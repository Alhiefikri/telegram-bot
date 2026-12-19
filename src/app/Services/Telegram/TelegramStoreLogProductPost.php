<?php

namespace App\Services\Telegram;

use App\Models\Product;
use App\Services\Admin\ProductImageOptimizer;
use App\Storefront\StorefrontUrl;

final readonly class TelegramStoreLogProductPost
{
    public function __construct(
        private TelegramBotClient $bot,
        private TelegramUiIcons $icons,
        private ProductImageOptimizer $images,
        private StorefrontUrl $urls,
    ) {}

    /** @return array{contents: string, filename: string}|null */
    public function photo(?Product $product): ?array
    {
        $family = $product?->family;
        foreach (array_unique([$product?->telegram_image_path, $product?->image_path, $family?->telegram_image_path, $family?->image_path]) as $path) {
            if ($path !== null && ($photo = $this->images->telegramPhoto($path)) !== null) {
                return $photo;
            }
        }

        return null;
    }

    /** @param array{contents: string, filename: string}|null $photo */
    public function send(string $chatId, string $text, ?int $productId, ?array $photo): array
    {
        $scope = CustomEmojiCapability::SCOPE_GROUP;
        $keyboard = ['inline_keyboard' => [[[
            ...$this->icons->apply('menu.products', 'View Product', $scope, preserveFallbackOnRejection: true),
            'style' => 'primary',
            'url' => $productId === null ? $this->urls->telegramStartUrl() : $this->urls->telegramProductStartUrlForId($productId),
        ]]]];
        $options = ['parse_mode' => 'HTML', TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => $scope];

        return $photo === null
            ? $this->bot->sendMessage($chatId, $text, $keyboard, $options)
            : $this->bot->sendPhoto($chatId, $photo['contents'], $photo['filename'], $text, $keyboard, $options);
    }
}
