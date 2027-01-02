<?php

namespace App\Models;

use App\Enums\OrderDeliveryFormat;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;

#[Fillable(['category_id', 'product_family_id', 'family_sort_order', 'family_option_label', 'telegram_plan_button_label', 'family_id', 'family_order', 'option_label', 'name', 'icon', 'custom_emoji_id', 'description', 'description_ms', 'description_en', 'product_type', 'access_duration', 'region', 'account_type', 'device_limit', 'included_items', 'limitations', 'fulfillment_expectation', 'warranty_policy', 'warranty_policy_ms', 'warranty_policy_en', 'support_policy', 'delivery_note', 'delivery_format', 'link_package_origins', 'usage_guide_title', 'usage_guide_url', 'price_amount', 'usdt_price_amount', 'reseller_price_amount', 'reseller_usdt_price_amount', 'currency', 'image_path', 'telegram_image_path', 'telegram_channel_image_path', 'is_active', 'unique_credential_email', 'manual_unlimited', 'manual_stock', 'featured_rank'])]
class Product extends Model
{
    protected $attributes = ['delivery_format' => OrderDeliveryFormat::Account->value, 'link_package_api_enabled' => false, 'link_package_store_bot_enabled' => false];

    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    protected $hidden = ['delivery_format', 'link_package_origins', 'link_package_api_enabled', 'link_package_store_bot_enabled', 'unique_credential_email', 'manual_stock', 'telegram_content', 'supplier_available_stock', 'supplier_available_until', 'supplierSources', 'supplierPricePolicy'];

    protected function casts(): array
    {
        return ['link_package_origins' => 'array', 'link_package_api_enabled' => 'boolean', 'link_package_store_bot_enabled' => 'boolean', 'telegram_content' => 'array', 'category_id' => 'integer', 'product_family_id' => 'integer', 'family_sort_order' => 'integer', 'price_amount' => 'integer', 'usdt_price_amount' => 'integer', 'reseller_price_amount' => 'integer', 'reseller_usdt_price_amount' => 'integer', 'stock' => 'integer', 'reserved_stock' => 'integer', 'supplier_available_stock' => 'integer', 'supplier_available_until' => 'datetime', 'is_active' => 'boolean', 'unique_credential_email' => 'boolean', 'manual_unlimited' => 'boolean', 'manual_stock' => 'boolean', 'featured_rank' => 'integer'];
    }

    /**
     * Mirror the PostgreSQL reseller-override CHECK constraints for the SQLite
     * lane: an override must be positive, and a dollar override can never
     * manufacture dollar eligibility without a base dollar price the retail
     * dollar rail can actually charge.
     */
    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            $dirty = $product->getDirty();
            $resellerIdr = $product->reseller_price_amount === null ? null : (int) $product->reseller_price_amount;
            $resellerUsdt = $product->reseller_usdt_price_amount === null ? null : (int) $product->reseller_usdt_price_amount;

            if (($resellerIdr !== null && $resellerIdr <= 0) || ($resellerUsdt !== null && $resellerUsdt <= 0)) {
                throw new InvalidArgumentException('A Product reseller price override must be positive.');
            }

            // Validate the state this write produces: the override this write
            // persists (otherwise the stored one) against the base price this write
            // persists (otherwise the stored one). A write that touches no price
            // column (stock, copy, images) never re-evaluates a stored override
            // against a historical zero base price.
            if (! $product->isDirty(['price_amount', 'usdt_price_amount', 'reseller_price_amount', 'reseller_usdt_price_amount'])) {
                return;
            }

            $effectiveResellerUsdt = array_key_exists('reseller_usdt_price_amount', $product->getAttributes())
                ? $product->getAttributes()['reseller_usdt_price_amount']
                : $product->getOriginal('reseller_usdt_price_amount');

            if ($effectiveResellerUsdt === null) {
                return;
            }

            $effectiveBaseUsdt = array_key_exists('usdt_price_amount', $dirty)
                ? $dirty['usdt_price_amount']
                : $product->getOriginal('usdt_price_amount');

            if ($effectiveBaseUsdt === null || (int) $effectiveBaseUsdt <= 0) {
                throw new InvalidArgumentException('A Product reseller USDT override requires a positive base USDT price.');
            }
        });
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopePublicVisible(Builder $query): Builder
    {
        return $this->scopeActiveCatalogListing($query)
            ->where($this->qualifyColumn('delivery_format'), OrderDeliveryFormat::Account->value);
    }

    public function scopeCustomerApiVisible(Builder $query, bool $supportsLinkPackages): Builder
    {
        if (! $supportsLinkPackages) {
            return $this->scopePublicVisible($query);
        }

        return $this->scopeActiveCatalogListing($query)->where(fn (Builder $formats) => $formats
            ->where('delivery_format', OrderDeliveryFormat::Account->value)
            ->orWhere(fn (Builder $links) => $links
                ->where('delivery_format', OrderDeliveryFormat::LinkPackage->value)
                ->where(fn (Builder $enabled) => $enabled
                    ->where('link_package_store_bot_enabled', true)
                    ->orWhere('link_package_api_enabled', true))));
    }

    public function scopeStoreBotVisible(Builder $query): Builder
    {
        return $this->scopeActiveCatalogListing($query)->where(fn (Builder $formats) => $formats
            ->where('delivery_format', OrderDeliveryFormat::Account->value)
            ->orWhere(fn (Builder $links) => $links
                ->where('delivery_format', OrderDeliveryFormat::LinkPackage->value)
                ->where('link_package_store_bot_enabled', true)));
    }

    public function scopeActiveCatalogListing(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('category_id')
                ->orWhereHas('category', fn (Builder $category) => $category->where('is_active', true)));
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeStorefrontOrder(Builder $query): Builder
    {
        $productsTable = $query->getModel()->getTable();
        $stockItemsTable = $this->stockItems()->getRelated()->getTable();

        return $query
            ->orderByRaw(
                "CASE WHEN ({$productsTable}.manual_stock = FALSE AND ({$productsTable}.manual_unlimited = ? OR ({$productsTable}.supplier_available_stock > 0 AND {$productsTable}.supplier_available_until > ?)))
                    OR ({$productsTable}.stock > {$productsTable}.reserved_stock
                    AND (
                        {$productsTable}.manual_stock = TRUE
                        OR NOT EXISTS (
                            SELECT 1
                            FROM {$stockItemsTable}
                            WHERE {$stockItemsTable}.product_id = {$productsTable}.id
                                AND {$stockItemsTable}.supplier_purchase_id IS NULL
                                AND {$stockItemsTable}.is_order_only = FALSE
                        )
                        OR EXISTS (
                            SELECT 1
                            FROM {$stockItemsTable}
                            WHERE {$stockItemsTable}.product_id = {$productsTable}.id
                                AND {$stockItemsTable}.supplier_purchase_id IS NULL
                                AND {$stockItemsTable}.is_order_only = FALSE
                                AND {$stockItemsTable}.order_item_id IS NULL
                                AND {$stockItemsTable}.retired_at IS NULL
                        )
                    ))
                THEN 0 ELSE 1 END",
                [true, now()],
            )
            ->orderBy('name')
            ->orderBy('id');
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeAvailableForPurchase(Builder $query): Builder
    {
        return $query->where(function (Builder $available): void {
            $available
                ->whereColumn('stock', '>', 'reserved_stock')
                ->where(fn (Builder $local) => $local
                    ->where('manual_stock', true)
                    ->orWhereDoesntHave('stockItems', fn (Builder $items) => $items->localCatalogStock())
                    ->orWhereHas('stockItems', fn (Builder $items) => $items->localCatalogStock()->whereNull('order_item_id')->whereNull('retired_at')))
                ->orWhere(fn (Builder $external) => $external
                    ->where('manual_stock', false)
                    ->where(fn (Builder $stock) => $stock
                        ->where('manual_unlimited', true)
                        ->orWhere(fn (Builder $supplier) => $supplier
                            ->where('supplier_available_stock', '>', 0)
                            ->where('supplier_available_until', '>', now()))));
        });
    }

    /**
     * Add the stock projection used by product lists without per-product queries.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeWithAvailability(Builder $query): Builder
    {
        if ($query->getQuery()->columns !== null) {
            $query->addSelect($this->qualifyColumn('manual_unlimited'), $this->qualifyColumn('manual_stock'), $this->qualifyColumn('supplier_available_stock'), $this->qualifyColumn('supplier_available_until'));
        }

        return $query
            // A scalar LIMIT keeps this a per-page index probe; PostgreSQL can
            // otherwise hash the entire stock-key table for an EXISTS projection.
            ->addSelect(['local_stock_items_exists' => ProductStockItem::query()
                ->selectRaw('1')
                ->whereColumn('product_stock_items.product_id', $this->qualifyColumn('id'))
                ->localCatalogStock()
                ->limit(1)])
            ->withCount(['stockItems as local_available_stock_items_count' => fn (Builder $items) => $items->localCatalogStock()->whereNull('order_item_id')->whereNull('retired_at')]);
    }

    public function availableStock(): int
    {
        return $this->manual_unlimited ? 2147483647 : $this->finiteAvailableStock();
    }

    public function finiteAvailableStock(): int
    {
        return $this->localAvailableStock() + $this->supplierAvailableStock();
    }

    public function supplierAvailableStock(): int
    {
        if ($this->manual_stock) {
            return 0;
        }

        return $this->supplier_available_until?->isFuture()
            ? max(0, (int) $this->supplier_available_stock)
            : 0;
    }

    public function localAvailableStock(): int
    {
        $numericAvailable = max(0, $this->stock - $this->reserved_stock);

        if ($this->manual_stock || ! $this->isCredentialManaged()) {
            return $numericAvailable;
        }

        return min($numericAvailable, $this->availableStockItemCount());
    }

    public function isAvailable(): bool
    {
        return $this->availableStock() > 0;
    }

    public function isCredentialManaged(): bool
    {
        if (array_key_exists('local_stock_items_exists', $this->attributes)) {
            return (bool) $this->attributes['local_stock_items_exists'];
        }

        if ($this->relationLoaded('stockItems')) {
            return $this->stockItems->whereNull('supplier_purchase_id')->where('is_order_only', false)->isNotEmpty();
        }

        return $this->stockItems()->localCatalogStock()->exists();
    }

    public function availableStockItemCount(): int
    {
        if (array_key_exists('local_available_stock_items_count', $this->attributes)) {
            return (int) $this->attributes['local_available_stock_items_count'];
        }

        if ($this->relationLoaded('stockItems')) {
            return $this->stockItems->whereNull('supplier_purchase_id')->where('is_order_only', false)->whereNull('order_item_id')->whereNull('retired_at')->count();
        }

        return $this->stockItems()->localCatalogStock()->whereNull('order_item_id')->whereNull('retired_at')->count();
    }

    public function isPublicVisible(): bool
    {
        return ! $this->isLinkPackage() && $this->hasActiveCatalogListing();
    }

    public function isLinkPackage(): bool
    {
        return $this->getAttribute('delivery_format') === OrderDeliveryFormat::LinkPackage->value;
    }

    public function hasActiveCatalogListing(): bool
    {
        return $this->is_active
            && ! $this->trashed()
            && ($this->category_id === null || ($this->relationLoaded('category')
                ? $this->category !== null && $this->category->is_active
                : $this->category()->where('is_active', true)->exists()));
    }

    public function cartItems()
    {
        return $this->hasMany(CartItem::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function family()
    {
        return $this->belongsTo(ProductFamily::class, 'product_family_id');
    }

    public function productFamily()
    {
        return $this->family();
    }

    public function getFamilyIdAttribute(): ?int
    {
        return $this->product_family_id;
    }

    public function setFamilyIdAttribute(mixed $value): void
    {
        $this->attributes['product_family_id'] = $value;
    }

    public function getFamilyOrderAttribute(): int
    {
        return (int) $this->family_sort_order;
    }

    public function setFamilyOrderAttribute(mixed $value): void
    {
        $this->attributes['family_sort_order'] = $value;
    }

    public function getOptionLabelAttribute(): ?string
    {
        return $this->family_option_label;
    }

    public function setOptionLabelAttribute(mixed $value): void
    {
        $this->attributes['family_option_label'] = $value;
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<ProductQuantityPriceTier>
     */
    public function quantityPriceTiers(): HasMany
    {
        return $this->hasMany(ProductQuantityPriceTier::class)->orderBy('minimum_quantity');
    }

    public function supplierSources(): HasMany
    {
        return $this->hasMany(ProductSupplierSource::class);
    }

    public function supplierPricePolicy(): HasOne
    {
        return $this->hasOne(SupplierPricePolicy::class);
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function stockItems()
    {
        return $this->hasMany(ProductStockItem::class);
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class, 'subject_id', 'audit_subject_id')->where('subject_type', self::class);
    }

    public function getAuditSubjectIdAttribute(): string
    {
        return (string) $this->getKey();
    }
}
