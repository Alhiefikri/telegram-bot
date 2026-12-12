<?php

namespace App\Services;

use App\Models\StoreChannelSetting;
use App\Services\Telegram\CustomEmojiCapability;
use App\Services\Telegram\TelegramBotApiRedactor;
use App\Services\Telegram\TelegramBotClient;
use App\Services\Telegram\TelegramOutboundResponseValidator;
use App\Services\Telegram\TelegramUiIcons;
use Illuminate\Http\Client\RequestException;
use Throwable;

class StoreChannelSetupVerifier
{
    public function __construct(
        private readonly TelegramBotClient $telegram,
        private readonly TelegramUiIcons $uiIcons,
    ) {}

    /** @return array{success: bool, chat_id: ?string, message_id: ?string, error: ?string} */
    public function test(StoreChannelSetting $setting): array
    {
        $target = $this->target($setting);
        if ($target === '') {
            return ['success' => false, 'chat_id' => null, 'message_id' => null, 'error' => 'Channel belum dikonfigurasi. Isi username/link channel publik.'];
        }

        try {
            $chat = $this->telegram->getChat($target);
            if (data_get($chat, 'ok') !== true || ! data_get($chat, 'result.id')) {
                return ['success' => false, 'chat_id' => null, 'message_id' => null, 'error' => 'Bot cannot access channel: Telegram tidak mengembalikan chat ID.'];
            }

            $chatId = (string) data_get($chat, 'result.id', $target);
            $message = $this->telegram->sendMessage(
                $chatId,
                $this->uiIcons->renderLegacyIcons(
                    "✅ LHIE STORE channel test succeeded.\n\nThe channel can receive test messages. Automatic features are not enabled yet.",
                    CustomEmojiCapability::SCOPE_CHANNEL,
                ),
                options: [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_CHANNEL],
            );
            if (data_get($message, 'ok') !== true || ! data_get($message, 'result.message_id')) {
                return ['success' => false, 'chat_id' => $chatId, 'message_id' => null, 'error' => 'Bot cannot post to channel: Telegram tidak mengembalikan message ID.'];
            }

            return [
                'success' => true,
                'chat_id' => $chatId,
                'message_id' => (string) data_get($message, 'result.message_id', ''),
                'error' => null,
            ];
        } catch (RequestException $e) {
            $description = (string) data_get($e->response?->json(), 'description', $e->getMessage());
            $lowerDescription = strtolower($description);
            $error = str_contains($lowerDescription, 'not enough rights') || str_contains($lowerDescription, 'can\'t post')
                ? 'Bot cannot post to channel: '.$description
                : (str_contains($lowerDescription, 'forbidden') || str_contains($lowerDescription, 'not a member')
                    ? 'Bot cannot access channel: '.$description
                    : 'Test failed: '.$description);

            return ['success' => false, 'chat_id' => null, 'message_id' => null, 'error' => TelegramBotApiRedactor::redactText($error)];
        } catch (Throwable $e) {
            return ['success' => false, 'chat_id' => null, 'message_id' => null, 'error' => TelegramBotApiRedactor::redactText('Test failed: '.$e->getMessage())];
        }
    }

    public function canPostToLogGroup(string $chatId): bool
    {
        try {
            $chat = $this->telegram->getChat($chatId);
            if (($chat['ok'] ?? false) !== true
                || (string) data_get($chat, 'result.id') !== $chatId
                || ! in_array(data_get($chat, 'result.type'), ['group', 'supergroup'], true)) {
                return false;
            }

            $result = $this->telegram->sendMessage(
                $chatId,
                $this->uiIcons->renderLegacyIcons('✅ Tes grup log LHIE STORE.', CustomEmojiCapability::SCOPE_GROUP),
                options: [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_GROUP],
            );

            return app(TelegramOutboundResponseValidator::class)->isValidMessageId(data_get($result, 'result.message_id'));
        } catch (Throwable) {
            return false;
        }
    }

    public function canCheckLogMembership(string $chatId): bool
    {
        try {
            $bot = $this->telegram->getMe();
            $botId = data_get($bot, 'result.id');
            if (($bot['ok'] ?? false) !== true || ! is_int($botId) || $botId < 1) {
                return false;
            }

            $member = $this->telegram->getChatMember($chatId, $botId);

            return ($member['ok'] ?? false) === true
                && in_array(data_get($member, 'result.status'), ['administrator', 'creator'], true);
        } catch (Throwable) {
            return false;
        }
    }

    private function target(StoreChannelSetting $setting): string
    {
        $value = trim((string) ($setting->channel_username ?: $setting->channel_link));
        if ($value === '') {
            return '';
        }
        if (preg_match('~(?:https?://)?t\.me/([^/?#]+)~i', $value, $matches)) {
            $value = $matches[1];
        }

        return str_starts_with($value, '@') || str_starts_with($value, '-') ? $value : '@'.$value;
    }
}
