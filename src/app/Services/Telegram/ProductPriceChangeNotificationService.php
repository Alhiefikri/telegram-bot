<?php

namespace App\Services\Telegram;

use App\Enums\TelegramOutboundEffectType;
use App\Models\Product;
use App\Models\ProductPriceChangeEvent;
use App\Models\ProductPriceChangeNotificationRecipient;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Services\Catalog\CatalogFamilyIconResolver;
use App\Storefront\StorefrontUrl;
use App\Support\DogfoodTiming;
use App\Support\Money;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProductPriceChangeNotificationService
{
    public function __construct(
        private readonly TelegramBotClient $bot,
        private readonly TelegramLocale $locale,
        private readonly StorefrontUrl $urls,
        private readonly TelegramProductNameRenderer $productNames,
        private readonly CatalogFamilyIconResolver $familyIcons,
        private readonly TelegramUiIcons $uiIcons,
        private readonly TelegramOutboundEffectService $outboundEffects,
        private readonly TelegramOutboundEffectLedgerProtocol $ledger,
        private readonly TelegramOutboundResponseValidator $responseValidator,
    ) {}

    public function createEventForCommittedUpdate(Product $product, array $oldValues, array $newValues): ?ProductPriceChangeEvent
    {
        $oldIdr = (int) $oldValues['price_amount'];
        $newIdr = (int) $newValues['price_amount'];
        $oldUsdt = $oldValues['usdt_price_amount'] === null ? null : (int) $oldValues['usdt_price_amount'];
        $newUsdt = $newValues['usdt_price_amount'] === null ? null : (int) $newValues['usdt_price_amount'];

        if (($oldIdr === $newIdr && $oldUsdt === $newUsdt) || ! $product->is_active || $product->isLinkPackage() || $product->availableStock() < 1) {
            return null;
        }

        $chatId = StoreChannelSetting::current()->logGroupFor(now());
        if ($chatId === null) {
            return null;
        }

        return DB::transaction(function () use ($product, $oldIdr, $newIdr, $oldUsdt, $newUsdt, $chatId): ProductPriceChangeEvent {
            $icon = $this->familyIcons->forProduct($product);
            $event = ProductPriceChangeEvent::create([
                'event_key' => (string) Str::uuid(),
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_icon' => $icon->icon,
                'product_custom_emoji_id' => $icon->customEmojiId,
                'old_price_amount' => $oldIdr,
                'new_price_amount' => $newIdr,
                'old_usdt_price_amount' => $oldUsdt,
                'new_usdt_price_amount' => $newUsdt,
                // Prevent pre-cutover workers from building a customer audience during a rolling restart.
                'recipients_materialized_at' => now(),
            ]);

            $this->outboundEffects->recordPriceChangeLogGroup($event, $chatId);

            return $event;
        }, 5);
    }

    public function deliver(int $eventId): void
    {
        if (blank(config('services.telegram.token'))) {
            return;
        }

        $effect = $this->ledger->readyToDispatchQuery(effectType: TelegramOutboundEffectType::PriceChangeStoreChannel->value)
            ->where('source_type', ProductPriceChangeEvent::class)
            ->where('source_id', (string) $eventId)
            ->where('target_type', 'store_log_group')
            ->orderBy('sequence')
            ->first();
        if ($effect === null) {
            return;
        }

        $event = ProductPriceChangeEvent::query()->findOrFail($eventId);
        $claimed = $this->ledger->claim((string) $effect->getKey());
        if ($claimed === null) {
            return;
        }

        if (StoreChannelSetting::current()->logGroupFor($event->created_at) !== $claimed->telegram_chat_id) {
            $finalized = $this->ledger->finalizeNotDeliverable($claimed->id, $claimed->claim_token, 'price_change_log_group_unavailable');
            if ($finalized !== null) {
                $this->synchronizeFailedProjection($finalized);
            }

            return;
        }

        try {
            $locale = TelegramLocale::STORE_CHANNEL_LOCALE;
            $scope = CustomEmojiCapability::SCOPE_GROUP;
            $response = $this->bot->sendMessage(
                $claimed->telegram_chat_id,
                $this->message($event, $locale, $scope),
                ['inline_keyboard' => [[[
                    ...$this->uiIcons->apply('menu.products', $this->locale->translateLocale($locale, 'notification.store_channel.cta'), $scope, preserveFallbackOnRejection: true),
                    'url' => $this->urls->telegramProductStartUrlForId((int) $event->product_id),
                    'style' => 'primary',
                ]]]],
                [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => $scope],
            );
            $messageId = $this->responseValidator->messageIdFromResponse($response, 'Telegram price notification');
        } catch (Throwable $exception) {
            $this->finalizeFailure($event, $claimed, $exception);

            return;
        }

        $finalized = $this->ledger->finalizeSent($claimed->id, $claimed->claim_token, (string) $messageId);
        if ($finalized !== null) {
            $event->forceFill([
                'store_channel_sent_at' => $finalized->sent_at,
                'store_channel_failed_at' => null,
                'store_channel_last_error' => null,
                'store_channel_message_id' => (string) $messageId,
                'store_channel_attempts' => (int) $finalized->attempts,
            ])->save();
        }
    }

    private function finalizeFailure(ProductPriceChangeEvent $event, TelegramOutboundEffect $claimed, Throwable $exception): void
    {
        $ambiguous = $this->ledger->isAmbiguous($exception);
        $finalized = $ambiguous
            ? $this->ledger->finalizeUnknown($claimed->id, $claimed->claim_token, $exception)
            : $this->ledger->finalizeFailed($claimed->id, $claimed->claim_token, $exception);
        if ($finalized === null) {
            return;
        }

        if ($ambiguous) {
            $this->synchronizeRecoveredUnknown($finalized);
        } else {
            $this->synchronizeFailedProjection($finalized, $exception);
        }

        Log::warning('telegram.product_price_change_effect_failed', [
            'event_id' => $event->id,
            'effect_id' => $claimed->id,
            'effect_type' => $claimed->effect_type,
            'recipient_correlation_id' => DogfoodTiming::correlation($claimed->telegram_chat_id),
            'attempts' => $claimed->attempts,
            'status' => $ambiguous ? 'unknown' : 'terminal_failure',
            'http_status' => $exception instanceof RequestException ? $exception->response?->status() : null,
            'exception' => $exception::class,
        ]);
    }

    private function synchronizeFailedProjection(TelegramOutboundEffect $effect, ?Throwable $exception = null): void
    {
        ProductPriceChangeEvent::query()
            ->whereKey($effect->source_id)
            ->whereNull('store_channel_sent_at')
            ->update([
                'store_channel_failed_at' => $effect->failed_at,
                'store_channel_last_error' => $exception === null ? $effect->last_error : mb_substr(TelegramBotApiRedactor::redactText($exception::class.': '.$exception->getMessage()), 0, 2000),
                'store_channel_attempts' => (int) $effect->attempts,
                'updated_at' => now(),
            ]);
    }

    public function synchronizeRecoveredUnknown(TelegramOutboundEffect $effect): void
    {
        $error = mb_substr($effect->last_error ?: 'Price change notification delivery outcome is unknown and requires review.', 0, 2000);
        if ($effect->source_type === ProductPriceChangeNotificationRecipient::class
            && $effect->effect_type === TelegramOutboundEffectType::PriceChangeNotificationRecipient->value) {
            ProductPriceChangeNotificationRecipient::query()
                ->whereKey($effect->source_id)
                ->whereNull('sent_at')
                ->update([
                    'failed_at' => null,
                    'attempts' => (int) $effect->attempts,
                    'last_error' => $error,
                    'updated_at' => $effect->unknown_at ?? now(),
                ]);

            return;
        }

        if ($effect->source_type !== ProductPriceChangeEvent::class || $effect->effect_type !== TelegramOutboundEffectType::PriceChangeStoreChannel->value) {
            return;
        }

        ProductPriceChangeEvent::query()
            ->whereKey($effect->source_id)
            ->whereNull('store_channel_sent_at')
            ->update([
                'store_channel_failed_at' => null,
                'store_channel_attempts' => (int) $effect->attempts,
                'store_channel_last_error' => $error,
                'updated_at' => $effect->unknown_at ?? now(),
            ]);
    }

    private function message(ProductPriceChangeEvent $event, string $locale, string $scope): string
    {
        $text = fn (string $key): string => $this->locale->translateLocale($locale, 'notification.price.'.$key);
        $icon = $this->uiIcons->renderTextIcon('message.price_tag', $scope);
        $arrow = $this->uiIcons->renderLegacyIcons(' → ', $scope);
        $lines = [
            trim($icon.' '.$text($this->titleKey($event))),
            TelegramStoreLogLayout::DIVIDER,
            '',
            $this->productNames->render($event->product_name, $event->product_icon, $event->product_custom_emoji_id, $scope),
            '',
        ];

        if ($event->old_price_amount !== $event->new_price_amount) {
            $label = $this->uiIcons->renderLegacyIcons($text('qris.label'), $scope);
            $lines[] = $label.': '.Money::rupiah($event->old_price_amount).$arrow.Money::rupiah($event->new_price_amount);
        }

        $usdtLine = $this->usdtLine($event, $locale, $arrow);
        if ($usdtLine !== null) {
            $label = $this->uiIcons->renderTextIcon('message.crypto', $scope).' '.$text('usdt.label');
            $lines[] = $label.': '.$usdtLine;
        }

        $lines[] = '';
        $lines[] = $text('existing_orders');

        return implode("\n", $lines);
    }

    private function titleKey(ProductPriceChangeEvent $event): string
    {
        $oldUsdt = $event->old_usdt_price_amount;
        $newUsdt = $event->new_usdt_price_amount;
        if (($oldUsdt === null) !== ($newUsdt === null)) {
            return 'title.update';
        }

        $idrDirection = $event->new_price_amount <=> $event->old_price_amount;
        $usdtDirection = $newUsdt <=> $oldUsdt;

        return match ($idrDirection + $usdtDirection) {
            -2, -1 => 'title.drop',
            1, 2 => 'title.increase',
            default => 'title.update',
        };
    }

    private function usdtLine(ProductPriceChangeEvent $event, string $locale, string $arrow): ?string
    {
        if ($event->old_usdt_price_amount === $event->new_usdt_price_amount) {
            return null;
        }
        if ($event->old_usdt_price_amount === null) {
            return $this->locale->translateLocale($locale, 'notification.price.usdt.now_available', ['amount' => Money::usdt($event->new_usdt_price_amount)]);
        }
        if ($event->new_usdt_price_amount === null) {
            return $this->locale->translateLocale($locale, 'notification.price.usdt.unavailable');
        }

        return Money::usdt($event->old_usdt_price_amount).$arrow.Money::usdt($event->new_usdt_price_amount);
    }
}
