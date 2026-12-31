<?php

namespace App\Models;

use App\Enums\CredentialFormat;
use App\Services\Credentials\LinkPackagePayload;
use App\Services\Credentials\StructuredCredentialPayload;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

#[Fillable(['product_id', 'order_item_id', 'supplier_purchase_id', 'supplier_unit_index', 'retired_at', 'retired_reason', 'secret', 'credential_format', 'credential_payload'])]
class ProductStockItem extends Model
{
    protected $hidden = ['is_order_only', 'supplier_purchase_id', 'supplier_unit_index', 'supplierPurchase', 'supplier_purchase', 'supplierAccountUnit', 'supplier_account_unit', 'secret', 'credential_payload'];

    public function scopeLocalCatalogStock(Builder $query): void
    {
        $query->whereNull('supplier_purchase_id')->where('is_order_only', false);
    }

    public function supplierPurchase()
    {
        return $this->belongsTo(SupplierPurchase::class);
    }

    public function supplierAccountUnit()
    {
        return $this->hasOne(SupplierAccountUnit::class);
    }

    protected static function booted(): void
    {
        static::saving(function (ProductStockItem $stockItem): void {
            $format = $stockItem->getAttribute('credential_format');
            if ($format === null) {
                $format = CredentialFormat::Legacy;
            }
            if (! $format instanceof CredentialFormat) {
                try {
                    $format = CredentialFormat::from((string) $format);
                } catch (\ValueError) {
                    throw new InvalidArgumentException('Product Stock Item credential format is invalid.');
                }
            }

            if ($format === CredentialFormat::Legacy) {
                if ($stockItem->getAttribute('credential_payload') !== null) {
                    throw new InvalidArgumentException('Legacy Product Stock Item cannot have a structured payload.');
                }
                if ($stockItem->getAttribute('secret') === null) {
                    throw new InvalidArgumentException('Legacy Product Stock Item requires a secret.');
                }

                return;
            }

            if ($stockItem->getAttribute('secret') !== null) {
                throw new InvalidArgumentException('Structured Product Stock Item cannot have a legacy secret.');
            }

            $payload = $stockItem->getAttribute('credential_payload');
            if (! is_array($payload)) {
                throw new InvalidArgumentException('Structured Product Stock Item requires a valid payload.');
            }

            if ($format === CredentialFormat::LinkPackage
                && (! $stockItem->is_order_only || $stockItem->order_item_id === null || $stockItem->supplier_purchase_id !== null)) {
                throw new InvalidArgumentException('Paket Link requires an order-only allocation.');
            }
            $stockItem->setAttribute(
                'credential_payload',
                $format === CredentialFormat::LinkPackage
                    ? LinkPackagePayload::fromArray($payload)->toArray()
                    : StructuredCredentialPayload::fromArray($payload)->toArray(),
            );
        });
    }

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'order_item_id' => 'integer',
            'supplier_purchase_id' => 'integer',
            'supplier_unit_index' => 'integer',
            'is_order_only' => 'boolean',
            'retired_at' => 'datetime',
            'credential_format' => CredentialFormat::class,
            'credential_payload' => 'encrypted:array',
            'secret' => 'encrypted',
        ];
    }

    public function safeCredentialFormat(): ?CredentialFormat
    {
        try {
            $format = $this->getAttribute('credential_format');
        } catch (Throwable) {
            return null;
        }

        if ($format === null) {
            return CredentialFormat::Legacy;
        }

        return $format instanceof CredentialFormat ? $format : null;
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function credentialIdentities()
    {
        return $this->hasMany(CredentialIdentity::class, 'product_stock_item_id');
    }
}
