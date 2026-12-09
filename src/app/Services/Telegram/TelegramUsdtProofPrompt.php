<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class TelegramUsdtProofPrompt
{
    public function __construct(
        private readonly TelegramBotClient $bot,
        private readonly TelegramOutboundResponseValidator $responses,
    ) {}

    public function send(string $chatId, string $topUpId, string $text): void
    {
        $key = $this->key($chatId);
        Cache::lock($key.':lock', 30)->block(3, function () use ($key, $chatId, $topUpId, $text): void {
            $previous = Cache::get($key);
            if (($previous['top_up_id'] ?? null) === $topUpId) {
                return;
            }

            $response = $this->bot->sendMessage($chatId, $text, options: ['parse_mode' => null]);
            $messageId = $this->responses->messageIdFromResponse($response, 'USDT proof prompt');
            Cache::put($key, ['top_up_id' => $topUpId, 'message_id' => $messageId], now()->addHours(48));
            if ($previous !== null) {
                $this->delete($chatId, $previous['message_id']);
            }
        });
    }

    public function clear(string $chatId, ?string $topUpId = null): void
    {
        $key = $this->key($chatId);
        try {
            Cache::lock($key.':lock', 30)->block(3, function () use ($key, $chatId, $topUpId): void {
                $prompt = Cache::get($key);
                if ($prompt === null || ($topUpId !== null && $prompt['top_up_id'] !== $topUpId)) {
                    return;
                }

                Cache::forget($key);
                $this->delete($chatId, $prompt['message_id']);
            });
        } catch (Throwable $error) {
            Log::warning('telegram.usdt_proof_prompt_cleanup_failed', ['exception' => $error::class]);
        }
    }

    private function delete(string $chatId, string $messageId): void
    {
        try {
            $this->bot->deleteMessage($chatId, $messageId);
        } catch (Throwable $error) {
            Log::warning('telegram.usdt_proof_prompt_delete_failed', [
                'message_id' => $messageId,
                'exception' => $error::class,
            ]);
        }
    }

    private function key(string $chatId): string
    {
        return 'telegram:usdt-proof-prompt:'.$chatId;
    }
}
