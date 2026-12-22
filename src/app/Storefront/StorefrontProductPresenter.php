<?php

namespace App\Storefront;

use App\Catalog\LocalizedProductCopy;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ManualPaymentSetting;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\Binance\BinancePayClient;
use App\Services\Bsc\BscReadiness;
use App\Services\Catalog\CatalogFamilyIconResolver;
use App\Services\CheckoutMaintenance\CheckoutMaintenance;
use App\Services\CheckoutMaintenance\CheckoutMaintenanceState;
use App\Services\KlikQris\KlikQrisCheckoutSelector;
use App\Services\Pricing\ProductPriceTierQuote;
use App\Services\Pricing\ProductQuantityPricing;
use App\Services\Sakurupiah\SakurupiahProviderReadiness;
use App\Services\WijayaPay\WijayaPayProviderReadiness;
use App\Support\PaymentProvider;

class StorefrontProductPresenter
{
    private ?bool $binancePayEnabled = null;

    private ?bool $bscRailAvailable = null;

    private ?ManualPaymentSetting $paymentSetting = null;

    private bool $paymentSettingResolved = false;

    private ?StorefrontProductCheckoutReadiness $checkoutReadiness = null;

    private ?bool $checkoutReadinessObservedExternally = null;

    private ?bool $bscRailReadinessObservedExternally = null;

    public function __construct(
        private readonly CheckoutMaintenance $maintenance,
        private readonly BscReadiness $bscReadiness,
        private readonly KlikQrisCheckoutSelector $klikQrisCheckout,
        private readonly SakurupiahProviderReadiness $sakurupiahReadiness,
        private readonly WijayaPayProviderReadiness $wijayapayReadiness,
        private readonly StorefrontProductPlaceholder $placeholder,
        private readonly ProductQuantityPricing $pricing,
        private readonly CatalogFamilyIconResolver $familyIcons,
        private readonly BinancePayClient $binance,
    ) {}

    public function present(
        Product $product,
        ?int $stockAvailable = null,
        ?int $soldQuantity = null,
        ?CheckoutMaintenanceState $maintenanceState = null,
        bool $observeExternalReadiness = true,
    ): StorefrontProductPresentation {
        $stockAvailable ??= $product->availableStock();
        $pricingQuote = $stockAvailable > 0 ? $this->pricing->quote($product, 1) : null;
        $reachableStock = min(
            max(0, $stockAvailable),
            ProductQuantityPricing::MAXIMUM_TIER_QUANTITY,
        );
        $reachableQuantityPriceTiers = $reachableStock < 1
            ? []
            : array_values(array_filter(
                $pricingQuote?->tiers() ?? [],
                static fn (ProductPriceTierQuote $tier): bool => $tier->minimumQuantity <= $reachableStock,
            ));
        $maintenanceState ??= $this->maintenance->current();
        if ($soldQuantity === null) {
            $attributes = $product->getAttributes();
            $soldQuantity = array_key_exists('sold_quantity', $attributes)
                ? (int) $attributes['sold_quantity']
                : $this->soldQuantity($product);
        }
        $familyOptionLabel = trim((string) $product->family_option_label);
        $familyOptionLabel = $familyOptionLabel === '' ? null : $familyOptionLabel;

        $isAvailable = $stockAvailable > 0;
        $paymentSetting = $this->paymentSetting();
        $checkoutReadiness = $this->readinessFor($paymentSetting, $observeExternalReadiness);
        $checkoutChoices = $isAvailable && ! $maintenanceState->active
            ? $this->checkoutChoices($product, $paymentSetting, $checkoutReadiness, $observeExternalReadiness)
            : [];
        $isBuyable = $isAvailable && ! $maintenanceState->active && $checkoutChoices !== [];
        $statusLabel = ! $isAvailable
            ? StorefrontLocale::text('restock')
            : ($maintenanceState->active
                ? StorefrontLocale::text('checkout_maintenance')
                : ($isBuyable ? StorefrontLocale::text('ready_to_buy') : $checkoutReadiness->label));
        $cardActionLabel = ! $isAvailable
            ? StorefrontLocale::text('no_stock')
            : ($maintenanceState->active
                ? StorefrontLocale::text('checkout_maintenance')
                : ($isBuyable ? StorefrontLocale::text('buy_now') : $checkoutReadiness->label));
        $product->loadMissing('family:id,image_path,icon,custom_emoji_id');
        // A variant without its own icon shows the family icon the catalog uses.
        $icon = $this->familyIcons->forProduct($product);
        $description = LocalizedProductCopy::text($product->getAttributes(), 'description', StorefrontLocale::code());

        return new StorefrontProductPresentation(
            id: (int) $product->id,
            categoryKey: (string) ($product->category_id ?? 'lainnya'),
            name: $product->name,
            description: $description,
            descriptionSnippet: StorefrontProductPresentationNormalizer::descriptionSnippet($description),
            priceAmount: (int) $product->price_amount,
            merchandising: StorefrontProductMerchandising::fromProduct($product),
            stockAvailable: $stockAvailable,
            soldQuantity: $soldQuantity,
            isAvailable: $isAvailable,
            isBuyable: $isBuyable,
            availabilityLabel: $isAvailable ? StorefrontLocale::text('available') : StorefrontLocale::text('sold_out'),
            stockLabel: $isAvailable ? StorefrontLocale::text('stock_count', ['count' => $product->manual_unlimited ? StorefrontLocale::text('manual_stock') : $stockAvailable]) : StorefrontLocale::text('no_stock'),
            soldLabel: StorefrontLocale::text('sold_count', ['count' => $soldQuantity]),
            statusLabel: $statusLabel,
            cardActionLabel: $cardActionLabel,
            productUrl: route('storefront.products.show', $product),
            cover: new StorefrontProductCoverPresentation(
                theme: StorefrontProductPresentationNormalizer::defaultCoverTheme(),
                imageUrl: $this->imageUrl($product, $icon->icon),
                icon: $icon->icon,
            ),
            checkoutChoices: $checkoutChoices,
            checkoutReadiness: $checkoutReadiness,
            checkoutMaintenanceActive: $maintenanceState->active,
            checkoutMaintenanceNotice: StorefrontCheckoutMaintenanceCopy::notice($maintenanceState),
            usdtPriceAmount: $product->usdt_price_amount !== null ? (int) $product->usdt_price_amount : null,
            canJoinWaitlist: ! $isAvailable,
            waitlistUrl: route('storefront.waitlist.store', ['product' => $product->getKey()]),
            waitlistCtaLabel: StorefrontLocale::text('waitlist'),
            familyOptionLabel: $familyOptionLabel,
            reachableQuantityPriceTiers: $reachableQuantityPriceTiers,
        );
    }

    private function soldQuantity(Product $product): int
    {
        return (int) OrderItem::query()
            ->where('product_id', $product->id)
            ->whereHas('order', fn ($order) => $order
                ->whereIn('order_status', [OrderStatus::Processing, OrderStatus::Completed])
                ->where('payment_status', PaymentStatus::Paid))
            ->sum('quantity');
    }

    private function imageUrl(Product $product, ?string $icon = null): ?string
    {
        $imageUrl = StorefrontProductPresentationNormalizer::publicStorageUrl($product->image_path)
            ?? StorefrontProductPresentationNormalizer::publicStorageUrl($product->family?->image_path);

        return $imageUrl ?? $this->defaultProductImageUrl($icon);
    }

    private function defaultProductImageUrl(?string $icon = null): ?string
    {
        return trim((string) $icon) === '' ? $this->placeholder->imageUrl() : null;
    }

    /**
     * @return array<string, StorefrontProductCheckoutChoice>
     */
    private function checkoutChoices(
        Product $product,
        ?ManualPaymentSetting $setting,
        StorefrontProductCheckoutReadiness $readiness,
        bool $observeExternalReadiness,
    ): array {
        $choices = [];

        if ($readiness->ready) {
            $isManual = $readiness->provider === PaymentProvider::MANUAL;
            $choices['website_qris'] = new StorefrontProductCheckoutChoice(
                key: 'website_qris',
                label: $isManual ? StorefrontLocale::text('pay_manual_qr') : StorefrontLocale::text('pay_qris'),
                description: $isManual
                    ? StorefrontLocale::text('manual_qr_choice_help')
                    : StorefrontLocale::text('automatic_qris_help'),
                enabled: true,
                provider: $readiness->provider,
            );
        }

        if ($product->usdt_price_amount === null || $setting === null) {
            return $choices;
        }

        $binancePayAvailable = $this->binancePayEnabled($setting);
        $bscAvailable = $this->bscRailAvailable($setting, $observeExternalReadiness);

        if ($binancePayAvailable || $bscAvailable) {
            $choices['website_binance_pay'] = new StorefrontProductCheckoutChoice(
                key: 'website_binance_pay',
                label: StorefrontLocale::text('pay_usdt'),
                description: match (true) {
                    $binancePayAvailable && $bscAvailable => StorefrontLocale::text('usdt_choose_method'),
                    $binancePayAvailable => StorefrontLocale::text('checkout_binance'),
                    default => StorefrontLocale::text('checkout_bsc'),
                },
                enabled: true,
            );

            if ($binancePayAvailable) {
                $choices['website_binance_pay_id'] = new StorefrontProductCheckoutChoice(
                    key: 'website_binance_pay_id',
                    label: StorefrontLocale::text('pay_binance'),
                    description: StorefrontLocale::text('binance_choice_help'),
                    enabled: true,
                );
            }

            if ($bscAvailable) {
                $choices['website_usdt_bep20'] = new StorefrontProductCheckoutChoice(
                    key: 'website_usdt_bep20',
                    label: StorefrontLocale::text('pay_bsc'),
                    description: StorefrontLocale::text('bsc_choice_help'),
                    enabled: true,
                );
            }
        }

        return $choices;
    }

    private function paymentSetting(): ?ManualPaymentSetting
    {
        if (! $this->paymentSettingResolved) {
            $this->paymentSetting = ManualPaymentSetting::current();
            $this->paymentSettingResolved = true;
        }

        return $this->paymentSetting;
    }

    private function readinessFor(?ManualPaymentSetting $setting, bool $observeExternalReadiness): StorefrontProductCheckoutReadiness
    {
        if ($this->checkoutReadiness !== null
            && $this->checkoutReadinessObservedExternally === $observeExternalReadiness
        ) {
            return $this->checkoutReadiness;
        }

        $this->checkoutReadinessObservedExternally = $observeExternalReadiness;

        if ($setting === null) {
            return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
                provider: null,
                ready: false,
                label: StorefrontLocale::text('checkout_unavailable'),
                notice: StorefrontLocale::text('checkout_inactive'),
            );
        }

        $provider = $setting->paymentProvider();
        if ($provider === PaymentProvider::MANUAL) {
            return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
                provider: $provider,
                ready: true,
                label: StorefrontLocale::text('manual_qr'),
                notice: StorefrontLocale::text('manual_qr_help'),
            );
        }

        if ($provider === PaymentProvider::KLIKQRIS && $this->klikQrisCheckout->enabled()) {
            return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
                provider: $provider,
                ready: true,
                label: StorefrontLocale::text('automatic_qris'),
                notice: StorefrontLocale::text('automatic_qris_help'),
            );
        }

        if ($provider === PaymentProvider::KLIKQRIS) {
            return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
                provider: $provider,
                ready: false,
                label: StorefrontLocale::text('automatic_qris_unready'),
                notice: StorefrontLocale::text('automatic_qris_unready_help'),
            );
        }

        if ($provider === PaymentProvider::SAKURUPIAH) {
            $readiness = $observeExternalReadiness
                ? $this->sakurupiahReadiness->observe()
                : $this->sakurupiahReadiness->configurationReport();
            $ready = $readiness->permitsCheckout();

            return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
                provider: $provider,
                ready: $ready,
                label: $ready ? StorefrontLocale::text('automatic_qris') : StorefrontLocale::text('automatic_qris_unready'),
                notice: $ready
                    ? StorefrontLocale::text('automatic_qris_help')
                    : StorefrontLocale::text('automatic_qris_unready_help'),
            );
        }

        if ($provider === PaymentProvider::WIJAYAPAY) {
            $readiness = $observeExternalReadiness
                ? $this->wijayapayReadiness->observe()
                : $this->wijayapayReadiness->configurationReport();

            return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
                provider: $provider,
                ready: $readiness->isReady(),
                label: $readiness->isReady() ? StorefrontLocale::text('automatic_qris') : StorefrontLocale::text('automatic_qris_unready'),
                notice: $readiness->isReady()
                    ? StorefrontLocale::text('automatic_qris_help')
                    : StorefrontLocale::text('automatic_qris_unready_help'),
            );
        }

        return $this->checkoutReadiness = new StorefrontProductCheckoutReadiness(
            provider: $provider,
            ready: false,
            label: StorefrontLocale::text('checkout_unavailable'),
            notice: StorefrontLocale::text('checkout_provider_unavailable'),
        );
    }

    private function binancePayEnabled(?ManualPaymentSetting $setting): bool
    {
        if ($this->binancePayEnabled === null) {
            $this->binancePayEnabled = (bool) $setting?->binance_pay_enabled
                && $this->binance->configured()
                && (filled(config('services.binance.pay_id')) || filled(config('services.binance.pay_uid')));
        }

        return $this->binancePayEnabled;
    }

    private function bscRailAvailable(?ManualPaymentSetting $setting, bool $observeExternalReadiness): bool
    {
        if ($this->bscRailAvailable !== null
            && $this->bscRailReadinessObservedExternally === $observeExternalReadiness
        ) {
            return $this->bscRailAvailable;
        }

        $this->bscRailReadinessObservedExternally = $observeExternalReadiness;
        $this->bscRailAvailable = (bool) $setting?->bsc_payment_enabled
            && ($observeExternalReadiness
                ? $this->bscReadiness->check($setting)->isReady()
                : $this->bscReadiness->configuration($setting)->isReady());

        return $this->bscRailAvailable;
    }
}
