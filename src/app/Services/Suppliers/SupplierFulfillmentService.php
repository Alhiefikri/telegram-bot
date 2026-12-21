<?php

namespace App\Services\Suppliers;

use App\Enums\GuestOrderNotificationEvent;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SupplierProvider;
use App\Enums\UserRole;
use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidOrderTransition;
use App\Jobs\ProcessSupplierFulfillment;
use App\Jobs\SendTelegramReceipt;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\ProductSupplierSource;
use App\Models\SalesProofPost;
use App\Models\StoreChannelSetting;
use App\Models\Supplier;
use App\Models\SupplierAccountUnit;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierFulfillment;
use App\Models\SupplierManualHandoff;
use App\Models\SupplierOrderHistoryReconciliation;
use App\Models\SupplierPricePolicy;
use App\Models\SupplierPurchase;
use App\Models\SupplierPurchaseEvidence;
use App\Models\User;
use App\Models\WarrantyClaim;
use App\Services\AuditLogger;
use App\Services\Credentials\UniqueCredentialEmailPolicy;
use App\Services\GuestOrderNotificationService;
use App\Services\InventoryLedger;
use App\Services\OrderCredentialMailService;
use App\Services\OrderLifecycle;
use App\Services\ProductCredentialAllocator;
use App\Services\Telegram\AdminOrderNotificationDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectDispatcher;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

final class SupplierFulfillmentService
{
    public function __construct(private readonly SupplierClient $client, private readonly SupplierPricing $pricing, private readonly SupplierAvailability $availability, private readonly AuditLogger $audit) {}

    /** Checkout already owns all Product locks. Lock all candidate resources once, globally ordered. */
    public function lockCheckoutResources(Collection $products): void
    {
        $sources = ProductSupplierSource::query()->whereIn('product_id', $products->modelKeys())->get();
        $this->lockResources($sources->pluck('supplier_catalog_item_id')->all());
    }

    public function reserve(OrderItem $item, Product $product, int $externalQuantity, int $retailSubtotal): SupplierFulfillment
    {
        if (DB::transactionLevel() === 0 || $externalQuantity <= 0 || $externalQuantity !== $item->supplier_quantity) {
            throw new InvalidOrderTransition('Invalid external reservation context.');
        }

        return $this->reserveEligible($item, $product, $externalQuantity, $retailSubtotal)
            ?? throw new InsufficientStock('Ordered product is not available.');
    }

    private function reserveEligible(OrderItem $item, Product $product, int $externalQuantity, int $retailSubtotal, bool $fromUnlimited = false, ?int $refreshedSupplierId = null, bool $refreshAvailability = true): ?SupplierFulfillment
    {
        $existing = SupplierFulfillment::query()->where('order_item_id', $item->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $policy = SupplierPricePolicy::query()->where('product_id', $product->id)->first();
        if ($policy === null) {
            return null;
        }
        $externalRetail = intdiv($retailSubtotal, $item->quantity) * $externalQuantity
            + intdiv(($retailSubtotal % $item->quantity) * $externalQuantity, $item->quantity);
        $sources = ProductSupplierSource::query()->where('product_id', $product->id)->where('is_active', true)->orderBy('priority')->orderBy('id')->get();
        [$suppliers, $catalog] = $this->lockResources($sources->pluck('supplier_catalog_item_id')->all());
        $snapshot = [];
        foreach ($sources as $source) {
            $sku = $catalog->get($source->supplier_catalog_item_id);
            $supplier = $sku ? $suppliers->get($sku->supplier_id) : null;
            if ($supplier === null || ! $this->pricing->isEligible($product, $supplier, $sku, $policy, $externalQuantity, $externalRetail)) {
                continue;
            }
            $snapshot[] = ['source_id' => $source->id, 'supplier_id' => $supplier->id, 'catalog_item_id' => $sku->id, 'external_id' => $sku->external_id, 'currency' => $supplier->currency, 'exchange_rate_idr' => $supplier->exchange_rate_idr, 'unit_price_micros' => $sku->unit_price_micros, 'expected_cost_micros' => $this->pricing->costMicros($sku, $externalQuantity)];
        }
        if ($snapshot === []) {
            return null;
        }
        if ($refreshedSupplierId !== null) {
            $candidates = array_values(array_filter($snapshot, fn (array $candidate) => $candidate['supplier_id'] === $refreshedSupplierId));
            if ($candidates === []) {
                return null;
            }
            $snapshot = array_merge($candidates, array_values(array_filter($snapshot, fn (array $candidate) => $candidate['supplier_id'] !== $refreshedSupplierId)));
        }
        if ($fromUnlimited) {
            // Move the deferred units to the supplier without changing owned stock or sale proof.
            $item->update(['local_quantity' => $item->localStockQuantity(), 'deferred_local_quantity' => 0, 'supplier_quantity' => $externalQuantity]);
        }
        $first = $snapshot[0];
        $fulfillment = SupplierFulfillment::create(['order_id' => $item->order_id, 'order_item_id' => $item->id, 'quantity' => $externalQuantity, 'state' => 'reserved', 'maximum_cost_idr' => $this->pricing->maximumCostIdr($policy, $externalRetail, $externalQuantity), 'sources_snapshot' => $snapshot]);
        $this->hold($fulfillment, $suppliers->get($first['supplier_id']), $catalog->get($first['catalog_item_id']), $first['expected_cost_micros'], refreshAvailability: $refreshAvailability);
        if ($refreshAvailability) {
            $this->availability->refreshProducts([$product->id]);
        }

        return $fulfillment;
    }

    public function hasPending(Order $order): bool
    {
        return $this->pendingOrderIds([$order->id]) !== [];
    }

    /** @param list<string> $orderIds
     * @return list<string>
     */
    public function pendingOrderIds(array $orderIds): array
    {
        return SupplierFulfillment::query()->whereIn('order_id', $orderIds)->where('state', '!=', 'delivered')
            ->distinct()->pluck('order_id')->all();
    }

    public function hasExternalHandoff(Order $order): bool
    {
        return SupplierManualHandoff::query()->whereHas('fulfillment', fn ($query) => $query->where('order_id', $order->id))->exists();
    }

    public function paid(Order $order): void
    {
        $items = $this->unassignedUnlimitedItems($order);
        $supplierIds = [];
        if ($items->isNotEmpty()) {
            $this->lockedOrderResources($order);
            foreach ($items as $item) {
                $product = $item->product;
                if ($product !== null && ! $product->trashed()) {
                    $fulfillment = $this->reserveEligible($item, $product, $item->deferred_local_quantity, $item->subtotal, fromUnlimited: true, refreshAvailability: false);
                    if ($fulfillment !== null) {
                        $supplierIds[$fulfillment->reserved_supplier_id] = true;
                    }
                }
            }
        }

        SupplierFulfillment::query()->where('order_id', $order->id)->where('state', 'reserved')->update(['state' => 'pending', 'next_attempt_at' => now()]);
        foreach (SupplierFulfillment::query()->where('order_id', $order->id)->where('state', 'pending')->pluck('id') as $id) {
            DB::afterCommit(fn () => ProcessSupplierFulfillment::dispatch($id));
        }
        if ($supplierIds !== []) {
            $products = ProductSupplierSource::query()->whereHas('catalogItem', fn ($sku) => $sku->whereIn('supplier_id', array_keys($supplierIds)))
                ->distinct()->pluck('product_id')->all();
            DB::afterCommit(fn () => $this->availability->refreshProducts($products));
        }
    }

    /** @return Collection<int, OrderItem> */
    public function unassignedUnlimitedItems(Order $order): Collection
    {
        return $order->orderItems()->where('manual_unlimited', true)->where('supplier_quantity', 0)
            ->where('deferred_local_quantity', '>', 0)->whereDoesntHave('supplierFulfillment')
            ->with('product')->withCount('stockItems')->orderBy('product_id')->orderBy('id')->get()
            // Only the original local allocation may exist; do not buy units already supplied manually.
            ->filter(fn (OrderItem $item): bool => $item->stock_items_count === $item->localStockQuantity());
    }

    public function retryUnlimitedReview(ManualFulfillmentReview $review, int $itemId, User $owner): string
    {
        if ($owner->role !== UserRole::Owner || DB::transactionLevel() !== 0) {
            throw new InvalidOrderTransition('Supplier retry requires an Owner and no active transaction.');
        }
        $order = $review->order;
        $item = $this->unassignedUnlimitedItems($order)->find($itemId);
        if ($item === null || ! $this->canRetryUnlimitedReview($review, $order)) {
            return 'unsafe';
        }
        $sources = ProductSupplierSource::query()->where('product_id', $item->product_id)->where('is_active', true)
            ->whereHas('catalogItem.supplier', fn ($query) => $query->where('is_active', true))
            ->with('catalogItem.supplier')->orderBy('priority')->orderBy('id')->get();
        $deadline = hrtime(true) + 8_000_000_000;
        $sync = app(SupplierCatalogSync::class);
        foreach ($sources->pluck('catalogItem.supplier')->filter()->unique('id') as $supplier) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            if ($sync->sync($supplier, deadline: $deadline)) {
                $result = $this->reserveUnlimitedReview($review, $itemId, $owner, $supplier->id);
                if ($result !== 'unavailable') {
                    return $result;
                }
            }
        }

        return 'unavailable';
    }

    private function reserveUnlimitedReview(ManualFulfillmentReview $review, int $itemId, User $owner, int $refreshedSupplierId): string
    {
        return DB::transaction(function () use ($review, $itemId, $owner, $refreshedSupplierId): string {
            $order = Order::query()->lockForUpdate()->findOrFail($review->order_id);
            Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            $this->lockedOrderResources($order);
            $review = ManualFulfillmentReview::query()->where('order_id', $order->id)->lockForUpdate()->findOrFail($review->id);
            $item = $this->unassignedUnlimitedItems($order)->find($itemId);
            if (! User::query()->whereKey($owner->id)->where('role', UserRole::Owner->value)->lockForUpdate()->first()
                || $item === null || ! $this->canRetryUnlimitedReview($review, $order)) {
                return 'unsafe';
            }
            $product = $item->product;
            $fulfillment = $product !== null && ! $product->trashed()
                ? $this->reserveEligible($item, $product, $item->deferred_local_quantity, $item->subtotal, fromUnlimited: true, refreshedSupplierId: $refreshedSupplierId)
                : null;
            if ($fulfillment === null) {
                return 'unavailable';
            }
            if (! $this->hasMissingLocalCredentials($order)) {
                $review->update(['reason' => 'supplier_fulfillment']);
            }
            $this->audit->log('supplier_fulfillment.unlimited_retry_queued', $fulfillment, null, ['review_id' => $review->id], $owner);
            $fulfillment->update(['state' => 'pending', 'next_attempt_at' => now()]);
            DB::afterCommit(fn () => ProcessSupplierFulfillment::dispatch($fulfillment->id));

            return 'queued';
        }, 5);
    }

    private function canRetryUnlimitedReview(ManualFulfillmentReview $review, Order $order): bool
    {
        return $review->reason === ManualFulfillmentReview::REASON_MANUAL_UNLIMITED
            && $review->state === ManualFulfillmentReview::STATE_PENDING
            && $order->payment_status === PaymentStatus::Paid && $order->order_status === OrderStatus::Processing
            && $order->payments()->whereKey($review->payment_id)->where('status', PaymentStatus::Paid)
                ->whereNotNull('paid_at')->whereNull('manual_alternative_at')->exists()
            && ! ManualFulfillmentReview::query()->where('order_id', $order->id)->whereKeyNot($review->id)->open()->exists()
            && ! OrderRefund::query()->where('order_id', $order->id)->exists();
    }

    public function lockForReview(Order $order): void
    {
        $this->lockedOrderResources($order);
    }

    public function hasMissingLocalCredentials(Order $order): bool
    {
        return $order->orderItems()->withCount(['stockItems as local_allocated' => fn ($stock) => $stock
            ->whereNull('supplier_purchase_id')->whereNull('retired_at')])
            ->get()->contains(fn (OrderItem $item) => $item->local_allocated < $item->localQuantity());
    }

    private function refundUncertain(Order $order): bool
    {
        return ManualFulfillmentReview::query()->where('order_id', $order->id)
            ->where('state', ManualFulfillmentReview::STATE_REFUND_UNCERTAIN)->exists();
    }

    /** Order and Payment locks must precede this operation, including before any refund credit. */
    public function assertRefundable(Order $order): void
    {
        $this->lockedOrderResources($order);
        if (SupplierAccountUnit::query()->where('order_id', $order->id)->whereIn('confirmation_state', ['requested', 'sending', 'unknown'])->exists()) {
            throw new InvalidOrderTransition('Account confirmation must be resolved before a full Order refund.');
        }
        if (WarrantyClaim::query()->where('order_id', $order->id)
            ->whereIn('settlement_state', ['replacement_pending', 'replacement_sending', 'replacement_unknown', 'replacement_review'])->exists()) {
            throw new InvalidOrderTransition('A warranty replacement must be resolved before a full Order refund.');
        }
        if (SupplierPurchase::query()->whereHas('fulfillment', fn ($q) => $q->where('order_id', $order->id))->whereIn('state', ['sending', 'awaiting_delivery', 'ambiguous', 'review'])->exists()) {
            throw new InvalidOrderTransition('Fulfillment is being reviewed. Contact support before refunding.');
        }
    }

    public function release(Order $order): void
    {
        [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
        foreach ($fulfillments as $fulfillment) {
            if (in_array($fulfillment->state, ['delivered', 'cancelled'], true)) {
                continue;
            }
            $purchase = $fulfillment->current_purchase_id ? SupplierPurchase::query()->lockForUpdate()->find($fulfillment->current_purchase_id) : null;
            if ($purchase && in_array($purchase->state, ['sending', 'awaiting_delivery', 'ambiguous', 'review'], true)) {
                throw new InvalidOrderTransition('Fulfillment is being reviewed. Contact support before refunding.');
            }
            $this->unhold($fulfillment, $suppliers, $catalog);
            $fulfillment->update(['state' => 'cancelled', 'next_attempt_at' => null]);
            $purchase?->update(['state' => 'cancelled']);
        }
        $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());
    }

    public function process(int $fulfillmentId): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidOrderTransition('Fulfillment transport cannot run inside a transaction.');
        }
        $request = DB::transaction(fn () => $this->claim($fulfillmentId), 5);
        if ($request === null) {
            app(SupplierOrderHistoryReconciliationService::class)->reconcileAutomatically($fulfillmentId);

            return;
        }
        [$purchase, $supplier, $sku, $token, $read, $result] = $request;
        if ($result === null) {
            if (! $read && ! $this->startDispatch($purchase, $token)) {
                return;
            }
            try {
                $result = $read
                    ? $this->client->order($supplier, $purchase->supplier_order_id, $sku->external_id, $purchase->reference)
                    : $this->client->purchase($supplier, $sku, $purchase->quantity, $purchase->reference, (int) $purchase->expected_cost_micros);
            } catch (SupplierUnavailable $exception) {
                $result = new SupplierOrderResult('ambiguous', errorCode: $exception->errorCode);
            } catch (Throwable) {
                $result = new SupplierOrderResult('ambiguous', errorCode: 'transport_unavailable');
            }
            if (! $read && $supplier->provider === SupplierProvider::MwApi->value) {
                // Save the one-time response before waiting for financial locks.
                DB::table('supplier_purchase_dispatches')->where('claim_token', $token)->whereNull('finished_at')->whereNull('response_payload')
                    ->update(['response_payload' => Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))]);
            }
        }
        DB::transaction(fn () => $this->finalize($fulfillmentId, $purchase->id, $token, $result, $read), 5);
        app(AdminOrderNotificationDeliveryPipeline::class)->wakePaidOrder((string) $purchase->fulfillment->order_id);
    }

    public function recover(int $max = 100): array
    {
        $due = SupplierFulfillment::query()
            ->select('supplier_fulfillments.id')
            ->whereNotExists(fn ($review) => $review->selectRaw('1')->from('manual_fulfillment_reviews')
                ->whereColumn('manual_fulfillment_reviews.order_id', 'supplier_fulfillments.order_id')
                ->where('manual_fulfillment_reviews.state', ManualFulfillmentReview::STATE_REFUND_UNCERTAIN))
            ->whereNull('manual_takeover_at')
            ->where(fn ($query) => $query->whereIn('state', ['pending', 'purchasing', 'awaiting_delivery'])
                ->orWhere(fn ($review) => $review->where('state', 'review')->whereHas('currentPurchase', fn ($purchase) => $purchase
                    ->whereIn('state', ['ambiguous', 'review'])->whereNull('supplier_order_id')->whereNull('committed_at')->whereNotNull('dispatched_at')
                    ->whereHas('supplier', fn ($supplier) => $supplier->where('provider', 'toolorax'))
                    ->has('historyReconciliations', '<', 3, 'and', fn ($history) => $history->whereNull('actor_user_id')))))
            ->where(fn ($q) => $q->whereNull('next_attempt_at')
                ->orWhere('next_attempt_at', '<=', now())
                ->orWhereHas('currentPurchase', fn ($purchase) => $purchase->whereNotNull('lease_expires_at')->where('lease_expires_at', '<=', now())))
            ->orderBy('next_attempt_at')->orderBy('id')->limit(max(1, min($max, 500)))->get();
        $started = microtime(true);
        $processed = 0;
        foreach ($due as $fulfillment) {
            if (microtime(true) - $started >= 45) {
                break;
            }
            ProcessSupplierFulfillment::dispatch($fulfillment->id);
            $processed++;
        }

        return ['processed' => $processed];
    }

    /** Commit transport intent separately from the claim, before any financial HTTP. */
    private function startDispatch(SupplierPurchase $purchase, string $token): bool
    {
        return DB::transaction(function () use ($purchase, $token): bool {
            $initial = SupplierFulfillment::findOrFail($purchase->supplier_fulfillment_id);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            $payments = Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            $f = $fulfillments->get($initial->id);
            $locked = SupplierPurchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($f->manual_takeover_at !== null || $f->current_purchase_id !== $locked->id
                || $order->payment_status !== PaymentStatus::Paid
                || $this->refundUncertain($order)
                || ! $payments->contains(fn (Payment $payment) => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null)
                || ! in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true)
                || $locked->claim_token !== $token || ! $locked->lease_expires_at?->isFuture()) {
                return false;
            }
            if ($locked->dispatched_at === null && ! $this->dispatchQuoteValid($f, $locked, $suppliers, $catalog)) {
                $locked->update(['state' => 'rejected', 'claim_token' => null, 'lease_expires_at' => null, 'last_error' => 'cost_changed']);
                $this->review($f, $order, 'cost_changed');

                return false;
            }
            DB::table('supplier_purchase_dispatches')->insert([
                'supplier_purchase_id' => $locked->id, 'claim_token' => $token,
                'started_at' => now(), 'outcome' => 'started',
            ]);
            $locked->update(['dispatched_at' => $locked->dispatched_at ?? now()]);
            $purchase->dispatched_at = $locked->dispatched_at;

            return true;
        }, 5);
    }

    private function claim(int $id): ?array
    {
        $initial = SupplierFulfillment::find($id);
        if ($initial === null) {
            return null;
        }
        $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
        $payments = Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
        [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
        $f = $fulfillments->get($id);
        if ($order->payment_status !== PaymentStatus::Paid || $this->refundUncertain($order) || ! $payments->contains(fn (Payment $payment) => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null)
            || ! in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true) || $f === null || $f->manual_takeover_at !== null || ! in_array($f->state, ['pending', 'purchasing', 'awaiting_delivery'], true)) {
            return null;
        }
        $purchase = $f->current_purchase_id ? SupplierPurchase::query()->lockForUpdate()->findOrFail($f->current_purchase_id) : null;
        if ($purchase?->lease_expires_at?->isFuture()) {
            return null;
        }
        if ($f->next_attempt_at?->isFuture() && ! $purchase?->lease_expires_at?->isPast()) {
            return null;
        }
        if ($purchase?->state === 'sending' && $purchase->supplier_order_id === null) {
            $supplier = $suppliers->get($purchase->supplier_id);
            $provider = SupplierProvider::tryFrom($supplier->provider);
            $dispatch = DB::table('supplier_purchase_dispatches')->where('claim_token', $purchase->claim_token)->whereNull('finished_at');
            if ($provider === SupplierProvider::MwApi && $purchase->dispatched_at !== null) {
                $response = (clone $dispatch)->lockForUpdate()->value('response_payload');
                if ($response !== null) {
                    try {
                        $result = new SupplierOrderResult(...json_decode(Crypt::decryptString($response), true, flags: JSON_THROW_ON_ERROR));
                    } catch (DecryptException|JsonException) {
                        $result = new SupplierOrderResult('ambiguous', errorCode: 'dispatch_response_unreadable');
                    }
                    $lease = now()->addMinutes(2);
                    $purchase->update(['lease_expires_at' => $lease]);
                    $f->update(['next_attempt_at' => $lease]);

                    return [$purchase, $supplier, $catalog->get($purchase->supplier_catalog_item_id), $purchase->claim_token, false, $result];
                }
            }
            $dispatch->update(['finished_at' => now(), 'outcome' => 'unknown', 'error_code' => 'dispatch_outcome_unknown']);
            if ($purchase->dispatched_at === null) {
                // No transport intent was committed. No financial HTTP was authorized.
                $purchase->update(['state' => 'reserved']);
            } elseif ($suppliers->get($purchase->supplier_id)->is_active && $provider?->supportsIdempotency() && $purchase->replay_count === 0 && $purchase->dispatched_at?->gte(now()->subMinutes(10))) {
                $purchase->update(['state' => 'reserved', 'replay_count' => 1]);
            } else {
                $purchase->update(['state' => 'ambiguous', 'last_error' => 'dispatch_outcome_unknown', 'claim_token' => null, 'lease_expires_at' => null]);
                $this->review($f, $order, 'dispatch_outcome_unknown');

                return null;
            }
        }
        $read = $purchase?->supplier_order_id !== null;
        if ($purchase === null) {
            $supplier = $suppliers->get($f->reserved_supplier_id);
            $sku = $catalog->get($f->reserved_catalog_item_id);
            $candidate = collect($f->sources_snapshot)->first(fn ($c) => $c['supplier_id'] === $supplier?->id && $c['catalog_item_id'] === $sku?->id);
            if (! $candidate || ! $supplier->is_active || ! $sku->orderable || $sku->requires_input || $supplier->currency !== $candidate['currency'] || $sku->external_id !== $candidate['external_id']) {
                $this->review($f, $order, 'source_unavailable');

                return null;
            }
            // Never POST a request whose current documented price exceeds its immutable cap.
            $quantity = $f->reserved_quantity;
            $cost = $this->pricing->costMicros($sku, $quantity);
            if ($quantity < 1 || $cost === null || $cost > $f->reserved_cost_micros || SupplierMoney::costIdr($cost, $candidate['exchange_rate_idr']) > $this->remainingCostLimit($f)) {
                $this->review($f, $order, 'cost_changed');

                return null;
            }
            $purchase = SupplierPurchase::create(['supplier_fulfillment_id' => $f->id, 'supplier_id' => $supplier->id, 'supplier_catalog_item_id' => $sku->id, 'reference' => (string) Str::uuid(), 'quantity' => $quantity, 'expected_cost_micros' => $f->reserved_cost_micros, 'exchange_rate_idr' => $candidate['exchange_rate_idr'], 'state' => 'reserved']);
            $f->update(['current_purchase_id' => $purchase->id]);
        }
        if (! $read && ! in_array($purchase->state, ['reserved'], true)) {
            return null;
        }
        if (! $read && $purchase->dispatched_at === null && ! $this->dispatchQuoteValid($f, $purchase, $suppliers, $catalog)) {
            $purchase->update(['state' => 'rejected', 'claim_token' => null, 'lease_expires_at' => null, 'last_error' => 'cost_changed']);
            $this->review($f, $order, 'cost_changed');

            return null;
        }
        $token = (string) Str::uuid();
        $lease = now()->addMinutes(2);
        $purchase->update(['state' => $read ? 'awaiting_delivery' : 'sending', 'claim_token' => $token, 'lease_expires_at' => $lease]);
        $f->update(['state' => $read ? 'awaiting_delivery' : 'purchasing', 'next_attempt_at' => $lease]);

        return [$purchase, $suppliers->get($purchase->supplier_id), $catalog->get($purchase->supplier_catalog_item_id), $token, $read, null];
    }

    /** Validate the exact financial intent again before committing a POST. */
    private function dispatchQuoteValid(SupplierFulfillment $f, SupplierPurchase $purchase, Collection $suppliers, Collection $catalog): bool
    {
        $supplier = $suppliers->get($purchase->supplier_id);
        $sku = $catalog->get($purchase->supplier_catalog_item_id);
        $candidate = collect($f->sources_snapshot)->first(fn ($c) => $c['supplier_id'] === $purchase->supplier_id
            && $c['catalog_item_id'] === $purchase->supplier_catalog_item_id);
        $source = $candidate ? ProductSupplierSource::query()->whereKey($candidate['source_id'])->lockForUpdate()->first() : null;
        if ($candidate === null || ! $source?->is_active || $source->supplier_catalog_item_id !== $sku?->id
            || $source->product_id !== (int) OrderItem::query()->whereKey($f->order_item_id)->value('product_id')
            || ! $supplier?->is_active || ! $supplier->currency_confirmed || ! $sku?->orderable || $sku->requires_input
            || $supplier->currency !== $candidate['currency'] || $sku->external_id !== $candidate['external_id']
            || $f->reserved_supplier_id !== $supplier->id || $f->reserved_catalog_item_id !== $sku->id
            || $f->reserved_quantity !== $purchase->quantity || $this->outstandingQuantity($f) !== $purchase->quantity) {
            return false;
        }
        $cost = $this->pricing->costMicros($sku, $purchase->quantity);
        if ($cost === null || $cost > $f->reserved_cost_micros || $cost > $purchase->expected_cost_micros) {
            return false;
        }
        $approval = DB::table('supplier_retry_approvals')->where('approved_purchase_id', $purchase->id)->whereNotNull('used_at')->first();
        if ($approval === null) {
            return SupplierMoney::costIdr($cost, $purchase->exchange_rate_idr) <= $this->remainingCostLimit($f);
        }

        return (int) $approval->supplier_fulfillment_id === $f->id
            && (int) $approval->source_id === $source->id && (int) $approval->source_version === $source->version
            && (int) $approval->supplier_id === $supplier->id
            && (int) $approval->supplier_catalog_item_id === $sku->id && (int) $approval->quantity === $purchase->quantity
            && $approval->currency === $supplier->currency && (int) $approval->cost_micros === $cost
            && SupplierMoney::micros((string) $approval->exchange_rate_idr) === SupplierMoney::micros((string) $purchase->exchange_rate_idr)
            && SupplierMoney::micros((string) $approval->exchange_rate_idr) === SupplierMoney::micros((string) $supplier->exchange_rate_idr)
            && (int) $approval->cost_idr === SupplierMoney::costIdr($cost, $purchase->exchange_rate_idr)
            && $sku->observationExpiresAt($supplier)?->isFuture();
    }

    private function finalize(int $id, int $purchaseId, string $token, SupplierOrderResult $result, bool $read, ?array $debitEvidence = null): void
    {
        $initial = SupplierFulfillment::findOrFail($id);
        $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
        Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
        [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
        $f = $fulfillments->get($id);
        $purchase = SupplierPurchase::query()->lockForUpdate()->findOrFail($purchaseId);
        if ($purchase->claim_token !== $token || $f->current_purchase_id !== $purchase->id) {
            return;
        }
        if (! $read) {
            DB::table('supplier_purchase_dispatches')->where('claim_token', $token)->whereNull('finished_at')
                ->update(['finished_at' => now(), 'outcome' => $result->outcome, 'error_code' => $result->errorCode, 'response_payload' => null]);
        }
        $purchase->forceFill(['claim_token' => null, 'lease_expires_at' => null, 'last_error' => $result->errorCode]);
        $transient = in_array($result->errorCode, ['transport', 'transport_unavailable', 'upstream', 'rate_limited', 'snapshot_timeout'], true);
        if ($read && $purchase->supplier_order_id !== null && $transient) {
            $purchase->forceFill(['state' => 'awaiting_delivery', 'next_attempt_at' => now()->addMinute()])->save();
            if ($f->state !== 'delivered') {
                $f->update(['state' => 'awaiting_delivery', 'next_attempt_at' => now()->addMinute()]);
            }

            return;
        }
        $supplier = $suppliers->get($purchase->supplier_id);
        if (! $read && $result->outcome === 'ambiguous' && $transient && ! $result->identityTrusted && $result->orderId === null
            && $result->deliveries === [] && $result->costMicros === null
            && $supplier->is_active
            && SupplierProvider::tryFrom($supplier->provider)?->supportsIdempotency()
            && $purchase->replay_count === 0 && $purchase->dispatched_at?->gte(now()->subMinutes(10))) {
            // Re-enter the same bounded recovery used for interrupted dispatches.
            $purchase->forceFill(['state' => 'sending', 'next_attempt_at' => now()->addMinute()])->save();
            $f->update(['state' => 'purchasing', 'next_attempt_at' => now()->addMinute()]);

            return;
        }
        $previousOrderId = $purchase->supplier_order_id;
        if ($result->identityTrusted && $result->orderId !== null) {
            $collision = SupplierPurchase::query()->where('supplier_id', $purchase->supplier_id)->where('supplier_order_id', $result->orderId)->where('id', '!=', $purchase->id)->exists();
            if ($collision || ($purchase->supplier_order_id !== null && $purchase->supplier_order_id !== $result->orderId)) {
                $purchase->update(['state' => 'review', 'last_error' => 'order_identity_mismatch']);
                $this->review($f, $order, 'order_identity_mismatch');

                return;
            }
            $purchase->supplier_order_id = $result->orderId;
        }
        // A settled debit cannot be revised without an explicit economic adjustment.
        if ($purchase->committed_at !== null && $result->identityTrusted
            && (($result->costMicros !== null && $result->costMicros !== $purchase->actual_cost_micros)
                || ($result->quantity !== null && $result->quantity !== $purchase->observed_quantity))) {
            $purchase->forceFill(['state' => 'review', 'last_error' => 'economic_evidence_conflict'])->save();
            $this->review($f, $order, 'economic_evidence_conflict');

            return;
        }
        $previous = $purchase->delivery_payload ?? [];
        $conflictingDelivery = $previous !== [] && $result->deliveries !== []
            && array_diff($result->deliveries, $previous) !== []
            && array_diff($previous, $result->deliveries) !== [];
        // A subset observation cannot erase acquired units; unrelated sets
        // require review rather than a heuristic union.
        if ($result->deliveries !== [] && ($previous === [] || (! $conflictingDelivery && count($result->deliveries) > count($previous)))) {
            $purchase->delivery_payload = $result->deliveries;
        }
        if ($conflictingDelivery) {
            $purchase->trusted_delivery_payload = null;
        } elseif ($result->identityTrusted && $result->deliveryTrusted && $result->deliveries !== []) {
            $trusted = $purchase->trusted_delivery_payload ?? [];
            if (count($result->deliveries) >= count($trusted)) {
                $purchase->trusted_delivery_payload = $result->deliveries;
            }
        }
        if ($result->identityTrusted && $result->costMicros !== null) {
            $purchase->actual_cost_micros = $result->costMicros;
        }
        if ($result->identityTrusted && $result->quantity !== null) {
            $purchase->observed_quantity = $result->quantity;
        } elseif ($result->identityTrusted && $result->deliveryTrusted && $purchase->observed_quantity === null && count($result->deliveries) === $purchase->quantity) {
            // Complete acquired-unit evidence establishes delivered quantity
            // when the provider omits its redundant numeric field.
            $purchase->observed_quantity = count($result->deliveries);
        }
        $deliveries = $purchase->trusted_delivery_payload ?? [];
        $quantityMatches = $purchase->observed_quantity === $purchase->quantity;
        $economicProof = $result->identityTrusted && $purchase->supplier_order_id !== null && $quantityMatches;
        if ($debitEvidence !== null) {
            $matchesConfirmation = $economicProof
                && $purchase->supplier_order_id === $debitEvidence['order_id']
                && $purchase->observed_quantity === $debitEvidence['quantity']
                && $purchase->actual_cost_micros === $debitEvidence['cost_micros'];
            if ($matchesConfirmation) {
                $evidence = SupplierPurchaseEvidence::query()->firstOrCreate(
                    ['supplier_purchase_id' => $purchase->id, 'kind' => SupplierPurchaseEvidence::KIND_DEBIT_CONFIRMED],
                    [
                        'actor_user_id' => $debitEvidence['actor']->id,
                        'history_reconciliation_id' => $debitEvidence['history_reconciliation_id'] ?? null,
                        'evidence_source' => 'provider_exact_order',
                        'provider_reference' => $debitEvidence['order_id'],
                        'note' => $debitEvidence['note'],
                        'observed_at' => now(),
                    ],
                );
                if ($evidence->actor_user_id === $debitEvidence['actor']->id
                    && $evidence->provider_reference === $debitEvidence['order_id']
                    && $evidence->note === $debitEvidence['note']) {
                    $this->audit->log('supplier_purchase.debit_confirmed', $purchase, null, [
                        'supplier_order_id' => $debitEvidence['order_id'],
                        'quantity' => $debitEvidence['quantity'],
                        'cost_micros' => $debitEvidence['cost_micros'],
                        'currency' => $suppliers->get($purchase->supplier_id)->currency,
                        'history_reconciliation_id' => $debitEvidence['history_reconciliation_id'] ?? null,
                    ], $debitEvidence['actor'], $debitEvidence['ip']);
                }
            } else {
                $purchase->forceFill(['state' => 'ambiguous', 'last_error' => 'operator_evidence_mismatch'])->save();
                $this->review($f, $order, 'operator_evidence_mismatch');

                return;
            }
        }
        if ($purchase->committed_at === null && $purchase->actual_cost_micros !== null && $economicProof) {
            $this->commitDebit($f, $purchase, $suppliers, $catalog);
        }
        $hasExternalHandoff = SupplierManualHandoff::query()->where('supplier_fulfillment_id', $f->id)->exists();
        if (($f->state === 'delivered' || $hasExternalHandoff || $f->manual_takeover_at !== null)
            && $economicProof && $purchase->committed_at !== null && $purchase->actual_cost_micros !== null) {
            // Reconcile economics without sending a second delivery after takeover.
            $purchase->forceFill([
                'state' => count($deliveries) === $purchase->quantity ? 'delivered' : 'settled',
                'next_attempt_at' => null,
                'last_error' => SupplierMoney::costIdr($purchase->actual_cost_micros, $purchase->exchange_rate_idr) > $f->maximum_cost_idr ? 'cost_mismatch' : null,
            ])->save();
            if ($f->state !== 'delivered') {
                $this->review($f, $order, $f->manual_takeover_at !== null ? 'manual_takeover_pending' : 'external_handoff_remaining');
            }
            $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());

            return;
        }
        // Only a known order's intermediate delivery can remain a polling baseline.
        $pendingWithCorrelatedHistory = $result->outcome === 'pending' && ($previous === [] || $previousOrderId !== null);
        // A GET cannot erase evidence of a POST or prove that an existing order was never debited.
        if ($result->outcome === 'rejected' && ! $read && $purchase->replay_count === 0 && $result->deliveries === [] && $result->orderId === null && ($result->costMicros === null || $result->costMicros === 0) && $purchase->committed_at === null) {
            $purchase->state = 'rejected';
            $purchase->save();
            $this->unhold($f, $suppliers, $catalog);
            if ($f->manual_takeover_at === null && $this->fallback($f, $suppliers, $catalog)) {
                $f->update(['state' => 'pending', 'current_purchase_id' => null, 'next_attempt_at' => now()->addSeconds(10)]);
            } else {
                $this->review($f, $order, $result->errorCode ?? 'purchase_rejected');
            }
        } elseif (in_array($result->errorCode, ['provider_refunded', 'unpaid_draft'], true)) {
            $purchase->forceFill(['state' => 'review', 'last_error' => $result->errorCode, 'next_attempt_at' => null])->save();
            $this->review($f, $order, $result->errorCode);
        } elseif ($result->identityTrusted && $result->deliveryTrusted && ! $conflictingDelivery && $quantityMatches && count($deliveries) === $purchase->quantity && $purchase->committed_at !== null && $order->payment_status === PaymentStatus::Paid && in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true)) {
            $cost = $purchase->actual_cost_micros;
            $approval = DB::table('supplier_retry_approvals')->where('approved_purchase_id', $purchase->id)->whereNotNull('used_at')->first();
            $allowedCost = $approval === null ? $f->maximum_cost_idr : (int) $approval->cost_idr;
            if ($cost < 0 || ($approval !== null && $cost > (int) $approval->cost_micros)
                || SupplierMoney::costIdr($cost, $purchase->exchange_rate_idr) > $allowedCost) {
                $purchase->state = 'review';
                $purchase->save();
                $this->review($f, $order, 'cost_mismatch');

                return;
            }
            $purchase->forceFill(['state' => 'delivered'])->save();
            if ($f->state !== 'delivered') {
                try {
                    $this->materialize($f, $purchase, $deliveries);
                } catch (ValidationException) {
                    $purchase->update(['state' => 'review', 'last_error' => 'credential_email_unavailable', 'next_attempt_at' => null]);
                    $this->review($f, $order, 'credential_email_unavailable');

                    return;
                }
                $this->finish($f, $order);
            }
        } elseif ($result->identityTrusted && $result->deliveryTrusted && ! $conflictingDelivery && $quantityMatches && count($deliveries) === $purchase->quantity && $purchase->actual_cost_micros === null && $purchase->supplier_order_id !== null) {
            // Retain complete delivery evidence, but recover actual debit
            // before releasing its financial hold or completing fulfillment.
            $purchase->forceFill(['state' => 'awaiting_delivery', 'next_attempt_at' => now()->addMinute()])->save();
            if ($f->state !== 'delivered') {
                $f->update(['state' => 'awaiting_delivery', 'next_attempt_at' => now()->addMinute()]);
            }
        } elseif ($conflictingDelivery || (($purchase->delivery_payload ?? []) !== [] && ! $pendingWithCorrelatedHistory) || ($purchase->observed_quantity !== null && ! $quantityMatches) || ! $result->identityTrusted || $result->errorCode === 'delivery_unavailable') {
            $purchase->state = $purchase->supplier_order_id === null && ($purchase->delivery_payload ?? []) === [] ? 'ambiguous' : 'review';
            $purchase->save();
            $this->review($f, $order, $conflictingDelivery ? 'delivery_evidence_conflict' : ($result->errorCode ?? 'delivery_incomplete'));
        } elseif ($purchase->supplier_order_id !== null) {
            $purchase->forceFill(['state' => 'awaiting_delivery', 'next_attempt_at' => now()->addMinute()])->save();
            if ($f->state !== 'delivered') {
                $f->update(['state' => 'awaiting_delivery', 'next_attempt_at' => now()->addMinute()]);
            }
        } else {
            $purchase->state = 'ambiguous';
            $purchase->save();
            $this->review($f, $order, 'purchase_outcome_unknown');
        }
        $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());
    }

    private function fallback(SupplierFulfillment $f, Collection $suppliers, Collection $catalog): bool
    {
        $quantity = $this->outstandingQuantity($f);
        if ($quantity < 1) {
            return false;
        }
        $attempted = SupplierPurchase::query()->where('supplier_fulfillment_id', $f->id)->pluck('supplier_catalog_item_id')->all();
        foreach ($f->sources_snapshot as $candidate) {
            if (in_array($candidate['catalog_item_id'], $attempted, true)) {
                continue;
            }
            $sku = $catalog->get($candidate['catalog_item_id']);
            $supplier = $suppliers->get($candidate['supplier_id']);
            $source = ProductSupplierSource::find($candidate['source_id']);
            $cost = $sku ? $this->pricing->costMicros($sku, $quantity) : null;
            $provider = $supplier ? SupplierProvider::tryFrom($supplier->provider) : null;
            if ($provider === null || $quantity > $provider->maxOrderQuantity() || ! $source?->is_active || ! $supplier?->is_active || ! $supplier->currency_confirmed || ! $sku?->orderable || $sku->requires_input || $sku->external_id !== $candidate['external_id'] || $supplier->currency !== $candidate['currency'] || ! $sku->observationExpiresAt($supplier)?->isFuture() || $cost === null || SupplierMoney::costIdr($cost, $candidate['exchange_rate_idr']) > $this->remainingCostLimit($f) || ($sku->stock ?? 0) - $sku->reserved_quantity < $quantity || ($supplier->balance_micros ?? 0) - $supplier->reserved_balance_micros < $cost) {
                continue;
            }
            $this->hold($f, $supplier, $sku, $cost, $quantity);

            return true;
        }

        return false;
    }

    private function commitDebit(SupplierFulfillment $f, SupplierPurchase $purchase, Collection $suppliers, Collection $catalog): void
    {
        $supplier = $suppliers->get($purchase->supplier_id);
        $sku = $catalog->get($purchase->supplier_catalog_item_id);
        $this->unhold($f, $suppliers, $catalog);
        $supplier->forceFill(['balance_micros' => ($supplier->balance_micros ?? 0) - $purchase->actual_cost_micros, 'version' => $supplier->version + 1])->save();
        $sku->update(['stock' => $sku->stock === null ? null : max(0, $sku->stock - ($purchase->observed_quantity ?? $purchase->quantity))]);
        $purchase->committed_at = now();
    }

    private function hold(SupplierFulfillment $f, Supplier $supplier, SupplierCatalogItem $sku, int $cost, ?int $quantity = null, bool $refreshAvailability = true): void
    {
        $quantity ??= $f->quantity;
        $supplier->increment('reserved_balance_micros', $cost);
        $supplier->increment('version');
        $sku->increment('reserved_quantity', $quantity);
        if ($refreshAvailability) {
            $this->refreshSharedWalletAfterCommit($supplier->id);
        }
        $f->update(['reserved_supplier_id' => $supplier->id, 'reserved_catalog_item_id' => $sku->id, 'reserved_cost_micros' => $cost, 'reserved_quantity' => $quantity]);
    }

    private function unhold(SupplierFulfillment $f, Collection $suppliers, Collection $catalog): void
    {
        if ($f->reserved_quantity === 0) {
            return;
        }
        $supplier = $suppliers->get($f->reserved_supplier_id);
        $sku = $catalog->get($f->reserved_catalog_item_id);
        if ($supplier === null || $sku === null || $supplier->reserved_balance_micros < $f->reserved_cost_micros || $sku->reserved_quantity < $f->reserved_quantity) {
            throw new InvalidOrderTransition('Fulfillment commitment invariant violated.');
        }
        $supplier->decrement('reserved_balance_micros', $f->reserved_cost_micros);
        $supplier->increment('version');
        $this->refreshSharedWalletAfterCommit($supplier->id);
        $sku->decrement('reserved_quantity', $f->reserved_quantity);
        $f->update(['reserved_cost_micros' => 0, 'reserved_quantity' => 0]);
    }

    private function refreshSharedWalletAfterCommit(int $supplierId): void
    {
        $ids = ProductSupplierSource::query()->whereHas('catalogItem', fn ($q) => $q->where('supplier_id', $supplierId))->pluck('product_id')->unique()->all();
        DB::afterCommit(fn () => $this->availability->refreshProducts($ids));
    }

    private function lockResources(array $catalogIds): array
    {
        $supplierIds = SupplierCatalogItem::query()->whereIn('id', $catalogIds)->pluck('supplier_id');
        $suppliers = Supplier::query()->whereIn('id', $supplierIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $catalog = SupplierCatalogItem::query()->whereIn('id', $catalogIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$suppliers, $catalog];
    }

    private function lockedOrderResources(Order $order): array
    {
        $items = $order->orderItems()->orderBy('product_id')->lockForUpdate()->get();
        // Retain checkout's FK-compatible Product lock during the paid lifecycle.
        Product::withTrashed()->whereIn('id', $items->pluck('product_id'))->orderBy('id')
            ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->get();
        $initial = SupplierFulfillment::query()->where('order_id', $order->id)->get();
        $catalogIds = [];
        foreach ($initial as $f) {
            foreach ($f->sources_snapshot as $candidate) {
                $catalogIds[] = $candidate['catalog_item_id'];
            }
        }
        // Include every current mapping because coherent availability refresh needs these resources too.
        $catalogIds = array_merge($catalogIds, ProductSupplierSource::query()->whereIn('product_id', $items->pluck('product_id'))->pluck('supplier_catalog_item_id')->all());
        [$suppliers, $catalog] = $this->lockResources($catalogIds);
        $fulfillments = SupplierFulfillment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        SupplierPurchase::query()->whereIn('supplier_fulfillment_id', $fulfillments->keys())->orderBy('id')->lockForUpdate()->get();

        return [$fulfillments, $suppliers, $catalog];
    }

    private function review(SupplierFulfillment $f, Order $order, string $error): void
    {
        $f->update(['state' => $f->state === 'delivered' ? 'delivered' : 'review', 'last_error' => $error, 'next_attempt_at' => null]);
        $payment = $order->payments()->whereNull('manual_alternative_at')->where('status', PaymentStatus::Paid)->first();
        if ($payment !== null) {
            $review = ManualFulfillmentReview::query()->firstOrCreate(['payment_id' => $payment->id], ['order_id' => $order->id, 'amount' => $payment->amount, 'currency' => $payment->currency, 'reason' => 'supplier_fulfillment', 'state' => ManualFulfillmentReview::STATE_PENDING]);
            if (in_array($review->reason, ManualFulfillmentReview::DEFERRED_CREDENTIAL_REASONS, true)
                && $review->state === ManualFulfillmentReview::STATE_FULFILLED) {
                $before = $review->only(['state', 'reason', 'resolution_reason', 'actor_user_id', 'resolved_at']);
                $review->update([
                    'reason' => 'supplier_fulfillment',
                    'state' => ManualFulfillmentReview::STATE_PENDING,
                    'resolution_reason' => null,
                    'actor_user_id' => null,
                    'resolved_at' => null,
                ]);
                $this->audit->log('manual_fulfillment_review.supplier_review_resumed', $review, $before, [
                    'state' => ManualFulfillmentReview::STATE_PENDING,
                    'reason' => 'supplier_fulfillment',
                ]);
            }
            $effect = app(TelegramOutboundEffectService::class)->recordAdminOrderReviewNotification($review);
            if ($effect !== null) {
                app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
            }
        }
    }

    private function materialize(SupplierFulfillment $f, SupplierPurchase $purchase, array $deliveries): void
    {
        $item = OrderItem::findOrFail($f->order_item_id);
        $allocated = ProductStockItem::query()->where('supplier_purchase_id', $purchase->id)->pluck('supplier_unit_index')->flip();
        $candidates = [];
        foreach (array_values($deliveries) as $index => $secret) {
            if (! $allocated->has($index + 1)) {
                $candidates[] = new ProductStockItem([
                    'product_id' => $item->product_id,
                    'order_item_id' => $item->id,
                    'supplier_purchase_id' => $purchase->id,
                    'supplier_unit_index' => $index + 1,
                    'secret' => $secret,
                ]);
            }
        }
        app(UniqueCredentialEmailPolicy::class)->assertCanAssign($item, $candidates);
        foreach ($candidates as $candidate) {
            $candidate->save();
        }
        $f->update(['state' => 'delivered', 'delivered_at' => now(), 'next_attempt_at' => null]);
    }

    private function remainingCostLimit(SupplierFulfillment $f): int
    {
        $spent = 0;
        foreach ($f->purchases()->whereNull('warranty_claim_id')->whereNotNull('committed_at')->get(['actual_cost_micros', 'exchange_rate_idr']) as $purchase) {
            $spent = SupplierMoney::checkedAdd($spent, SupplierMoney::costIdr($purchase->actual_cost_micros, $purchase->exchange_rate_idr));
        }

        return max(0, $f->maximum_cost_idr - $spent);
    }

    private function outstandingQuantity(SupplierFulfillment $f): int
    {
        $acquired = ProductStockItem::query()->where('order_item_id', $f->order_item_id)
            ->whereHas('supplierPurchase', fn ($q) => $q->where('supplier_fulfillment_id', $f->id)->whereNull('warranty_claim_id'))->count();

        $handedOff = (int) SupplierManualHandoff::query()->where('supplier_fulfillment_id', $f->id)->sum('quantity');

        return max(0, $f->quantity - $acquired - (int) $f->refunded_quantity - $handedOff);
    }

    private function rejectedPurchaseIsSafe(SupplierPurchase $purchase): bool
    {
        return $purchase->state === 'rejected'
            && $purchase->committed_at === null
            && $purchase->supplier_order_id === null
            && $purchase->actual_cost_micros === null
            && $purchase->claim_token === null
            && ! $purchase->lease_expires_at?->isFuture();
    }

    /** A UI hint only. Retry always rechecks the purchase history under lock. */
    public function canOfferInvoiceRetry(SupplierFulfillment $fulfillment): bool
    {
        return $fulfillment->state === 'review' && $fulfillment->manual_takeover_at === null
            && $fulfillment->reserved_catalog_item_id !== null && $fulfillment->manualHandoffs->isEmpty()
            && ($fulfillment->current_purchase_id === null || $fulfillment->purchases->contains('id', $fulfillment->current_purchase_id))
            && $fulfillment->purchases->every($this->rejectedPurchaseIsSafe(...));
    }

    public function completeMissingRefund(SupplierFulfillment $initial, OrderRefund $refund): void
    {
        if (DB::transactionLevel() === 0 || $refund->state !== 'confirmed' || (int) $refund->supplier_fulfillment_id !== (int) $initial->id) {
            throw new InvalidOrderTransition('Missing-unit completion requires confirmed refund evidence.');
        }
        $order = Order::query()->whereKey($initial->order_id)->lockForUpdate()->firstOrFail();
        [$fulfillments] = $this->lockedOrderResources($order);
        $f = $fulfillments->get($initial->id);
        if ($f->state === 'delivered' && (int) $f->refunded_quantity === (int) $refund->missing_quantity) {
            return;
        }
        if ($f->state !== 'refund_pending' || $f->reserved_quantity !== 0 || $this->outstandingQuantity($f) !== (int) $refund->missing_quantity) {
            throw new InvalidOrderTransition('Missing-unit refund does not match the remaining fulfillment.');
        }
        $f->forceFill(['state' => 'delivered', 'refunded_quantity' => $refund->missing_quantity, 'next_attempt_at' => null, 'last_error' => 'missing_units_refunded'])->save();
        $payment = Payment::findOrFail($refund->payment_id);
        if ((int) OrderRefund::where('payment_id', $payment->id)->where('state', 'confirmed')->sum('amount') === $payment->amount) {
            app(OrderLifecycle::class)->applyPaymentRefunded($payment);

            return;
        }
        $this->finish($f, $order);
    }

    private function finish(SupplierFulfillment $f, Order $order): void
    {
        if ($this->hasPending($order) || $this->refundUncertain($order)) {
            return;
        }
        if (ManualFulfillmentReview::query()->where('order_id', $order->id)
            ->whereIn('reason', ManualFulfillmentReview::DEFERRED_CREDENTIAL_REASONS)
            ->where('state', ManualFulfillmentReview::STATE_PENDING)->exists()) {
            return;
        }
        if ($order->orderItems()->where('manual_unlimited', true)->exists() && $this->hasMissingLocalCredentials($order)) {
            $payment = $order->payments()->whereNull('manual_alternative_at')->where('status', PaymentStatus::Paid)->first();
            if ($payment !== null) {
                $review = ManualFulfillmentReview::query()->firstOrCreate(['payment_id' => $payment->id], [
                    'order_id' => $order->id, 'amount' => $payment->amount, 'currency' => $payment->currency,
                    'reason' => ManualFulfillmentReview::REASON_MIXED_LOCAL_CREDENTIALS_MISSING,
                    'state' => ManualFulfillmentReview::STATE_PENDING,
                ]);
                if ($review->state === ManualFulfillmentReview::STATE_PENDING
                    && in_array($review->reason, ['supplier_fulfillment', ManualFulfillmentReview::REASON_LATE_PAYMENT], true)) {
                    $review->update(['reason' => ManualFulfillmentReview::REASON_MIXED_LOCAL_CREDENTIALS_MISSING]);
                }
                $effect = app(TelegramOutboundEffectService::class)->recordAdminOrderReviewNotification($review);
                if ($effect !== null) {
                    app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
                }
            }

            return;
        }
        foreach ($order->orderItems()->with('product')->get() as $item) {
            if (($item->unique_credential_email || $item->product?->unique_credential_email || $item->deferred_local_quantity > 0)
                && $item->stockItems()->whereNull('supplier_purchase_id')->whereNull('retired_at')->count() < $item->localQuantity()) {
                return;
            }
        }
        ManualFulfillmentReview::query()->where('order_id', $order->id)->whereIn('reason', ['supplier_fulfillment', ManualFulfillmentReview::REASON_LATE_PAYMENT])->where('state', ManualFulfillmentReview::STATE_PENDING)->update(['state' => ManualFulfillmentReview::STATE_FULFILLED, 'resolved_at' => now()]);
        $order->update(['order_status' => OrderStatus::Completed]);
        app(GuestOrderNotificationService::class)->record($order, GuestOrderNotificationEvent::FulfillmentCompleted);
        app(OrderCredentialMailService::class)->record($order);
        if ((bool) StoreChannelSetting::current()->sales_proof_enabled) {
            $post = SalesProofPost::firstOrCreate(['order_id' => $order->id], ['status' => SalesProofPost::STATUS_PENDING]);
            $effect = app(TelegramOutboundEffectService::class)->recordSalesProofPost($order, $post);
            if ($effect !== null) {
                app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
            }
        }
        DB::afterCommit(function () use ($order): void {
            try {
                SendTelegramReceipt::dispatch(
                    (string) $order->id,
                    false,
                    now()->toISOString(),
                    null,
                    SendTelegramReceipt::ENQUEUE_FIRST,
                    SendTelegramReceipt::REASON_SUPPLIER_FULFILLMENT,
                )->onQueue(TelegramOutboundEffectService::RECEIPT_QUEUE);
            } catch (Throwable $exception) {
                Log::warning('telegram.receipt_handoff_dispatch_failed', [
                    'order_id' => (string) $order->getKey(),
                    'stage' => 'supplier_fulfillment_after_commit',
                    'status' => 'failed',
                    'error_code' => 'receipt_dispatch_failed',
                    'exception' => $exception::class,
                ]);

                throw $exception;
            }
        });
    }

    /**
     * An owner retry may reuse a rejected source, but never an uncertain dispatch.
     * No provider transport is performed while the order resources are locked.
     */
    public function retryInvoice(int $id, bool $forceSync = false, ?int $expectedPurchaseId = null, ?int $reviewId = null, ?User $owner = null): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidOrderTransition('Supplier retry cannot run inside a transaction.');
        }
        $prepared = $this->invoiceRetryTransaction($id, 'prepare', $owner, expectedPurchaseId: $expectedPurchaseId, reviewId: $reviewId);
        if ($prepared['status'] !== 'ready') {
            return $prepared;
        }
        $supplier = Supplier::find($prepared['supplier_id']);
        if ($supplier === null || ! app(SupplierCatalogSync::class)->sync($supplier, $forceSync, $supplier->version)) {
            return ['status' => 'sync_failed'];
        }

        return $this->invoiceRetryTransaction($id, 'attempt', $owner, expectedPurchaseId: $expectedPurchaseId, reviewId: $reviewId);
    }

    /** Retire only capacity whose purchase is known not to have debited the supplier. */
    public function releaseProvenRejectedHold(int $id): array
    {
        return DB::transaction(function () use ($id): array {
            $initial = SupplierFulfillment::find($id);
            if ($initial === null) {
                return ['status' => 'invalid_order'];
            }
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            $payments = Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            $f = $fulfillments->get($id);
            if ($order->payment_status !== PaymentStatus::Paid
                || ! $payments->contains(fn (Payment $payment) => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null)) {
                return ['status' => 'invalid_order'];
            }
            if ($f->reserved_quantity === 0) {
                return ['status' => 'no_hold'];
            }
            $purchases = SupplierPurchase::query()->where('supplier_fulfillment_id', $id)->whereNull('warranty_claim_id')->get();
            $current = $f->current_purchase_id === null ? null : $purchases->firstWhere('id', $f->current_purchase_id);
            if ($f->current_purchase_id !== null && $current === null) {
                return ['status' => 'unsafe'];
            }
            foreach ($purchases as $purchase) {
                $unpostedTakeoverIntent = $f->manual_takeover_at !== null && $purchase->id === $f->current_purchase_id
                    && $purchase->state === 'reserved' && $purchase->dispatched_at === null;
                if (! $this->rejectedPurchaseIsSafe($purchase)
                    && (! $unpostedTakeoverIntent || $purchase->committed_at !== null
                        || $purchase->supplier_order_id !== null || $purchase->actual_cost_micros !== null
                        || $purchase->claim_token !== null || $purchase->lease_expires_at?->isFuture())) {
                    return ['status' => 'unsafe'];
                }
            }
            if ($current !== null && $current->state === 'reserved') {
                $current->update(['state' => 'rejected', 'last_error' => 'manual_takeover_before_dispatch']);
            }
            $this->unhold($f, $suppliers, $catalog);
            $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());

            return ['status' => 'released'];
        }, 5);
    }

    public function previewInvoiceRetry(int $id, User $owner, ?int $expectedPurchaseId = null, ?int $reviewId = null): array
    {
        if (User::query()->whereKey($owner->id)->where('role', UserRole::Owner->value)->doesntExist()) {
            throw new InvalidOrderTransition('Owner access required.');
        }

        return $this->invoiceRetryTransaction($id, 'preview', $owner, expectedPurchaseId: $expectedPurchaseId, reviewId: $reviewId);
    }

    public function confirmInvoiceRetry(int $id, User $owner, string $token, ?int $reviewId = null): array
    {
        if (User::query()->whereKey($owner->id)->where('role', UserRole::Owner->value)->doesntExist()) {
            throw new InvalidOrderTransition('Owner access required.');
        }

        return $this->invoiceRetryTransaction($id, 'confirm', $owner, $token, reviewId: $reviewId);
    }

    private function invoiceRetryTransaction(int $id, string $mode, ?User $owner = null, ?string $token = null, ?int $expectedPurchaseId = null, ?int $reviewId = null): array
    {
        return DB::transaction(function () use ($id, $mode, $owner, $token, $expectedPurchaseId, $reviewId): array {
            $initial = SupplierFulfillment::find($id);
            if ($initial === null) {
                return ['status' => 'invalid_order'];
            }
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            $payments = Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            if ($owner !== null && User::query()->whereKey($owner->id)->where('role', UserRole::Owner->value)->lockForUpdate()->first() === null) {
                throw new InvalidOrderTransition('Owner access required.');
            }
            $f = $fulfillments->get($id);
            if ($f->manual_takeover_at !== null || SupplierManualHandoff::query()->where('supplier_fulfillment_id', $id)->exists()) {
                return ['status' => 'manual_takeover'];
            }
            if ($order->payment_status !== PaymentStatus::Paid
                || $this->refundUncertain($order)
                || ($reviewId !== null && ! $this->isPendingPaidFulfillmentReview($order, $reviewId))
                || ! $payments->contains(fn (Payment $payment) => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null)
                || ! in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true)) {
                return ['status' => 'invalid_order'];
            }
            if (in_array($f->state, ['pending', 'purchasing', 'awaiting_delivery'], true)) {
                return ['status' => 'already_processing'];
            }
            if ($f->state !== 'review' || ($expectedPurchaseId !== null && (int) $f->current_purchase_id !== $expectedPurchaseId)) {
                return ['status' => 'unsafe'];
            }
            $purchase = $f->current_purchase_id === null ? null : SupplierPurchase::find($f->current_purchase_id);
            if (($f->current_purchase_id !== null && ($purchase === null || $purchase->supplier_fulfillment_id !== $id))
                || ($purchase !== null && ! $this->rejectedPurchaseIsSafe($purchase))
                || SupplierPurchase::query()->where('supplier_fulfillment_id', $id)->whereNull('warranty_claim_id')
                    ->where(fn ($q) => $q->where('state', '!=', 'rejected')->orWhereNotNull('committed_at')
                        ->orWhereNotNull('supplier_order_id')->orWhereNotNull('actual_cost_micros')
                        ->orWhereNotNull('claim_token')->orWhere('lease_expires_at', '>', now()))->exists()) {
                return ['status' => 'unsafe'];
            }
            $candidate = collect($f->sources_snapshot)->first(fn ($c) => $c['catalog_item_id'] === $f->reserved_catalog_item_id);
            if ($candidate === null) {
                return ['status' => 'unavailable'];
            }
            // With no current purchase the hold was never dispatched; otherwise
            // only a recorded rejection permits retiring it.
            if ($f->reserved_quantity > 0) {
                $this->unhold($f, $suppliers, $catalog);
                $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());
            }
            if ($mode === 'prepare') {
                return ['status' => 'ready', 'supplier_id' => $candidate['supplier_id']];
            }
            $sku = $catalog->get($candidate['catalog_item_id']);
            $supplier = $suppliers->get($candidate['supplier_id']);
            $source = ProductSupplierSource::query()->whereKey($candidate['source_id'])->lockForUpdate()->first();
            $quantity = $this->outstandingQuantity($f);
            $cost = $sku && $quantity > 0 ? $this->pricing->costMicros($sku, $quantity) : null;
            $provider = $supplier ? SupplierProvider::tryFrom($supplier->provider) : null;
            if ($provider === null || $quantity < 1 || $quantity > $provider->maxOrderQuantity()
                || ! $source?->is_active || $source->supplier_catalog_item_id !== $sku?->id
                || $source->product_id !== (int) OrderItem::query()->whereKey($f->order_item_id)->value('product_id')
                || ! $supplier?->is_active || ! $supplier->currency_confirmed || ! $sku?->observationExpiresAt($supplier)?->isFuture()
                || $sku->requires_input || $sku->external_id !== $candidate['external_id']
                || $supplier->currency !== $candidate['currency'] || $cost === null) {
                return ['status' => 'unavailable'];
            }
            if ($sku->stock === null) {
                return ['status' => 'stock_unknown'];
            }
            if ($sku->stock - $sku->reserved_quantity < $quantity) {
                return ['status' => 'stock_unavailable'];
            }
            if (! $sku->orderable) {
                return ['status' => 'unavailable'];
            }
            if ($supplier->balance_micros === null) {
                return ['status' => 'balance_unknown'];
            }
            if ($supplier->balance_micros - $supplier->reserved_balance_micros < $cost) {
                return ['status' => 'insufficient_balance'];
            }
            $rate = (string) $supplier->exchange_rate_idr;
            $costIdr = SupplierMoney::costIdr($cost, $rate);
            $limit = $this->remainingCostLimit($f);
            $quote = [
                'cost_idr' => $costIdr, 'maximum_cost_idr' => $limit, 'quantity' => $quantity,
                'supplier_id' => $supplier->id, 'catalog_item_id' => $sku->id, 'currency' => $supplier->currency,
                'cost_micros' => $cost, 'exchange_rate_idr' => $rate,
            ];
            if ($mode === 'preview') {
                if ($costIdr <= $limit) {
                    return ['status' => 'approval_not_required'] + $quote;
                }
                $plainToken = Str::random(64);
                $expiresAt = now()->addMinutes(5);
                DB::table('supplier_retry_approvals')->insert([
                    'token_hash' => hash('sha256', $plainToken), 'owner_id' => $owner->id,
                    'supplier_fulfillment_id' => $id, 'previous_purchase_id' => $purchase?->id,
                    'source_id' => $source->id, 'source_version' => $source->version,
                    'supplier_id' => $supplier->id, 'supplier_catalog_item_id' => $sku->id,
                    'supplier_version' => $supplier->version, 'quantity' => $quantity, 'currency' => $supplier->currency,
                    'exchange_rate_idr' => $rate, 'cost_micros' => $cost, 'cost_idr' => $costIdr,
                    'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return ['status' => 'price_approval_required', 'token' => $plainToken, 'expires_at' => $expiresAt->toISOString()] + $quote;
            }
            $approval = null;
            if ($mode === 'confirm') {
                $approval = DB::table('supplier_retry_approvals')->where('token_hash', hash('sha256', (string) $token))
                    ->where('owner_id', $owner->id)->where('supplier_fulfillment_id', $id)->lockForUpdate()->first();
                if ($approval === null || $approval->used_at !== null || now()->greaterThanOrEqualTo($approval->expires_at)
                    || (int) $approval->previous_purchase_id !== (int) $purchase?->id
                    || (int) $approval->source_id !== (int) $source->id || (int) $approval->source_version !== (int) $source->version
                    || (int) $approval->supplier_id !== (int) $supplier->id
                    || (int) $approval->supplier_catalog_item_id !== (int) $sku->id || (int) $approval->supplier_version !== (int) $supplier->version
                    || (int) $approval->quantity !== $quantity || $approval->currency !== $supplier->currency
                    || SupplierMoney::micros((string) $approval->exchange_rate_idr) !== SupplierMoney::micros($rate)
                    || (int) $approval->cost_micros !== $cost || (int) $approval->cost_idr !== $costIdr) {
                    return ['status' => 'quote_changed'] + $quote;
                }
            } elseif ($costIdr > $limit) {
                return ['status' => 'price_approval_required'] + $quote;
            }
            $this->hold($f, $supplier, $sku, $cost, $quantity);
            $next = SupplierPurchase::create([
                'supplier_fulfillment_id' => $id, 'supplier_id' => $supplier->id, 'supplier_catalog_item_id' => $sku->id,
                'reference' => (string) Str::uuid(), 'quantity' => $quantity, 'expected_cost_micros' => $cost,
                'exchange_rate_idr' => $rate, 'state' => 'reserved',
            ]);
            if ($approval !== null) {
                DB::table('supplier_retry_approvals')->where('id', $approval->id)->update([
                    'approved_purchase_id' => $next->id, 'used_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit->log('supplier_fulfillment.retry_cost_approved', $f, null, [
                    'purchase_id' => $next->id, 'source_id' => $source->id, 'supplier_id' => $supplier->id,
                    'catalog_item_id' => $sku->id, 'quantity' => $quantity, 'currency' => $supplier->currency,
                    'cost_micros' => $cost, 'cost_idr' => $costIdr, 'exchange_rate_idr' => $rate,
                    'original_remaining_cost_idr' => $limit,
                ], $owner);
            }
            $f->update(['state' => 'pending', 'current_purchase_id' => $next->id, 'next_attempt_at' => now(), 'last_error' => null]);
            DB::afterCommit(fn () => ProcessSupplierFulfillment::dispatch($id));

            return ['status' => 'queued'] + $quote;
        }, 5);
    }

    /**
     * Accepts a human-reviewed, durable no-debit proof. This does not create
     * a replacement purchase or delivery; it only retires the original hold.
     */
    public function confirmNoDebit(
        int $id,
        User $actor,
        string $providerReference,
        string $note,
        ?string $ip = null,
        string $evidenceSource = 'provider_case',
        ?int $historyReconciliationId = null,
        ?int $expectedPurchaseId = null,
    ): SupplierPurchase {
        if (! in_array($evidenceSource, ['provider_case', 'provider_statement', 'provider_history'], true)
            || trim($note) === ''
            || ($evidenceSource !== 'provider_history' && trim($providerReference) === '')
            || ($evidenceSource === 'provider_history' && $historyReconciliationId === null)) {
            throw new InvalidOrderTransition('Bukti no-debit dan catatan verifikasi wajib diisi.');
        }

        return DB::transaction(function () use ($id, $actor, $providerReference, $note, $ip, $evidenceSource, $historyReconciliationId, $expectedPurchaseId): SupplierPurchase {
            $initial = SupplierFulfillment::query()->findOrFail($id);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            $fulfillment = $fulfillments->get($id) ?? throw new InvalidOrderTransition('Fulfillment tidak ditemukan.');
            $purchase = $fulfillment->current_purchase_id === null
                ? null
                : SupplierPurchase::query()->lockForUpdate()->find($fulfillment->current_purchase_id);
            if ($expectedPurchaseId !== null && $purchase?->id !== $expectedPurchaseId) {
                throw new InvalidOrderTransition('Purchase berubah sejak form dibuka. Muat ulang bukti.');
            }
            $existingEvidence = $purchase === null ? null : SupplierPurchaseEvidence::query()
                ->where('supplier_purchase_id', $purchase->id)
                ->where('kind', SupplierPurchaseEvidence::KIND_NO_DEBIT)
                ->lockForUpdate()
                ->first();
            if ($existingEvidence !== null) {
                $expectedReference = $evidenceSource === 'provider_history'
                    ? 'history-scan#'.$historyReconciliationId
                    : trim($providerReference);
                if ($existingEvidence->actor_user_id !== $actor->id
                    || $existingEvidence->evidence_source !== $evidenceSource
                    || $existingEvidence->provider_reference !== $expectedReference
                    || $existingEvidence->history_reconciliation_id !== $historyReconciliationId
                    || $existingEvidence->note !== trim($note)) {
                    throw new InvalidOrderTransition('Bukti no-debit purchase ini sudah direkam dengan data berbeda.');
                }

                return $purchase;
            }
            if ($purchase === null || $purchase->committed_at !== null || $purchase->supplier_order_id !== null
                || $purchase->lease_expires_at?->isFuture() || ! in_array($purchase->state, ['ambiguous', 'review'], true)) {
                throw new InvalidOrderTransition('Purchase ini belum dapat dikonfirmasi no-debit.');
            }

            $historyEvidence = null;
            if ($evidenceSource === 'provider_history') {
                $historyEvidence = SupplierOrderHistoryReconciliation::query()
                    ->whereKey($historyReconciliationId)
                    ->where('supplier_purchase_id', $purchase->id)
                    ->lockForUpdate()
                    ->first();
                $latestHistoryId = SupplierOrderHistoryReconciliation::query()
                    ->where('supplier_purchase_id', $purchase->id)
                    ->orderByDesc('observed_at')->orderByDesc('id')
                    ->value('id');
                if ($historyEvidence === null
                    || (int) $latestHistoryId !== (int) $historyEvidence->id
                    || $historyEvidence->outcome !== SupplierOrderHistoryReconciliation::OUTCOME_NO_ORDER
                    || $suppliers->get($purchase->supplier_id)?->provider !== 'toolorax'
                    || $historyEvidence->requested_at->lessThan($purchase->dispatched_at)
                    || $historyEvidence->observed_at->lessThan($historyEvidence->requested_at)
                    || $historyEvidence->observed_at->lessThan($purchase->dispatched_at)
                    || $historyEvidence->row_count >= $historyEvidence->requested_limit
                    || $historyEvidence->reported_count !== $historyEvidence->row_count
                    || $historyEvidence->coverage_start === null
                    || $historyEvidence->coverage_end === null
                    || $historyEvidence->coverage_end->greaterThan($historyEvidence->observed_at)
                    || $historyEvidence->coverage_start->greaterThan($purchase->dispatched_at)) {
                    throw new InvalidOrderTransition('Riwayat supplier tidak membuktikan bahwa jendela lengkap mencakup waktu dispatch.');
                }
            }

            SupplierPurchaseEvidence::query()->create([
                'supplier_purchase_id' => $purchase->id,
                'actor_user_id' => $actor->id,
                'history_reconciliation_id' => $historyEvidence?->id,
                'kind' => SupplierPurchaseEvidence::KIND_NO_DEBIT,
                'evidence_source' => $evidenceSource,
                'provider_reference' => $historyEvidence === null ? trim($providerReference) : 'history-scan#'.$historyEvidence->id,
                'note' => trim($note),
                'observed_at' => now(),
            ]);
            $this->unhold($fulfillment, $suppliers, $catalog);
            $purchase->update(['state' => 'rejected', 'last_error' => 'provider_no_debit_confirmed', 'next_attempt_at' => null]);
            if ($fulfillment->state !== 'delivered') {
                $fulfillment->update(['state' => 'review', 'next_attempt_at' => null, 'last_error' => 'provider_no_debit_confirmed']);
            }
            $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());
            $this->audit->log('supplier_purchase.no_debit_confirmed', $purchase, ['state' => 'ambiguous'], [
                'evidence_source' => $evidenceSource,
                'evidence_reference' => $historyEvidence === null ? trim($providerReference) : 'history-scan#'.$historyEvidence->id,
                'fulfillment_id' => $fulfillment->id,
            ], $actor, $ip);

            return $purchase->fresh();
        }, 5);
    }

    /** An operator supplies an exact order identity; quantity/cost evidence must match on GET. */
    public function recoverOrder(int $id, string $orderId): void
    {
        $this->recoverOrderWithEvidence($id, $orderId);
    }

    public function confirmDebit(int $id, User $actor, string $orderId, int $quantity, int $costMicros, string $note, ?string $ip = null, ?int $expectedPurchaseId = null, ?int $historyReconciliationId = null, ?string $expectedPurchaseVersion = null, ?string $providerReference = null): SupplierPurchase
    {
        if ($quantity < 1 || $costMicros < 1 || trim($note) === '') {
            throw new InvalidOrderTransition('Supplier order, jumlah, biaya, dan catatan bukti wajib valid.');
        }
        if (preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $orderId) !== 1) {
            throw new InvalidOrderTransition('Invalid order identity.');
        }

        $evidence = [
            'actor' => $actor,
            'order_id' => $orderId,
            'quantity' => $quantity,
            'cost_micros' => $costMicros,
            'note' => trim($note),
            'ip' => $ip,
            'purchase_id' => $expectedPurchaseId,
            'history_reconciliation_id' => $historyReconciliationId,
            'purchase_version' => $expectedPurchaseVersion,
        ];
        $confirmed = DB::transaction(function () use ($id, $orderId, $quantity, $costMicros, $expectedPurchaseId, $historyReconciliationId, $expectedPurchaseVersion, $providerReference, $evidence): ?SupplierPurchase {
            $initial = SupplierFulfillment::query()->findOrFail($id);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            $fulfillment = $fulfillments->get($id);
            $purchase = $fulfillment?->current_purchase_id === null
                ? null
                : SupplierPurchase::query()->where('supplier_fulfillment_id', $id)->whereKey($fulfillment->current_purchase_id)->lockForUpdate()->first();
            if ($expectedPurchaseId !== null && $purchase?->id !== $expectedPurchaseId) {
                throw new InvalidOrderTransition('Purchase berubah sejak form dibuka. Muat ulang bukti.');
            }
            if ($purchase !== null && $suppliers->get($purchase->supplier_id)?->provider === SupplierProvider::MwApi->value) {
                return $this->confirmMwApiDebit($order, $fulfillment, $purchase, $suppliers, $catalog, $evidence, trim($providerReference ?? ''));
            }

            $evidence = $purchase?->evidence()->where('kind', SupplierPurchaseEvidence::KIND_DEBIT_CONFIRMED)->first();
            if ($historyReconciliationId !== null) {
                if ($purchase === null) {
                    throw new InvalidOrderTransition('Purchase tidak ditemukan.');
                }
                app(SupplierOrderHistoryReconciliationService::class)->assertCandidate(
                    $purchase, $historyReconciliationId, $orderId, $quantity, $costMicros, $expectedPurchaseVersion, $evidence !== null,
                );
            }
            if ($evidence === null) {
                return null;
            }
            if ($purchase->supplier_order_id !== $orderId || $purchase->observed_quantity !== $quantity
                || $purchase->actual_cost_micros !== $costMicros || $evidence->provider_reference !== $orderId) {
                throw new InvalidOrderTransition('Purchase ini sudah dikonfirmasi dengan bukti ekonomi berbeda.');
            }

            return $purchase;
        }, 5);
        if ($confirmed !== null) {
            return $confirmed;
        }

        $this->recoverOrderWithEvidence($id, $orderId, $evidence);

        $purchase = SupplierFulfillment::query()->findOrFail($id)->currentPurchase;
        $confirmed = $purchase?->evidence()->where('kind', SupplierPurchaseEvidence::KIND_DEBIT_CONFIRMED)->exists() === true;
        if (! $confirmed || $purchase->supplier_order_id !== $orderId || $purchase->observed_quantity !== $quantity || $purchase->actual_cost_micros !== $costMicros) {
            throw new InvalidOrderTransition('Data supplier tidak cocok dengan bukti debit yang dimasukkan. Hold tetap memerlukan pemeriksaan.');
        }

        return $purchase->fresh();
    }

    private function confirmMwApiDebit(Order $order, SupplierFulfillment $fulfillment, SupplierPurchase $purchase, Collection $suppliers, Collection $catalog, array $evidence, string $providerReference): SupplierPurchase
    {
        ['actor' => $actor, 'order_id' => $orderId, 'quantity' => $quantity, 'cost_micros' => $costMicros, 'note' => $note] = $evidence;
        if ($actor->role !== UserRole::Owner
            || User::query()->whereKey($actor->id)->where('role', UserRole::Owner->value)->doesntExist()) {
            throw new InvalidOrderTransition('Only the Owner may confirm MWAPI debit evidence.');
        }
        if ($evidence['purchase_id'] === null || $evidence['history_reconciliation_id'] !== null
            || (string) (int) $orderId !== $orderId || (int) $orderId < 1
            || $providerReference === '' || $providerReference === $orderId || mb_strlen($providerReference) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $providerReference) === 1) {
            throw new InvalidOrderTransition('Referensi kasus MWAPI yang terpisah dan nomor order yang valid wajib diisi.');
        }

        $source = 'owner_provider_case';
        $recorded = $purchase->evidence()->where('kind', SupplierPurchaseEvidence::KIND_DEBIT_CONFIRMED)->first();
        if ($recorded !== null) {
            if ($purchase->committed_at === null || $purchase->supplier_order_id !== $orderId
                || $purchase->observed_quantity !== $quantity || $purchase->actual_cost_micros !== $costMicros
                || $recorded->evidence_source !== $source || $recorded->provider_reference !== $providerReference
                || $recorded->actor_user_id !== $actor->id || $recorded->note !== $note) {
                throw new InvalidOrderTransition('Bukti debit MWAPI sudah direkam dengan data berbeda.');
            }

            return $purchase;
        }

        $this->assertActive($order);
        if (! in_array($fulfillment->state, ['review', 'delivered'], true)
            || ! in_array($purchase->state, ['ambiguous', 'review'], true)
            || $purchase->dispatched_at === null || $purchase->committed_at !== null || $purchase->lease_expires_at?->isFuture()
            || $purchase->quantity !== $quantity
            || ($purchase->supplier_order_id !== null && $purchase->supplier_order_id !== $orderId)
            || ($purchase->observed_quantity !== null && $purchase->observed_quantity !== $quantity)
            || ($purchase->actual_cost_micros !== null && $purchase->actual_cost_micros !== $costMicros)
            || $purchase->evidence()->where('kind', SupplierPurchaseEvidence::KIND_NO_DEBIT)->exists()
            || SupplierPurchase::query()->where('supplier_id', $purchase->supplier_id)->where('supplier_order_id', $orderId)->whereKeyNot($purchase->id)->exists()) {
            throw new InvalidOrderTransition('Bukti debit MWAPI tidak cocok dengan purchase yang belum terselesaikan.');
        }

        $supplier = $suppliers->get($purchase->supplier_id);
        if (($supplier->balance_micros ?? 0) < PHP_INT_MIN + $costMicros) {
            throw new InvalidOrderTransition('MWAPI debit exceeds the wallet projection range.');
        }
        $overBudget = SupplierMoney::costIdr($costMicros, $purchase->exchange_rate_idr) > $fulfillment->maximum_cost_idr;
        $purchase->forceFill([
            'supplier_order_id' => $orderId,
            'observed_quantity' => $quantity,
            'actual_cost_micros' => $costMicros,
            'state' => 'settled',
            'claim_token' => null,
            'lease_expires_at' => null,
            'next_attempt_at' => null,
            'last_error' => match (true) {
                $overBudget => 'cost_mismatch',
                $fulfillment->state !== 'delivered' => 'delivery_unavailable',
                default => null,
            },
        ]);
        $this->commitDebit($fulfillment, $purchase, $suppliers, $catalog);
        $purchase->save();
        $purchase->evidence()->create([
            'actor_user_id' => $actor->id,
            'kind' => SupplierPurchaseEvidence::KIND_DEBIT_CONFIRMED,
            'evidence_source' => $source,
            'provider_reference' => $providerReference,
            'note' => $note,
            'observed_at' => now(),
        ]);
        $this->audit->log('supplier_purchase.debit_confirmed', $purchase, null, [
            'supplier_order_id' => $orderId,
            'quantity' => $quantity,
            'cost_micros' => $costMicros,
            'currency' => $supplier->currency,
            'evidence_source' => $source,
            'evidence_reference' => $providerReference,
        ], $actor, $evidence['ip']);
        $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());

        return $purchase;
    }

    private function recoverOrderWithEvidence(int $id, string $orderId, ?array $debitEvidence = null): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidOrderTransition('Recovery transport cannot run inside a transaction.');
        }
        if (preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $orderId) !== 1) {
            throw new InvalidOrderTransition('Invalid order identity.');
        }
        $request = DB::transaction(function () use ($id, $debitEvidence): array {
            $initial = SupplierFulfillment::findOrFail($id);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            $f = $fulfillments->get($id);
            $this->assertActive($order);
            $purchase = SupplierPurchase::findOrFail($f->current_purchase_id);
            $supplier = $suppliers->get($purchase->supplier_id);
            if ($supplier->provider === SupplierProvider::MwApi->value) {
                throw new InvalidOrderTransition('MWAPI Reseller does not provide exact-order recovery.');
            }
            if (($debitEvidence['purchase_id'] ?? null) !== null && $purchase->id !== $debitEvidence['purchase_id']) {
                throw new InvalidOrderTransition('Purchase berubah sejak form dibuka. Muat ulang bukti.');
            }
            if ($purchase->lease_expires_at?->isFuture() || ! in_array($purchase->state, ['ambiguous', 'review', 'awaiting_delivery'], true)) {
                throw new InvalidOrderTransition('This purchase is not eligible for recovery.');
            }
            if ($debitEvidence !== null && ($purchase->state === 'awaiting_delivery' || $purchase->supplier_order_id !== null)) {
                throw new InvalidOrderTransition('Bukti debit hanya dapat dikonfirmasi untuk purchase ambigu tanpa order ID.');
            }
            if (($debitEvidence['history_reconciliation_id'] ?? null) !== null) {
                app(SupplierOrderHistoryReconciliationService::class)->assertCandidate(
                    $purchase, $debitEvidence['history_reconciliation_id'], $debitEvidence['order_id'],
                    $debitEvidence['quantity'], $debitEvidence['cost_micros'], $debitEvidence['purchase_version'],
                );
            }
            $token = (string) Str::uuid();
            $purchase->update(['claim_token' => $token, 'lease_expires_at' => now()->addMinutes(2)]);

            return [$purchase, $supplier, $token];
        }, 5);
        [$purchase, $supplier, $token] = $request;
        try {
            $result = $this->client->order($supplier, $orderId, $purchase->catalogItem->external_id, $purchase->reference);
        } catch (Throwable) {
            $result = new SupplierOrderResult('ambiguous', null, null, null, [], 'transport_unavailable');
        }
        // Uncorrelated recovery must carry complete matching economic metadata, not name/time heuristics.
        $requestedQuantity = $result->quantity;
        if (($purchase->supplier_order_id === null && ($result->orderId !== $orderId || $requestedQuantity !== $purchase->quantity || $result->costMicros === null)) || ($purchase->supplier_order_id !== null && $purchase->supplier_order_id !== $orderId)) {
            $result = new SupplierOrderResult('ambiguous', null, null, null, [], 'order_identity_mismatch');
        }
        if ($debitEvidence !== null
            && ($result->orderId !== $debitEvidence['order_id']
                || $requestedQuantity !== $debitEvidence['quantity']
                || $result->costMicros !== $debitEvidence['cost_micros'])) {
            $result = new SupplierOrderResult('ambiguous', null, null, null, [], 'operator_evidence_mismatch');
            $debitEvidence = null;
        }
        DB::transaction(fn () => $this->finalize($id, $purchase->id, $token, $result, true, $debitEvidence), 5);
    }

    /**
     * Owner attestation is recorded as such, never as provider-verified evidence.
     * Known orders, observed costs and live transport cannot be overridden here.
     */
    public function confirmOwnerNoDebit(int $id, User $actor, int $expectedPurchaseId): void
    {
        if ($actor->role !== UserRole::Owner) {
            throw new InvalidOrderTransition('Only the Owner may attest supplier economics.');
        }
        DB::transaction(function () use ($id, $actor, $expectedPurchaseId): void {
            $initial = SupplierFulfillment::query()->findOrFail($id);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments, $suppliers, $catalog] = $this->lockedOrderResources($order);
            $this->assertActive($order);
            $f = $fulfillments->get($id);
            $purchase = $f->currentPurchase;
            if ((int) $f->current_purchase_id !== $expectedPurchaseId
                || ! in_array($f->state, ['review', 'delivered'], true)) {
                throw new InvalidOrderTransition('Reload the invoice before resolving its reservation.');
            }
            if ($purchase !== null) {
                $manualOnly = $purchase->last_error === 'manual_delivery' && $purchase->dispatched_at === null;
                if ($purchase->committed_at !== null || $purchase->supplier_order_id !== null
                    || $purchase->actual_cost_micros !== null || $purchase->lease_expires_at?->isFuture()
                    || (! $manualOnly && ! in_array($purchase->state, ['ambiguous', 'review', 'rejected'], true))) {
                    throw new InvalidOrderTransition('Existing supplier evidence requires exact-order recovery.');
                }
                $existing = $purchase->evidence()->where('kind', SupplierPurchaseEvidence::KIND_NO_DEBIT)->first();
                if ($existing === null) {
                    $purchase->evidence()->create([
                        'actor_user_id' => $actor->id,
                        'kind' => SupplierPurchaseEvidence::KIND_NO_DEBIT,
                        'evidence_source' => 'owner_attestation',
                        'provider_reference' => $order->invoice_number,
                        'note' => 'Owner confirms the original purchase did not debit the supplier account.',
                        'observed_at' => now(),
                    ]);
                }
                if (! $manualOnly) {
                    $purchase->update(['state' => 'rejected', 'last_error' => 'owner_no_debit_confirmed', 'next_attempt_at' => null, 'claim_token' => null, 'lease_expires_at' => null]);
                }
            } elseif ($f->purchases()->exists()) {
                throw new InvalidOrderTransition('Historical purchases require review.');
            }
            if ($f->reserved_quantity === 0) {
                return;
            }
            $before = ['reserved_cost_micros' => $f->reserved_cost_micros, 'reserved_quantity' => $f->reserved_quantity];
            $this->unhold($f, $suppliers, $catalog);
            $this->audit->log('supplier_fulfillment.owner_no_debit_confirmed', $f, $before, [
                'reserved_cost_micros' => 0,
                'evidence_source' => $purchase === null ? 'not_dispatched' : 'owner_attestation',
                'invoice_number' => $order->invoice_number,
            ], $actor);
            $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());
        }, 5);
    }

    public function provideManualCredentials(int $id, array $credentials): void
    {
        DB::transaction(function () use ($id, $credentials): void {
            $initial = SupplierFulfillment::findOrFail($id);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            Payment::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            [$fulfillments] = $this->lockedOrderResources($order);
            $f = $fulfillments->get($id);
            if ($f->manual_takeover_at !== null) {
                throw new InvalidOrderTransition('Manual takeover already owns customer delivery.');
            }
            $lateManual = $order->payment_status === PaymentStatus::Paid && $f->state === 'cancelled'
                && ManualFulfillmentReview::query()->where('order_id', $order->id)->where('reason', ManualFulfillmentReview::REASON_LATE_PAYMENT)->where('state', ManualFulfillmentReview::STATE_PENDING)->exists();
            if ($lateManual) {
                $ledger = app(InventoryLedger::class);
                [$items, $movements, $products] = $ledger->orderInventoryState($order);
                if (! $ledger->hasSaleProof($items, $movements)) {
                    $allocator = app(ProductCredentialAllocator::class);
                    foreach ($items->where('manual_unlimited', true) as $item) {
                        $allocator->reallocateLateUnlimitedStock($item, $products->get($item->product_id));
                    }
                    $ledger->recordLatePaymentSales($order, $items, $products, $movements);
                    foreach ($items->where('manual_unlimited', false) as $item) {
                        $allocator->allocate($item, $products->get($item->product_id), $item->localQuantity());
                    }
                }
                $order->update(['order_status' => OrderStatus::Processing]);
            } else {
                $this->assertActive($order);
            }
            $quantity = $this->outstandingQuantity($f);
            if ((! $lateManual && $f->state !== 'review') || $quantity < 1 || count($credentials) !== $quantity || count(array_unique($credentials)) !== $quantity) {
                throw new InvalidOrderTransition('Complete matching manual delivery is required.');
            }
            foreach ($credentials as $secret) {
                if (! is_string($secret) || trim($secret) === '' || strlen($secret) > 16384) {
                    throw new InvalidOrderTransition('Invalid manual delivery.');
                }
            }
            $item = OrderItem::findOrFail($f->order_item_id);
            $candidates = array_map(
                fn (string $secret): ProductStockItem => new ProductStockItem(['product_id' => $item->product_id, 'secret' => $secret]),
                $credentials,
            );
            app(UniqueCredentialEmailPolicy::class)->assertCanAssign($item, $candidates);
            $purchase = $f->current_purchase_id ? SupplierPurchase::findOrFail($f->current_purchase_id) : null;
            if ($purchase?->lease_expires_at?->isFuture()) {
                throw new InvalidOrderTransition('A purchase is still in flight.');
            }
            if ($item->manual_unlimited && $f->reserved_quantity > 0
                && ($purchase === null || $this->rejectedPurchaseIsSafe($purchase))) {
                // Release only proven unused capacity, before creating the
                // manual delivery record. An ambiguous debit keeps its hold.
                $this->releaseProvenRejectedHold($f->id);
            }
            if ($purchase === null || $purchase->state === 'rejected' || ($quantity < $f->quantity && $purchase->committed_at !== null)) {
                $candidate = collect($f->sources_snapshot)->first(fn ($c) => $c['catalog_item_id'] === $f->reserved_catalog_item_id);
                $purchase = SupplierPurchase::create(['supplier_fulfillment_id' => $f->id, 'supplier_id' => $candidate['supplier_id'], 'supplier_catalog_item_id' => $candidate['catalog_item_id'], 'reference' => (string) Str::uuid(), 'quantity' => $quantity, 'expected_cost_micros' => 0, 'exchange_rate_idr' => $candidate['exchange_rate_idr'], 'state' => 'delivered', 'delivery_payload' => $credentials, 'last_error' => 'manual_delivery']);
                $f->update(['current_purchase_id' => $purchase->id]);
            }
            if ($purchase->committed_at !== null && $purchase->supplier_order_id !== null
                && $purchase->observed_quantity === $purchase->quantity && $purchase->actual_cost_micros !== null) {
                $purchase->update(['state' => 'settled', 'next_attempt_at' => null]);
            }
            // Manual replacement satisfies customer delivery, not unknown supplier debit. Preserve its hold and refund guard.
            $this->materialize($f, $purchase, $credentials);
            $this->finish($f, $order);
            $this->availability->refreshProducts($order->orderItems()->pluck('product_id')->all());
        }, 5);
    }

    private function assertActive(Order $order): void
    {
        if ($order->payment_status !== PaymentStatus::Paid || $this->refundUncertain($order)
            || ! in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true)) {
            throw new InvalidOrderTransition('Only active paid orders can be fulfilled.');
        }
    }

    /** Called under the Order and Payment locks by mutation paths. */
    public function isPendingPaidFulfillmentReview(Order $order, int $reviewId): bool
    {
        return ManualFulfillmentReview::query()->where('order_id', $order->id)->whereKey($reviewId)
            ->where('state', ManualFulfillmentReview::STATE_PENDING)
            ->whereIn('reason', ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE)
            ->whereHas('payment', fn ($payment) => $payment->where('status', PaymentStatus::Paid)
                ->whereNotNull('paid_at')->whereNull('manual_alternative_at'))->exists();
    }
}
