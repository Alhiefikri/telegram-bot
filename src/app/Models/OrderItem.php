<?php

namespace App\Models;

use App\Enums\OrderDeliveryFormat;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['order_id', 'product_id', 'product_name', 'product_icon', 'product_custom_emoji_id', 'family_id', 'family_name', 'delivery_note', 'delivery_note_snapshotted', 'delivery_format', 'link_package_origins', 'usage_guide_title', 'usage_guide_url', 'usage_guide_snapshotted', 'quantity', 'local_quantity', 'supplier_quantity', 'unique_credential_email', 'manual_unlimited', 'manual_stock', 'deferred_local_quantity', 'quantity_price_tier_minimum', 'unit_price', 'usdt_unit_price', 'subtotal', 'usdt_subtotal'])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    protected $hidden = ['delivery_format', 'link_package_origins', 'local_quantity', 'supplier_quantity', 'unique_credential_email', 'manual_unlimited', 'manual_stock', 'deferred_local_quantity', 'supplierFulfillment', 'supplier_fulfillment'];

    public function isLinkPackage(): bool
    {
        return $this->delivery_format === OrderDeliveryFormat::LinkPackage->value;
    }

    public function localQuantity(): int
    {
        return $this->local_quantity ?? $this->quantity;
    }

    public function localStockQuantity(): int
    {
        return $this->localQuantity() - ($this->deferred_local_quantity ?? 0);
    }

    public function supplierFulfillment()
    {
        return $this->hasOne(SupplierFulfillment::class);
    }

    protected function casts(): array
    {
        return ['link_package_origins' => 'array', 'unique_credential_email' => 'boolean', 'manual_unlimited' => 'boolean', 'manual_stock' => 'boolean', 'deferred_local_quantity' => 'integer', 'local_quantity' => 'integer', 'supplier_quantity' => 'integer', 'family_id' => 'integer', 'quantity_price_tier_minimum' => 'integer', 'delivery_note_snapshotted' => 'boolean', 'usage_guide_snapshotted' => 'boolean', 'quantity' => 'integer', 'unit_price' => 'integer', 'usdt_unit_price' => 'integer', 'subtotal' => 'integer', 'usdt_subtotal' => 'integer'];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function family()
    {
        return $this->belongsTo(ProductFamily::class, 'family_id')->withTrashed();
    }

    public function stockItems()
    {
        return $this->hasMany(ProductStockItem::class);
    }
}
