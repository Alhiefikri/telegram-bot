<?php

namespace Tests\Feature;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StoreBalanceEntryKind;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Jobs\ProcessSupplierFulfillment;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerBalanceAccount;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\ProductSupplierSource;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierFulfillment;
use App\Models\SupplierPricePolicy;
use App\Models\SupplierPurchase;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\Credentials\CredentialDeliveryEligibility;
use App\Services\CustomerApi\CustomerApiCredentials;
use App\Services\CustomerApi\CustomerApiOrderCheckout;
use App\Services\CustomerApi\CustomerApiOrderRequest;
use App\Services\CustomerApi\CustomerApiOrders;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\Suppliers\SupplierAvailability;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierFulfillmentService;
use App\Services\Suppliers\SupplierManualTakeover;
use App\Services\Suppliers\SupplierManualTakeoverNotice;
use App\Services\Suppliers\SupplierMoney;
use App\Services\Suppliers\SupplierPricing;
use App\Services\Telegram\ReceiptDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectLedgerProtocol;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NonTransactionalDatabaseTestCase as TestCase;

class SupplierFulfillmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_unique_email_supplier_delivery_is_held_and_manual_submission_rejects_the_same_email(): void
    {
        [$product, $supplier, , $cart] = $this->fixture();
        $product->update(['unique_credential_email' => true]);
        $history = Order::factory()->create(['customer_id' => $cart->customer_id, 'payment_status' => PaymentStatus::Paid, 'order_status' => OrderStatus::Completed]);
        $historicalItem = OrderItem::factory()->create(['order_id' => $history->id, 'product_id' => $product->id, 'quantity' => 1]);
        ProductStockItem::create(['product_id' => $product->id, 'order_item_id' => $historicalItem->id, 'secret' => 'repeat@example.test|old-password']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response(['status' => 'delivered', 'orderId' => 'unique-supplier', 'quantity' => 1, 'total_cost' => '1', 'deliveredKeys' => ['REPEAT@example.test|changed-password']]));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);

        $this->assertSame('review', $f->fresh()->state);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(0, $order->orderItems()->sole()->stockItems()->count());
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        try {
            $service->provideManualCredentials($f->id, ['repeat@example.test|manual-password']);
            $this->fail('Duplicate manual supplier email was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('credentials', $exception->errors());
        }
        $this->assertSame(0, $order->orderItems()->sole()->stockItems()->count());
        $service->provideManualCredentials($f->id, ['fresh@example.test|fresh-password']);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame('fresh@example.test|fresh-password', $order->orderItems()->sole()->stockItems()->sole()->secret);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
    }

    public static function uniqueMixedSupplierEmails(): array
    {
        return ['fresh supplier account' => [false], 'duplicate supplier account' => [true]];
    }

    #[DataProvider('uniqueMixedSupplierEmails')]
    public function test_mixed_unique_order_finishes_only_after_both_local_and_supplier_accounts_are_ready(bool $duplicate): void
    {
        [$product, , , $cart] = $this->fixture(local: 1, quantity: 2);
        $product->update(['unique_credential_email' => true]);
        $history = Order::factory()->create(['customer_id' => $cart->customer_id, 'payment_status' => PaymentStatus::Paid, 'order_status' => OrderStatus::Completed]);
        $historicalItem = OrderItem::factory()->create(['order_id' => $history->id, 'product_id' => $product->id, 'quantity' => 1]);
        ProductStockItem::create(['product_id' => $product->id, 'order_item_id' => $historicalItem->id, 'secret' => 'repeat@example.test|old-password']);
        $available = ProductStockItem::create(['product_id' => $product->id, 'secret' => 'repeat@example.test|changed-password']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $item = $order->orderItems()->sole();
        $this->assertSame(1, $item->deferred_local_quantity);
        $this->assertSame(1, $item->supplier_quantity);
        $email = $duplicate ? 'repeat@example.test' : 'supplier@example.test';
        Http::fake(fn () => Http::response(['status' => 'delivered', 'orderId' => 'mixed-unique-supplier', 'quantity' => 1, 'total_cost' => '1', 'deliveredKeys' => [$email.'|supplier-password']]));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $resolved = app(ManualFulfillmentResolutionService::class)->provideLocalCredentials(
            $review, $owner, [$item->id => ['local-fresh@example.test|local-password']], 'Complete missing local account.',
        );
        if ($duplicate) {
            $this->assertSame('supplier_fulfillment', $resolved->reason);
            $this->assertSame('pending', $resolved->state);
            $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
            app(SupplierFulfillmentService::class)->provideManualCredentials($f->id, ['supplier-fresh@example.test|supplier-password']);
        }
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        $this->assertSame(2, $item->stockItems()->whereNull('retired_at')->count());
        $this->assertNull($available->fresh()->order_item_id);
        $this->assertSame(1, $product->fresh()->stock);
        $this->assertSame(0, $product->fresh()->reserved_stock);
    }

    public function test_invoice_recovery_delivers_manual_accounts_once_without_releasing_an_undispatched_hold(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $sku->update(['orderable' => false]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->assertSame('source_unavailable', $f->fresh()->last_error);
        $this->assertSame(0, SupplierPurchase::count());
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $url = route('admin.suppliers.resolve-invoice', $f);
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post($url, ['action' => 'send_accounts', 'purchase_id' => 0, 'confirmed' => 1, 'credentials' => 'manual-account@example.test | private-password'])
            ->assertRedirect(route('admin.suppliers.purchases', ['invoice' => $order->invoice_number]));
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame('manual-account@example.test | private-password', ProductStockItem::sole()->secret);
        $this->assertSame('fulfilled', ManualFulfillmentReview::sole()->state);
        $this->post($url, ['action' => 'send_accounts', 'purchase_id' => 0, 'confirmed' => 1, 'credentials' => 'duplicate-account'])->assertSessionHasErrors('recovery');
        $this->assertSame(1, ProductStockItem::count());
        $this->assertStringNotContainsString('private-password', json_encode(session()->all()));
        $this->assertStringNotContainsString('private-password', AuditLog::query()->get()->toJson());
        $this->get(route('admin.suppliers.purchases', ['invoice' => $order->invoice_number]))->assertOk()
            ->assertViewHas('fulfillments', fn ($rows) => $rows->count() === 1 && $rows->first()->id === $f->id)
            ->assertDontSee('private-password');
        config()->set('services.telegram.token', 'test-token');
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 912345]]));
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        $group = TelegramOutboundEffectService::receiptEffectGroupKey($order->id);
        while ($effect = $ledger->nextReceiptEffect($group)) {
            $pipeline->deliver($effect, dispatchNext: false);
        }
        $this->assertNotNull($order->fresh()->telegram_receipt_sent_at);
        Http::assertSent(fn ($request) => str_contains($request->body(), 'manual-account@example.test'));
        $sentCount = $this->deliveryRequestCount();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $this->assertSame($sentCount, $this->deliveryRequestCount());
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        app(SupplierFulfillmentService::class)->confirmOwnerNoDebit($f->id, $owner, SupplierPurchase::sole()->id);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame('delivered', $f->fresh()->state);
        $this->assertNotNull($order->fresh()->telegram_receipt_sent_at);
    }

    public function test_invoice_recovery_records_external_handoff_and_separately_releases_only_its_undispatched_reservation(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $sku->update(['orderable' => false]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))->withSession(['auth.password_confirmed_at' => time()]);
        $url = route('admin.suppliers.resolve-invoice', $f);
        $this->post($url, ['action' => 'handed_off', 'purchase_id' => 0, 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(1, $f->manualHandoffs()->sum('quantity'));
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        Http::fake(fn () => Http::response([], 503));
        $this->post($url, ['action' => 'not_debited', 'purchase_id' => 0, 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(10_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(0, SupplierPurchase::count());
        $this->assertSame(0, ProductStockItem::count());
        $this->assertNull($order->fresh()->telegram_receipt_sent_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'supplier_fulfillment.owner_no_debit_confirmed']);
        $this->assertSame(1, $supplier->fresh()->sync_failures);
        $this->assertNull($supplier->fresh()->balance_observed_at);
    }

    public function test_owner_no_debit_attestation_preserves_manual_delivery_and_replays_without_a_second_release(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response([], 500));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $purchase = SupplierPurchase::sole();
        $this->assertSame('ambiguous', $purchase->state);
        $service->provideManualCredentials($f->id, ['owner-replacement']);
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $service->confirmOwnerNoDebit($f->id, $owner, $purchase->id);
        $service->confirmOwnerNoDebit($f->id, $owner, $purchase->id);
        $this->assertSame('rejected', $purchase->fresh()->state);
        $this->assertSame('owner_attestation', $purchase->evidence()->sole()->evidence_source);
        $this->assertSame($owner->id, $purchase->evidence()->sole()->actor_user_id);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(10_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame('delivered', $f->fresh()->state);
        $this->assertSame('owner-replacement', ProductStockItem::sole()->secret);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(1, AuditLog::where('action', 'supplier_fulfillment.owner_no_debit_confirmed')->count());
    }

    public function test_invoice_recovery_rejects_stale_purchase_and_existing_debit_evidence_without_leaking_credentials(): void
    {
        [, $supplier, , $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response([], 500));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $purchase = SupplierPurchase::sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $url = route('admin.suppliers.resolve-invoice', $f);
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post($url, ['action' => 'not_debited', 'purchase_id' => $purchase->id + 1, 'confirmed' => 1])->assertSessionHasErrors('recovery');
        foreach ([
            ['supplier_order_id' => 'known-supplier-order'],
            ['actual_cost_micros' => 1_000_000],
            ['lease_expires_at' => now()->addMinute()],
        ] as $conflict) {
            $purchase->forceFill(['supplier_order_id' => null, 'actual_cost_micros' => null, 'lease_expires_at' => null])->forceFill($conflict)->save();
            $this->post($url, ['action' => 'not_debited', 'purchase_id' => $purchase->id, 'confirmed' => 1])->assertSessionHasErrors('recovery');
            $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
            $this->assertSame(0, $purchase->evidence()->count());
        }
        $this->post($url, ['action' => 'send_accounts', 'purchase_id' => $purchase->id, 'confirmed' => 1, 'credentials' => 'private-rejected-account'])->assertSessionHasErrors('recovery');
        $this->assertSame(0, ProductStockItem::count());
        $this->assertStringNotContainsString('private-rejected-account', json_encode(session()->all()));
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
    }

    public function test_invoice_recovery_requires_owner_attestation_confirmation_and_recent_password(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $sku->update(['orderable' => false]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $url = route('admin.suppliers.resolve-invoice', $f);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->withSession(['auth.password_confirmed_at' => time()])
            ->post($url, ['action' => 'not_debited', 'purchase_id' => 0, 'confirmed' => 1])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))->withSession(['auth.password_confirmed_at' => time()])
            ->post($url, ['action' => 'not_debited', 'purchase_id' => 0])->assertSessionHasErrors('recovery');
        $this->withSession(['auth.password_confirmed_at' => time() - 901])
            ->post($url, ['action' => 'send_accounts', 'purchase_id' => 0, 'confirmed' => 1, 'credentials' => 'expired-password-private-account'])
            ->assertRedirect(route('password.confirm'));
        $this->assertStringNotContainsString('expired-password-private-account', json_encode(session()->all()));
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, ProductStockItem::count());
        Http::assertNothingSent();
    }

    public function test_invoice_recovery_shows_owner_actions_and_rejects_admin_force_sync(): void
    {
        [, , $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $sku->update(['orderable' => false]);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($fulfillment->id);
        $invoiceUrl = route('admin.suppliers.purchases', ['invoice' => $order->invoice_number]);
        $actionUrl = route('admin.suppliers.resolve-invoice', $fulfillment);

        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get($invoiceUrl)
            ->assertOk()
            ->assertSee('Periksa, beli & kirim', false)
            ->assertSee('Paksa sinkron supplier ini')
            ->assertSee('Saya tangani sendiri')
            ->assertSee('Kirim akun lewat bot');

        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post($actionUrl, [
                'action' => 'force_sync',
                'purchase_id' => 0,
                'supplier_version' => $fulfillment->reservedSupplier->version,
            ])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_owner_takeover_releases_undispatched_hold_even_when_sync_fails(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $sku->update(['orderable' => false]);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($fulfillment->id);
        Http::fake(fn () => Http::response([], 503));

        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.suppliers.resolve-invoice', $fulfillment), [
                'action' => 'take_over', 'purchase_id' => 0, 'confirmed' => 1,
            ])->assertSessionHasNoErrors()->assertSessionHas('supplier_sync_warning');
        $this->assertNotNull($fulfillment->fresh()->manual_takeover_at);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, ProductStockItem::count());
    }

    public function test_api_replay_and_lost_queue_recovery_preserve_an_unknown_supplier_purchase(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone', local: 1, quantity: 2);
        ProductStockItem::create(['product_id' => $product->id, 'secret' => 'local-owned-account']);
        $customer = $cart->customer;
        app(StoreBalanceLedger::class)->creditTopUp($customer, 15_000, 'api-supplier-funding', 'api-supplier-funding');
        $credentials = app(CustomerApiCredentials::class);
        $principal = $credentials->authenticate('Bearer '.$credentials->generate($customer)->takeSecret());
        $http = Request::create('/api/v1/orders', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'product_id' => (string) $product->id, 'quantity' => 2,
            'preference' => 'idr_only', 'expected_totals' => ['IDR' => '10000'],
        ], JSON_THROW_ON_ERROR));
        $http->headers->set('Idempotency-Key', 'api-supplier-unknown');
        $request = CustomerApiOrderRequest::fromRequest($http);
        $checkout = app(CustomerApiOrderCheckout::class);
        $order = $checkout->place($principal, $request)->order;
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $this->assertSame('pending', $fulfillment->state);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertDatabaseCount('manual_fulfillment_reviews', 0);
        Http::assertNothingSent();
        $reads = app(CustomerApiOrders::class);
        $pending = $reads->detail($principal, $order->id)['data'];
        $this->assertSame(1, $pending['fulfillment']['allocated_units']);
        $this->assertSame(0, $pending['fulfillment']['released_units']);
        $this->assertSame([], $reads->delivery($principal, $order->id)['data']['units']);

        // Drop all wakeups, then rediscover the committed obligation.
        Queue::fake();
        $service = app(SupplierFulfillmentService::class);
        $service->recover();
        Queue::assertPushed(ProcessSupplierFulfillment::class);
        Http::fake(function () {
            $this->assertSame(0, DB::transactionLevel(), 'Supplier IO must be outside financial locks.');

            return Http::response(['message' => 'unknown purchase outcome'], 500);
        });
        $service->process($fulfillment->id);
        $service->recover();
        $service->process($fulfillment->id);
        $replay = $checkout->place($principal, $request);

        $this->assertTrue($replay->replayed);
        $this->assertSame($order->id, $replay->order->id);
        Http::assertSentCount(1);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, DB::table('store_balance_entries')->where('kind', 'purchase_debit')->count());
        $this->assertSame(5000, app(StoreBalanceLedger::class)->snapshot($customer)->balance());
        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame('ambiguous', SupplierPurchase::sole()->state);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame(1, ProductStockItem::count());
        $this->assertSame('review', $reads->detail($principal, $order->id)['data']['fulfillment']['state']);
        $this->assertSame([], $reads->delivery($principal, $order->id)['data']['units']);
        try {
            app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
            $this->fail('Unknown supplier purchase permitted a refund.');
        } catch (InvalidOrderTransition) {
            $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
            $this->assertSame(5000, app(StoreBalanceLedger::class)->snapshot($customer)->balance());
        }
        $service->provideManualCredentials($fulfillment->id, ['operator-replacement-account']);
        $delivery = $reads->delivery($principal, $order->id)['data'];
        $this->assertSame('ready', $delivery['state']);
        $this->assertSame(['local-owned-account', 'operator-replacement-account'], array_column($delivery['units'], 'text'));
        $this->assertSame($delivery, $reads->delivery($principal, $order->id)['data']);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(5000, app(StoreBalanceLedger::class)->snapshot($customer)->balance());
        Http::assertSentCount(1);
    }

    public function test_supplier_completion_without_materialized_receipt_is_recovered_without_reallocating(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $this->assertDatabaseCount('manual_fulfillment_reviews', 0);
        config()->set('services.telegram.token', 'test-token');
        $messageId = 900000;
        Http::fake(function ($request) use (&$messageId) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => ['message_id' => ++$messageId]]);
            }

            return Http::response([
                'status' => 'delivered',
                'orderId' => 'supplier-receipt-recovery',
                'quantity' => 1,
                'total_cost' => '1',
                'deliveredKeys' => ['original-supplier-credential'],
            ]);
        });

        $fulfillment = SupplierFulfillment::query()->where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($fulfillment->id);

        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertNull($order->fresh()->telegram_receipt_sent_at);
        $this->assertSame(0, $order->telegramOutboundEffects()
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)
            ->count());
        $this->assertSame(1, $fulfillment->purchases()->count());
        $this->assertSame(1, $fulfillment->orderItem->stockItems()->count());
        Http::assertSentCount(1);

        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();

        $receiptEffects = $order->telegramOutboundEffects()
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS);
        $this->assertNotNull($receiptEffects->first());
        $this->assertSame(
            TelegramOutboundEffectService::receiptEffectGroupKey((string) $order->getKey()),
            $receiptEffects->first()->effect_group_key,
        );
        $effectCountAfterRecovery = $receiptEffects->count();

        $groupKey = (string) $receiptEffects->first()->effect_group_key;
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        $effect = $ledger->nextReceiptEffect($groupKey);
        while ($effect !== null) {
            $pipeline->deliver($effect, dispatchNext: false);
            $effect = $ledger->nextReceiptEffect($groupKey, (int) $effect->sequence);
        }

        $this->assertNotNull($order->fresh()->telegram_receipt_sent_at);
        $this->assertSame(
            [TelegramOutboundEffectState::Sent],
            $receiptEffects->orderBy('sequence')->pluck('state')->unique()->values()->all(),
        );
        $containsCredential = function (mixed $value) use (&$containsCredential): bool {
            if (is_string($value)) {
                return str_contains($value, 'original-supplier-credential');
            }
            if (! is_array($value)) {
                return false;
            }
            foreach ($value as $nestedValue) {
                if ($containsCredential($nestedValue)) {
                    return true;
                }
            }

            return false;
        };
        $credentialSent = Http::recorded(fn ($request): bool => $containsCredential($request->data()));
        $this->assertNotEmpty($credentialSent);

        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();

        $this->assertSame($effectCountAfterRecovery, $receiptEffects->count());
        $this->assertSame(1, $fulfillment->purchases()->count());
        $this->assertSame(1, $fulfillment->orderItem->stockItems()->count());
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
    }

    public function test_local_first_mixed_order_remains_paid_processing_until_complete_private_delivery(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture(local: 1, quantity: 3);
        ProductStockItem::create(['product_id' => $product->id, 'secret' => 'local-owned-account']);
        $order = $this->checkout($cart);
        $item = $order->orderItems->sole();
        $this->assertSame(1, $item->localQuantity());
        $this->assertSame(2, $item->supplier_quantity);
        $this->assertSame(1, $product->fresh()->reserved_stock);
        $this->assertSame(2_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(2, $sku->fresh()->reserved_quantity);
        Http::assertNothingSent();
        $paid = app(OrderLifecycle::class)->applyManualCompletion($order);
        $this->assertSame(OrderStatus::Processing, $paid->order->order_status);
        $this->assertSame(PaymentStatus::Paid, $paid->order->payment_status);
        $this->assertFalse($paid->receiptEligible);
        $replayedApproval = app(OrderLifecycle::class)->applyManualCompletion($order);
        $this->assertFalse($replayedApproval->newlyApplied);
        $this->assertFalse($replayedApproval->receiptEligible);
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($paid->order, $order->customer));
        $this->assertNull(app(TelegramOutboundEffectService::class)->recordReceipt($paid->order));
        $this->assertSame(-3, InventoryMovement::where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->sole()->quantity);
        Http::fake(fn () => Http::response(['status' => 'delivered', 'orderId' => 'supplier-order-1', 'quantity' => 2, 'total_cost' => '2', 'deliveredKeys' => ['external-a', 'external-b']]));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        app(SupplierFulfillmentService::class)->process($f->id);
        Http::assertSentCount(1);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame(0, $product->fresh()->reserved_stock);
        $this->assertSame(3, $item->stockItems()->count());
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(8_000_000, $supplier->fresh()->balance_micros);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh(), $order->customer));
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh(), Customer::factory()->create()));
        $this->assertStringNotContainsString('external-a', DB::table('product_stock_items')->whereNotNull('supplier_purchase_id')->first()->secret);
        $this->assertArrayNotHasKey('sources_snapshot', $f->fresh()->toArray());
        $this->assertArrayNotHasKey('supplier_quantity', $item->toArray());
        $publicOrder = $order->fresh()->load([
            'orderItems.product.supplierSources.catalogItem.supplier',
            'orderItems.product.supplierPricePolicy',
            'orderItems.supplierFulfillment.purchases.supplier',
            'orderItems.stockItems.supplierPurchase.supplier',
        ])->toJson();
        foreach (['Private connection', 'fixture-secret', 'supplier_purchase_id', 'supplier_unit_index', 'expected_cost_micros', 'external-a'] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $publicOrder);
        }
        app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
        $this->assertSame(0, ProductStockItem::where('product_id', $product->id)->whereNull('retired_at')->count());
        $this->assertSame(0, $product->fresh()->localAvailableStock());
    }

    public function test_non_idempotent_ambiguous_purchase_is_never_retried_and_refund_cannot_release_hold(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response(['message' => 'private provider failure'], 500));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        app(SupplierFulfillmentService::class)->recover();
        Http::assertSentCount(1);
        $this->assertSame('review', $f->fresh()->state);
        $this->assertSame('ambiguous', SupplierPurchase::sole()->state);
        try {
            app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
            $this->fail('Unknown supplier debit must block refund.');
        } catch (InvalidOrderTransition) {
            $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
            $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
            $this->assertSame(1, $sku->fresh()->reserved_quantity);
        }
    }

    public function test_partial_delivery_is_encrypted_review_evidence_not_complete_or_repurchase(): void
    {
        [, $supplier, , $cart] = $this->fixture(quantity: 2);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response(['status' => 'delivered', 'orderId' => 'partial-order', 'quantity' => 2, 'total_cost' => '2', 'deliveredKeys' => ['partial-private-key']]));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        app(SupplierFulfillmentService::class)->process($f->id);
        Http::assertSentCount(1);
        $this->assertSame('review', $f->fresh()->state);
        $this->assertSame(['partial-private-key'], SupplierPurchase::sole()->delivery_payload);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(8_000_000, $supplier->fresh()->balance_micros);
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
    }

    public function test_slow_toolorax_bulk_purchase_allocates_all_units_without_buying_twice(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(quantity: 5, provider: 'toolorax');
        $sku->update(['external_id' => '4']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $credentials = ['gemini-one', 'gemini-two', 'gemini-three', 'gemini-four', 'gemini-five'];
        $posts = 0;
        Http::fake(function ($request, $options) use (&$posts, $credentials) {
            if ($request->method() === 'POST') {
                $posts++;
                // Model a supplier that commits first and answers after 20 seconds.
                if ($options['timeout'] < 20) {
                    throw new ConnectionException('Supplier response exceeded the client deadline after debit.');
                }

                return Http::response(['ok' => true, 'order_code' => 'slow-bulk-order']);
            }

            return Http::response(['ok' => true, 'order' => [
                'order_code' => 'slow-bulk-order', 'product_id' => 4, 'quantity' => 5,
                'status' => 'fulfilled', 'total' => '5', 'delivered_keys' => $credentials,
            ]]);
        });
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);

        $this->assertSame($credentials, ProductStockItem::orderBy('supplier_unit_index')->pluck('secret')->all());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        $service->process($fulfillment->id);
        $this->assertSame(1, $posts);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(5_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame($credentials, ProductStockItem::orderBy('supplier_unit_index')->pluck('secret')->all());
        config()->set('services.telegram.token', 'test-token');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 912345]]));
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        $group = TelegramOutboundEffectService::receiptEffectGroupKey($order->id);
        while ($effect = $ledger->nextReceiptEffect($group)) {
            $pipeline->deliver($effect, dispatchNext: false);
        }
        $this->assertNotNull($order->fresh()->telegram_receipt_sent_at);
        foreach ($credentials as $credential) {
            Http::assertSent(fn ($request) => str_contains($request->body(), $credential));
        }
        $sentCount = $this->deliveryRequestCount();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $this->assertSame($sentCount, $this->deliveryRequestCount());
    }

    public static function bulkSuppliers(): array
    {
        return array_map(static fn (string $provider): array => [$provider], [
            'prodseller', 'csxstore', 'arrs', 'warzone', 'aivault', 'nystore', 'toolorax', 'canboso', 'nastele', 'miraiapi',
        ]);
    }

    #[DataProvider('bulkSuppliers')]
    public function test_slow_ten_unit_purchase_completes_once_for_each_supplier(string $provider): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture(quantity: 10, provider: $provider);
        $sku->update(['external_id' => $provider === 'toolorax' ? '4' : ($provider === 'nastele' ? '43' : 'fixture-sku')]);
        $cost = 10_000_000;
        $initialBalance = 10_000_000;
        if ($provider === 'nastele') {
            $cost = 300_000_000_000;
            $initialBalance = 1_000_000_000_000;
            $product->update(['price_amount' => 50000]);
            $supplier->forceFill(['currency' => 'VND', 'exchange_rate_idr' => '0.650001', 'balance_micros' => $initialBalance])->save();
            $sku->update(['currency' => 'VND', 'unit_price_micros' => 30_000_000_000]);
            app(SupplierAvailability::class)->refreshProducts([$product->id]);
        } elseif ($provider === 'miraiapi') {
            $supplier->forceFill(['currency' => 'VND', 'exchange_rate_idr' => '0.650001'])->save();
            $sku->update(['currency' => 'VND']);
            app(SupplierAvailability::class)->refreshProducts([$product->id]);
        }
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $credentials = array_map(static fn (int $i): string => $provider === 'canboso'
            ? "bulk-{$i}@example.test\nsynthetic-password-{$i}"
            : "https://delivery.example.test/bulk-{$i}", range(1, 10));
        $posts = 0;
        Http::fake(function ($request, $options) use ($provider, $credentials, &$posts) {
            if ($request->method() === 'POST') {
                $posts++;
                if ($options['timeout'] < 20) {
                    throw new ConnectionException('Ten-unit acquisition completed after the client deadline.');
                }
            }

            return Http::response($this->tenUnitPayload($provider, $credentials, $request['external_order_id'] ?? null));
        });
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $this->assertSame($credentials, ProductStockItem::orderBy('supplier_unit_index')->pluck('secret')->all());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        $service->process($fulfillment->id);
        $this->assertSame(1, $posts);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame($initialBalance - $cost, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->deliverBulkReceipt($order, $credentials);
    }

    public static function pollingSuppliers(): array
    {
        return array_map(static fn (string $provider): array => [$provider], [
            'prodseller', 'csxstore', 'arrs', 'warzone', 'aivault', 'nystore', 'toolorax',
        ]);
    }

    #[DataProvider('pollingSuppliers')]
    public function test_ten_unit_processing_order_keeps_polling_until_all_units_are_ready(string $provider): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(quantity: 10, provider: $provider);
        $sku->update(['external_id' => $provider === 'toolorax' ? '4' : 'fixture-sku']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $credentials = array_map(static fn (int $i): string => "https://delivery.example.test/bulk-{$i}", range(1, 10));
        $posts = $gets = 0;
        Http::fake(function ($request) use ($provider, $credentials, &$posts, &$gets) {
            if ($request->method() === 'POST') {
                $posts++;
            } else {
                $gets++;
                if ($gets === 2) {
                    throw new ConnectionException('Temporary exact-order lookup outage.');
                }
            }
            $payload = $this->tenUnitPayload($provider, $credentials, $request['external_order_id'] ?? null);
            if ($gets < 3) {
                if ($provider === 'toolorax') {
                    $payload['order']['status'] = 'processing';
                    $payload['order']['delivered_keys'] = array_slice($credentials, 0, 2);
                } elseif ($provider === 'prodseller') {
                    $payload['status'] = 'processing';
                    $payload['deliveredKeys'] = array_slice($credentials, 0, 2);
                } else {
                    $payload[$provider === 'nystore' ? 'order_status' : 'status'] = 'processing';
                    $payload['products'] = array_slice($credentials, 0, 2);
                }
            }

            return Http::response($payload);
        });
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $this->assertSame('awaiting_delivery', $fulfillment->fresh()->state);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertNull($order->fresh()->telegram_receipt_sent_at);
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        foreach ([10, 60, 60] as $minutes) {
            $this->travel($minutes)->minutes();
            Queue::fake();
            $service->recover();
            Queue::assertPushed(ProcessSupplierFulfillment::class, fn ($job) => $job->fulfillmentId === $fulfillment->id);
            $service->process($fulfillment->id);
            if ($gets < 3) {
                $this->assertSame('awaiting_delivery', $fulfillment->fresh()->state);
                $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
                $this->assertSame(0, ProductStockItem::count());
            }
        }
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame($credentials, ProductStockItem::orderBy('supplier_unit_index')->pluck('secret')->all());
        $this->assertSame(1, $posts);
        $this->assertSame(3, $gets);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(0, $supplier->fresh()->balance_micros);
        $this->deliverBulkReceipt($order, $credentials);
    }

    public function test_conflicting_processing_credentials_require_review_instead_of_polling_forever(): void
    {
        [, , $sku, $cart] = $this->fixture(quantity: 10, provider: 'toolorax');
        $sku->update(['external_id' => '4']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn ($request) => Http::response(['ok' => true, 'order' => [
            'order_code' => 'bulk-order', 'product_id' => 4, 'quantity' => 10, 'status' => 'processing',
            'total' => '10', 'delivered_keys' => $request->method() === 'POST' ? ['first-unit', 'second-unit'] : ['unrelated-unit'],
        ]]));
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $this->assertSame('awaiting_delivery', $fulfillment->fresh()->state);
        $this->travel(2)->minutes();
        $service->process($fulfillment->id);

        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame('delivery_evidence_conflict', $fulfillment->fresh()->last_error);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
    }

    private function tenUnitPayload(string $provider, array $credentials, ?string $reference = null): array
    {
        return match ($provider) {
            'prodseller' => ['orderId' => 'bulk-order', 'status' => 'delivered', 'product' => ['id' => 'fixture-sku'], 'quantity' => 10, 'amount' => '10', 'deliveredKeys' => $credentials],
            'toolorax' => ['ok' => true, 'order' => ['order_code' => 'bulk-order', 'product_id' => 4, 'quantity' => 10, 'status' => 'fulfilled', 'total' => '10', 'delivered_keys' => $credentials]],
            'nystore' => ['success' => true, 'order_id' => 'bulk-order', 'order_status' => 'success', 'requested_quantity' => 10, 'charged_amount' => '10', 'products' => $credentials],
            'canboso' => [
                'success' => true,
                'order' => ['orderCode' => 'bulk-order', 'status' => 'completed', 'productId' => 'fixture-sku', 'productType' => 'account', 'quantity' => 10, 'bonusQuantity' => 0, 'finalQuantity' => 10],
                'payment' => ['amount' => '10', 'currency' => 'USD'],
                'delivery' => ['accounts' => array_map(static fn (int $i): array => ['user' => "bulk-{$i}@example.test", 'password' => "synthetic-password-{$i}"], range(1, 10))],
            ],
            'nastele' => ['success' => true, 'data' => ['orderId' => 2244, 'status' => 'completed', 'totalAmount' => 300000, 'items' => [['quantity' => 10, 'unitPrice' => 30000, 'accounts' => $credentials]]]],
            'miraiapi' => ['success' => true, 'data' => ['order_id' => 'bulk-order', 'external_order_id' => $reference, 'package_code' => 'fixture-sku', 'quantity' => 10, 'status' => 'fulfilled', 'total_vnd' => 10, 'redeem_codes' => $credentials, 'redeem_code' => $credentials[0]]],
            default => ['success' => true, 'status' => 'delivered', 'order_id' => 'bulk-order', 'service_id' => 'fixture-sku', 'quantity' => 10, 'total_cost' => '10', 'products' => $credentials]
                + ($provider === 'aivault' && $reference !== null ? ['external_order_id' => $reference] : []),
        };
    }

    private function deliveryRequestCount(): int
    {
        return Http::recorded()->count();
    }

    private function deliverBulkReceipt(Order $order, array $credentials): void
    {
        config()->set('services.telegram.token', 'test-token');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 912345]]));
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        while ($effect = $ledger->nextReceiptEffect(TelegramOutboundEffectService::receiptEffectGroupKey($order->id))) {
            $pipeline->deliver($effect, dispatchNext: false);
        }
        $this->assertNotNull($order->fresh()->telegram_receipt_sent_at);
        $receiptContents = Http::recorded()->map(static function ($pair): string {
            $request = $pair[0];
            if ($request->isMultipart()) {
                return collect($request->data())->whereIn('name', ['caption', 'document'])
                    ->pluck('contents')->filter(static fn ($value): bool => is_string($value))->implode("\n");
            }

            return (string) ($request['text'] ?? '');
        })->implode("\n");
        foreach ($credentials as $credential) {
            // A structured account's line break is rendered as message formatting.
            foreach (explode("\n", $credential) as $part) {
                $this->assertStringContainsString($part, $receiptContents);
            }
        }
        $sentCount = $this->deliveryRequestCount();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $this->assertSame($sentCount, $this->deliveryRequestCount());
    }

    public function test_toolorax_bulk_transport_loss_keeps_the_hold_without_another_purchase(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(quantity: 5, provider: 'toolorax');
        $sku->update(['external_id' => '4']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $posts = 0;
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts++;
                throw new ConnectionException('Response lost after possible supplier debit.');
            }

            return Http::response(['ok' => true, 'count' => 0, 'orders' => []]);
        });
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $this->travel(3)->minutes();
        $service->process($fulfillment->id);

        $this->assertSame(1, $posts);
        $this->assertSame('ambiguous', SupplierPurchase::sole()->state);
        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame(5_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(10_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
    }

    public function test_toolorax_known_create_identity_survives_failed_hydration_and_later_read_outage(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(quantity: 3, provider: 'toolorax');
        $sku->update(['external_id' => '4']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $gets = 0;
        Http::fake(function ($request) use (&$gets) {
            if ($request->method() === 'POST') {
                return Http::response(['ok' => true, 'order_code' => 'original-shopbot']);
            }
            $gets++;
            if ($gets === 1) {
                return Http::response([], 503);
            }
            if ($gets === 2) {
                throw new ConnectionException('Exact GET response lost');
            }

            return Http::response(['ok' => true, 'order' => [
                'order_code' => 'original-shopbot', 'product_id' => 4, 'quantity' => 3,
                'status' => 'fulfilled', 'total' => '3', 'delivered_keys' => ['shopbot-a', 'shopbot-b', 'shopbot-c'],
            ]]);
        });
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $this->assertSame('original-shopbot', SupplierPurchase::sole()->supplier_order_id);
        $this->assertSame(3_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->travel(2)->minutes();
        $service->process($f->id);
        $this->assertSame('awaiting_delivery', $f->fresh()->state);
        Queue::fake();
        $this->travel(2)->minutes();
        $service->recover();
        Queue::assertPushed(ProcessSupplierFulfillment::class);
        $service->process($f->id);
        $service->process($f->id);
        $this->assertSame(['shopbot-a', 'shopbot-b', 'shopbot-c'], ProductStockItem::orderBy('supplier_unit_index')->pluck('secret')->all());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(7_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'POST')->count());
        $this->assertSame(3, $gets);
    }

    public function test_canboso_history_without_credentials_stops_for_operator_review_not_endless_polling(): void
    {
        [, $supplier, , $cart] = $this->fixture(provider: 'canboso');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()->push([
            'success' => true,
            'order' => ['orderCode' => 'original-canboso', 'productId' => 'fixture-sku', 'productType' => 'account',
                'quantity' => 1, 'bonusQuantity' => 0, 'finalQuantity' => 1, 'status' => 'completed'],
            'payment' => ['currency' => 'USD', 'amount' => '1'],
        ])->push(['success' => true, 'orders' => [['orderCode' => 'original-canboso', 'status' => 'completed', 'quantity' => 1]]]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $this->travel(2)->minutes();
        $service->process($f->id);
        $this->assertSame('review', $f->fresh()->state);
        $this->assertSame('delivery_unavailable', $f->fresh()->last_error);
        $this->assertSame('pending', ManualFulfillmentReview::sole()->state);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertNull($order->fresh()->telegram_receipt_sent_at);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        Queue::fake();
        $service->recover();
        $service->process($f->id);
        Queue::assertNotPushed(ProcessSupplierFulfillment::class);
        Http::assertSentCount(2);
    }

    public static function exactReadProviders(): array
    {
        return array_map(fn (string $provider) => [$provider], ['prodseller', 'csxstore', 'arrs', 'warzone', 'aivault', 'nystore']);
    }

    #[DataProvider('exactReadProviders')]
    public function test_known_order_read_failure_remains_due_and_eventually_delivers_all_units(string $provider): void
    {
        [, $supplier, , $cart] = $this->fixture(quantity: 3, provider: $provider);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()
            ->push(['status' => 'pending', 'orderId' => 'original-order', 'service_id' => 'fixture-sku', 'quantity' => 3, 'total_cost' => '3'])
            ->pushStatus(503)
            ->push(['status' => 'delivered', 'orderId' => 'original-order', 'service_id' => 'fixture-sku', 'quantity' => 3, 'total_cost' => '3', 'deliveredKeys' => ['unit-a', 'unit-b', 'unit-c']]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $this->travel(2)->minutes();
        $service->process($f->id);
        Queue::fake();
        $this->travel(2)->minutes();
        $service->recover();
        Queue::assertPushed(ProcessSupplierFulfillment::class, fn ($job) => $job->fulfillmentId === $f->id);
        $service->process($f->id);
        $service->process($f->id);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(['unit-a', 'unit-b', 'unit-c'], ProductStockItem::orderBy('supplier_unit_index')->pluck('secret')->all());
        $this->assertSame(7_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'POST')->count());
        $this->assertSame(2, Http::recorded(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/original-order'))->count());
    }

    public function test_returned_transport_unknown_uses_the_same_bounded_idempotent_recovery_as_worker_loss(): void
    {
        [, $supplier, , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $calls[] = $request->header('Idempotency-Key');
            if (count($calls) === 1) {
                throw new ConnectionException('Response lost after supplier accepted purchase');
            }

            return Http::response(['status' => 'delivered', 'orderId' => 'accepted-once', 'quantity' => 1, 'total_cost' => '1', 'deliveredKeys' => ['original-unit']]);
        });
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $reference = SupplierPurchase::sole()->reference;
        $service->process($f->id);
        $this->assertSame([[$reference]], $calls, 'Duplicate wakeups must respect the durable retry deadline.');
        $this->travel(2)->minutes();
        Queue::fake();
        $service->recover();
        Queue::assertPushed(ProcessSupplierFulfillment::class);
        $service->process($f->id);
        $service->process($f->id);
        $this->assertSame([[$reference], [$reference]], $calls);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame('original-unit', ProductStockItem::sole()->secret);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
    }

    public static function exhaustedPurchaseRecovery(): array
    {
        return ['second unknown' => [2, 2, 1], 'expired idempotency window' => [11, 1, 0]];
    }

    #[DataProvider('exhaustedPurchaseRecovery')]
    public function test_unknown_purchase_recovery_is_bounded_and_never_falls_back(int $minutes, int $expectedPosts, int $replays): void
    {
        [, $supplier, , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $references = [];
        Http::fake(function ($request) use (&$references) {
            $references[] = $request->header('Idempotency-Key');
            throw new ConnectionException('No authoritative purchase result');
        });
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $this->travel($minutes)->minutes();
        $service->process($f->id);
        $service->recover();
        $service->process($f->id);
        $this->assertSame($expectedPosts, count($references));
        $this->assertSame([SupplierPurchase::sole()->reference], $references[0]);
        $this->assertSame(1, count(array_unique(array_map('json_encode', $references))));
        $this->assertSame($replays, SupplierPurchase::sole()->replay_count);
        $this->assertSame('review', $f->fresh()->state);
        $this->assertSame('pending', ManualFulfillmentReview::sole()->state);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(10_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(0, ProductStockItem::count());
        $this->assertNull($order->fresh()->telegram_receipt_sent_at);
    }

    public function test_known_order_recovery_only_reads_and_allocates_complete_matching_delivery_once(): void
    {
        [, , , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()->push(['status' => 'pending', 'orderId' => 'known-order', 'quantity' => 1, 'total_cost' => '1'])->push(['status' => 'delivered', 'orderId' => 'known-order', 'deliveredKeys' => ['recovered-key']]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->travel(2)->minutes();
        app(SupplierFulfillmentService::class)->recover();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->travelBack();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/orders/known-order'));
        $this->assertSame('delivered', $f->fresh()->state);
        $this->assertSame(1, ProductStockItem::count());
        $this->assertSame('recovered-key', ProductStockItem::sole()->secret);
    }

    public function test_delivery_without_actual_cost_retains_hold_until_metadata_only_recovery(): void
    {
        [, $supplier, , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()
            ->push(['status' => 'delivered', 'orderId' => 'economic-recovery', 'quantity' => 1, 'deliveredKeys' => ['retained-private-key']])
            ->push(['status' => 'delivered', 'orderId' => 'economic-recovery', 'total_cost' => '1']);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->assertSame('awaiting_delivery', $f->fresh()->state);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, ProductStockItem::count());
        try {
            app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
            $this->fail('Unobserved actual debit must block refund.');
        } catch (InvalidOrderTransition) {
            $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        }
        $this->travel(2)->minutes();
        app(SupplierFulfillmentService::class)->recover();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->travelBack();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/orders/economic-recovery'));
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame('retained-private-key', ProductStockItem::sole()->secret);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
    }

    public function test_catalog_sync_during_generic_purchase_does_not_apply_the_same_wallet_debit_twice(): void
    {
        [, $supplier, , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(function ($request) use ($supplier) {
            $this->assertSame(0, DB::transactionLevel());
            if ($request->method() === 'GET') {
                return Http::response(str_ends_with($request->url(), '/balance')
                    ? ['balance' => '9', 'currency' => 'USDT']
                    : ['products' => [['id' => 'fixture-sku', 'name' => 'Private', 'price' => '1', 'stock' => 9]], 'currency' => 'USDT']);
            }
            $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier->fresh()));

            return Http::response(['status' => 'delivered', 'orderId' => 'sync-during-purchase', 'quantity' => 1, 'total_cost' => '1', 'deliveredKeys' => ['single-debit-key']]);
        });
        app(SupplierFulfillmentService::class)->process(SupplierFulfillment::where('order_id', $order->id)->sole()->id);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame('single-debit-key', ProductStockItem::sole()->secret);
        Http::assertSentCount(3);
    }

    #[DataProvider('stockBeforeConcurrentProdSellerSync')]
    public function test_prodseller_purchase_and_catalog_sync_reconcile_stock(int $stockBefore, int $observed, int $afterPurchase): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture();
        $sku->update(['stock' => $stockBefore]);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(function ($request) use ($supplier, $sku, $observed) {
            if ($request->method() === 'GET') {
                return Http::response(str_ends_with($request->url(), '/balance')
                    ? ['balance' => '9']
                    : ['products' => [
                        ['id' => 'fixture-sku', 'name' => 'Private', 'price' => '1', 'stock' => $observed],
                        ['id' => 'unrelated-sku', 'name' => 'Unrelated', 'price' => '1', 'stock' => 8],
                    ]]);
            }
            $this->travel(1)->minute();
            $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier));
            $this->assertSame($observed === 1 ? 2 : $observed, $sku->fresh()->stock);
            $this->assertTrue($sku->fresh()->synced_at->equalTo($sku->synced_at));
            $freshSupplier = $supplier->fresh();
            $this->assertEquals($freshSupplier->synced_at, SupplierCatalogItem::where('external_id', 'unrelated-sku')->sole()->synced_at);
            $this->assertEquals($sku->synced_at->addMinutes(5), $sku->fresh()->observationExpiresAt($freshSupplier));

            return Http::response(['status' => 'delivered', 'orderId' => 'sync-during-purchase', 'quantity' => 1, 'amount' => '1', 'deliveredKeys' => ['fixture-only-key']]);
        });
        app(SupplierFulfillmentService::class)->process(SupplierFulfillment::where('order_id', $order->id)->sole()->id);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame($afterPurchase, $product->fresh()->availableStock());
        $this->assertSame($afterPurchase, $sku->fresh()->stock);
    }

    public static function stockBeforeConcurrentProdSellerSync(): array
    {
        return ['only our purchase affected stock' => [2, 1, 1], 'stock also fell independently' => [20, 5, 4]];
    }

    public function test_metadata_omission_cannot_erase_a_previously_observed_quantity_mismatch(): void
    {
        [, $supplier, , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()
            ->push(['status' => 'delivered', 'orderId' => 'quantity-mismatch', 'quantity' => 2, 'total_cost' => '2', 'deliveredKeys' => ['mismatched-private-key']])
            ->push(['status' => 'delivered', 'orderId' => 'quantity-mismatch', 'total_cost' => '2', 'deliveredKeys' => ['mismatched-private-key']]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        app(SupplierFulfillmentService::class)->recoverOrder($f->id, 'quantity-mismatch');
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->assertSame(2, SupplierPurchase::sole()->observed_quantity);
        $this->assertSame('review', $f->fresh()->state);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
    }

    public function test_recovering_original_debit_never_reopens_a_manually_delivered_customer_obligation(): void
    {
        [, $supplier, , $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()
            ->push(['message' => 'unknown purchase outcome'], 500)
            ->push(['status' => 'pending', 'order_id' => 'original-order', 'quantity' => 1])
            ->push(['status' => 'pending', 'order_id' => 'original-order', 'quantity' => 1, 'amount' => '1']);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        app(SupplierFulfillmentService::class)->provideManualCredentials($f->id, ['owner-replacement-key']);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $this->get(route('admin.suppliers.purchases'))->assertOk()
            ->assertViewHas('fulfillments', fn ($rows) => $rows->contains('id', $f->id))
            ->assertDontSee('owner-replacement-key');

        app(SupplierFulfillmentService::class)->recoverOrder($f->id, 'original-order');
        $this->assertSame('delivered', $f->fresh()->state);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh(), $order->customer));
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.suppliers.operate', $f), ['action' => 'recover', 'supplier_order_id' => 'original-order'])
            ->assertRedirect(route('admin.suppliers.purchases'));
        $this->assertSame('settled', SupplierPurchase::sole()->state);
        $this->assertSame('delivered', $f->fresh()->state);
        $this->assertSame('owner-replacement-key', ProductStockItem::sole()->secret);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->get(route('admin.suppliers.purchases'))->assertOk()
            ->assertViewHas('fulfillments', fn ($rows) => ! $rows->contains('id', $f->id));
        Http::assertSentCount(3);
        app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
        $this->assertSame(PaymentStatus::Refunded, $order->fresh()->payment_status);
        $this->assertSame(0, ProductStockItem::whereNull('retired_at')->count());
    }

    public function test_cancelled_unpaid_supplier_order_releases_capacity_and_late_paid_never_buys(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyPendingCancellation($order);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        app(OrderLifecycle::class)->applyPaymentPaid($order->payments()->sole());
        app(SupplierFulfillmentService::class)->recover();
        Http::assertNothingSent();
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->order_status);
        $this->assertSame(0, $product->fresh()->stock);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->provideManualCredentials($f->id, ['owner-supplied-late-key']);
        Http::assertNothingSent();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame('owner-supplied-late-key', ProductStockItem::sole()->secret);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
    }

    public function test_late_supplier_order_with_unlimited_shortage_waits_for_local_manual_accounts(): void
    {
        [, , , $cart] = $this->fixture();
        $unlimited = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0, 'manual_unlimited' => true]);
        ProductStockItem::create(['product_id' => $unlimited->id, 'secret' => 'one-local-account']);
        $cart->cartItems()->create(['product_id' => $unlimited->id, 'quantity' => 2]);
        $order = $this->checkout($cart);
        $lifecycle = app(OrderLifecycle::class);
        $lifecycle->applyPendingCancellation($order);
        $lifecycle->applyPaymentPaid($order->payments()->sole());

        $service = app(SupplierFulfillmentService::class);
        $service->provideManualCredentials(SupplierFulfillment::sole()->id, ['manual-supplier-account']);
        $item = $order->orderItems()->where('product_id', $unlimited->id)->sole();
        $review = $order->manualFulfillmentReviews()->sole();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(ManualFulfillmentReview::REASON_MIXED_LOCAL_CREDENTIALS_MISSING, $review->reason);
        $this->assertSame(1, $item->deferred_local_quantity);
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));

        app(ManualFulfillmentResolutionService::class)->provideLocalCredentials(
            $review, User::factory()->create(['role' => UserRole::Owner]), [$item->id => ['manual-local-account']],
        );
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertTrue(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        Http::assertNothingSent();
    }

    public function test_stale_non_idempotent_claim_is_held_without_a_second_post(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $purchase = SupplierPurchase::create(['supplier_fulfillment_id' => $f->id, 'supplier_id' => $supplier->id, 'supplier_catalog_item_id' => $sku->id, 'reference' => (string) Str::uuid(), 'quantity' => 1, 'expected_cost_micros' => 1_000_000, 'exchange_rate_idr' => 1000, 'state' => 'sending', 'claim_token' => (string) Str::uuid(), 'lease_expires_at' => now()->subMinute(), 'dispatched_at' => now()->subMinutes(3)]);
        $f->update(['state' => 'purchasing', 'current_purchase_id' => $purchase->id, 'next_attempt_at' => now()->subMinute()]);
        app(SupplierFulfillmentService::class)->recover();
        app(SupplierFulfillmentService::class)->process($f->id);
        Http::assertNothingSent();
        $this->assertSame('ambiguous', $purchase->fresh()->state);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
    }

    public function test_documented_idempotent_stale_dispatch_replays_only_the_original_reference_once(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $reference = (string) Str::uuid();
        $purchase = SupplierPurchase::create(['supplier_fulfillment_id' => $f->id, 'supplier_id' => $supplier->id, 'supplier_catalog_item_id' => $sku->id, 'reference' => $reference, 'quantity' => 1, 'expected_cost_micros' => 1_000_000, 'exchange_rate_idr' => 1000, 'state' => 'sending', 'claim_token' => (string) Str::uuid(), 'lease_expires_at' => now()->subMinute(), 'dispatched_at' => now()->subMinutes(3)]);
        $f->update(['state' => 'purchasing', 'current_purchase_id' => $purchase->id, 'next_attempt_at' => now()->subMinute()]);
        Http::fake(fn () => Http::response(['status' => 'delivered', 'orderId' => 'replayed-order', 'quantity' => 1, 'total_cost' => '1', 'deliveredKeys' => ['original-reference-delivery']]));
        app(SupplierFulfillmentService::class)->recover();
        app(SupplierFulfillmentService::class)->process($f->id);
        app(SupplierFulfillmentService::class)->recover();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->header('Idempotency-Key') === [$reference]);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(1, $purchase->fresh()->replay_count);
        $this->assertSame('original-reference-delivery', ProductStockItem::sole()->secret);
    }

    public function test_only_definitive_no_debit_rejection_can_fallback_to_a_snapshotted_equivalent_source(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'warzone');
        $alternative = $supplier->replicate();
        $alternative->api_key = 'alternative-fixture-key';
        $alternative->save();
        $secondSku = $sku->replicate();
        $secondSku->supplier_id = $alternative->id;
        $secondSku->save();
        ProductSupplierSource::create(['product_id' => $cart->cartItems()->sole()->product_id, 'supplier_catalog_item_id' => $secondSku->id, 'is_active' => true, 'priority' => 1]);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fakeSequence()->push(['message' => 'insufficient wallet'], 400)->push(['status' => 'delivered', 'orderId' => 'fallback-order', 'quantity' => 1, 'total_cost' => '1', 'delivered_products' => ['equivalent-delivery']]);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1_000_000, $alternative->fresh()->reserved_balance_micros);
        $this->travel(1)->minutes();
        app(SupplierFulfillmentService::class)->recover();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->travelBack();
        Http::assertSentCount(2);
        $this->assertSame('delivered', $f->fresh()->state);
        $this->assertSame('equivalent-delivery', ProductStockItem::sole()->secret);
        $this->assertSame($alternative->id, ProductStockItem::sole()->supplierPurchase->supplier_id);
        $this->assertSame(10_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(9_000_000, $alternative->fresh()->balance_micros);
    }

    public function test_store_balance_refund_guard_precedes_any_credit_while_purchase_is_in_flight(): void
    {
        [, $supplier, , $cart] = $this->fixture();
        $customer = $cart->customer;
        app(StoreBalanceLedger::class)->credit($customer, 10000, StoreBalanceEntryKind::TopUpCredit, 'balance_top_up', 'fixture-credit', 'fixture-credit:once');
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::storeBalance());
        $this->assertSame(5000, CustomerBalanceAccount::where('customer_id', $customer->id)->value('balance'));
        $blocked = false;
        Http::fake(function () use ($order, &$blocked) {
            try {
                app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
            } catch (InvalidOrderTransition) {
                $blocked = true;
            }

            return Http::response(['status' => 'delivered', 'orderId' => 'balance-order', 'quantity' => 1, 'total_cost' => '1', 'deliveredKeys' => ['balance-owned-key']]);
        });
        app(SupplierFulfillmentService::class)->process(SupplierFulfillment::where('order_id', $order->id)->sole()->id);
        $this->assertTrue($blocked);
        $this->assertSame(5000, CustomerBalanceAccount::where('customer_id', $customer->id)->value('balance'));
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
        app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
        app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
        $this->assertSame(10000, CustomerBalanceAccount::where('customer_id', $customer->id)->value('balance'));
        $this->assertSame(0, ProductStockItem::whereNull('retired_at')->count());
    }

    public function test_toolorax_disputed_exact_order_debit_retains_hold_without_allocating_delivery(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture(provider: 'toolorax');
        $sku->update(['external_id' => '4']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn ($request) => Http::response($request->method() === 'POST'
            ? ['ok' => true, 'order_code' => 'order-conflict', 'quantity' => 1, 'total' => 1, 'delivered_keys' => ['PRIVATE-UNIT']]
            : ['ok' => true, 'order' => ['order_code' => 'order-conflict', 'product_id' => 4, 'quantity' => 1, 'total' => 1.1, 'status' => 'fulfilled', 'delivered_keys' => ['PRIVATE-UNIT']]]));
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($fulfillment->id);
        $purchase = $fulfillment->purchases()->sole();
        $this->assertSame('order-conflict', $purchase->supplier_order_id);
        $this->assertNull($purchase->committed_at);
        $this->assertNull($purchase->actual_cost_micros);
        $this->assertSame(10_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, $order->orderItems->sole()->stockItems()->count());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        Http::assertSentCount(2);
    }

    public function test_nastele_ambiguous_purchase_keeps_holds_and_exact_get_recovers_once_at_fractional_rate(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture();
        $product->update(['price_amount' => 50000]);
        $supplier->forceFill(['provider' => 'nastele', 'currency' => 'VND', 'exchange_rate_idr' => '0.650001', 'balance_micros' => 300_000_000_000])->save();
        $sku->update(['external_id' => '43', 'currency' => 'VND', 'unit_price_micros' => 30_000_000_000]);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response(['success' => false], 500));
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);
        $service->process($f->id);
        $service->process($f->id);
        $service->recover();
        Http::assertSentCount(1);
        $this->assertSame('ambiguous', SupplierPurchase::sole()->state);
        $this->assertSame(30_000_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, ProductStockItem::whereNotNull('supplier_purchase_id')->count());
        Http::swap(new Factory);
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method());

            return Http::response(['success' => true, 'data' => [
                'orderId' => 2244, 'status' => 'completed', 'totalAmount' => 30000,
                'items' => [['quantity' => 1, 'unitPrice' => 30000, 'accounts' => ['synthetic-nastele|password']]],
            ]]);
        });
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $service->recoverOrder($f->id, '2244', $owner);
        $service->process($f->id);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(270_000_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, ProductStockItem::whereNotNull('supplier_purchase_id')->count());
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(19501, SupplierMoney::costIdr(
            SupplierPurchase::sole()->actual_cost_micros, SupplierPurchase::sole()->exchange_rate_idr,
        ));
        Http::assertSentCount(1);
    }

    public function test_nastele_owner_funding_rate_purchase_allocates_credentials_once_with_exact_idr_cost(): void
    {
        [$product, $supplier, $sku, $cart] = $this->nasteleFixture();

        // Phase 1: the funded connection was observed, never hand-set.
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/balance'));
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/products'));
        $this->assertSame(300_000_000_000, $supplier->balance_micros);
        $this->assertSame(69_000_000_000, $sku->unit_price_micros);
        $this->assertSame(4, $sku->stock);
        $this->assertTrue($sku->orderable);
        $this->assertFalse($sku->requires_input);

        $order = $this->checkout($cart);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();

        // Reservation is local: one wallet hold and one SKU hold for one 69.000 VND unit.
        Http::assertSentCount(2);
        $this->assertSame('reserved', $f->state);
        $this->assertSame(1, $f->quantity);
        $this->assertSame(69_000_000_000, $f->reserved_cost_micros);
        $this->assertSame(49500, $f->maximum_cost_idr);
        $this->assertSame(69_000_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, $product->fresh()->reserved_stock);

        $paid = app(OrderLifecycle::class)->applyManualCompletion($order);
        $this->assertSame(PaymentStatus::Paid, $paid->order->payment_status);
        $this->assertSame(OrderStatus::Processing, $paid->order->order_status);
        Http::assertSentCount(2);

        Http::swap(new Factory);
        $this->fakeNasteleOrders(7911, null, ['nastele-vnd-43@example.test | OwnerFunding-47770'], ['nastele-vnd-43@example.test | OwnerFunding-47770']);
        app(SupplierFulfillmentService::class)->process($f->id);

        // Phase 2: exactly one purchase POST and no fallback dispatch.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/orders'));
        Http::assertSent(fn ($request) => $request->data()['productId'] === 43 && $request->data()['qty'] === 1);
        $this->assertSame(1, $f->fresh()->purchases()->count());
        $purchase = SupplierPurchase::sole();
        $this->assertSame('delivered', $purchase->state);
        $this->assertNotNull($purchase->committed_at);
        $this->assertSame(69_000_000_000, $purchase->actual_cost_micros);
        $this->assertSame('0.692308', $purchase->exchange_rate_idr);
        // Exact evidence: ceil(69.000 VND x 0.692308) = 47770 IDR, not 69.000 x 18.000.
        $this->assertSame(47770, SupplierMoney::costIdr($purchase->actual_cost_micros, $purchase->exchange_rate_idr));
        $this->assertLessThanOrEqual($f->maximum_cost_idr, 47770);

        // The credential is allocated exactly once and owned by this order.
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(1, ProductStockItem::count());
        $stockItem = ProductStockItem::sole();
        $this->assertSame('nastele-vnd-43@example.test | OwnerFunding-47770', $stockItem->secret);
        $this->assertSame($f->order_item_id, $stockItem->order_item_id);
        $this->assertSame($purchase->id, $stockItem->supplier_purchase_id);
        $this->assertSame($order->id, $stockItem->orderItem->order_id);
        $this->assertSame(1, $f->fresh()->orderItem->stockItems()->count());

        // The provider currency wallet is debited exactly once and the SKU hold released.
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(231_000_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(3, $sku->fresh()->stock);
    }

    public function test_nastele_unconfirmed_create_keeps_holds_and_exact_get_recovers_without_a_second_post(): void
    {
        [$product, $supplier, $sku, $cart] = $this->nasteleFixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $f = SupplierFulfillment::where('order_id', $order->id)->sole();

        Http::swap(new Factory);
        $this->fakeNasteleOrders(7911, 'pending', [], ['nastele-vnd-43@example.test | OwnerFunding-47770']);
        app(SupplierFulfillmentService::class)->process($f->id);

        // The create response proved neither delivery nor debit, so every hold stays.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/orders'));
        $this->assertSame(1, SupplierPurchase::count());
        $purchase = SupplierPurchase::sole();
        $this->assertSame('7911', $purchase->supplier_order_id);
        $this->assertSame('awaiting_delivery', $purchase->state);
        $this->assertNull($purchase->committed_at);
        $this->assertNull($purchase->actual_cost_micros);
        $this->assertSame(69_000_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame('awaiting_delivery', $f->fresh()->state);

        $this->travel(2)->minutes();
        app(SupplierFulfillmentService::class)->recover();
        app(SupplierFulfillmentService::class)->process($f->id);
        $this->travelBack();

        // Recovery read the exact order; the create was never replayed.
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/orders/7911'));
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'POST')->count());
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame('delivered', $purchase->fresh()->state);
        $this->assertSame(69_000_000_000, $purchase->fresh()->actual_cost_micros);
        $this->assertSame(47770, SupplierMoney::costIdr($purchase->fresh()->actual_cost_micros, $purchase->fresh()->exchange_rate_idr));
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(1, ProductStockItem::count());
        $this->assertSame('nastele-vnd-43@example.test | OwnerFunding-47770', ProductStockItem::sole()->secret);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(231_000_000_000, $supplier->fresh()->balance_micros);
    }

    /**
     * Synthetic Nastele VND connection funded through the real catalog sync:
     * SKU 43 at 69.000 VND, an observed wallet of 300.000 VND and the owner
     * funding rate 0.692308 IDR per VND.
     *
     * @return array{0: Product, 1: Supplier, 2: SupplierCatalogItem, 3: Cart}
     */
    private function nasteleFixture(): array
    {
        [$product, $supplier, $sku, $cart] = $this->fixture();
        $product->update(['price_amount' => 50000]);
        $supplier->forceFill(['provider' => 'nastele', 'currency' => 'VND', 'exchange_rate_idr' => '0.692308', 'balance_micros' => 0])->save();
        $sku->update(['external_id' => '43', 'currency' => 'VND']);
        Http::fake(function ($request) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/balance')) {
                return Http::response(['success' => true, 'data' => ['balance' => 300_000, 'currency' => 'VND']]);
            }
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/products')) {
                return Http::response(['success' => true, 'data' => [[
                    'id' => 43, 'name' => 'Nastele VND account', 'price' => 69000, 'stock' => 4, 'currency' => 'VND',
                ]]]);
            }

            return Http::response(['success' => false], 405);
        });
        $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier->fresh()));

        return [$product->fresh(), $supplier->fresh(), $sku->fresh(), $cart];
    }

    /**
     * @param  list<string>  $createAccounts
     * @param  list<string>  $recoveredAccounts
     */
    private function fakeNasteleOrders(int $orderId, ?string $createStatus, array $createAccounts, array $recoveredAccounts): void
    {
        Http::fake(function ($request) use ($orderId, $createStatus, $createAccounts, $recoveredAccounts) {
            if ($request->method() === 'POST') {
                $created = ['orderId' => $orderId, 'totalAmount' => 69000, 'items' => [['quantity' => 1, 'unitPrice' => 69000, 'accounts' => $createAccounts]]];
                if ($createStatus !== null) {
                    $created['status'] = $createStatus;
                }

                return Http::response(['success' => true, 'data' => $created], 201);
            }

            return Http::response(['success' => true, 'data' => [
                'orderId' => $orderId, 'status' => 'completed', 'totalAmount' => 69000,
                'items' => [['quantity' => 1, 'unitPrice' => 69000, 'accounts' => $recoveredAccounts]],
            ]]);
        });
    }

    public function test_akunding_lost_response_replays_once_with_the_same_idempotency_key_and_body(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture(provider: 'akunding');
        $supplier->forceFill(['currency' => 'USDT'])->save();
        $sku->update(['external_id' => '41', 'currency' => 'USDT']);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $references = [];
        $bodies = [];
        Http::fake(function ($request) use (&$references, &$bodies) {
            $this->assertSame('POST', $request->method());
            $references[] = $request->header('X-Idempotency-Key');
            $bodies[] = $request->data();
            if (count($references) === 1) {
                throw new ConnectionException('Response lost after supplier accepted purchase');
            }

            return Http::response([
                'id' => 959,
                'status' => 'delivered',
                'product' => ['id' => 41],
                'quantity' => 1,
                'unit_price' => '1.0000',
                'subtotal' => '1.0000',
                'discount' => '0.0000',
                'payable' => '1.0000',
                'payment_method' => 'wallet',
                'items' => ['AK-REPLAY-ITEM'],
                'charged' => '1.0000',
                'idempotent' => true,
            ]);
        });
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $service = app(SupplierFulfillmentService::class);

        $service->process($fulfillment->id);
        $reference = SupplierPurchase::sole()->reference;
        $service->process($fulfillment->id);
        $this->assertSame([[$reference]], $references);
        $this->travel(2)->minutes();
        Queue::fake();
        $service->recover();
        Queue::assertPushed(ProcessSupplierFulfillment::class, fn ($job) => $job->fulfillmentId === $fulfillment->id);
        $service->process($fulfillment->id);
        $service->process($fulfillment->id);

        $this->assertSame([[$reference], [$reference]], $references);
        $this->assertSame([
            ['product_id' => 41, 'quantity' => 1],
            ['product_id' => 41, 'quantity' => 1],
        ], $bodies);
        $this->assertSame(1, SupplierPurchase::count());
        $this->assertSame(1, SupplierPurchase::sole()->replay_count);
        $this->assertSame('AK-REPLAY-ITEM', ProductStockItem::sole()->secret);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(9_000_000, $supplier->fresh()->balance_micros);
    }

    public function test_akunding_capacity_and_checkout_ceiling_follow_the_1000_unit_contract(): void
    {
        [$product, $supplier, $sku] = $this->fixture(quantity: 1001, provider: 'akunding');
        $supplier->forceFill(['currency' => 'USDT', 'balance_micros' => 2_000_000_000])->save();
        $sku->update(['external_id' => '41', 'currency' => 'USDT', 'stock' => 1200]);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);

        $capacity = app(SupplierPricing::class)->capacity(
            $product->fresh(),
            $supplier->fresh(),
            $sku->fresh(),
            SupplierPricePolicy::where('product_id', $product->id)->sole(),
        );

        $this->assertSame(1000, $capacity);
        $this->assertFalse(app(SupplierPricing::class)->isEligible(
            $product->fresh(),
            $supplier->fresh(),
            $sku->fresh(),
            SupplierPricePolicy::where('product_id', $product->id)->sole(),
            1001,
            5_005_000,
        ));
    }

    public function test_akunding_refund_response_enters_review_and_keeps_the_purchase_hold(): void
    {
        [$product, $supplier, $sku, $cart] = $this->fixture(provider: 'akunding');
        $supplier->forceFill(['currency' => 'USDT'])->save();
        $sku->update(['external_id' => '41', 'currency' => 'USDT']);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        Http::fake(fn () => Http::response([
            'id' => 955,
            'status' => 'failed',
            'product' => ['id' => 41],
            'quantity' => 1,
            'payment_method' => 'wallet',
            'items' => [],
            'charged' => '1.0000',
            'idempotent' => false,
        ]));
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();

        app(SupplierFulfillmentService::class)->process($fulfillment->id);

        $purchase = SupplierPurchase::where('supplier_fulfillment_id', $fulfillment->id)->sole();
        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame('provider_refunded', $fulfillment->fresh()->last_error);
        $this->assertSame('review', $purchase->state);
        $this->assertSame('provider_refunded', $purchase->last_error);
        $this->assertSame('955', $purchase->supplier_order_id);
        $this->assertNull($purchase->next_attempt_at);
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, $order->orderItems()->sole()->stockItems()->count());
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://akunding.shop/api/v1/orders'
            && $request->hasHeader('X-Idempotency-Key', $purchase->reference));
    }

    public function test_akunding_sync_rejects_two_credentials_for_the_same_wallet(): void
    {
        [, $first] = $this->fixture(provider: 'akunding');
        $first->forceFill(['currency' => 'USDT'])->save();
        $second = $first->replicate();
        $second->name = 'Other fixture connection';
        $second->api_key = 'another-synthetic-akunding-key';
        $second->save();
        Http::fake(fn ($request) => str_ends_with($request->url(), '/v1/me')
            ? Http::response(['user_id' => 765, 'balance' => 10, 'referral_credit' => 1, 'paid_balance' => 9])
            : Http::response([]));

        $sync = app(SupplierCatalogSync::class);
        $this->assertTrue($sync->sync($first->fresh()));
        $this->assertFalse($sync->sync($second->fresh()));
        $this->assertSame('765', $first->fresh()->external_account_id);
        $this->assertNull($second->fresh()->external_account_id);
        $this->assertSame('duplicate_account', $second->fresh()->last_error);
        $this->assertNull($second->fresh()->sync_expires_at);
        Http::assertSentCount(4);
    }

    public function test_owner_takeover_notifies_buyer_once_and_leaves_delivery_pending(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture();
        $cart->customer->update(['locale' => 'ms']);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $service = app(SupplierManualTakeover::class);

        $service->takeOver($fulfillment->id, $owner);
        $service->takeOver($fulfillment->id, $owner);

        $this->assertNotNull($fulfillment->fresh()->manual_takeover_at);
        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(0, $fulfillment->manualHandoffs()->count());
        $this->assertSame(1_000_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(1, $sku->fresh()->reserved_quantity);
        $effect = TelegramOutboundEffect::where('effect_type', TelegramOutboundEffectType::SupplierManualTakeoverNotice->value)->sole();
        $this->assertStringContainsString($order->invoice_number, $effect->outcome_metadata['message']);
        $this->assertStringContainsString('Penghantaran belum selesai', $effect->outcome_metadata['message']);
        $this->assertStringContainsString('https://t.me/Alhie02', $effect->outcome_metadata['message']);

        config()->set('services.telegram.token', 'test-token');
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 12345]]));
        $notice = app(SupplierManualTakeoverNotice::class);
        $notice->deliver($effect);
        $notice->deliver($effect->fresh());
        Http::assertSentCount(1);
        $this->assertSame(TelegramOutboundEffectState::Sent, $effect->fresh()->state);
        try {
            app(SupplierFulfillmentService::class)->provideManualCredentials($fulfillment->id, ['manual-account@example.test|manual-secret']);
            $this->fail('Takeover must block a stale credential delivery.');
        } catch (InvalidOrderTransition) {
            $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        }
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.suppliers.resolve-invoice', $fulfillment), [
                'action' => 'handed_off', 'purchase_id' => 0, 'confirmed' => 1,
            ])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
    }

    #[DataProvider('takeoverLanguages')]
    public function test_takeover_notifies_in_buyer_language(string $locale, string $expected): void
    {
        [, , , $cart] = $this->fixture();
        $cart->customer->update(['locale' => $locale]);
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierManualTakeover::class)->takeOver($fulfillment->id, User::factory()->create(['role' => UserRole::Owner]));
        $effect = TelegramOutboundEffect::where('effect_type', TelegramOutboundEffectType::SupplierManualTakeoverNotice->value)->sole();

        $this->assertStringContainsString($expected, $effect->outcome_metadata['message']);
        $this->assertStringContainsString($order->invoice_number, $effect->outcome_metadata['message']);
        $this->assertStringContainsString('https://t.me/Alhie02', $effect->outcome_metadata['message']);
    }

    public static function takeoverLanguages(): array
    {
        return [
            'Indonesian' => ['id', 'Pengiriman belum selesai'],
            'English' => ['en', 'Delivery has not yet been completed'],
            'Malay' => ['ms', 'Penghantaran belum selesai'],
        ];
    }

    public function test_ambiguous_takeover_notice_is_never_blindly_resent(): void
    {
        [, , , $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierManualTakeover::class)->takeOver($fulfillment->id, User::factory()->create(['role' => UserRole::Owner]));
        $effect = TelegramOutboundEffect::where('effect_type', TelegramOutboundEffectType::SupplierManualTakeoverNotice->value)->sole();
        config()->set('services.telegram.token', 'test-token');
        Http::fake(fn () => throw new ConnectionException('response lost'));
        $notice = app(SupplierManualTakeoverNotice::class);
        $notice->deliver($effect);
        $notice->deliver($effect->fresh());
        $this->assertSame(TelegramOutboundEffectState::Unknown, $effect->fresh()->state);
        $this->assertSame(1, $effect->fresh()->attempts);
        $actor = User::factory()->create(['role' => UserRole::Owner]);
        $resend = app(TelegramOutboundEffectService::class)->resend($effect->fresh(), $actor);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 12346]]));
        $notice->deliver($resend);
        $this->assertSame(TelegramOutboundEffectState::Sent, $resend->fresh()->state);
        Http::assertSent(fn ($request) => str_contains($request->body(), $order->invoice_number)
            && str_contains($request->body(), 'Alhie02'));
    }

    public function test_takeover_refuses_a_live_supplier_lease(): void
    {
        [, $supplier, $sku, $cart] = $this->fixture();
        $order = $this->checkout($cart);
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        SupplierPurchase::create([
            'supplier_fulfillment_id' => $fulfillment->id, 'supplier_id' => $supplier->id,
            'supplier_catalog_item_id' => $sku->id, 'reference' => (string) Str::uuid(),
            'quantity' => 1, 'expected_cost_micros' => 1000000, 'exchange_rate_idr' => 1000,
            'state' => 'sending', 'claim_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinute(),
        ]);
        try {
            app(SupplierManualTakeover::class)->takeOver($fulfillment->id, User::factory()->create(['role' => UserRole::Owner]));
            $this->fail('A live purchase must block takeover.');
        } catch (InvalidOrderTransition) {
            $this->assertNull($fulfillment->fresh()->manual_takeover_at);
            $this->assertSame(0, TelegramOutboundEffect::where('effect_type', TelegramOutboundEffectType::SupplierManualTakeoverNotice->value)->count());
        }
    }

    protected function fixture(int $local = 0, int $quantity = 1, string $provider = 'prodseller'): array
    {
        $product = Product::factory()->create(['stock' => $local, 'reserved_stock' => 0, 'price_amount' => 5000]);
        $vnd = in_array($provider, ['nastele', 'miraiapi'], true);
        $supplier = Supplier::forceCreate(['name' => 'Private connection', 'provider' => $provider, 'api_key' => 'fixture-secret', 'currency' => $provider === 'prodseller' ? 'USDT' : ($vnd ? 'VND' : 'USD'), 'currency_confirmed' => true, 'exchange_rate_idr' => $vnd ? '0.650001' : 1000, 'balance_micros' => 10_000_000, 'is_active' => true, 'synced_at' => now(), 'sync_expires_at' => now()->addMinutes(5)]);
        $sku = SupplierCatalogItem::create(['supplier_id' => $supplier->id, 'external_id' => 'fixture-sku', 'name' => 'Private supplier SKU', 'unit_price_micros' => 1_000_000, 'stock' => 10, 'orderable' => true, 'requires_input' => false, 'synced_at' => now(), 'price_tiers' => [], 'bulk_discounts' => []]);
        SupplierPricePolicy::create(['product_id' => $product->id, 'mode' => 'manual', 'minimum_profit_idr' => 500, 'rounding_idr' => 1]);
        ProductSupplierSource::create(['product_id' => $product->id, 'supplier_catalog_item_id' => $sku->id, 'is_active' => true, 'priority' => 0]);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);
        $customer = Customer::factory()->create(['telegram_id' => 790001]);
        $cart = Cart::factory()->create(['customer_id' => $customer->id, 'expires_at' => now()->addHour()]);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => $quantity]);

        return [$product, $supplier, $sku, $cart];
    }

    protected function checkout(Cart $cart): Order
    {
        return app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
    }
}
