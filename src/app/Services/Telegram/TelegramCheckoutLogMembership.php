<?php

namespace App\Services\Telegram;

use App\Models\StoreChannelSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use TypeError;

final readonly class TelegramCheckoutLogMembership
{
    public function __construct(
        private TelegramBotClient $bot,
        private TelegramLocale $locale,
        private TelegramStockUpdatesButton $stockUpdates,
    ) {}

    public function allows(TelegramCallbackContext $context): bool
    {
        $setting = StoreChannelSetting::current();
        if (! $setting->require_log_group_join) {
            return true;
        }

        $member = $this->membership($setting->log_group_chat_id, $context->customer->telegram_id);
        if ($member === true) {
            return true;
        }

        $this->bot->answerCallbackQuery($context->callbackQueryId);
        $button = $member === false ? $this->stockUpdates->make($context->customer, $setting) : null;
        $this->bot->sendMessage(
            $context->chatId,
            $this->locale->translate($context->customer, $button === null ? 'checkout.log_group_unavailable' : 'checkout.log_group_required'),
            $button === null ? [] : ['inline_keyboard' => [[$button]]],
        );

        return false;
    }

    private function membership(string $chatId, int $telegramId): ?bool
    {
        try {
            $response = $this->bot->getChatMember($chatId, $telegramId);
        } catch (ConnectionException|RequestException|TypeError $exception) {
            Log::warning('telegram.log_membership_unavailable', ['error_class' => $exception::class]);

            return null;
        }

        if (($response['ok'] ?? null) !== true) {
            return null;
        }

        return match (data_get($response, 'result.status')) {
            'creator', 'administrator', 'member' => true,
            'left', 'kicked' => false,
            'restricted' => match (data_get($response, 'result.is_member')) {
                true => true,
                false => false,
                default => null,
            },
            default => null,
        };
    }
}
