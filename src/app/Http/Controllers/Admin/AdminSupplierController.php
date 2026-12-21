<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TelegramOutboundEffectType;
use App\Enums\UserRole;
use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidOrderTransition;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupplierAdminRequest;
use App\Http\Requests\Admin\SupplierCurrencyRateRequest;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\ProductSupplierSource;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierCurrencyRate;
use App\Models\SupplierFulfillment;
use App\Models\SupplierPurchase;
use App\Models\TelegramOutboundEffect;
use App\Services\Admin\AdminProductWorkspaceData;
use App\Services\Admin\AdminSupplierDashboardData;
use App\Services\Admin\SupplierOperationConfirmation;
use App\Services\AuditLogger;
use App\Services\Suppliers\ProductSupplierManager;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierCurrencyRateManager;
use App\Services\Suppliers\SupplierExchangeRate;
use App\Services\Suppliers\SupplierFulfillmentService;
use App\Services\Suppliers\SupplierManager;
use App\Services\Suppliers\SupplierMoney;
use App\Services\Suppliers\SupplierOrderHistoryReconciliationService;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AdminSupplierController extends Controller
{
    public function currencyRates(SupplierCurrencyRateRequest $request, SupplierCurrencyRateManager $manager)
    {
        app(SupplierOperationConfirmation::class)->requireRecent($request);
        try {
            $changed = $manager->save($request->validated('rates'), $request->attributes->get('adminUser'), $request->ip());
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => 'Kurs berubah di tempat lain. Muat ulang sebelum menyimpan.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return $this->saved($changed === 0 ? 'Kurs mata uang tidak berubah.' : 'Kurs mata uang supplier disimpan dan kapasitas produk dihitung ulang.');
    }

    public function store(SupplierAdminRequest $request, SupplierManager $manager)
    {
        app(SupplierOperationConfirmation::class)->requireRecent($request);

        return $this->mutate(fn () => $manager->save(null, $request->validated(), $request->attributes->get('adminUser'), $request->ip()), 'Supplier dibuat. Sinkronkan sebelum mengaktifkan pemetaan.');
    }

    public function update(SupplierAdminRequest $request, Supplier $supplier, SupplierManager $manager)
    {
        if ($request->filled('api_key') || $request->input('provider') !== $supplier->provider) {
            app(SupplierOperationConfirmation::class)->requireRecent($request);
        }

        return $this->mutate(fn () => $manager->save($supplier, $request->validated(), $request->attributes->get('adminUser'), $request->ip()), 'Supplier diperbarui. Sinkronisasi ulang diperlukan.');
    }

    public function destroy(SupplierAdminRequest $request, Supplier $supplier, SupplierManager $manager)
    {
        try {
            $manager->delete($supplier, $request->integer('version'), $request->attributes->get('adminUser'), $request->ip());
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->validator->errors()->first(), 'errors' => $exception->errors()], 409);
            }

            return redirect()->route('admin.dashboard', ['tab' => 'suppliers'])->with('error', $exception->validator->errors()->first());
        }

        return $this->saved('Supplier dihapus. Koneksi dan API key tersimpan telah dihapus dari aplikasi.');
    }

    public function sync(SupplierAdminRequest $request, Supplier $supplier, SupplierCatalogSync $sync, AdminSupplierDashboardData $dashboard)
    {
        // This POST is only a CSRF-protected local action. Provider snapshot is GET-only.
        $applied = $sync->sync($supplier);

        return $this->saved($applied ? 'Katalog dan saldo disinkronkan.' : $dashboard->syncFailureMessage($supplier->refresh()));
    }

    public function forceSync(SupplierAdminRequest $request, Supplier $supplier, SupplierCatalogSync $sync, AdminSupplierDashboardData $dashboard, AuditLogger $audit)
    {
        $actor = $request->attributes->get('adminUser');
        abort_unless($actor?->role === UserRole::Owner, 403);

        $version = $request->integer('version');
        $audit->log('supplier.sync_forced', $supplier, null, ['version' => $version], $actor, $request->ip());
        $applied = $sync->sync($supplier, force: true, expectedVersion: $version);
        if ($applied) {
            return $this->saved('Katalog dan saldo disinkronkan.');
        }
        $supplier->refresh();
        if ($supplier->version !== $version && ! ($supplier->sync_token !== null && $supplier->sync_lease_expires_at?->isFuture())) {
            return $this->saved('Koneksi supplier berubah. Muat ulang halaman sebelum mencoba lagi.');
        }

        return $this->saved($dashboard->syncFailureMessage($supplier));
    }

    public function catalog(Request $request, Supplier $supplier)
    {
        $this->authorizeManager($request);
        $items = SupplierCatalogItem::query()->where('supplier_id', $supplier->id)->with(['sources.product'])->orderBy('id')->paginate(25);
        $products = Product::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'price_amount', 'is_active']);
        $currency = $supplier->currency;
        $rateIdr = (string) $supplier->exchange_rate_idr;
        $dollar = in_array($currency, ['USD', 'USDT'], true);
        // Only a non-dollar supplier cost needs the global dollar rate. This is
        // one query per page, never one per catalog item.
        $usdRateIdr = $dollar ? null : SupplierCurrencyRate::query()->whereKey('USD')->value('exchange_rate_idr');
        $conversion = [
            'dollar' => $dollar,
            'rate_idr' => $rateIdr,
            'rate_storable' => SupplierExchangeRate::isStorable($currency, $rateIdr),
            'usd_rate_idr' => $usdRateIdr,
            'usd_rate_storable' => $usdRateIdr !== null && SupplierExchangeRate::isStorable('USD', $usdRateIdr),
        ];
        $unitCosts = [];
        foreach ($items as $item) {
            $unitCosts[$item->id] = $this->unitCosts($item->unit_price_micros, $conversion);
        }
        $supplierData = $supplier->only(['id', 'name', 'provider', 'currency', 'exchange_rate_idr', 'version', 'synced_at']);
        $supplierData['usd_rate_idr'] = $usdRateIdr;

        return view('admin.suppliers.catalog', ['supplier' => $supplierData, 'items' => $items, 'products' => $products, 'unitCosts' => $unitCosts]);
    }

    /**
     * Display-only estimate of one supplier unit price in USD and rupiah.
     * Pure arithmetic: the caller resolves the currency and both rates once,
     * so rendering a page never queries the database per item.
     *
     * @param  array{dollar: bool, rate_idr: string, rate_storable: bool, usd_rate_idr: ?string, usd_rate_storable: bool}  $conversion
     * @return array{idr: ?int, usd_micros: ?int}
     */
    private function unitCosts(?int $unit, array $conversion): array
    {
        if ($unit === null) {
            return ['idr' => null, 'usd_micros' => null];
        }
        $usd = $conversion['dollar'] ? $unit : null;
        $idr = null;
        $usdRateIdr = $conversion['usd_rate_idr'];
        if ($conversion['rate_storable']) {
            try {
                $idr = SupplierMoney::costIdr($unit, $conversion['rate_idr']);
                if (! $conversion['dollar'] && $conversion['usd_rate_storable'] && $usdRateIdr !== null) {
                    $usd = SupplierMoney::usdMicrosFromIdr($idr, $usdRateIdr);
                }
            } catch (InvalidArgumentException) {
                $idr = null;
            }
        }

        return ['idr' => $idr, 'usd_micros' => $usd];
    }

    public function import(SupplierAdminRequest $request, SupplierCatalogItem $catalogItem, ProductSupplierManager $manager)
    {
        try {
            $product = $manager->import($catalogItem, $request->validated(), $request->attributes->get('adminUser'), $request->ip());
        } catch (ValidationException $exception) {
            return response()->json(['message' => 'Katalog berubah. Muat ulang sebelum mengimpor.', 'errors' => $exception->errors()], 409);
        }

        return $this->saved('Draft produk tersedia. Lengkapi detail sebelum dipublikasikan.', $product, 'detail');
    }

    public function map(SupplierAdminRequest $request, SupplierCatalogItem $catalogItem, ProductSupplierManager $manager)
    {
        $product = Product::query()->findOrFail($request->integer('product_id'));

        return $this->mutate(fn () => $manager->map($product, $catalogItem, $request->validated(), $request->attributes->get('adminUser'), $request->ip()), 'Pemetaan supplier disimpan.', $product);
    }

    public function move(SupplierAdminRequest $request, SupplierCatalogItem $catalogItem, ProductSupplierManager $manager)
    {
        $product = Product::query()->findOrFail($request->integer('product_id'));
        try {
            $manager->move($product, $catalogItem, $request->validated(), $request->attributes->get('adminUser'), $request->ip());
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Urutan berubah. Muat ulang lalu coba lagi.', 'errors' => $exception->errors()], 409);
            }

            return redirect()->route('admin.products.workspace', ['product' => $product, 'section' => 'supplier'])->withErrors($exception->errors())->with('status', 'Urutan tidak berubah. Muat ulang halaman lalu coba lagi.');
        }

        return $this->saved('Urutan supplier diperbarui.', $product);
    }

    public function detach(SupplierAdminRequest $request, SupplierCatalogItem $catalogItem, ProductSupplierManager $manager)
    {
        $product = Product::query()->findOrFail($request->integer('product_id'));
        try {
            $manager->detach($product, $catalogItem, $request->validated(), $request->attributes->get('adminUser'), $request->ip());
        } catch (ValidationException $exception) {
            return response()->json(['message' => 'Pemetaan berubah. Muat ulang sebelum melepas mapping.', 'errors' => $exception->errors()], 422);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }

            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return $this->saved('Mapping supplier dilepas. Stok lokal, harga, dan riwayat tetap tersimpan.', $product);
    }

    public function price(SupplierAdminRequest $request, Product $product, ProductSupplierManager $manager)
    {
        return $this->mutate(fn () => $manager->price($product, $request->validated(), $request->attributes->get('adminUser'), $request->ip()), 'Kebijakan harga supplier disimpan.', $product, 'price');
    }

    public function preview(SupplierAdminRequest $request, Product $product, ProductSupplierManager $manager)
    {
        $item = SupplierCatalogItem::query()->findOrFail($request->integer('catalog_item_id'));
        abort_unless(ProductSupplierSource::query()->where('product_id', $product->id)->where('supplier_catalog_item_id', $item->id)->exists(), 422);

        $input = $request->validated();
        $pricePreview = $manager->preview($product, $item, $input, max(1, min(10000, (int) ($input['quantity'] ?? 1))));
        if ($request->expectsJson()) {
            return response()->json($pricePreview);
        }

        $workspace = app(AdminProductWorkspaceData::class)->for($product, includeOptions: true);
        $workspace['policy'] = array_intersect_key($input, array_flip(['version', 'mode', 'markup_basis_points', 'profit_idr', 'minimum_profit_idr', 'rounding_idr']));
        $workspace['price_preview'] = $pricePreview;
        $workspace['preview_catalog_item_id'] = $item->id;
        $workspace['initial_section'] = 'price';

        return view('admin.products.workspace', compact('workspace'));
    }

    public function purchases(Request $request)
    {
        $this->authorizeManager($request);
        $invoice = is_string($request->query('invoice')) ? trim($request->query('invoice')) : '';
        abort_if(strlen($invoice) > 100, 422);
        if ($invoice !== '') {
            $request->session()->put('url.intended', route('admin.suppliers.purchases', ['invoice' => $invoice]));
        }
        $purchases = SupplierPurchase::query()->select(['id', 'supplier_fulfillment_id', 'supplier_id', 'reference', 'supplier_order_id', 'quantity', 'expected_cost_micros', 'actual_cost_micros', 'state', 'last_error', 'created_at', 'updated_at'])
            ->when($invoice !== '', fn ($q) => $q->whereHas('fulfillment.order', fn ($order) => $order->where('invoice_number', $invoice)))
            ->orderByDesc('id')->paginate(25)->withQueryString();
        $fulfillments = SupplierFulfillment::query()->with([
            'currentPurchase.supplier', 'currentPurchase.latestHistoryReconciliation',
            'reservedSupplier', 'manualHandoffs:id,supplier_fulfillment_id,quantity',
            'order' => fn ($query) => $query->select(['id', 'customer_id', 'invoice_number', 'order_status', 'payment_status', 'currency', 'telegram_receipt_sent_at', 'expires_at', 'created_at'])
                ->withExists(['manualFulfillmentReviews as supplier_refund_uncertain' => fn ($reviews) => $reviews->where('state', ManualFulfillmentReview::STATE_REFUND_UNCERTAIN)]),
            'order.customer:id,telegram_id',
            'orderItem:id,product_name,unit_price',
        ])
            ->select(['supplier_fulfillments.*'])
            ->when($invoice !== '',
                fn ($q) => $q->whereHas('order', fn ($order) => $order->where('invoice_number', $invoice)),
                fn ($q) => $q->where(fn ($query) => $query->whereNotIn('state', ['delivered', 'cancelled'])
                    ->orWhere('reserved_quantity', '>', 0)
                    ->orWhereHas('purchases', fn ($purchases) => $purchases->whereNotIn('state', ['delivered', 'settled', 'rejected', 'cancelled']))))
            ->orderByDesc('id')->paginate(25, ['*'], 'fulfillments_page')->withQueryString();
        $allocated = ProductStockItem::query()
            ->whereIn('order_item_id', $fulfillments->pluck('order_item_id'))
            ->whereHas('supplierPurchase', fn ($q) => $q->whereNull('warranty_claim_id'))
            ->selectRaw('order_item_id, count(*) as quantity')->groupBy('order_item_id')->pluck('quantity', 'order_item_id');
        foreach ($fulfillments as $fulfillment) {
            $fulfillment->remaining_quantity = max(0, $fulfillment->quantity - $fulfillment->refunded_quantity
                - (int) $fulfillment->manualHandoffs->sum('quantity') - (int) ($allocated[$fulfillment->order_item_id] ?? 0));
            $fulfillment->unpaid_reservation = $fulfillment->isUnpaidReservation();
        }
        $takeoverIds = $fulfillments->filter(fn ($fulfillment) => $fulfillment->manual_takeover_at !== null)->pluck('id');
        $takeoverEffects = $takeoverIds->isEmpty() ? collect() : TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectType::SupplierManualTakeoverNotice->value)
            ->where('source_type', SupplierFulfillment::class)
            ->whereIn('source_id', $takeoverIds->map(fn ($id) => (string) $id))
            ->orderByDesc('sequence')->get()->unique('source_id')->keyBy('source_id');
        $manualReviews = ManualFulfillmentReview::query()
            ->whereHas('order.orderItems', fn ($items) => $items->where('manual_unlimited', true))
            ->whereHas('payment', fn ($payment) => $payment->where('status', 'paid'))
            ->whereHas('order', fn ($order) => $order->where('payment_status', 'paid')
                ->when($invoice !== '', fn ($query) => $query->where('invoice_number', $invoice)))
            ->when($invoice === '', fn ($query) => $query->where(fn ($pending) => $pending->open()
                ->orWhere(fn ($ready) => $ready->where('state', ManualFulfillmentReview::STATE_FULFILLED)
                    ->whereHas('order', fn ($order) => $order->whereNull('telegram_receipt_sent_at')))))
            ->with('order:id,invoice_number,order_status,payment_status,telegram_receipt_sent_at')
            ->latest()->paginate(25, ['*'], 'manual_page')->withQueryString();
        $manualReceiptEffects = TelegramOutboundEffect::query()
            ->where('source_type', Order::class)
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)
            ->whereIn('source_id', $manualReviews->pluck('order_id'))
            ->orderByDesc('sequence')->orderByDesc('created_at')->groupLimit(1, 'source_id')->get()->keyBy('source_id');

        return view('admin.suppliers.purchases', compact('purchases', 'fulfillments', 'invoice', 'manualReviews', 'manualReceiptEffects', 'takeoverEffects'));
    }

    public function operate(SupplierAdminRequest $request, SupplierFulfillment $fulfillment, SupplierFulfillmentService $service, SupplierOrderHistoryReconciliationService $history)
    {
        app(SupplierOperationConfirmation::class)->requireRecent($request);
        try {
            match ($request->input('action')) {
                'recover' => $service->recoverOrder((int) $fulfillment->id, $request->string('supplier_order_id')->toString()),
                'manual' => $service->provideManualCredentials((int) $fulfillment->id, array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $request->string('credentials')->toString())), fn (string $value): bool => $value !== ''))),
                'no_debit' => $service->confirmNoDebit(
                    (int) $fulfillment->id,
                    $request->attributes->get('adminUser'),
                    $request->string('proof_reference')->toString(),
                    $request->string('proof_note')->toString(),
                    $request->ip(),
                    $request->string('proof_source')->toString(),
                    $request->filled('history_reconciliation_id') ? $request->integer('history_reconciliation_id') : null,
                    $request->integer('purchase_id'),
                ),
                'debit_confirmed' => $service->confirmDebit(
                    (int) $fulfillment->id,
                    $request->attributes->get('adminUser'),
                    $request->string('supplier_order_id')->toString(),
                    $request->integer('debit_quantity'),
                    $request->integer('debit_cost_micros'),
                    $request->string('proof_note')->toString(),
                    $request->ip(),
                    $request->integer('purchase_id'),
                    providerReference: $request->filled('proof_reference') ? $request->string('proof_reference')->toString() : null,
                ),
                'history' => $history->reconcile(
                    (int) $fulfillment->id,
                    $request->attributes->get('adminUser'),
                    $request->string('history_timezone')->toString(),
                    $request->ip(),
                    $request->integer('purchase_id'),
                    $request->filled('purchase_version') ? $request->string('purchase_version')->toString() : null,
                ),
                'history_confirm' => $history->confirmCandidate(
                    (int) $fulfillment->id,
                    $request->attributes->get('adminUser'),
                    $request->integer('history_reconciliation_id'),
                    $request->string('supplier_order_id')->toString(),
                    $request->string('proof_note')->toString(),
                    $request->ip(),
                    $request->integer('purchase_id'),
                    $request->string('purchase_version')->toString(),
                ),
            };
        } catch (InvalidOrderTransition|InsufficientStock|\DomainException|InvalidArgumentException|ValidationException $exception) {
            // Operational errors may contain delivery data: never echo them.
            return response()->json(['message' => 'Tindakan tidak aman untuk status fulfillment saat ini.'], 409);
        }

        return redirect()->route('admin.suppliers.purchases')->with('status', 'Tindakan supplier diproses. Periksa status dan bukti sebelum tindakan berikutnya.');
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless($request->attributes->get('adminUser')?->role?->canManageStoreOperations() === true, 403);
    }

    private function mutate(callable $mutation, string $message, ?Product $product = null, string $section = 'supplier')
    {
        try {
            $mutation();
        } catch (ValidationException $exception) {
            $conflict = array_key_exists('version', $exception->errors()) || array_key_exists('connection', $exception->errors());

            if (array_key_exists('api_key', $exception->errors())) {
                return response()->json(['message' => $exception->validator->errors()->first('api_key'), 'errors' => $exception->errors()], 422);
            }

            return response()->json(['message' => $conflict ? 'Konfigurasi berubah atau komitmen supplier masih aktif. Muat ulang.' : 'Pemetaan atau kebijakan tidak valid.', 'errors' => $exception->errors()], $conflict ? 409 : 422);
        }

        return $this->saved($message, $product, $section);
    }

    private function saved(string $message, ?Product $product = null, string $section = 'supplier')
    {
        $url = $product === null ? route('admin.dashboard', ['tab' => 'suppliers']) : route('admin.products.workspace', ['product' => $product, 'section' => $section]);
        if (request()->expectsJson()) {
            // The dashboard supplier form follows redirect_url with a full navigation, so the
            // confirmation survives only as a session flash. Workspace mutations render the
            // JSON message inline and must not leave a flash behind for the next page load.
            if ($product === null) {
                request()->session()->flash('status', $message);
            }

            return response()->json(['message' => $message, 'redirect_url' => $url] + ($product === null ? [] : ['workspace' => app(AdminProductWorkspaceData::class)->for($product)]))->header('Cache-Control', 'no-store, private');
        }

        return redirect()->to($url)->with('status', $message);
    }
}
