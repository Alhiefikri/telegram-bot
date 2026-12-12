<?php

namespace App\Services\Telegram;

use App\Enums\StoreBalanceTopUpStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Enums\UsdtBalanceEntryKind;
use App\Models\CustomerUsdtTopUp;
use App\Models\StoreBalanceTopUp;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Services\Admin\ProductImageOptimizer;
use App\Services\PaidInvoice\PaidInvoiceRenderer;
use App\Services\PaidInvoice\PaidInvoiceTopUpPresentationAdapter;
use App\Storefront\StorefrontUrl;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Public Store Channel proof for a settled Store Balance top-up.
 *
 * Eligibility, masking, and rendering live in the PaidInvoice seam; the ledger
 * protocol owns every delivery transition, and the frozen effect target keeps
 * a later channel change from re-routing an already materialized post.
 */
final class BalanceTopUpChannelProofDeliveryPipeline
{
    public function __construct(
        private readonly TelegramOutboundEffectLedgerProtocol $ledger,
        private readonly TelegramOutboundResponseValidator $responseValidator,
        private readonly TelegramBotClient $bot,
        private readonly SalesProofPostFormatter $formatter,
        private readonly PaidInvoiceRenderer $invoiceRenderer,
        private readonly PaidInvoiceTopUpPresentationAdapter $invoicePresentation,
        private readonly StorefrontUrl $urls,
        private readonly TelegramUiIcons $icons,
        private readonly ProductImageOptimizer $images,
        private readonly TelegramStoreLogProofFormatter $logFormatter,
    ) {}

    public function deliver(TelegramOutboundEffect $effect): void
    {
        if ($effect->effect_type !== TelegramOutboundEffectType::BalanceTopUpChannelProof->value) {
            throw new InvalidArgumentException('Unsupported Telegram balance top-up channel proof effect type.');
        }

        $claimed = $this->ledger->claim((string) $effect->getKey());
        if ($claimed === null) {
            return;
        }

        try {
            $setting = StoreChannelSetting::current();
            if ($claimed->template_version === TelegramOutboundEffectService::TEMPLATE_STORE_LOG_TOP_UP) {
                $this->publishGroupLog($claimed, $setting);

                return;
            }

            $topUp = StoreBalanceTopUp::query()
                ->with('customer')
                ->findOrFail($claimed->source_id);

            if (! $setting->sales_proof_enabled) {
                $this->finalizeNotDeliverable($claimed, 'proof_disabled', 'Sales Proof Post is disabled.');

                return;
            }

            if (trim((string) ($setting->telegram_chat_id ?: $setting->channel_username)) === '') {
                $this->finalizeNotDeliverable($claimed, 'proof_target_missing', 'Store Channel chat is not configured.');

                return;
            }

            if (! $this->eligible($topUp)) {
                $this->finalizeNotDeliverable(
                    $claimed,
                    'balance_top_up_proof_not_eligible',
                    'Store Balance channel proof requires a settled paid top-up.',
                );

                return;
            }

            $presentation = $this->invoicePresentation->present($topUp);
            $invoice = $this->invoiceRenderer->render($presentation);

            try {
                $response = $this->bot->sendPhoto(
                    (string) $claimed->telegram_chat_id,
                    $invoice->bytes,
                    $invoice->filename,
                    $this->formatter->formatTopUp($presentation),
                    [
                        'inline_keyboard' => [[[
                            'text' => $this->formatter->shoppingButtonLabel(),
                            'url' => $this->shoppingButtonUrl(),
                        ]]],
                    ],
                    [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_CHANNEL],
                );
            } finally {
                unset($invoice, $presentation);
            }

            $messageId = $this->responseValidator->messageIdFromResponse($response, 'Telegram balance top-up channel proof');
            $this->ledger->finalizeSent(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $messageId,
            );
        } catch (Throwable $exception) {
            if ($this->ledger->isAmbiguous($exception)) {
                $this->ledger->finalizeUnknown(
                    (string) $claimed->getKey(),
                    (string) $claimed->claim_token,
                    $exception,
                );

                return;
            }

            if ($this->ledger->finalizeFailed(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $exception,
            )) {
                throw $exception;
            }
        }
    }

    private function publishGroupLog(TelegramOutboundEffect $effect, StoreChannelSetting $setting): void
    {
        if ($setting->log_group_chat_id === null || $setting->log_group_chat_id !== $effect->telegram_chat_id) {
            $this->finalizeNotDeliverable($effect, 'proof_target_missing', 'Grup Log top-up tidak lagi dikonfigurasi untuk tujuan ini.');

            return;
        }

        $credit = match ($effect->source_type) {
            StoreBalanceTopUp::class => DB::table('store_balance_top_ups as top_up')
                ->leftJoin('customers as customer', 'customer.id', '=', 'top_up.customer_id')
                ->where('top_up.id', $effect->source_id)->where('top_up.status', StoreBalanceTopUpStatus::Paid->value)
                ->whereNotNull('top_up.settled_at')->where('top_up.currency', 'IDR')
                ->first(['top_up.amount', 'top_up.provider_payment_method as method', 'customer.telegram_id']),
            CustomerUsdtTopUp::class => DB::table('customer_usdt_top_up_resolutions as resolution')
                ->join('customer_usdt_balance_entries as entry', 'entry.id', '=', 'resolution.entry_id')
                ->join('customer_usdt_top_ups as top_up', 'top_up.id', '=', 'resolution.top_up_id')
                ->leftJoin('customers as customer', 'customer.id', '=', 'top_up.customer_id')
                ->where('resolution.top_up_id', $effect->source_id)
                ->where('entry.kind', UsdtBalanceEntryKind::FundingCredit->value)
                ->first(['entry.amount_micro as amount', 'top_up.rail as method', 'customer.telegram_id']),
            default => null,
        };
        if ($credit === null || (int) $credit->amount <= 0) {
            $this->finalizeNotDeliverable($effect, 'balance_top_up_proof_not_eligible', 'Top-up belum memiliki saldo yang dikreditkan.');

            return;
        }

        $scope = CustomEmojiCapability::SCOPE_GROUP;
        $message = $this->logFormatter->wallet(
            (int) $credit->amount,
            $effect->source_type === CustomerUsdtTopUp::class,
            $credit->telegram_id === null ? null : (int) $credit->telegram_id,
            $credit->method,
        );
        $markup = ['inline_keyboard' => [[[
            ...$this->icons->apply('menu.balance', 'Open Store Bot', $scope, preserveFallbackOnRejection: true),
            'style' => 'primary',
            'url' => $this->shoppingButtonUrl(),
        ]]]];
        $options = ['parse_mode' => 'HTML', TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => $scope];
        $photo = $this->images->telegramPhoto($setting->wallet_log_banner_path);
        $method = $photo === null ? 'sendMessage' : 'sendPhoto';
        if ($effect->telegram_method !== $method && ! TelegramOutboundEffect::query()->whereKey($effect->getKey())
            ->where('state', TelegramOutboundEffectState::Sending->value)
            ->where('claim_token', $effect->claim_token)->update(['telegram_method' => $method])) {
            return;
        }
        $response = $photo === null
            ? $this->bot->sendMessage($effect->telegram_chat_id, $message, $markup, $options)
            : $this->bot->sendPhoto($effect->telegram_chat_id, $photo['contents'], $photo['filename'], $message, $markup, $options);
        $messageId = $this->responseValidator->messageIdFromResponse($response, 'Telegram top-up group log');
        $this->ledger->finalizeSent((string) $effect->getKey(), (string) $effect->claim_token, $messageId);
    }

    private function eligible(StoreBalanceTopUp $topUp): bool
    {
        return $topUp->status === StoreBalanceTopUpStatus::Paid
            && $topUp->settled_at !== null
            && $topUp->settledPaymentTotal() !== null
            && (int) $topUp->amount > 0
            && strtoupper(trim((string) $topUp->currency)) === 'IDR'
            && in_array(strtoupper(trim((string) $topUp->provider_payment_method)), ['QRIS', 'QR_MANUAL'], true);
    }

    private function shoppingButtonUrl(): string
    {
        return $this->urls->telegramStartUrl();
    }

    private function finalizeNotDeliverable(TelegramOutboundEffect $effect, string $reason, string $message): void
    {
        $this->ledger->finalizeNotDeliverable(
            (string) $effect->getKey(),
            (string) $effect->claim_token,
            $reason,
            $message,
        );
    }
}
