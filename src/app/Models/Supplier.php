<?php

namespace App\Models;

use App\Enums\SupplierProvider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use SensitiveParameter;

#[Fillable(['name', 'provider', 'api_key', 'currency', 'currency_confirmed', 'exchange_rate_idr', 'is_active', 'low_balance_threshold_micros'])]
#[Hidden(['api_key', 'sync_token', 'webhook_secret', 'external_account_id', 'account_metadata', 'mwapi_credential_fingerprint'])]
class Supplier extends Model
{
    public const OBSERVATION_FRESHNESS_SECONDS = 300;

    protected static function booted(): void
    {
        static::saving(function (self $supplier): void {
            if (! $supplier->isDirty(['provider', 'api_key'])) {
                return;
            }

            if ($supplier->provider === SupplierProvider::MwApi->value) {
                $supplier->mwapi_credential_fingerprint = self::mwApiCredentialFingerprint($supplier->api_key);
            } elseif ($supplier->getRawOriginal('provider') === SupplierProvider::MwApi->value) {
                $supplier->mwapi_credential_fingerprint = null;
            }
        });
    }

    public static function mwApiCredentialFingerprint(#[SensitiveParameter] string $key): string
    {
        // MWAPI exposes no account ID, so different keys for the same wallet cannot be matched.
        // Its random keys allow a stable fingerprint that survives APP_KEY rotation.
        return hash('sha256', "supplier:mwapi\0".$key);
    }

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'account_metadata' => 'array',
            'purchase_paused_until' => 'immutable_datetime',
            'currency_confirmed' => 'boolean',
            'exchange_rate_idr' => 'decimal:6',
            'balance_micros' => 'integer',
            'reserved_balance_micros' => 'integer',
            'is_active' => 'boolean',
            'version' => 'integer',
            'synced_at' => 'immutable_datetime',
            'sync_expires_at' => 'immutable_datetime',
            'balance_observed_at' => 'immutable_datetime',
            'sync_attempted_at' => 'immutable_datetime',
            'sync_next_attempt_at' => 'immutable_datetime',
            'sync_failures' => 'integer',
            'sync_lease_expires_at' => 'immutable_datetime',
            'low_balance_threshold_micros' => 'integer',
            'low_balance_alerted_at' => 'immutable_datetime',
        ];
    }

    public function catalogItems(): HasMany
    {
        return $this->hasMany(SupplierCatalogItem::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(SupplierPurchase::class);
    }
}
