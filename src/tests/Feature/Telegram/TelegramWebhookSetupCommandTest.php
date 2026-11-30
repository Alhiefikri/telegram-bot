<?php

namespace Tests\Feature\Telegram;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TelegramWebhookSetupCommandTest extends TestCase
{
    public function test_it_sets_telegram_webhook_from_app_url_and_secret(): void
    {
        config()->set('app.url', 'https://store.example.com');
        config()->set('services.telegram.token', 'bot-token');
        config()->set('services.telegram.webhook_secret', 'webhook-secret');
        config()->set('services.telegram.api_base_url', 'https://api.telegram.org');

        Http::fake([
            'https://api.telegram.org/botbot-token/setWebhook' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $this->artisan('telegram:webhook:set')->assertSuccessful();

        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/botbot-token/setWebhook'
            && $request['url'] === 'https://store.example.com/api/webhook/telegram'
            && $request['secret_token'] === 'webhook-secret'
            && $request['allowed_updates'] === ['message', 'callback_query', 'pre_checkout_query']
            && $request['drop_pending_updates'] === false);
    }

    public function test_it_skips_when_app_url_is_not_public_https(): void
    {
        config()->set('app.url', 'http://127.0.0.1:8000');
        config()->set('services.telegram.token', 'bot-token');
        config()->set('services.telegram.webhook_secret', 'webhook-secret');

        Http::fake();

        $this->artisan('telegram:webhook:set')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_setup_and_release_gate_share_the_dedicated_hostname(): void
    {
        $this->withWebhookHostFile("telegram-hook.example.com\n", function (): void {
            Http::fake([
                '*/setWebhook' => Http::response(['ok' => true, 'result' => true]),
                '*/getWebhookInfo' => Http::response(['ok' => true, 'result' => [
                    'url' => 'https://telegram-hook.example.com/api/webhook/telegram',
                    'pending_update_count' => 0,
                ]]),
            ]);

            $this->artisan('telegram:webhook:set')->assertSuccessful();
            $this->artisan('ops:check-telegram-webhook')->assertSuccessful();

            Http::assertSent(fn ($request) => str_ends_with($request->url(), '/setWebhook')
                && $request['url'] === 'https://telegram-hook.example.com/api/webhook/telegram'
                && $request['secret_token'] === 'webhook-secret'
                && $request['drop_pending_updates'] === false);
            $this->assertSame('https://store.example.com', config('app.url'));
        });
    }

    public function test_both_commands_reject_an_invalid_override_without_contacting_telegram(): void
    {
        $this->withWebhookHostFile("https://other.example.com/path\n", function (): void {
            Http::fake();

            $this->artisan('telegram:webhook:set')->assertFailed();
            $this->artisan('ops:check-telegram-webhook')->assertFailed();
            Http::assertNothingSent();
        });
    }

    private function withWebhookHostFile(string $value, callable $test): void
    {
        $previous = $this->app->storagePath();
        $storage = sys_get_temp_dir().'/telegram-hook-'.Str::uuid();
        File::makeDirectory($storage.'/app', 0700, true);
        File::put($storage.'/app/telegram-webhook-host', $value);
        $this->app->useStoragePath($storage);
        config()->set('app.url', 'https://store.example.com');
        config()->set('services.telegram.token', 'bot-token');
        config()->set('services.telegram.webhook_secret', 'webhook-secret');

        try {
            $test();
        } finally {
            $this->app->useStoragePath($previous);
            File::deleteDirectory($storage);
        }
    }
}
