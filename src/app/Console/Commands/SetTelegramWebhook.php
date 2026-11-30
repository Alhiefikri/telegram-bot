<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBotApiRequestFactory;
use App\Services\Telegram\TelegramWebhookTarget;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SetTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook:set {--dry-run : Print the target without calling Telegram}';

    protected $description = 'Set the Telegram webhook to the configured HTTPS target.';

    public function handle(TelegramBotApiRequestFactory $requests, TelegramWebhookTarget $target): int
    {
        $token = trim((string) config('services.telegram.token'));
        $secret = trim((string) config('services.telegram.webhook_secret'));

        if ($token === '') {
            $this->warn('Telegram bot token is empty. Webhook setup skipped.');

            return self::SUCCESS;
        }

        if ($secret === '') {
            $this->warn('Telegram webhook secret is empty. Webhook setup skipped.');

            return self::SUCCESS;
        }

        try {
            $webhookUrl = $target->url();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! Str::startsWith($webhookUrl, 'https://')) {
            $this->warn('APP_URL must be a public HTTPS URL for Telegram webhooks. Webhook setup skipped.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line('Telegram webhook target: '.$webhookUrl);

            return self::SUCCESS;
        }

        try {
            $response = $requests->request()->post($requests->url('setWebhook'), [
                'url' => $webhookUrl,
                'secret_token' => $secret,
                'allowed_updates' => ['message', 'callback_query', 'pre_checkout_query'],
                'drop_pending_updates' => false,
            ]);
        } catch (ConnectionException) {
            $this->error('Telegram webhook setup failed: request failed');

            return self::FAILURE;
        }

        if (! $response->ok() || data_get($response->json(), 'ok') !== true) {
            $this->error('Telegram webhook setup failed: Telegram did not confirm registration.');

            return self::FAILURE;
        }

        $this->info('Telegram webhook configured: '.$webhookUrl);

        return self::SUCCESS;
    }
}
