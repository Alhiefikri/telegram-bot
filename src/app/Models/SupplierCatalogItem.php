<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['supplier_id', 'external_id', 'name', 'description', 'currency', 'unit_price_micros', 'stock', 'orderable', 'requires_input', 'price_tiers', 'bulk_discounts', 'synced_at'])]
class SupplierCatalogItem extends Model
{
    protected function casts(): array
    {
        return [
            'supplier_id' => 'integer',
            'unit_price_micros' => 'integer',
            'stock' => 'integer',
            'reserved_quantity' => 'integer',
            'orderable' => 'boolean',
            'requires_input' => 'boolean',
            'price_tiers' => 'array',
            'bulk_discounts' => 'array',
            'synced_at' => 'immutable_datetime',
        ];
    }

    public function observationExpiresAt(Supplier $supplier): ?CarbonImmutable
    {
        $expires = $supplier->sync_expires_at;
        if ($expires === null || $supplier->synced_at === null || $this->synced_at === null) {
            return null;
        }
        if ($this->synced_at->lt($supplier->synced_at)) {
            // A newer connection sync may have withheld this SKU's observation.
            // It cannot extend the freshness of the previously observed stock.
            return $expires->min($this->synced_at->addSeconds(Supplier::OBSERVATION_FRESHNESS_SECONDS));
        }

        return $expires;
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ProductSupplierSource::class);
    }
}
