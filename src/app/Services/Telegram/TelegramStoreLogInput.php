<?php

namespace App\Services\Telegram;

use App\Models\StoreChannelSetting;

final class TelegramStoreLogInput
{
    public static function ignores(array $payload): bool
    {
        $chatId = (string) (data_get($payload, 'message.chat.id') ?? data_get($payload, 'callback_query.message.chat.id'));

        return str_starts_with($chatId, '-') && StoreChannelSetting::query()
            ->where('singleton_key', StoreChannelSetting::SINGLETON_KEY)
            ->where('log_group_chat_id', $chatId)
            ->exists();
    }
}
