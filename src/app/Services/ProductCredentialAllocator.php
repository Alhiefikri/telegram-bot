<?php

namespace App\Services;

use App\Exceptions\InsufficientStock;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Services\Credentials\UniqueCredentialEmailPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ProductCredentialAllocator
{
    /** Caller holds the Product lock. Reserve only actual, deliverable accounts. */
    public function reserveUnlimitedStock(OrderItem $item, Product $product, int $stockFloor = 0): void
    {
        $available = max(0, $product->stock - $product->reserved_stock);
        if ($stockFloor > 0 && $available > $stockFloor) {
            // Read fresh rows under the Product lock rather than using a checkout projection.
            $probe = min($available, $stockFloor + $item->localQuantity());
            $available = $this->availableCredentialQuery($product)->limit($probe)->pluck('id')->count();
        }
        $limit = min($item->localQuantity(), max(0, $available - $stockFloor));
        $selected = match (true) {
            $limit === 0 => [],
            $item->unique_credential_email || $product->unique_credential_email => app(UniqueCredentialEmailPolicy::class)->selectAvailableForUnlimited($item, $limit),
            default => $this->availableCredentials($product, $limit)->all(),
        };

        if ($selected !== []) {
            $this->assign($item, $selected);
        }
        $item->update(['deferred_local_quantity' => $item->localQuantity() - count($selected)]);
    }

    /** The order's original local allocations were released on expiry/cancellation. */
    public function reallocateLateUnlimitedStock(OrderItem $item, Product $product): void
    {
        if ($product->hasActiveCatalogListing()) {
            $this->reserveUnlimitedStock($item, $product);
        } else {
            $item->update(['deferred_local_quantity' => $item->localQuantity()]);
        }
    }

    public function allocate(OrderItem $orderItem, Product $product, int $quantity, bool $allowDeferred = false): void
    {
        if ($quantity === 0) {
            return;
        }
        if ($orderItem->unique_credential_email || $product->unique_credential_email) {
            $policy = app(UniqueCredentialEmailPolicy::class);
            // Every allocation path shares the Product lock, including manual delivery.
            Product::withTrashed()->whereKey($product->id)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->firstOrFail();
            $missing = max(0, $quantity - $orderItem->stockItems()->whereNull('retired_at')->count());
            if ($missing === 0) {
                return;
            }
            $selected = $policy->selectAvailable($orderItem, $missing);
            if (count($selected) < $missing && ! $allowDeferred) {
                throw new InsufficientStock('Not enough account credentials are available.');
            }
            $this->assign($orderItem, $selected);
            if ($allowDeferred) {
                $orderItem->update(['deferred_local_quantity' => $missing - count($selected)]);
            }

            return;
        }
        $credentialCount = ProductStockItem::where('product_id', $product->id)->localCatalogStock()->count();
        if ($credentialCount === 0 && ! $orderItem->manual_unlimited) {
            return;
        }

        $credentials = $this->availableCredentials($product, $quantity);
        if ($credentials->count() < $quantity) {
            throw new InsufficientStock('Not enough account credentials are available.');
        }

        $this->assign($orderItem, $credentials->all());
    }

    /** @return Collection<int, ProductStockItem> */
    private function availableCredentials(Product $product, int $quantity): Collection
    {
        return $this->availableCredentialQuery($product)
            ->orderBy('id')
            ->lockForUpdate()
            ->limit($quantity)
            ->get(['id']);
    }

    private function availableCredentialQuery(Product $product): Builder
    {
        return ProductStockItem::where('product_id', $product->id)
            ->localCatalogStock()
            ->whereNull('order_item_id')
            ->whereNull('retired_at');
    }

    /** @param list<ProductStockItem> $credentials */
    private function assign(OrderItem $item, array $credentials): void
    {
        ProductStockItem::whereKey(array_map(fn (ProductStockItem $stock) => $stock->id, $credentials))
            ->update(['order_item_id' => $item->id, 'updated_at' => now()]);
    }

    public function release(Order $order): void
    {
        $orderItemIds = $order->orderItems()->pluck('id');
        if ($orderItemIds->isEmpty()) {
            return;
        }

        ProductStockItem::whereIn('order_item_id', $orderItemIds)
            ->localCatalogStock()
            ->whereNull('retired_at')
            ->update(['order_item_id' => null, 'updated_at' => now()]);
    }

    /** Retired credentials retain their allocation and can never re-enter stock. */
    public function retire(Order $order, string $reason = 'refunded_after_delivery'): void
    {
        $orderItemIds = $order->orderItems()->pluck('id');
        if ($orderItemIds->isEmpty()) {
            return;
        }

        ProductStockItem::whereIn('order_item_id', $orderItemIds)
            ->whereNull('retired_at')
            ->update(['retired_at' => now(), 'retired_reason' => $reason, 'updated_at' => now()]);
    }
}
