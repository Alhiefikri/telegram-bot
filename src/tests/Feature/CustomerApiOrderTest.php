<?php

namespace Tests\Feature;

use App\Enums\BalancePaymentPreference;
use App\Enums\CartOrigin;
use App\Enums\CartStatus;
use App\Enums\InventoryMovementType;
use App\Enums\OrderDeliveryFormat;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\InvalidCartState;
use App\Http\Controllers\CustomerApiOrderController;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerApiOrderClaim;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\User;
use App\Services\Admin\AdminProductWorkspaceData;
use App\Services\CartService;
use App\Services\CustomerApi\CustomerApiCredentials;
use App\Services\CustomerApi\CustomerApiFailure;
use App\Services\CustomerApi\CustomerApiOrders;
use App\Services\CustomerApi\CustomerApiPrincipal;
use App\Services\OrderLifecycle;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\Telegram\StockNotificationDeliveryPipeline;
use App\Services\Telegram\TelegramProductNotificationService;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Services\UsdtBalance\VerifiedUsdtFunding;
use App\Storefront\StorefrontGuestCart;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LinkPackageInvoice;
use Tests\TestCase;

final class CustomerApiOrderTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private CustomerApiPrincipal $principal;

    private int $fundingSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['services.telegram.admin_telegram_chat_id' => '123456', 'services.telegram.token' => 'fixture-token']);
        $this->customer = Customer::factory()->create();
        $this->customer->forceFill(['balance_payment_preference' => BalancePaymentPreference::UsdFirst])->save();
        $credentials = app(CustomerApiCredentials::class);
        $this->principal = $credentials->authenticate('Bearer '.$credentials->generate($this->customer)->takeSecret());
    }

    public static function packageOrders(): array
    {
        return ['two packages and refund' => [false], 'mixed with legacy and retirement' => [true]];
    }

    #[DataProvider('packageOrders')]
    public function test_link_package_opt_in_checkout_and_owned_delivery(bool $mixed): void
    {
        $this->enableCustomerApi();
        $connection = Mockery::mock();
        $connection->shouldReceive('eval')->andReturn([1, 120, 119, 2000000000, 0]);
        $store = Mockery::mock(RedisStore::class)->makePartial();
        $store->shouldReceive('connection')->andReturn($connection);
        $store->shouldReceive('getPrefix')->andReturn('package:');
        Cache::extend('package', fn () => new Repository($store));
        config(['cache.stores.package' => ['driver' => 'package'], 'cache.limiter' => 'package']);
        $keys = app(CustomerApiCredentials::class);
        $customer = Customer::factory()->create();
        app(CustomerUsdtBalanceLedger::class)->creditVerifiedTopUp($customer,
            new VerifiedUsdtFunding($customer->id, UsdtMicroAmount::fromUnits(10_000_000), 'package-funding', 'package-receipt', 'v1'), 'package-funding');
        $auth = ['Authorization' => 'Bearer '.$keys->generate($customer)->takeSecret()];
        $optIn = $auth + ['X-Delivery-Capabilities' => 'future_format, link_package'];
        $legacy = Product::factory()->create(['stock' => 1, 'manual_stock' => true]);
        $product = Product::factory()->create([
            'delivery_format' => OrderDeliveryFormat::LinkPackage->value,
            'link_package_origins' => [LinkPackageInvoice::ORIGIN],
            'stock' => 2, 'manual_stock' => true, 'usdt_price_amount' => 2_000_000,
        ]);
        $sku = "/api/v1/products/{$product->id}";
        $checkout = ['product_id' => (string) $product->id, 'quantity' => 2, 'preference' => 'usd_only', 'expected_totals' => ['USD' => '4']];
        $key = ['Idempotency-Key' => 'fixture-package'];
        $this->get($sku, $optIn)->assertJsonPath('error.code', 'not_found')->assertNotFound();
        $this->postJson('/api/v1/orders', $checkout, $optIn + $key)->assertJsonPath('error.code', 'not_found')->assertNotFound();

        $update = route('admin.products.update', $product);
        $settings = [
            'workspace_section' => 'detail',
            'workspace_version' => app(AdminProductWorkspaceData::class)->version($product->fresh(), 'detail'),
            'link_package_api_enabled' => true,
        ];
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->patchJson($update, $settings)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))->patchJson($update, $settings)
            ->assertOk()->assertJsonPath('workspace.product.link_package_api_enabled', true);
        $this->get('/api/v1/products', $auth)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $legacy->id)->assertJsonMissingPath('data.0.delivery_format');
        $this->get('/api/v1/products', $optIn)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.delivery_format', 'link_package');
        $this->get($sku, $auth + ['X-Delivery-Capabilities' => 'not_link_package'])->assertNotFound();
        $this->get($sku, $optIn)->assertOk()->assertJsonPath('data.delivery_format', 'link_package');
        $this->get(route('storefront.products.show', $product))->assertNotFound();
        $this->postJson('/api/v1/orders', $checkout, $auth + $key)->assertNotFound();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 1);
        $this->assertSame(2, $product->fresh()->stock);

        $id = $this->postJson('/api/v1/orders', $checkout, $optIn + $key)->assertCreated()
            ->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.status', 'processing')->json('data.id');
        $order = Order::findOrFail($id);
        $item = $order->orderItems()->sole();
        $this->assertTrue($item->isLinkPackage());
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 2);

        // The public create contract remains single-SKU; seed an already allocated
        // legacy item to exercise recovery of an owned mixed-format Order.
        if ($mixed) {
            $account = $order->orderItems()->create([
                'product_id' => $legacy->id, 'product_name' => $legacy->name, 'quantity' => 1, 'local_quantity' => 1,
                'unit_price' => $legacy->price_amount, 'subtotal' => $legacy->price_amount,
            ]);
            $account->stockItems()->create(['product_id' => $legacy->id, 'secret' => 'buyer@example.test | fixture-password', 'is_order_only' => true]);
        }
        $delivery = "/api/v1/orders/$id/delivery";
        $this->get($delivery, $auth)->assertOk()->assertJsonPath('data.state', 'not_ready')
            ->assertJsonPath('data.progress.state', 'review')->assertJsonPath('data.units', []);

        $reviewRoute = route('admin.manual-fulfillment-reviews.link-packages', $order->manualFulfillmentReviews()->sole());
        $inputs = LinkPackageInvoice::inputs($order);
        $inputs[$item->id]['units'][1]['paste'] .= "\n.example.test\tTRUE\t/\tFALSE\t0\tSessionId\tfixture-cookie-1";
        $item->update(['link_package_origins' => [LinkPackageInvoice::ORIGIN, 'https://example.test']]);
        if ($mixed) {
            unset($inputs[$account->id]);
        }
        unset($inputs[$item->id]['units'][2]['note']);
        $preview = $this->postJson($reviewRoute, ['operation' => 'preview', 'items' => $inputs])->assertOk();
        $this->postJson($reviewRoute, ['operation' => 'confirm', 'items' => $inputs, 'confirmation' => $preview->json('confirmation')])
            ->assertOk()->assertDontSee('fixture-link');

        $this->patchJson($update, array_replace($settings, [
            'workspace_version' => app(AdminProductWorkspaceData::class)->version($product->fresh(), 'detail'),
            'link_package_api_enabled' => false,
        ]))->assertOk()->assertJsonPath('workspace.product.link_package_api_enabled', false);
        $this->get($sku, $optIn)->assertNotFound();
        $this->postJson('/api/v1/orders', $checkout, $auth + $key)->assertOk()
            ->assertJsonPath('idempotent_replay', true)->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 2);

        $counts = fn () => array_map(fn (string $table) => DB::table($table)->count(),
            ['orders', 'payments', 'customer_usdt_balance_entries', 'inventory_movements', 'product_stock_items', 'supplier_purchases']);
        $before = $counts();
        $all = $this->get($delivery, $auth)->assertOk()->assertJsonPath('data.state', 'ready')->json('data.units');
        $packages = array_slice($all, (int) $mixed);
        $this->assertCount(2, $packages);
        $this->assertSame([1, 2], array_column($packages, 'number'));
        $this->assertSame([
            ['device' => 'mobile', 'label' => 'HP', 'url' => LinkPackageInvoice::ORIGIN.'/hp/fixture-link-1'],
            ['device' => 'tv', 'label' => 'TV', 'url' => LinkPackageInvoice::ORIGIN.'/tv/fixture-link-1'],
        ], $packages[0]['links']);
        $this->assertSame('Buka di aplikasi.', $packages[0]['note']);
        $this->assertSame(".example.test\tTRUE\t/\tFALSE\t0\tSessionId\tfixture-cookie-1", $packages[0]['cookies']);
        $this->assertArrayNotHasKey('note', $packages[1]);
        $this->assertArrayNotHasKey('cookies', $packages[1]);
        $this->assertNotSame($packages[0]['links'], $packages[1]['links']);
        foreach ($packages as $unit) {
            $this->assertSame('link_package', $unit['format']);
            $this->assertSame([], array_intersect(['text', 'email', 'password', 'access_method', 'access_value'], array_keys($unit)));
        }
        if ($mixed) {
            $this->assertSame('legacy', $all[0]['format']);
            $this->assertArrayHasKey('text', $all[0]);
        }
        $first = $this->get($delivery.'?limit=1', $auth)->assertOk()->assertJsonPath('data.state', 'ready');
        $cursor = $first->json('data.pagination.next_cursor');
        $next = $delivery.'?limit=2&cursor='.$cursor;
        $this->get($next, $auth)->assertOk()->assertJsonPath('data.units', array_slice($all, 1))
            ->assertJsonPath('data.pagination.has_more', false);
        $other = Customer::factory()->create();
        $this->get($delivery, ['Authorization' => 'Bearer '.$keys->generate($other)->takeSecret()])->assertNotFound();
        $this->assertSame($before, $counts());

        if ($mixed) {
            ProductStockItem::findOrFail($packages[0]['id'])->update(['retired_at' => now()]);
        } else {
            app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());
        }
        $this->get($next, $auth)->assertOk()->assertJsonPath('data.state', 'not_ready')->assertJsonPath('data.units', []);
    }

    public function test_manual_unlimited_checkout_and_recovery_offer_support_without_credentials(): void
    {
        $product = $this->product(0);
        $product->update(['manual_unlimited' => true]);
        $this->fundUsd(5_000_000);
        $created = $this->send($this->body($product), 'manual-claim');
        $this->assertSame(201, $created->getStatusCode());
        $data = $created->getData(true)['data'];
        $this->assertSame('paid', $data['payment_status']);
        $this->assertSame('processing', $data['status']);
        $support = $data['manual_support'];
        $this->assertSame('@Alhie02', $support['telegram']);
        $this->assertStringContainsString('account or redeem code', $support['instructions']);
        $product->update(['manual_unlimited' => false]);
        $this->assertSame($support, $this->send($this->body($product), 'manual-claim')->getData(true)['data']['manual_support']);

        $orders = app(CustomerApiOrders::class);
        $summary = $orders->detail($this->principal, $data['id'])['data'];
        $this->assertSame($support, $summary['manual_support']);
        $this->assertSame('review', $summary['fulfillment']['state']);
        $this->assertSame(0, $summary['fulfillment']['released_units']);
        $this->assertSame($support, $orders->page($this->principal, 20, null, null)['data'][0]['manual_support']);
        $delivery = $orders->delivery($this->principal, $data['id'])['data'];
        $this->assertSame($support, $delivery['manual_support']);
        $this->assertSame('not_ready', $delivery['state']);
        $this->assertSame([], $delivery['units']);
        $this->assertSame(0, ProductStockItem::whereNotNull('order_item_id')->count());
        $order = Order::findOrFail($data['id']);
        $order->update(['payment_status' => PaymentStatus::Refunded]);
        $this->assertArrayNotHasKey('manual_support', $orders->detail($this->principal, $data['id'])['data']);
        $this->assertArrayNotHasKey('manual_support', $orders->delivery($this->principal, $data['id'])['data']);
    }

    public function test_one_paid_balance_order_is_created_and_the_same_claim_replays_it_unchanged(): void
    {
        $product = $this->product();
        $this->fundUsd(5_000_000);

        $created = $this->send($this->body($product), 'claim-1');

        $this->assertSame(201, $created->getStatusCode());
        $payload = $created->getData(true);
        $this->assertFalse($payload['idempotent_replay']);
        $this->assertSame(['id', 'invoice_number', 'origin', 'status', 'payment_status', 'currency', 'amount',
            'quantity', 'product', 'created_at', 'request_id'], array_keys($payload['data']));
        $this->assertSame('api', $payload['data']['origin']);
        $this->assertSame('request-fixture', $payload['data']['request_id']);
        $this->assertSame('USD', $payload['data']['currency']);
        $this->assertSame('2', $payload['data']['amount']);
        $this->assertSame(1, $payload['data']['quantity']);
        $this->assertSame(['id' => (string) $product->id, 'name' => $product->name], $payload['data']['product']);

        $order = Order::sole();
        $this->assertSame((string) $order->id, $payload['data']['id']);
        $this->assertSame($order->order_status->value, $payload['data']['status']);
        $this->assertSame(PaymentStatus::Paid->value, $payload['data']['payment_status']);
        $this->assertSame('USDT', $order->currency);
        $this->assertSame('usd_first', $order->balance_checkout_snapshot['preference']);
        $this->assertSame('account', $order->balance_checkout_snapshot['source']);
        $claim = CustomerApiOrderClaim::sole();
        $this->assertSame($this->principal->credentialId, $claim->credential_id);
        $this->assertSame($order->id, $claim->order_id);
        $this->assertSame(CustomerApiOrderClaim::STATE_ACCEPTED, $claim->state);
        $this->assertSame($claim->id, $order->api_order_claim_id);
        $this->assertSame(3_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());
        $this->assertSame(2, InventoryMovement::where('order_id', $order->id)->count());
        $this->assertSame(1, InventoryMovement::where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->count());
        $this->assertSame(1, ProductStockItem::whereNotNull('order_item_id')->count());
        $this->assertSame(CartStatus::CheckedOut, Cart::sole()->status);
        $this->assertSame(CartOrigin::Api, Cart::sole()->origin);
        $this->assertSame($order->id, Cart::sole()->orders()->sole()->id);

        // Lost response: the same claim reconstructs the accepted Order without
        // current stock or price, even after every mutable input changed.
        $product->update(['price_amount' => 99_000, 'usdt_price_amount' => 9_000_000, 'reseller_usdt_price_amount' => 1]);
        $this->customer->forceFill(['balance_payment_preference' => BalancePaymentPreference::IdrOnly])->save();
        $replayed = $this->send($this->body($product), 'claim-1');

        $this->assertSame(200, $replayed->getStatusCode());
        $this->assertTrue($replayed->getData(true)['idempotent_replay']);
        $this->assertSame($payload['data'], $replayed->getData(true)['data']);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, Cart::count());
        Http::assertNothingSent();
    }

    public function test_sold_out_recipient_failure_does_not_rollback_purchase_and_recovers_without_charging_again(): void
    {
        $product = $this->product();
        $this->fundUsd(2_000_000);
        $notifications = app(TelegramProductNotificationService::class);
        $unavailable = Mockery::mock(TelegramProductNotificationService::class);
        $unavailable->shouldReceive('productSoldOutDeliveryBatch')->andThrow(new \RuntimeException('Recipient renderer unavailable'));
        $this->app->instance(TelegramProductNotificationService::class, $unavailable);

        $response = $this->send($this->body($product), 'sold-out-renderer');
        $this->assertSame(201, $response->getStatusCode());
        $order = Order::sole();
        $sale = InventoryMovement::where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->sole();
        try {
            app(StockNotificationDeliveryPipeline::class)->deliver($sale->id);
            $this->fail('The unavailable renderer must prevent notification delivery.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Recipient renderer unavailable', $error->getMessage());
        }

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(0, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());
        $this->assertSame(1, ProductStockItem::whereNotNull('order_item_id')->count());
        $this->app->instance(TelegramProductNotificationService::class, $notifications);
        $pipeline = app(StockNotificationDeliveryPipeline::class);
        $pipeline->materialize($sale->id);
        $recipients = DB::table('stock_notification_recipients')->where('customer_id', $this->customer->id)->get();
        $this->assertCount(1, $recipients);
        $this->assertStringContainsString($product->name, $recipients->first()->text);
        $pipeline->materialize($sale->id);
        $replay = $this->send($this->body($product), 'sold-out-renderer');
        $this->assertSame((string) $order->id, $replay->getData(true)['data']['id']);
        $this->assertSame(1, DB::table('stock_notification_recipients')->where('customer_id', $this->customer->id)->count());
        $this->assertSame(1, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(0, $product->fresh()->reserved_stock);
    }

    public function test_request_override_wins_and_an_unacknowledged_secondary_price_is_never_charged(): void
    {
        $first = $this->product();
        $second = $this->product();
        $this->fundIdr(30_000);

        // Explicit request override wins over the account preference.
        $order = $this->send(['product_id' => (string) $first->id, 'quantity' => 1,
            'preference' => 'idr_only', 'expected_totals' => ['IDR' => '15000']], 'override');
        $this->assertSame(201, $order->getStatusCode());
        $this->assertSame('IDR', $order->getData(true)['data']['currency']);
        $this->assertSame('override', Order::sole()->balance_checkout_snapshot['source']);
        $this->assertSame(15_000, app(StoreBalanceLedger::class)->snapshot($this->customer)->balance());

        // The secondary wallet is affordable but not authorized: no fallback.
        $unauthorized = $this->failure(['product_id' => (string) $second->id, 'quantity' => 1,
            'preference' => 'usd_first', 'expected_totals' => ['USD' => '2']], 'fallback-unacknowledged');
        $this->assertSame(402, $unauthorized->status);
        $this->assertSame('insufficient_funds', $unauthorized->machineCode);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, ProductStockItem::whereNull('order_item_id')->count());
        $this->assertSame(2, InventoryMovement::count());

        // Authorized secondary consent falls back inside the same locked snapshot.
        $fallback = $this->send(['product_id' => (string) $second->id, 'quantity' => 1,
            'preference' => 'usd_first', 'expected_totals' => ['USD' => '2', 'IDR' => '15000']], 'fallback-authorized');
        $this->assertSame(201, $fallback->getStatusCode());
        $this->assertSame('IDR', $fallback->getData(true)['data']['currency']);
        $this->assertSame(0, app(StoreBalanceLedger::class)->snapshot($this->customer)->balance());
        $this->assertSame(2, Order::count());
    }

    public function test_changed_payload_on_the_same_key_conflicts_and_a_rolled_back_claim_stays_retryable(): void
    {
        $product = $this->product();
        $other = $this->product();
        $this->fundUsd(2_000_000);
        $this->send($this->body($product), 'retryable');
        $cartsBefore = Cart::count();

        foreach ([
            ['product_id' => (string) $other->id, 'quantity' => 1, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) PHP_INT_MAX, 'quantity' => 1, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 2, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'preference' => 'idr_only', 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => ['USD' => '3']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => ['USD' => '2', 'IDR' => '15000']],
        ] as $index => $changed) {
            $failure = $this->failure($changed, 'retryable');
            $this->assertSame(409, $failure->status, 'changed payload '.$index);
            $this->assertSame('idempotency_conflict', $failure->machineCode);
        }

        $this->assertSame(1, Order::count());
        $this->assertSame($cartsBefore, Cart::count());
        $this->assertSame(1, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());

        // A financially rolled-back request is never an accepted claim and
        // leaves its lease recoverable for the same key.
        $failure = $this->failure($this->body($other), 'exhausted');
        $this->assertSame(402, $failure->status);
        $claim = CustomerApiOrderClaim::where('idempotency_key', 'exhausted')->sole();
        $this->assertSame(CustomerApiOrderClaim::STATE_IN_PROGRESS, $claim->state);
        $this->assertNull($claim->order_id);
        $this->assertNull($claim->attempt_token);
        $this->assertSame($cartsBefore, Cart::count());
        $this->assertSame(0, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());

        $this->fundUsd(2_000_000);
        $retried = $this->send($this->body($other), 'exhausted');
        $this->assertSame(201, $retried->getStatusCode());
        $this->assertSame(CustomerApiOrderClaim::STATE_ACCEPTED, $claim->fresh()->state);
        $this->assertSame(2, Order::count());
        $this->assertSame(2, Cart::where('status', CartStatus::CheckedOut)->count());
        $this->assertSame(0, Cart::where('origin', CartOrigin::Customer)->count());
    }

    public function test_expired_unaccepted_key_can_be_reused_only_after_safe_cleanup(): void
    {
        $first = $this->product();
        $second = $this->product();
        $this->assertSame('insufficient_funds', $this->failure($this->body($first), 'retention-seed')->machineCode);
        $seed = (array) DB::table('customer_api_order_claims')->where('idempotency_key', 'retention-seed')->first();
        unset($seed['id']);
        $seed['idempotency_key'] = 'expired-key';
        $seed['created_at'] = now()->subHours(25);
        $seed['updated_at'] = now()->subHours(25);
        $seed['lease_expires_at'] = now()->subMinute();
        DB::table('customer_api_order_claims')->insert($seed);

        $conflict = $this->failure($this->body($second), 'expired-key');
        $this->assertSame('idempotency_conflict', $conflict->machineCode);
        $this->assertSame('insufficient_funds', $this->failure($this->body($second), 'cleanup-trigger')->machineCode);
        $this->assertSame('insufficient_funds', $this->failure($this->body($second), 'expired-key')->machineCode);
        $this->assertSame(0, Order::count());
    }

    public function test_claim_capacity_is_retryable_and_expired_nonaccepted_claims_can_be_reclaimed_without_losing_replays(): void
    {
        $product = $this->product(2);
        $this->fundUsd(2_000_000);
        $accepted = $this->send($this->body($product), 'permanent-acceptance');
        $this->assertSame(201, $accepted->getStatusCode());
        $this->assertSame('insufficient_funds', $this->failure($this->body($product), 'pending-seed')->machineCode);
        $seed = (array) DB::table('customer_api_order_claims')->where('idempotency_key', 'pending-seed')->first();
        unset($seed['id']);
        $seed['created_at'] = now()->subHours(25);
        $seed['updated_at'] = now()->subHours(25);
        $seed['attempt_token'] = str_repeat('a', 32);
        $seed['lease_expires_at'] = now()->addHour();
        for ($offset = 0; $offset < 10000; $offset += 40) {
            $rows = [];
            for ($index = $offset; $index < $offset + 40; $index++) {
                $rows[] = array_merge($seed, ['idempotency_key' => 'capacity-'.$index]);
            }
            DB::table('customer_api_order_claims')->insert($rows);
        }

        $full = $this->failure($this->body($product), 'new-at-capacity');
        $this->assertSame(503, $full->status);
        $this->assertSame('temporarily_unavailable', $full->machineCode);
        $this->assertSame('5', $full->headers['Retry-After']);
        $this->assertSame($accepted->getData(true)['data']['id'], $this->send($this->body($product), 'permanent-acceptance')->getData(true)['data']['id']);

        DB::table('customer_api_order_claims')->where('idempotency_key', 'like', 'capacity-%')
            ->update(['lease_expires_at' => now()->subMinute()]);
        $retry = $this->failure($this->body($product), 'new-at-capacity');
        $this->assertSame('insufficient_funds', $retry->machineCode);
        $this->assertSame(1, Order::count());
        $this->assertSame($accepted->getData(true)['data']['id'], $this->send($this->body($product), 'permanent-acceptance')->getData(true)['data']['id']);
    }

    public function test_a_worker_that_lost_its_claim_lease_cannot_commit_a_purchase(): void
    {
        $product = $this->product();
        $this->fundUsd(5_000_000);
        CustomerApiOrderClaim::created(function (CustomerApiOrderClaim $claim): void {
            // Simulate takeover while the original worker was suspended after admission.
            DB::table('customer_api_order_claims')->where('id', $claim->id)->update([
                'attempt_token' => str_repeat('b', 32),
                'lease_expires_at' => now()->addMinute(),
            ]);
        });

        try {
            $failure = $this->failure($this->body($product), 'stale-worker');
            $this->assertSame('in_progress', $failure->machineCode);
            $this->assertSame(409, $failure->status);
        } finally {
            CustomerApiOrderClaim::flushEventListeners();
        }

        $this->assertSame(0, Order::count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, Cart::count());
        $this->assertSame(0, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());
        $this->assertSame(5_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());
        $this->assertSame(1, ProductStockItem::whereNull('order_item_id')->count());
        $this->assertSame(str_repeat('b', 32), CustomerApiOrderClaim::sole()->attempt_token);
    }

    public function test_stale_expected_totals_and_missing_primary_consent_never_charge(): void
    {
        $product = $this->product();
        $this->fundIdr(20_000);
        $this->fundUsd(5_000_000);

        $missing = $this->failure(['product_id' => (string) $product->id, 'quantity' => 1,
            'preference' => 'usd_first'], 'consent-missing');
        $this->assertSame(422, $missing->status);
        $this->assertSame('invalid_input', $missing->machineCode);

        $stale = $this->failure(['product_id' => (string) $product->id, 'quantity' => 1,
            'preference' => 'usd_first', 'expected_totals' => ['USD' => '1500000']], 'consent-stale');
        $this->assertSame(409, $stale->status);
        $this->assertSame('price_changed', $stale->machineCode);
        $this->assertSame([['currency' => 'IDR', 'total' => '15000'], ['currency' => 'USD', 'total' => '2']], $stale->details['quotes']);

        // A stale secondary rejects even when the primary wallet would cover it.
        $secondary = $this->failure(['product_id' => (string) $product->id, 'quantity' => 1,
            'preference' => 'usd_first', 'expected_totals' => ['USD' => '2', 'IDR' => '16000']], 'consent-secondary');
        $this->assertSame(409, $secondary->status);
        $this->assertSame('price_changed', $secondary->machineCode);

        $this->assertSame(0, Order::count());
        $this->assertSame(20_000, app(StoreBalanceLedger::class)->snapshot($this->customer)->balance());
        $this->assertSame(5_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());
        $this->assertSame(0, Cart::count());
        $this->assertSame(0, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());
        $this->assertSame(0, DB::table('store_balance_entries')->where('kind', 'purchase_debit')->count());
        $this->assertSame(0, CustomerApiOrderClaim::whereNotNull('order_id')->count());
    }

    public function test_malformed_body_header_and_unsupported_fields_are_rejected_before_any_claim(): void
    {
        $product = $this->product();
        $base = $this->body($product);

        foreach ([
            $base + ['inputs' => ['email' => 'x@y.z']],
            $base + ['unknown' => true],
            ['product_id' => $product->id, 'quantity' => 1, 'expected_totals' => ['USD' => '2']],
            ['product_id' => '01', 'quantity' => 1, 'expected_totals' => ['USD' => '2']],
            ['product_id' => '0', 'quantity' => 1, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 0, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 101, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 1.5, 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => '1', 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'preference' => 'mixed', 'expected_totals' => ['USD' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => ['EUR' => '2']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => ['USD' => '1.0000001']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => ['USD' => '-1']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => ['IDR' => '15.5']],
            ['product_id' => (string) $product->id, 'quantity' => 1, 'expected_totals' => []],
        ] as $index => $body) {
            $failure = $this->failure($body, 'malformed-'.$index);
            $this->assertSame(422, $failure->status, 'malformed body '.$index);
            $this->assertSame('invalid_input', $failure->machineCode);
        }

        foreach ([null, '', str_repeat('a', 129), "key\nwith-control", 'key-ñ'] as $index => $key) {
            $failure = $this->failure($base, $key);
            $this->assertSame(422, $failure->status, 'malformed header '.$index);
            $this->assertSame('invalid_input', $failure->machineCode);
        }
        foreach (['"scalar"', '["list"]', '{bad json', ''] as $index => $raw) {
            $failure = $this->failure($base, 'body-shape-'.$index, $raw);
            $this->assertSame(422, $failure->status, 'non-object body '.$index);
        }

        $this->assertSame(0, CustomerApiOrderClaim::query()->count());
        $this->assertSame(0, Order::count());
        $this->assertSame(0, Cart::count());
    }

    public function test_reseller_usd_override_above_a_zero_base_usd_price_never_charges_usd_at_checkout(): void
    {
        $product = $this->product();
        // The guard rejects this pair on write, so the malformed row is staged the
        // way legacy data exists: a zero base price that survived an override.
        $product->forceFill(['usdt_price_amount' => 0])->save();
        DB::table('products')->where('id', $product->id)->update(['reseller_usdt_price_amount' => 400_000]);
        $this->fundUsd(5_000_000);

        // The account preference is USD first, so the override amount is what the
        // customer would try to acknowledge. The quote's dollar total is 0 instead,
        // and a zero total is not even representable as consent, so the malformed
        // row can never become a dollar charge.
        $unacknowledged = $this->failure(['product_id' => (string) $product->id, 'quantity' => 1,
            'preference' => 'usd_first', 'expected_totals' => ['USD' => '0.4']], 'zero-base-usd');
        $this->assertSame(409, $unacknowledged->status);
        $this->assertSame('price_changed', $unacknowledged->machineCode);
        $this->assertContains(['currency' => 'USD', 'total' => '0'], $unacknowledged->details['quotes']);

        $zeroConsent = $this->failure(['product_id' => (string) $product->id, 'quantity' => 1,
            'preference' => 'usd_first', 'expected_totals' => ['USD' => '0']], 'zero-base-usd-zero');
        $this->assertSame(422, $zeroConsent->status);
        $this->assertSame('invalid_input', $zeroConsent->machineCode);

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Cart::count());
        $this->assertSame(5_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());
        $this->assertSame(0, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());
    }

    public function test_api_carts_stay_invisible_to_bot_and_storefront_cart_surfaces(): void
    {
        $product = $this->product();
        $this->fundUsd(5_000_000);
        $carts = app(CartService::class);
        $this->assertNull($carts->currentActiveCartFor($this->customer));

        $this->send($this->body($product), 'claim-cart');
        $apiCartId = (int) Cart::sole()->getKey();

        $this->assertNull($carts->currentActiveCartFor($this->customer));
        $botCart = $carts->activeCartFor($this->customer);
        $this->assertNotSame($apiCartId, (int) $botCart->getKey());
        $this->assertSame(CartOrigin::Customer, $botCart->origin);
        $this->assertSame(0, $botCart->cartItems()->count());
        $this->assertSame(2, Cart::count());

        // The bot "cancel active carts" write is origin-scoped exactly as the
        // Telegram cancel paths issue it and cannot touch the API cart.
        $this->customer->carts()->where('origin', CartOrigin::Customer)->where('status', CartStatus::Active)
            ->update(['status' => CartStatus::Abandoned]);
        $this->assertSame(CartStatus::CheckedOut, Cart::findOrFail($apiCartId)->status);
        $this->assertSame(CartStatus::Abandoned, $botCart->fresh()->status);

        // Customer cart mutations reject an API cart outright.
        try {
            $carts->addItem(Cart::findOrFail($apiCartId), $product, 1);
            $this->fail('An API cart accepted a customer cart mutation.');
        } catch (InvalidCartState) {
            $this->assertSame(1, Cart::findOrFail($apiCartId)->cartItems()->count());
        }

        // The storefront "resume last cart" and "current cart" surfaces use the
        // same origin filter, so an accepted API order never becomes a Web cart.
        $session = app('session.store');
        $session->put(StorefrontGuestCart::CLIENT_KEY, 'guest-client');
        $session->put('storefront.guest_customer_id', (int) $this->customer->id);
        $session->put('storefront.guest_customer_client_key', 'guest-client');
        $this->assertNull(app(StorefrontGuestCart::class)->checkoutCandidate($session));
        $this->assertNull(app(StorefrontGuestCart::class)->current($session));
    }

    public function test_unknown_product_revoked_key_and_hidden_product_fail_closed_without_mutation(): void
    {
        $product = $this->product();
        $hidden = Product::factory()->create(['is_active' => false, 'price_amount' => 15_000, 'usdt_price_amount' => 2_000_000]);
        ProductStockItem::create(['product_id' => $hidden->id, 'secret' => 'hidden-secret']);
        $this->fundUsd(5_000_000);

        $missing = $this->failure($this->body(['id' => PHP_INT_MAX]), 'missing-product');
        $this->assertSame(404, $missing->status);
        $this->assertSame('not_found', $missing->machineCode);
        $this->assertSame(0, CustomerApiOrderClaim::query()->count());

        $notPublic = $this->failure($this->body($hidden), 'hidden-product');
        $this->assertSame(404, $notPublic->status);
        $this->assertSame('not_found', $notPublic->machineCode);
        $this->assertSame(0, CustomerApiOrderClaim::query()->count());
        $hidden->delete();
        $deleted = $this->failure($this->body($hidden), 'deleted-product');
        $this->assertSame($missing->status, $deleted->status);
        $this->assertSame($missing->machineCode, $deleted->machineCode);
        $this->assertSame(0, CustomerApiOrderClaim::query()->count());

        // An unavailable Product must not reserve the key and reveal its existence.
        $this->fundUsd(2_000_000);
        $accepted = $this->send($this->body($product), 'hidden-product');
        $this->assertSame(201, $accepted->getStatusCode());
        $product->delete();
        $replay = $this->send($this->body($product), 'hidden-product');
        $this->assertSame(200, $replay->getStatusCode());
        $this->assertSame($accepted->getData(true)['data']['id'], $replay->getData(true)['data']['id']);
        $product = $this->product();

        app(CustomerApiCredentials::class)->disable($this->customer);
        $revoked = $this->failure($this->body($product), 'revoked-key');
        $this->assertSame(401, $revoked->status);
        $this->assertSame('unauthenticated', $revoked->machineCode);

        $this->assertSame(1, Order::count());
        $this->assertSame(1, Cart::count());
        $this->assertSame(1, CustomerApiOrderClaim::query()->whereNotNull('order_id')->count());
        $this->assertSame(5_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($this->customer)->balanceMicro());
        $this->assertSame(1, DB::table('customer_usdt_balance_entries')->where('kind', 'purchase_debit')->count());
    }

    public function test_claim_and_order_api_origin_identity_are_immutable(): void
    {
        $product = $this->product();
        $this->fundUsd(5_000_000);
        $this->send($this->body($product), 'claim-immutable');
        $claim = CustomerApiOrderClaim::sole();
        $order = Order::sole();
        $cart = Cart::sole();

        foreach ([['fingerprint' => str_repeat('a', 64)], ['quantity' => 2],
            ['state' => CustomerApiOrderClaim::STATE_IN_PROGRESS], ['order_id' => null]] as $dirty) {
            try {
                $claim->forceFill($dirty)->save();
                $this->fail('Claim identity mutation was accepted: '.json_encode($dirty));
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
        try {
            $claim->delete();
            $this->fail('Claim deletion was accepted.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        try {
            $order->forceFill(['api_order_claim_id' => null])->save();
            $this->fail('Order API origin mutation was accepted.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        try {
            $cart->forceFill(['origin' => CartOrigin::Customer])->save();
            $this->fail('Cart origin mutation was accepted.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->assertSame('claim-immutable', $claim->fresh()->idempotency_key);
        $this->assertSame($claim->id, $order->fresh()->api_order_claim_id);
        $this->assertSame(CartOrigin::Api, $cart->fresh()->origin);
    }

    public function test_model_rejects_acceptance_without_an_order_on_create_and_update(): void
    {
        $product = $this->product();
        $this->assertSame('insufficient_funds', $this->failure($this->body($product), 'invalid-acceptance')->machineCode);
        $claim = CustomerApiOrderClaim::sole();

        foreach ([false, true] as $creating) {
            $invalid = $creating ? $claim->replicate() : $claim->fresh();
            $invalid->forceFill(['state' => CustomerApiOrderClaim::STATE_ACCEPTED, 'order_id' => null]);
            try {
                $invalid->save();
                $this->fail('An acceptance without an Order was saved.');
            } catch (LogicException $error) {
                $this->assertSame('Customer API order claim acceptance requires exactly one Order.', $error->getMessage());
            }
        }

        $this->assertSame(CustomerApiOrderClaim::STATE_IN_PROGRESS, $claim->fresh()->state);
        $this->assertNull($claim->fresh()->order_id);
    }

    /**
     * @param  array<string, mixed>|Product  $product
     * @return array<string, mixed>
     */
    private function body(array|Product $product): array
    {
        $id = $product instanceof Product ? $product->id : $product['id'];

        return ['product_id' => (string) $id, 'quantity' => 1, 'expected_totals' => ['USD' => '2']];
    }

    private function product(int $stock = 1): Product
    {
        $product = Product::factory()->create(['price_amount' => 15_000, 'usdt_price_amount' => 2_000_000, 'stock' => $stock, 'reserved_stock' => 0]);
        for ($index = 0; $index < $stock; $index++) {
            ProductStockItem::create(['product_id' => $product->id, 'secret' => 'api-order-secret-'.$product->id.'-'.$index]);
        }

        return $product;
    }

    private function fundIdr(int $amount): void
    {
        $sequence = ++$this->fundingSequence;
        app(StoreBalanceLedger::class)->creditTopUp($this->customer, $amount, 'api-fixture-idr-'.$sequence, 'api-fixture-idr-'.$sequence);
    }

    private function fundUsd(int $micro): void
    {
        $sequence = ++$this->fundingSequence;
        app(CustomerUsdtBalanceLedger::class)->creditVerifiedTopUp(
            $this->customer,
            new VerifiedUsdtFunding($this->customer->id, UsdtMicroAmount::fromUnits($micro), 'api-fixture-usd-'.$sequence, 'api-fixture-receipt-'.$sequence, 'v1'),
            'api-fixture-usd-'.$sequence,
        );
    }

    private function send(array $body, ?string $key, ?string $raw = null): JsonResponse
    {
        $request = Request::create('/api/v1/orders', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw ?? json_encode($body, JSON_THROW_ON_ERROR));
        if ($key !== null) {
            $request->headers->set('Idempotency-Key', $key);
        }
        $request->attributes->set('customer_api_principal', $this->principal);
        $request->attributes->set('customer_api_request_id', 'request-fixture');

        return app()->call([app(CustomerApiOrderController::class), 'store'], ['request' => $request]);
    }

    private function failure(array $body, ?string $key, ?string $raw = null): CustomerApiFailure
    {
        try {
            $this->send($body, $key, $raw);
        } catch (CustomerApiFailure $failure) {
            return $failure;
        }

        $this->fail('An unsafe API order request was accepted.');
    }
}
