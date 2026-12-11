<?php

namespace App\Services\Telegram;

use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Models\Order;
use App\Models\SalesProofPost;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Services\Admin\ProductImageOptimizer;
use App\Services\PaidInvoice\PaidInvoiceOrderPresentationAdapter;
use App\Services\PaidInvoice\PaidInvoiceRenderer;
use App\Services\PaymentReceiptReport;
use App\Storefront\StorefrontUrl;
use App\Support\DogfoodTiming;
use App\Support\Money;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Adapter for the public Store Channel Sales Proof delivery. The Sales Proof
 * row is a read projection; only the ledger protocol owns delivery state.
 */
final class SalesProofDeliveryPipeline
{
    public function __construct(
        private readonly TelegramOutboundEffectLedgerProtocol $ledger,
        private readonly TelegramOutboundResponseValidator $responseValidator,
        private readonly TelegramBotClient $bot,
        private readonly SalesProofPostFormatter $formatter,
        private readonly SalesProofPostNumbering $numbering,
        private readonly SalesProofStockSignal $stockSignal,
        private readonly StorefrontUrl $urls,
        private readonly PaidInvoiceRenderer $invoiceRenderer,
        private readonly PaidInvoiceOrderPresentationAdapter $invoicePresentation,
        private readonly SalesProofEffectNormalizer $effectNormalizer,
        private readonly ProductImageOptimizer $images,
        private readonly TelegramProductNameRenderer $productNames,
        private readonly TelegramUiIcons $uiIcons,
        private readonly PaymentReceiptReport $receiptReport,
    ) {}

    public function deliver(TelegramOutboundEffect $effect): void
    {
        if ($effect->effect_type !== TelegramOutboundEffectType::SalesProofPost->value) {
            throw new InvalidArgumentException('Unsupported Telegram Sales Proof effect type.');
        }

        $effect = $this->effectNormalizer->normalize($effect);
        $claimed = $this->ledger->claim((string) $effect->getKey());
        if ($claimed === null) {
            return;
        }

        try {
            $order = Order::query()
                ->with(['customer', 'orderItems', 'salesProofPost', 'payments'])
                ->findOrFail($claimed->source_id);
            $setting = StoreChannelSetting::current();
            $isGroupLog = $claimed->template_version === TelegramOutboundEffectService::TEMPLATE_STORE_LOG_SALE;
            $chatId = $isGroupLog
                ? (string) $setting->log_group_chat_id
                : trim((string) ($setting->telegram_chat_id ?: $setting->channel_username));

            if (! $setting->sales_proof_enabled) {
                $this->finalizeNotDeliverable($claimed, 'proof_disabled', 'Sales Proof Post is disabled.');

                return;
            }

            if ($chatId === '' || ($isGroupLog && $chatId !== (string) $claimed->telegram_chat_id)) {
                $this->finalizeNotDeliverable($claimed, 'proof_target_missing', 'Store Channel chat is not configured.');

                return;
            }

            $invariantFailure = app(SalesProofEligibility::class)->rejectionReason($order);
            if ($invariantFailure !== null) {
                $this->finalizeNotDeliverable($claimed, 'proof_not_eligible', $invariantFailure);

                return;
            }

            if ($isGroupLog) {
                $response = $this->sendGroupLog($order, $claimed);
                if ($response === null) {
                    return;
                }
            } elseif ($this->isPhotoEffect($claimed)) {
                $presentation = $this->invoicePresentation->present($order);
                $invoice = $this->invoiceRenderer->render($presentation);
                $remainingStock = $this->stockSignal->forOrder($order);
                $postNumber = $this->numbering->reserveNextNumber();

                try {
                    $response = $this->bot->sendPhoto(
                        (string) $claimed->telegram_chat_id,
                        $invoice->bytes,
                        $invoice->filename,
                        $this->formatter->format($presentation, $postNumber, $remainingStock),
                        [
                            'inline_keyboard' => [[[
                                'text' => $this->formatter->shoppingButtonLabel(),
                                'url' => $this->salesProofShoppingButtonUrl($order),
                            ]]],
                        ],
                        [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_CHANNEL],
                    );
                } finally {
                    unset($invoice, $presentation);
                }
            } else {
                $postNumber = $this->numbering->reserveNextNumber();
                $response = $this->bot->sendMessage(
                    (string) $claimed->telegram_chat_id,
                    $this->formatter->formatLegacy($order, $postNumber),
                    [
                        'inline_keyboard' => [[[
                            'text' => $this->formatter->shoppingButtonLabel(),
                            'url' => $this->salesProofShoppingButtonUrl($order),
                        ]]],
                    ],
                    [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_CHANNEL],
                );
            }
            $messageId = $this->responseValidator->messageIdFromResponse($response, 'Telegram Sales Proof');
            $finalized = $this->ledger->finalizeSent(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $messageId,
            );

            if ($finalized !== null) {
                $this->synchronizeSentProjection($finalized);
                Log::info('telegram.sales_proof_effect_sent', [
                    'effect_id' => (string) $finalized->getKey(),
                    'source_correlation_id' => DogfoodTiming::correlation($finalized->source_id),
                    'attempts' => (int) $finalized->attempts,
                    'telegram_message_id' => (string) $finalized->telegram_message_id,
                ]);
            }
        } catch (Throwable $exception) {
            if ($this->ledger->isAmbiguous($exception)) {
                $finalized = $this->ledger->finalizeUnknown(
                    (string) $claimed->getKey(),
                    (string) $claimed->claim_token,
                    $exception,
                );
                if ($finalized !== null) {
                    $this->synchronizeUnknownProjection($finalized);
                }
                $this->logDeliveryFailure($finalized ?? $claimed, $exception, 'unknown');

                return;
            }

            $finalized = $this->ledger->finalizeFailed(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $exception,
            );
            if ($finalized !== null) {
                $this->synchronizeFailedProjection($finalized);
            }
            $this->logDeliveryFailure($finalized ?? $claimed, $exception, 'failed');
        }
    }

    public function synchronizeRecoveredUnknown(TelegramOutboundEffect $effect): void
    {
        if ($effect->effect_type === TelegramOutboundEffectType::SalesProofPost->value) {
            $this->synchronizeUnknownProjection($effect);
        }
    }

    /**
     * Repair Sales Proof Post projections for effects already finalized as sent.
     *
     * Recovery only examines sent ledger rows; it never claims or dispatches an
     * effect. Conditional projection updates make repeated recovery idempotent.
     */
    public function reconcileSentProjections(int $chunk = 100): int
    {
        $repaired = 0;
        $effects = app(TelegramOutboundRecoveryPage::class)->load(
            'sent_sales_proof_projections',
            TelegramOutboundEffect::query()
                ->where('source_type', Order::class)
                ->where('effect_type', TelegramOutboundEffectType::SalesProofPost->value)
                ->where('state', TelegramOutboundEffectState::Sent->value),
            max(1, $chunk),
        );

        foreach ($effects as $effect) {
            if ($this->synchronizeSentProjection($effect)) {
                $repaired++;
            }
        }

        return $repaired;
    }

    public function recoverMissingApiProofs(int $chunk = 100): int
    {
        $orders = app(TelegramOutboundRecoveryPage::class)->load(
            'api_sales_proof_handoffs',
            Order::query()->whereNotNull('api_order_claim_id')->where('payment_status', 'paid')
                ->whereIn('order_status', ['processing', 'completed'])->whereDoesntHave('salesProofPost'),
            max(1, $chunk),
        );
        $dispatched = 0;
        foreach ($orders as $order) {
            $effect = DB::transaction(function () use ($order): ?TelegramOutboundEffect {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                if (! StoreChannelSetting::current()->sales_proof_enabled
                    || app(SalesProofEligibility::class)->rejectionReason($locked) !== null) {
                    return null;
                }
                $post = SalesProofPost::query()->firstOrCreate(['order_id' => $locked->id], ['status' => SalesProofPost::STATUS_PENDING]);

                return app(TelegramOutboundEffectService::class)->recordSalesProofPost($locked, $post);
            });
            if ($effect !== null) {
                app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
                $dispatched++;
            }
        }

        return $dispatched;
    }

    private function sendGroupLog(Order $order, TelegramOutboundEffect $claimed): ?array
    {
        $scope = CustomEmojiCapability::SCOPE_GROUP;
        $items = $order->orderItems->take(8);
        $lines = $items->map(fn ($item): string => $this->productNames->render(
            e(mb_strimwidth((string) $item->product_name, 0, 64, '…', 'UTF-8')),
            $item->product_icon,
            $item->product_custom_emoji_id,
            $scope,
        ).' × '.$item->quantity);
        if ($order->orderItems->count() > $items->count()) {
            $lines->push('+ '.($order->orderItems->count() - $items->count()).' more items');
        }
        $count = $order->orderItems->sum('quantity');
        $paid = $this->groupPaidAmount($order);
        $text = implode("\n", [
            $this->uiIcons->renderTextIcon('message.success', $scope).' <b>Order paid</b>',
            '',
            $this->uiIcons->renderTextIcon('message.cart', $scope).' <b>Products purchased</b>',
            ...$lines,
            '',
            $this->uiIcons->renderTextIcon('message.quantity', $scope).' <b>Quantity:</b> '.$count,
            ...($paid === null ? [] : [$this->uiIcons->renderTextIcon('message.cash', $scope).' <b>Total paid:</b> '.$paid]),
            '',
            'Open the product to check current stock and pricing.',
        ]);
        $keyboard = ['inline_keyboard' => [[[
            ...$this->uiIcons->apply('menu.products', 'View Product', $scope, preserveFallbackOnRejection: true),
            'style' => 'primary',
            'url' => $this->salesProofShoppingButtonUrl($order),
        ]]]];
        $options = ['parse_mode' => 'HTML', TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => $scope];
        $product = $items->first()?->product;
        $family = $product?->family;
        $photo = null;
        foreach (array_unique([$product?->telegram_image_path, $product?->image_path, $family?->telegram_image_path, $family?->image_path]) as $path) {
            if ($path !== null && ($photo = $this->images->telegramPhoto($path)) !== null) {
                break;
            }
        }
        $method = $photo === null ? 'sendMessage' : 'sendPhoto';
        if ($claimed->telegram_method !== $method && ! TelegramOutboundEffect::query()->whereKey($claimed->getKey())
            ->where('state', TelegramOutboundEffectState::Sending->value)
            ->where('claim_token', $claimed->claim_token)->update(['telegram_method' => $method])) {
            return null;
        }

        return $photo === null
            ? $this->bot->sendMessage($claimed->telegram_chat_id, $text, $keyboard, $options)
            : $this->bot->sendPhoto($claimed->telegram_chat_id, $photo['contents'], $photo['filename'], $text, $keyboard, $options);
    }

    private function groupPaidAmount(Order $order): ?string
    {
        $payment = $this->receiptReport->canonicalFromPayments($order->payments->filter(
            fn ($payment): bool => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null,
        ))->first();
        if ($payment === null) {
            return null;
        }

        return match ($this->receiptReport->currency($payment)) {
            'IDR' => Money::rupiah($payment->provider_total_payment ?? $order->total_amount),
            'USDT' => Money::usdt($payment->amount),
            'XTR' => Money::xtr((int) $payment->amount),
            default => null,
        };
    }

    private function salesProofShoppingButtonUrl(Order $order): string
    {
        $productId = $order->orderItems->first()?->product_id;

        return $productId
            ? $this->urls->telegramProductStartUrlForId((int) $productId)
            : $this->urls->telegramStartUrl();
    }

    private function isPhotoEffect(TelegramOutboundEffect $effect): bool
    {
        return $effect->telegram_method === 'sendPhoto'
            && $effect->template_version === TelegramOutboundEffectService::TEMPLATE_SALES_PROOF;
    }

    private function synchronizeSentProjection(TelegramOutboundEffect $effect): bool
    {
        $messageId = (string) $effect->telegram_message_id;
        if (! $this->responseValidator->isValidMessageId($messageId)) {
            return false;
        }

        $sentAt = $effect->sent_at ?? now();
        $attempts = (int) $effect->attempts;

        return SalesProofPost::query()
            ->where('order_id', $effect->source_id)
            ->where(function ($post) use ($messageId, $sentAt, $attempts): void {
                $post
                    ->where('status', '<>', SalesProofPost::STATUS_SENT)
                    ->orWhere('attempts', '<>', $attempts)
                    ->orWhereNull('telegram_message_id')
                    ->orWhere('telegram_message_id', '<>', $messageId)
                    ->orWhereNull('sent_at')
                    ->orWhere('sent_at', '<>', $sentAt)
                    ->orWhereNotNull('last_error');
            })
            ->update([
                'status' => SalesProofPost::STATUS_SENT,
                'attempts' => $attempts,
                'telegram_message_id' => $messageId,
                'sent_at' => $sentAt,
                'last_error' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    private function synchronizeUnknownProjection(TelegramOutboundEffect $effect): void
    {
        SalesProofPost::query()
            ->where('order_id', $effect->source_id)
            ->update([
                'status' => SalesProofPost::STATUS_UNKNOWN,
                'attempts' => (int) $effect->attempts,
                'last_error' => mb_substr($effect->last_error ?: 'Sales Proof delivery outcome is unknown and requires review.', 0, 1000),
                'updated_at' => $effect->unknown_at ?? now(),
            ]);
    }

    private function synchronizeFailedProjection(TelegramOutboundEffect $effect): void
    {
        SalesProofPost::query()
            ->where('order_id', $effect->source_id)
            ->whereNotIn('status', [
                SalesProofPost::STATUS_SENT,
                SalesProofPost::STATUS_UNKNOWN,
                SalesProofPost::STATUS_MANUAL_REVIEW,
            ])
            ->update([
                'status' => SalesProofPost::STATUS_FAILED,
                'attempts' => (int) $effect->attempts,
                'last_error' => mb_substr($effect->last_error ?: 'Sales Proof delivery failed before completion.', 0, 1000),
                'updated_at' => now(),
            ]);
    }

    private function finalizeNotDeliverable(TelegramOutboundEffect $effect, string $reason, string $message): void
    {
        $finalized = $this->ledger->finalizeNotDeliverable(
            (string) $effect->getKey(),
            (string) $effect->claim_token,
            $reason,
            $message,
        );
        if ($finalized !== null) {
            $this->synchronizeFailedProjection($finalized);
            Log::warning('telegram.sales_proof_effect_not_deliverable', [
                'effect_id' => (string) $finalized->getKey(),
                'source_correlation_id' => DogfoodTiming::correlation($finalized->source_id),
                'attempts' => (int) $finalized->attempts,
                'reason' => $reason,
            ]);
        }
    }

    private function logDeliveryFailure(
        TelegramOutboundEffect $effect,
        Throwable $exception,
        string $state,
    ): void {
        Log::warning('telegram.sales_proof_effect_failed', [
            'effect_id' => (string) $effect->getKey(),
            'source_correlation_id' => DogfoodTiming::correlation($effect->source_id),
            'attempts' => (int) $effect->attempts,
            'state' => $state,
            'last_error_code' => $effect->last_error_code,
            'http_status' => $exception instanceof RequestException ? $exception->response?->status() : null,
            'exception' => $exception::class,
        ]);
    }
}
