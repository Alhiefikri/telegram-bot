<?php

namespace App\Services\CustomerApi;

use App\Models\Product;
use App\Services\Catalog\CatalogFamilyIconResolver;
use App\Services\Pricing\ProductPriceQuote;
use App\Services\Pricing\ProductQuantityPricing;
use App\Services\Pricing\ResellerPricingContext;
use App\Services\UsdtBalance\UsdtMicroAmount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class CustomerApiCatalog
{
    private const COLUMNS = [
        'id', 'category_id', 'product_family_id', 'family_option_label', 'name', 'icon', 'custom_emoji_id',
        'description', 'description_ms', 'description_en', 'product_type', 'access_duration', 'region',
        'account_type', 'device_limit', 'included_items', 'limitations', 'fulfillment_expectation',
        'warranty_policy', 'warranty_policy_ms', 'warranty_policy_en', 'support_policy', 'delivery_note',
        'usage_guide_title', 'usage_guide_url', 'price_amount', 'usdt_price_amount', 'reseller_price_amount',
        'reseller_usdt_price_amount', 'stock', 'reserved_stock', 'delivery_format',
    ];

    public function __construct(private ProductQuantityPricing $pricing, private CatalogFamilyIconResolver $icons) {}

    public function page(CustomerApiPrincipal $principal, array $filters, bool $supportsLinkPackages = false): array
    {
        $query = $this->query($supportsLinkPackages)->where('products.id', '>', $filters['after']);
        foreach (['category_id', 'product_family_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (($filters['available'] ?? null) === 'true') {
            $query->availableForPurchase();
        }
        if (($filters['available'] ?? null) === 'false') {
            $query->whereNot(fn (Builder $available) => $available->availableForPurchase());
        }
        $products = $query->orderBy('products.id')->limit($filters['limit'] + 1)->get();
        $hasMore = $products->count() > $filters['limit'];
        $products = $products->take($filters['limit']);

        return ['data' => $this->serialize($products, $filters['quantity'], $principal),
            'pagination' => ['next_cursor' => $hasMore ? (string) $products->last()->id : null, 'has_more' => $hasMore]];
    }

    public function detail(CustomerApiPrincipal $principal, int $id, int $quantity, ?string $currency, bool $supportsLinkPackages = false): array
    {
        $product = $this->query($supportsLinkPackages)->whereKey($id)->first();
        if ($product === null) {
            throw new CustomerApiFailure(404, 'not_found', 'Resource not found.');
        }
        if ($currency === 'USD' && ! $this->hasUsdPrice($product)) {
            throw new CustomerApiFailure(422, 'currency_unavailable', 'This Product has no USD price.');
        }

        return ['data' => $this->serialize(collect([$product]), $quantity, $principal, failOnUnavailable: true)[0]];
    }

    private function query(bool $supportsLinkPackages): Builder
    {
        return Product::query()->select(self::COLUMNS)->customerApiVisible($supportsLinkPackages)->withAvailability()->with([
            'category:id,name,slug,description',
            'family:id,name,slug,description,icon,custom_emoji_id',
            'quantityPriceTiers:id,product_id,minimum_quantity,price_amount,usdt_price_amount',
        ]);
    }

    private function serialize(Collection $products, int $quantity, CustomerApiPrincipal $principal, bool $failOnUnavailable = false): array
    {
        $context = ResellerPricingContext::forAuthenticatedApiRequest($principal->customerId);
        $icons = $this->icons->forProducts($products);

        return $products->map(function (Product $product) use ($context, $icons, $quantity, $failOnUnavailable): array {
            try {
                $quote = $this->pricing->quote($product, $quantity, $context);
            } catch (InvalidArgumentException) {
                if ($failOnUnavailable) {
                    throw new CustomerApiFailure(422, 'quote_unavailable', 'The requested quantity cannot be quoted safely.');
                }
                $quote = null;
            }
            $stock = $product->manual_unlimited ? null : $product->availableStock();
            $metadata = [];
            foreach (['product_type', 'access_duration', 'region', 'account_type', 'device_limit', 'included_items',
                'limitations', 'fulfillment_expectation', 'warranty_policy', 'warranty_policy_ms', 'warranty_policy_en',
                'support_policy', 'delivery_note', 'usage_guide_title', 'usage_guide_url'] as $field) {
                $metadata[$field] = $product->{$field};
            }

            return [
                'id' => (string) $product->id, 'name' => $product->name, 'plan_label' => $product->family_option_label,
                ...($product->isLinkPackage() ? ['delivery_format' => $product->delivery_format] : []),
                'description' => $product->description, 'description_ms' => $product->description_ms, 'description_en' => $product->description_en,
                'icon' => $icons[$product->id]->icon, 'custom_emoji_id' => $icons[$product->id]->customEmojiId,
                'category' => $product->category === null ? null : ['id' => (string) $product->category->id,
                    'name' => $product->category->name, 'slug' => $product->category->slug, 'description' => $product->category->description],
                'family' => $product->family === null ? null : ['id' => (string) $product->family->id,
                    'name' => $product->family->name, 'slug' => $product->family->slug, 'description' => $product->family->description,
                    'icon' => $product->family->icon, 'custom_emoji_id' => $product->family->custom_emoji_id],
                'stock' => ['available' => $stock, 'is_available' => $stock === null || $stock > 0, 'quantity_available' => $stock === null || $stock >= $quantity],
                ...($product->manual_unlimited ? ['manual_support' => [
                    'telegram' => '@Alhie02',
                    'instructions' => 'After payment, check delivery. If your account or redeem code is not ready, contact @Alhie02 on Telegram with your invoice number.',
                ]] : []),
                'quantity' => $quantity, 'quotes' => [$this->money($quote, false), $this->money($quote, true)],
                'input_requirements' => [], 'metadata' => $metadata, 'informational' => true,
            ];
        })->values()->all();
    }

    private function money(?ProductPriceQuote $quote, bool $usd): array
    {
        if ($quote === null) {
            return ['currency' => $usd ? 'USD' : 'IDR', 'eligible' => false,
                'regular_unit' => null, 'effective_unit' => null, 'regular_total' => null, 'total' => null];
        }

        $base = $usd ? $quote->baseUsdtUnitAmount : $quote->baseIdrUnitAmount;
        $effective = $usd ? $quote->effectiveUsdtUnitAmount : $quote->effectiveIdrUnitAmount;
        $total = $usd ? $quote->usdtSubtotal : $quote->idrSubtotal;
        $regularTotal = $usd ? $quote->baseUsdtSubtotal : $quote->baseIdrSubtotal;
        $format = static fn (?int $amount): ?string => $amount === null ? null : ($usd ? UsdtMicroAmount::formatUnits($amount) : (string) $amount);

        return ['currency' => $usd ? 'USD' : 'IDR', 'eligible' => $usd ? $this->hasUsdPrice($quote) : $base !== null,
            'regular_unit' => $format($base), 'effective_unit' => $format($effective),
            'regular_total' => $format($regularTotal), 'total' => $format($total)];
    }

    /**
     * A dollar quote is only usable above zero: a `0` micro-USDT base price can
     * never be charged, so it is the absent-USD-price case rather than a free
     * Product. Product and quote values are read over the same column set, so the
     * check works for both.
     */
    private function hasUsdPrice(Product|ProductPriceQuote $priceSource): bool
    {
        $amount = $priceSource instanceof ProductPriceQuote
            ? $priceSource->baseUsdtUnitAmount
            : $priceSource->usdt_price_amount;

        return $amount !== null && (int) $amount > 0;
    }
}
