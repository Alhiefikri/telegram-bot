<?php

namespace App\Services\Telegram;

use App\Catalog\CatalogIconSelection;
use App\Catalog\LocalizedProductCopy;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StoreChannelSetting;
use App\Services\Catalog\CatalogFamilyIconResolver;
use App\Services\Pricing\ProductPriceTierQuote;
use App\Services\Pricing\ProductQuantityPricing;
use App\Storefront\StorefrontUrl;
use App\Support\Money;
use App\Support\StockDisplay;
use InvalidArgumentException;
use Throwable;

class TelegramProductNotificationService
{
    public function __construct(
        private TelegramBroadcastService $broadcast,
        private TelegramBotClient $bot,
        private StorefrontUrl $urls,
        private TelegramLocale $locale,
        private ProductQuantityPricing $pricing,
        private TelegramProductNameRenderer $productNames,
        private CatalogFamilyIconResolver $familyIcons,
        private TelegramUiIcons $uiIcons,
    ) {}

    public function notifyProductCreated(Product $product): array
    {
        if (! $product->is_active || $product->isLinkPackage()) {
            return $this->skippedResult();
        }

        $availableStock = $product->availableStock();
        if ($availableStock < 1) {
            return $this->skippedResult();
        }

        $promotedTier = $this->promotedTier($product, null, $availableStock);
        $icon = $this->familyIcons->forProduct($product);

        return $this->broadcast->sendToActiveUsers(
            fn (Customer $customer) => implode("\n", [
                $this->locale->translate($customer, 'notification.product.created.lead'),
                $this->productNames->renderSelection($product->name, $icon),
                $this->customerPriceLine($product, $this->locale->code($customer)),
                $this->locale->translate($customer, 'notification.product.stock', ['stock' => $product->manual_unlimited ? '∞' : StockDisplay::label($availableStock)]),
                ...$this->customerTierLines($customer, $promotedTier),
                '',
                $this->locale->translate($customer, 'notification.product.description'),
                $this->descriptionText($product, $this->locale->code($customer)),
            ]),
            fn (Customer $customer) => $this->locale->translate($customer, 'notification.product.created.title'),
            fn (Customer $customer) => $this->productReplyMarkup($product, $availableStock, $this->locale->code($customer)),
        );
    }

    public function notifyStockAdded(
        Product $product,
        int $addedQuantity,
        ?int $availableBefore = null,
        ?int $availableAfter = null,
    ): array {
        $product = $product->fresh();
        if (! $product || ! $product->is_active || $product->isLinkPackage() || $addedQuantity < 1) {
            return $this->skippedResult();
        }

        $availableStock = $product->availableStock();
        if ($availableStock < 1) {
            return $this->skippedResult();
        }

        $availableAfter ??= $availableStock;
        $promotedTier = $this->promotedTier($product, $availableBefore, $availableAfter);
        $icon = $this->familyIcons->forProduct($product);
        $channelChatId = $this->storeChannelChatId();
        $this->sendStoreChannel(
            $this->storeChannelRestockMessage($product, $icon, $addedQuantity, $availableStock, $promotedTier),
            $this->storeChannelProductReplyMarkup($product),
        );

        return $this->shouldNotifyCustomers($availableBefore, $channelChatId)
            ? $this->broadcast->sendToActiveUsers(
                fn (Customer $customer) => implode("\n", [
                    $this->locale->translate($customer, 'notification.product.restock.lead'),
                    $this->productNames->renderSelection($product->name, $icon),
                    $this->customerPriceLine($product, $this->locale->code($customer)),
                    $this->locale->translate($customer, 'notification.product.stock', ['stock' => $product->manual_unlimited ? '∞' : StockDisplay::label($availableStock)]),
                    ...$this->customerTierLines($customer, $promotedTier),
                    '',
                    $this->locale->translate($customer, 'notification.product.description'),
                    $this->descriptionText($product, $this->locale->code($customer)),
                ]),
                fn (Customer $customer) => $this->locale->translate($customer, 'notification.product.restock.title'),
                fn (Customer $customer) => $this->productReplyMarkup($product, $availableStock, $this->locale->code($customer)),
            )
            : $this->skippedResult();
    }

    /** @return list<array{customer_id:?int,recipient_type:string,telegram_id:string,locale:?string,text:string,reply_markup:array,photo_path:?string}> */
    public function stockAddedDeliveries(
        Product $product,
        int $addedQuantity,
        ?int $availableBefore,
        ?int $availableAfter = null,
    ): array {
        $deliveries = [];
        $cursor = 0;

        do {
            $batch = $this->stockAddedDeliveryBatch(
                $product,
                $addedQuantity,
                $availableBefore,
                $availableAfter,
                $cursor,
                100,
            );
            $deliveries = [...$deliveries, ...$batch['deliveries']];
            $cursor = $batch['next_cursor'];
        } while ($batch['has_more']);

        return $deliveries;
    }

    /**
     * @return array{
     *     deliveries:list<array{customer_id:?int,recipient_type:string,telegram_id:string,locale:?string,text:string,reply_markup:array,photo_path:?string}>,
     *     next_cursor:int,
     *     has_more:bool
     * }
     */
    public function stockAddedDeliveryBatch(
        Product $product,
        int $addedQuantity,
        ?int $availableBefore,
        ?int $availableAfter = null,
        int $customerCursor = 0,
        int $limit = 100,
        ?ProductPriceTierQuote $promotedTier = null,
        bool $promotedTierResolved = false,
        ?string $logGroupChatId = null,
    ): array {
        $product = $product->fresh();
        $customerCursor = max(0, $customerCursor);
        $limit = max(1, $limit);

        if (! $product || ! $product->is_active || $addedQuantity < 1) {
            return ['deliveries' => [], 'next_cursor' => $customerCursor, 'has_more' => false];
        }
        if ($product->isLinkPackage() && ($logGroupChatId === null
            || ! Product::query()->storeBotVisible()->whereKey($product->getKey())->exists())) {
            return ['deliveries' => [], 'next_cursor' => $customerCursor, 'has_more' => false];
        }
        $availableStock = $availableAfter ?? $product->availableStock();
        if ($availableStock < 1) {
            return ['deliveries' => [], 'next_cursor' => $customerCursor, 'has_more' => false];
        }

        if ($logGroupChatId === null && ! $promotedTierResolved) {
            $promotedTier = $this->promotedTier($product, $availableBefore, $availableStock);
        }
        $icon = $this->familyIcons->forProduct($product);
        $channelChatId = $logGroupChatId ?? $this->storeChannelChatId();
        $scope = $logGroupChatId === null ? CustomEmojiCapability::SCOPE_CHANNEL : CustomEmojiCapability::SCOPE_GROUP;
        $deliveries = [];
        if ($customerCursor === 0 && $channelChatId) {
            $deliveries[] = [
                'customer_id' => null,
                'recipient_type' => $logGroupChatId === null ? 'store_channel' : 'store_log_group',
                'telegram_id' => $channelChatId,
                'locale' => null,
                'text' => $logGroupChatId === null
                    ? $this->storeChannelRestockMessage($product, $icon, $addedQuantity, $availableStock, $promotedTier, $scope)
                    : $this->groupRestockMessage($product, $icon, $addedQuantity, $availableStock),
                'reply_markup' => $logGroupChatId === null ? $this->storeChannelProductReplyMarkup($product) : [
                    'inline_keyboard' => [[[
                        ...$this->uiIcons->apply('menu.products', 'Buy Now', $scope, preserveFallbackOnRejection: true),
                        'url' => $this->urls->telegramProductStartUrl($product),
                        'style' => 'primary',
                    ]]],
                ],
                'photo_path' => $this->telegramImagePath($product),
            ];
        }

        if ($logGroupChatId !== null || ! $this->shouldNotifyCustomers($availableBefore, $channelChatId)) {
            return ['deliveries' => $deliveries, 'next_cursor' => $customerCursor, 'has_more' => false];
        }

        $customers = Customer::query()
            ->whereNotNull('telegram_id')
            ->where('id', '>', $customerCursor)
            ->orderBy('id')
            ->limit($limit + 1)
            ->get(['id', 'telegram_id', 'locale']);
        $customerPage = $customers->take($limit);
        $deliveries = [
            ...$deliveries,
            ...$this->renderCustomerDeliveries(
                $product,
                $icon,
                $availableStock,
                false,
                $customerPage->filter(fn (Customer $customer): bool => trim((string) $customer->telegram_id) !== ''),
                $promotedTier,
            ),
        ];

        return [
            'deliveries' => $deliveries,
            'next_cursor' => (int) ($customerPage->last()?->id ?? $customerCursor),
            'has_more' => $customers->count() > $limit,
        ];
    }

    /** @return list<array{customer_id:?int,recipient_type:string,telegram_id:string,locale:?string,text:string,reply_markup:array,photo_path:?string}> */
    public function productSoldOutDeliveries(Product $product): array
    {
        $deliveries = [];
        $cursor = 0;

        do {
            $batch = $this->productSoldOutDeliveryBatch($product, $cursor, 100);
            $deliveries = [...$deliveries, ...$batch['deliveries']];
            $cursor = $batch['next_cursor'];
        } while ($batch['has_more']);

        return $deliveries;
    }

    /**
     * @return array{
     *     deliveries:list<array{customer_id:?int,recipient_type:string,telegram_id:string,locale:?string,text:string,reply_markup:array,photo_path:?string}>,
     *     next_cursor:int,
     *     has_more:bool
     * }
     */
    public function productSoldOutDeliveryBatch(Product $product, int $customerCursor = 0, int $limit = 100, ?string $logGroupChatId = null): array
    {
        $product = $product->fresh();
        $customerCursor = max(0, $customerCursor);
        $limit = max(1, $limit);

        if (! $product || $product->availableStock() > 0) {
            return ['deliveries' => [], 'next_cursor' => $customerCursor, 'has_more' => false];
        }

        $icon = $this->familyIcons->forProduct($product);
        $deliveries = [];
        if ($customerCursor === 0 && ($channelChatId = $logGroupChatId ?? $this->storeChannelChatId())) {
            $deliveries[] = [
                'customer_id' => null,
                'recipient_type' => $logGroupChatId === null ? 'store_channel' : 'store_log_group',
                'telegram_id' => $channelChatId,
                'locale' => null,
                'text' => $logGroupChatId === null
                    ? $this->storeChannelSoldOutMessage($product, $icon)
                    : $this->groupSoldOutMessage($product, $icon),
                'reply_markup' => [],
                'photo_path' => null,
            ];
        }

        if ($logGroupChatId !== null) {
            return ['deliveries' => $deliveries, 'next_cursor' => $customerCursor, 'has_more' => false];
        }

        $customers = Customer::query()
            ->whereNotNull('telegram_id')
            ->where('id', '>', $customerCursor)
            ->orderBy('id')
            ->limit($limit + 1)
            ->get(['id', 'telegram_id', 'locale']);
        $customerPage = $customers->take($limit);

        $deliveries = [
            ...$deliveries,
            ...$this->renderSoldOutCustomerDeliveries(
                $product,
                $icon,
                $customerPage->filter(fn (Customer $customer): bool => trim((string) $customer->telegram_id) !== ''),
            ),
        ];

        return [
            'deliveries' => $deliveries,
            'next_cursor' => (int) ($customerPage->last()?->id ?? $customerCursor),
            'has_more' => $customers->count() > $limit,
        ];
    }

    /**
     * @param  iterable<Customer>  $customers
     * @return list<array{customer_id:?int,recipient_type:string,telegram_id:string,locale:string,text:string,reply_markup:array,photo_path:?string}>
     */
    private function renderCustomerDeliveries(
        Product $product,
        CatalogIconSelection $icon,
        int $availableStock,
        bool $created,
        iterable $customers,
        ?ProductPriceTierQuote $promotedTier = null,
    ): array {
        $deliveries = [];
        foreach ($customers as $customer) {
            $locale = $this->locale->code($customer);
            $title = $this->locale->translateLocale($locale, $created ? 'notification.product.created.title' : 'notification.product.restock.title');
            $lead = $this->locale->translateLocale($locale, $created ? 'notification.product.created.lead' : 'notification.product.restock.lead');
            $text = implode("\n", [
                $title,
                '━━━━━━━━━━━━━━',
                $lead,
                $this->productNames->renderSelection($product->name, $icon),
                $this->customerPriceLine($product, $locale),
                $this->locale->translateLocale($locale, 'notification.product.stock', ['stock' => $product->manual_unlimited ? '∞' : StockDisplay::label($availableStock)]),
                ...$this->customerTierLines($customer, $promotedTier),
                '',
                $this->locale->translateLocale($locale, 'notification.product.description'),
                $this->descriptionText($product, $locale),
                '',
                $this->locale->translateLocale($locale, 'notification.broadcast.help'),
            ]);

            $deliveries[] = [
                'customer_id' => $customer->id,
                'recipient_type' => 'customer',
                'telegram_id' => (string) $customer->telegram_id,
                'locale' => $locale,
                'text' => $text,
                'reply_markup' => $this->productReplyMarkup($product, $availableStock, $locale),
                'photo_path' => null,
            ];
        }

        return $deliveries;
    }

    /**
     * @param  iterable<Customer>  $customers
     * @return list<array{customer_id:?int,recipient_type:string,telegram_id:string,locale:string,text:string,reply_markup:array,photo_path:?string}>
     */
    private function renderSoldOutCustomerDeliveries(Product $product, CatalogIconSelection $icon, iterable $customers): array
    {
        $deliveries = [];
        foreach ($customers as $customer) {
            $locale = $this->locale->code($customer);
            $deliveries[] = [
                'customer_id' => $customer->id,
                'recipient_type' => 'customer',
                'telegram_id' => (string) $customer->telegram_id,
                'locale' => $locale,
                'text' => implode("\n", [
                    $this->locale->translateLocale($locale, 'notification.product.sold_out.title'),
                    '━━━━━━━━━━━━━━',
                    $this->productNames->renderSelection($product->name, $icon),
                    $this->locale->translateLocale($locale, 'notification.product.sold_out.message'),
                    '',
                    $this->locale->translateLocale($locale, 'notification.product.sold_out.catalog'),
                ]),
                'reply_markup' => [],
                'photo_path' => null,
            ];
        }

        return $deliveries;
    }

    private function customerPriceLine(Product $product, string $locale): string
    {
        return $this->locale->translateLocale($locale, $product->usdt_price_amount === null
            ? 'notification.product.price'
            : 'notification.product.price_dual', [
                'amount' => number_format($product->price_amount, 0, ',', '.'),
                'usd' => $product->usdt_price_amount === null ? '' : $this->formatUsdt($product->usdt_price_amount),
            ]);
    }

    /** @return list<string> */
    private function customerTierLines(Customer $customer, ?ProductPriceTierQuote $tier): array
    {
        if ($tier === null) {
            return [];
        }

        return [$this->locale->translate($customer, $tier->usdtPriceAmount === null
            ? 'notification.product.tier'
            : 'notification.product.tier_dual', [
                'minimum' => $tier->minimumQuantity,
                'amount' => number_format($tier->priceAmount, 0, ',', '.'),
                'usd' => $tier->usdtPriceAmount === null ? '' : $this->formatUsdt($tier->usdtPriceAmount),
            ])];
    }

    public function tierPromotionForStock(Product $product, ?int $availableBefore, int $availableAfter): ?ProductPriceTierQuote
    {
        return $this->promotedTier($product, $availableBefore, $availableAfter);
    }

    private function promotedTier(Product $product, ?int $availableBefore, int $availableAfter): ?ProductPriceTierQuote
    {
        if ($availableAfter < 1) {
            return null;
        }

        try {
            $quote = $this->pricing->quote($product, min($availableAfter, ProductQuantityPricing::MAXIMUM_TIER_QUANTITY));
        } catch (InvalidArgumentException $exception) {
            report($exception);

            return null;
        }

        $before = $availableBefore === null ? null : max(0, $availableBefore);
        foreach ($quote->orderedTiers as $tier) {
            if ($tier->minimumQuantity > $availableAfter) {
                break;
            }

            if ($before === null || $before < $tier->minimumQuantity) {
                return $tier;
            }
        }

        return null;
    }

    private function descriptionText(Product $product, string $locale): string
    {
        $description = LocalizedProductCopy::text($product->getAttributes(), 'description', $locale);

        return trim($description) !== ''
            ? $description
            : $this->locale->translateLocale($locale, 'notification.product.description_missing');
    }

    private function telegramImagePath(Product $product): ?string
    {
        return $product->telegram_channel_image_path
            ?? $product->telegram_image_path
            ?? $product->family?->telegram_image_path
            ?? $product->image_path
            ?? $product->family?->image_path;
    }

    private function productReplyMarkup(Product $product, int $availableStock, string $locale): array
    {
        if ($availableStock < 1) {
            return [];
        }

        return [
            'inline_keyboard' => [[
                ['text' => $this->locale->translateLocale($locale, 'notification.product.cta'), 'callback_data' => 'product:'.$product->id],
            ]],
        ];
    }

    private function skippedResult(): array
    {
        return [
            'sent' => 0,
            'failed' => 0,
            'skipped' => true,
            'recipient_count' => 0,
            'telegram_total_duration_ms' => 0.0,
            'per_recipient_telegram' => [],
        ];
    }

    private function sendStoreChannel(string $text, array $replyMarkup = []): void
    {
        $channelChatId = $this->storeChannelChatId();
        if (blank(config('services.telegram.token')) || $channelChatId === null) {
            return;
        }

        try {
            $this->bot->sendMessage($channelChatId, $text, $replyMarkup, [
                TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_CHANNEL,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function renderStoreChannelProductName(Product $product, CatalogIconSelection $icon, string $scope): string
    {
        return $this->productNames->renderSelection($product->name, $icon, $scope);
    }

    private function groupRestockMessage(Product $product, CatalogIconSelection $icon, int $added, int $available): string
    {
        $heading = $available === $added && ! $product->manual_unlimited ? 'Back in stock' : 'Stock added';
        $lines = [
            $this->uiIcons->renderTextIcon('message.restock', CustomEmojiCapability::SCOPE_GROUP).' '.$heading,
            TelegramStoreLogLayout::DIVIDER,
            '',
            $this->renderStoreChannelProductName($product, $icon, CustomEmojiCapability::SCOPE_GROUP),
            'Price: '.$this->groupUnitPrice($product->price_amount, $product->usdt_price_amount),
            $product->manual_unlimited
                ? 'Available: Unlimited'
                : 'Available: '.number_format($available).' (+'.number_format($added).')',
        ];

        try {
            $tiers = $this->pricing->quote($product, 1)->orderedTiers;
        } catch (InvalidArgumentException $exception) {
            report($exception);
            $tiers = [];
        }

        $bulk = [];
        foreach ($tiers as $tier) {
            if (! $product->manual_unlimited && $tier->minimumQuantity > $available) {
                break;
            }
            $bulk[] = $tier->minimumQuantity.'+ · '.$this->groupUnitPrice(
                $tier->priceAmount,
                $tier->usdtPriceAmount ?? $product->usdt_price_amount,
            );
        }
        if ($bulk !== []) {
            $lines[] = '';
            $lines[] = 'Bulk price per unit';
            array_push($lines, ...$bulk);
        }

        return implode("\n", $lines);
    }

    private function groupSoldOutMessage(Product $product, CatalogIconSelection $icon): string
    {
        return implode("\n", [
            $this->uiIcons->renderTextIcon('message.stock_empty', CustomEmojiCapability::SCOPE_GROUP).' Sold out',
            TelegramStoreLogLayout::DIVIDER,
            '',
            $this->renderStoreChannelProductName($product, $icon, CustomEmojiCapability::SCOPE_GROUP),
            '',
            'This product can’t be ordered right now.',
            'Watch this group for the next restock.',
        ]);
    }

    private function groupUnitPrice(int $idr, ?int $usdt): string
    {
        return Money::rupiah($idr).($usdt === null ? '' : ' / '.Money::usdt($usdt));
    }

    private function storeChannelRestockMessage(
        Product $product,
        CatalogIconSelection $icon,
        int $addedQuantity,
        int $availableStock,
        ?ProductPriceTierQuote $promotedTier = null,
        string $scope = CustomEmojiCapability::SCOPE_CHANNEL,
    ): string {
        $locale = TelegramLocale::STORE_CHANNEL_LOCALE;
        $unitPrice = $this->locale->translateLocale($locale, 'notification.store_channel.restock.price', [
            'amount' => number_format($product->price_amount, 0, ',', '.'),
        ]);
        if ($product->usdt_price_amount !== null) {
            $unitPrice .= ' / '.$this->locale->translateLocale($locale, 'notification.store_channel.restock.binance', [
                'amount' => $this->formatUsdt($product->usdt_price_amount),
            ]);
        }

        $lines = [
            $this->locale->translateLocale($locale, 'notification.store_channel.restock.title', ['product' => $this->renderStoreChannelProductName(
                $product,
                $icon,
                $scope,
            )]),
            ...($product->manual_unlimited ? [] : [$this->locale->translateLocale($locale, 'notification.store_channel.restock.added', [
                'quantity' => $addedQuantity,
            ])]),
            $this->locale->translateLocale($locale, 'notification.store_channel.restock.available', [
                'stock' => $product->manual_unlimited ? '∞' : StockDisplay::label($availableStock),
            ]),
            $unitPrice,
        ];
        if ($promotedTier !== null) {
            $tierLine = $this->locale->translateLocale($locale, 'notification.store_channel.restock.tier', [
                'minimum' => $promotedTier->minimumQuantity,
                'amount' => number_format($promotedTier->priceAmount, 0, ',', '.'),
            ]);
            if ($promotedTier->usdtPriceAmount !== null) {
                $tierLine .= ' / '.$this->formatUsdt($promotedTier->usdtPriceAmount).' USDT each';
            }
            $lines[] = $tierLine;
        }

        return implode("\n", $lines);
    }

    private function storeChannelSoldOutMessage(Product $product, CatalogIconSelection $icon, string $scope = CustomEmojiCapability::SCOPE_CHANNEL): string
    {
        $locale = TelegramLocale::STORE_CHANNEL_LOCALE;

        return implode("\n", [
            $this->renderStoreChannelProductName($product, $icon, $scope),
            $this->locale->translateLocale($locale, 'notification.store_channel.sold_out.label'),
            '━━━━━━━━━━━━━━',
            '',
            $this->locale->translateLocale($locale, 'notification.store_channel.sold_out.confirmation'),
            $this->locale->translateLocale($locale, 'notification.store_channel.sold_out.thanks'),
            '',
            $this->locale->translateLocale($locale, 'notification.store_channel.sold_out.unavailable'),
            $this->locale->translateLocale($locale, 'notification.store_channel.sold_out.follow_up'),
        ]);
    }

    private function storeChannelProductReplyMarkup(Product $product): array
    {
        return [
            'inline_keyboard' => [[
                [
                    'text' => $this->locale->translateLocale(TelegramLocale::STORE_CHANNEL_LOCALE, 'notification.store_channel.cta'),
                    'url' => $this->urls->telegramProductStartUrl($product),
                ],
            ]],
        ];
    }

    private function storeChannelChatId(): ?string
    {
        $setting = StoreChannelSetting::current();
        if ($setting->last_test_success !== true) {
            return null;
        }

        $chatId = trim((string) $setting->telegram_chat_id);

        return $chatId === '' ? null : $chatId;
    }

    private function shouldNotifyCustomers(?int $availableBefore, ?string $channelChatId): bool
    {
        unset($availableBefore, $channelChatId);

        // Store Channel membership is never an access or notification gate.
        // Every Telegram Customer remains eligible for the localized DM.
        return true;
    }

    private function formatUsdt(int $amount): string
    {
        return rtrim(rtrim(number_format($amount / 1_000_000, 6, '.', ''), '0'), '.');
    }
}
