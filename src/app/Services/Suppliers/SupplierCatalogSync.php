<?php

namespace App\Services\Suppliers;

use App\Enums\SupplierProvider;
use App\Models\Product;
use App\Models\ProductSupplierSource;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierPurchase;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SupplierCatalogSync
{
    public const FRESHNESS_SECONDS = Supplier::OBSERVATION_FRESHNESS_SECONDS;

    // Leave room for the minute scheduler tick and the bounded snapshot read.
    private const SCHEDULER_MARGIN_SECONDS = 120;

    public function __construct(private readonly SupplierClient $client, private readonly SupplierAvailability $availability) {}

    public function sync(Supplier $supplier, bool $force = false, ?int $expectedVersion = null, ?int $deadline = null, bool $mappedDetailsOnly = false): bool
    {
        $connection = Supplier::query()->find($supplier->id);
        if ($connection === null || ! $connection->is_active
            || ($expectedVersion !== null && $connection->version !== $expectedVersion)
            || (! $force && $connection->sync_failures > 0 && $connection->sync_next_attempt_at?->isFuture())) {
            return false;
        }
        $token = (string) Str::uuid();
        $version = $connection->version;
        // A durable lease suppresses concurrent scheduler/manual reads without
        // holding a financial transaction across provider HTTP.
        if (Supplier::query()->whereKey($connection->id)->where('version', $version)->where('is_active', true)
            ->when(! $force, fn ($query) => $query->where(fn ($query) => $query->where('sync_failures', 0)
                ->orWhereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now())))
            ->where(fn ($query) => $query->whereNull('sync_token')->orWhere('sync_lease_expires_at', '<=', now()))
            ->update(['sync_token' => $token, 'sync_attempted_at' => now(), 'sync_lease_expires_at' => now()->addMinute()]) !== 1) {
            return false;
        }
        $detailSkuIds = $mappedDetailsOnly && $connection->provider === SupplierProvider::ProdSeller->value
            ? $this->mappedSkuIds($connection->id)
            : null;
        try {
            $snapshot = $this->client->snapshot($connection, $deadline, $detailSkuIds);
            if ($snapshot->currency !== $connection->currency) {
                $this->fail($connection->id, $version, $token, 'currency_mismatch');
                $this->releaseLease($connection->id, $token);

                return false;
            }
        } catch (SupplierUnavailable $exception) {
            $this->fail($connection->id, $version, $token, $exception->errorCode, $exception->retryAfterSeconds);
            $this->releaseLease($connection->id, $token);

            return false;
        }
        $productIds = $this->affectedProducts($connection->id);
        try {
            $applied = DB::transaction(function () use ($connection, $token, $version, $snapshot, $productIds, $detailSkuIds): bool {
                $products = Product::withTrashed()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
                $sources = ProductSupplierSource::query()->whereIn('product_id', $productIds)->orderBy('priority')->orderBy('id')->get();
                $mappedItems = $sources->pluck('supplier_catalog_item_id')->unique();
                $supplierIds = SupplierCatalogItem::query()->whereIn('id', $mappedItems)->pluck('supplier_id')->push($connection->id)->unique();
                $suppliers = Supplier::query()->whereIn('id', $supplierIds)->orderBy('id')->lockForUpdate()->get();
                $locked = $suppliers->firstWhere('id', $connection->id);
                if ($locked === null || ! $locked->is_active || $locked->version !== $version || $locked->sync_token !== $token
                    || $this->affectedProducts($connection->id) !== $productIds
                    || ($detailSkuIds !== null && $detailSkuIds !== $this->mappedSkuIds($connection->id))) {
                    return false;
                }
                if ($snapshot->accountMetadata !== []) {
                    $accountId = $snapshot->accountMetadata['account_id'];
                    if ($locked->external_account_id !== null && $locked->external_account_id !== $accountId) {
                        $locked->forceFill(['sync_expires_at' => null, 'sync_token' => null, 'sync_lease_expires_at' => null, 'last_error' => 'account_identity_mismatch', 'version' => $locked->version + 1])->save();
                        foreach ($products as $product) {
                            $product->forceFill(['supplier_available_until' => null])->save();
                        }

                        return false;
                    }
                    if (Supplier::query()->where('provider', $locked->provider)->where('external_account_id', $accountId)->whereKeyNot($locked->id)->exists()) {
                        $locked->forceFill(['sync_expires_at' => null, 'sync_token' => null, 'sync_lease_expires_at' => null, 'last_error' => 'duplicate_account', 'version' => $locked->version + 1])->save();

                        return false;
                    }
                }
                // The remote snapshot may already include an unsettled purchase.
                // Keep both its wallet and affected SKU observations on the local
                // pre-debit baseline so finalization debits them exactly once.
                $unsettled = SupplierPurchase::query()->where('supplier_id', $locked->id)
                    ->whereNull('committed_at')->whereIn('state', ['sending', 'ambiguous', 'awaiting_delivery', 'review']);
                $pendingUnits = $unsettled->selectRaw('supplier_catalog_item_id, SUM(quantity) AS units')
                    ->groupBy('supplier_catalog_item_id')->pluck('units', 'supplier_catalog_item_id');
                $balanceBlocked = $pendingUnits->isNotEmpty();
                SupplierCatalogItem::query()->where(fn ($query) => $query->where('supplier_id', $locked->id)->orWhereIn('id', $mappedItems))
                    ->select('id')->orderBy('id')->lockForUpdate()->get();
                $withheld = $balanceBlocked ? $locked->catalogItems()->whereIn('id', $pendingUnits->keys())
                    ->get(['id', 'external_id', 'stock', 'synced_at'])->keyBy('external_id') : new Collection;
                $previousItems = SupplierHealthService::adminTarget() === null
                    ? new Collection
                    : SupplierCatalogItem::query()->where('supplier_id', $locked->id)->whereIn('id', $mappedItems)
                        ->get(['id', 'unit_price_micros', 'price_tiers', 'bulk_discounts', 'synced_at']);
                $previousSupplierStock = $products->mapWithKeys(fn (Product $product): array => [$product->id => $product->supplierAvailableStock()])->all();
                $now = now();
                $rows = [];
                foreach ($snapshot->products as $item) {
                    $baseline = $withheld->get($item->externalId);
                    $stock = $item->stock;
                    if ($baseline !== null && $stock !== null && $baseline->stock !== null
                        && $baseline->stock - $stock <= (int) $pendingUnits[$baseline->id]) {
                        // The difference can be explained by our pending orders.
                        // A larger drop cannot: use the lower provider count.
                        $stock = $baseline->stock;
                    }
                    $rows[] = [
                        'supplier_id' => $locked->id,
                        'external_id' => $item->externalId,
                        'name' => $item->name,
                        'description' => $item->description,
                        'currency' => $snapshot->currency,
                        'unit_price_micros' => $item->unitPriceMicros,
                        'stock' => $stock,
                        'orderable' => $item->orderable,
                        'requires_input' => $item->requiresInput,
                        'price_tiers' => json_encode($item->priceTiers, JSON_THROW_ON_ERROR),
                        'bulk_discounts' => json_encode($item->bulkDiscounts, JSON_THROW_ON_ERROR),
                        'synced_at' => $baseline === null ? $now : $baseline->synced_at,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                foreach (array_chunk($rows, 200) as $chunk) {
                    // Never replace reserved_quantity: held commitments are owned by checkout/purchase.
                    SupplierCatalogItem::query()->upsert($chunk, ['supplier_id', 'external_id'], [
                        'name', 'description', 'currency', 'unit_price_micros', 'stock', 'orderable', 'requires_input', 'price_tiers', 'bulk_discounts', 'synced_at', 'updated_at',
                    ]);
                }
                // Observed missing SKUs are authoritatively unavailable, but their holds survive.
                SupplierCatalogItem::query()->where('supplier_id', $locked->id)
                    ->whereNotIn('external_id', array_column($rows, 'external_id'))
                    ->update(['stock' => 0, 'orderable' => false, 'synced_at' => $now, 'updated_at' => $now]);
                $balance = $balanceBlocked ? $locked->balance_micros : $snapshot->balanceMicros;
                // Budget for balance/list plus actual detail reads, retaining
                // headroom for purchases and exact-order recovery.
                $delay = $locked->provider === 'prodseller'
                    ? max(60, (int) ceil(($snapshot->productDetailReads + 2) * 900 / 180))
                    : 60;
                $freshness = max(self::FRESHNESS_SECONDS, $delay + self::SCHEDULER_MARGIN_SECONDS);
                if ($locked->sync_expires_at?->isFuture() !== true) {
                    DB::table('supplier_health_states')->where('supplier_id', $locked->id)->update(['error_recovered_at' => null]);
                }
                $locked->forceFill([
                    // Canboso validates the wallet, catalog, and every SKU currency in its snapshot.
                    'currency_confirmed' => $locked->provider === SupplierProvider::Canboso->value || $locked->currency_confirmed,
                    'balance_micros' => $balance,
                    'balance_observed_at' => $balanceBlocked ? $locked->balance_observed_at : $now,
                    'synced_at' => $now,
                    'sync_next_attempt_at' => $now->copy()->addSeconds($delay),
                    'sync_failures' => 0,
                    'sync_expires_at' => $now->copy()->addSeconds($freshness),
                    'sync_token' => null,
                    'sync_lease_expires_at' => null,
                    'last_error' => null,
                    'version' => $locked->version + 1,
                ])->save();
                app(SupplierHealthService::class)->observeRecovery($locked, ! $balanceBlocked);
                if ($snapshot->accountMetadata !== []) {
                    $locked->forceFill(['external_account_id' => $snapshot->accountMetadata['account_id'], 'account_metadata' => $snapshot->accountMetadata])->save();
                }
                $items = SupplierCatalogItem::query()->whereIn('id', $mappedItems)->orderBy('id')->get();
                $this->availability->refreshLocked($products, $suppliers, $items, $sources);
                app(SupplierPriceChangeNotificationService::class)->record($locked, $products, $sources, $previousItems, $items, $previousSupplierStock);

                return true;
            }, 5);
        } catch (UniqueConstraintViolationException) {
            $this->fail($connection->id, $version, $token, 'duplicate_account');
            $this->releaseLease($connection->id, $token);

            return false;
        }
        if (! $applied) {
            $this->releaseLease($connection->id, $token);
        }

        return $applied;
    }

    private function releaseLease(int $supplierId, string $token): void
    {
        Supplier::query()->whereKey($supplierId)->where('sync_token', $token)
            ->update(['sync_token' => null, 'sync_lease_expires_at' => null]);
    }

    private function affectedProducts(int $supplierId): array
    {
        return ProductSupplierSource::query()->whereHas('catalogItem', fn ($query) => $query->where('supplier_id', $supplierId))
            ->orderBy('product_id')->pluck('product_id')->unique()->map(fn ($id): int => (int) $id)->values()->all();
    }

    private function mappedSkuIds(int $supplierId): array
    {
        return SupplierCatalogItem::query()->where('supplier_id', $supplierId)->whereHas('sources')
            ->orderBy('id')->pluck('external_id')->all();
    }

    private function fail(int $supplierId, int $version, string $token, string $code, int $retryAfterSeconds = 0): void
    {
        if ($code === 'currency_mismatch') {
            $ids = $this->affectedProducts($supplierId);
            $applied = DB::transaction(function () use ($supplierId, $version, $token, $code, $ids): bool {
                $products = Product::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                $supplier = Supplier::query()->whereKey($supplierId)->lockForUpdate()->first();
                if ($supplier === null || $supplier->version !== $version || $supplier->sync_token !== $token
                    || $this->affectedProducts($supplierId) !== $ids) {
                    return false;
                }
                $supplier->forceFill([
                    'currency_confirmed' => false,
                    'sync_expires_at' => null,
                    'sync_token' => null,
                    'sync_lease_expires_at' => null,
                    'last_error' => $code,
                    'version' => $version + 1,
                ])->save();
                foreach ($products as $product) {
                    $product->forceFill(['supplier_available_until' => null])->save();
                }

                return true;
            }, 5);
            if ($applied) {
                $this->availability->refreshProducts($ids);
            }

            return;
        }
        // Preserve observed data/freshness; a failed GET is not evidence of sold-out inventory.
        DB::transaction(function () use ($supplierId, $version, $token, $code, $retryAfterSeconds): void {
            $supplier = Supplier::query()->whereKey($supplierId)->lockForUpdate()->first();
            if ($supplier === null || $supplier->version !== $version || $supplier->sync_token !== $token) {
                return;
            }
            $failures = min(10, $supplier->sync_failures + 1);
            $delay = max($retryAfterSeconds, min(1800, 120 * (2 ** ($failures - 1))));
            $supplier->forceFill([
                'sync_token' => null, 'sync_lease_expires_at' => null, 'last_error' => $code,
                'sync_failures' => $failures, 'sync_next_attempt_at' => now()->addSeconds($delay),
            ])->save();
            DB::table('supplier_health_states')->where('supplier_id', $supplierId)->update(['error_recovered_at' => null]);
        }, 5);
    }
}
