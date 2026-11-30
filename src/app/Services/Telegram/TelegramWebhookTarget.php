<?php

namespace App\Services\Telegram;

use InvalidArgumentException;

final class TelegramWebhookTarget
{
    public function url(): string
    {
        $file = storage_path('app/telegram-webhook-host');
        $base = rtrim(trim((string) config('app.url')), '/');

        if (file_exists($file) || is_link($file)) {
            $contents = is_file($file) && is_readable($file) ? file_get_contents($file, length: 257) : false;
            $host = is_string($contents) && strlen($contents) <= 255 ? trim($contents) : '';

            if (! preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $host)) {
                throw new InvalidArgumentException('Telegram webhook host file must contain one DNS hostname.');
            }

            $base = 'https://'.strtolower($host);
        }

        return $base.'/api/webhook/telegram';
    }
}
