<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Exceptions\InvalidOrderTransition;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\ProductSupplierSource;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierFulfillment;
use App\Models\SupplierPricePolicy;
use App\Models\SupplierPurchase;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use App\Services\Suppliers\SupplierAvailability;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierClient;
use App\Services\Suppliers\SupplierFulfillmentService;
use App\Services\Suppliers\SupplierResponseSink;
use App\Services\Suppliers\SupplierUnavailable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class MwApiSupplierTest extends NonTransactionalDatabaseTestCase
{
    private const BASE = 'https://telebot.mwapi.dev/api/reseller';

    private const KEY = 'rsk_fixture_not_live';

    private const GOODS = ['key-first', 'key-second'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['cache.default' => 'array', 'cache.limiter' => 'array']);
        Cache::flush();
        RateLimiterFacade::swap(new RateLimiter(Cache::store('array')));
        Http::preventStrayRequests();
    }

    public function test_sync_and_paid_purchase_deliver_two_order_owned_units_once(): void
    {
        [$supplier, $sku, $fulfillment] = $this->paidFixture(fn () => Http::response($this->purchasePayload()));
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $service->process($fulfillment->id);

        $purchase = SupplierPurchase::sole();
        $this->assertSame('5012', $purchase->supplier_order_id);
        $this->assertSame(3_600_000, $purchase->actual_cost_micros);
        $this->assertSame(21_400_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(OrderStatus::Completed, $fulfillment->order->order_status);
        $units = $fulfillment->orderItem->stockItems()->orderBy('id')->get();
        $this->assertSame(self::GOODS, $units->pluck('secret')->all());
        $this->assertSame([$purchase->id, $purchase->id], $units->pluck('supplier_purchase_id')->all());
        $this->assertSame(['GET /info', 'GET /info', 'POST /buy'], Http::recorded()
            ->map(fn (array $pair): string => $pair[0]->method().' '.substr($pair[0]->url(), strlen(self::BASE)))->all());
    }

    public function test_buy_response_survives_rolled_back_finalization_without_replaying(): void
    {
        [$supplier, $sku, $fulfillment] = $this->paidFixture(fn () => Http::response($this->purchasePayload()));
        $service = app(SupplierFulfillmentService::class);
        $failOnce = true;
        Event::listen('eloquent.creating: '.ProductStockItem::class, function () use (&$failOnce): void {
            if ($failOnce) {
                $failOnce = false;

                throw new RuntimeException('fixture allocation interrupted');
            }
        });

        try {
            $service->process($fulfillment->id);
            $this->fail('The fixture must interrupt finalization.');
        } catch (RuntimeException $exception) {
            $this->assertSame('fixture allocation interrupted', $exception->getMessage());
        }

        $purchase = SupplierPurchase::sole();
        $dispatch = DB::table('supplier_purchase_dispatches')->where('supplier_purchase_id', $purchase->id);
        $journal = $dispatch->value('response_payload');
        $this->assertIsString($journal);
        $this->assertStringNotContainsString(self::GOODS[0], $journal);
        $this->assertSame(self::GOODS, json_decode(Crypt::decryptString($journal), true, flags: JSON_THROW_ON_ERROR)['deliveries']);
        $this->assertNull($purchase->committed_at);
        $this->assertSame(25_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(2, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, ProductStockItem::count());

        $this->travel(3)->minutes();
        $service->process($fulfillment->id);

        $this->assertSame(OrderStatus::Completed, $fulfillment->order->order_status);
        $this->assertSame(self::GOODS, $fulfillment->orderItem->stockItems()->orderBy('id')->get()->pluck('secret')->all());
        $this->assertSame(21_400_000, $supplier->fresh()->balance_micros);
        $this->assertNotNull($purchase->fresh()->committed_at);
        $this->assertNull($dispatch->value('response_payload'));
        Http::assertSentCount(3);
    }

    public static function unknownPurchases(): array
    {
        return [
            'timeout' => [null, [], null, null],
            'server error' => [500, [], null, null],
            'bad gateway' => [502, [], null, null],
            'unknown conflict' => [409, [], null, null],
            'wrong product' => [200, ['product_id' => 99], null, null],
            'wrong quantity' => [200, ['quantity' => 3], '5012', null],
            'wrong currency' => [200, ['currency' => 'VND'], '5012', null],
            'missing total' => [200, ['total_price' => null], '5012', null, self::GOODS],
            'decimal total' => [200, ['total_price' => 3_600_000.1], '5012', null, self::GOODS],
            'total mismatch' => [200, ['total_price' => 1], '5012', null, self::GOODS],
            'overflowing total' => [200, ['unit_price' => PHP_INT_MAX], '5012', null, self::GOODS],
            'missing goods' => [200, ['items' => []], '5012', 3_600_000],
            'numeric-key object instead of list' => [200, ['items' => (object) self::GOODS], '5012', 3_600_000],
            'decimal instead of credential' => [200, ['items' => [1.25, self::GOODS[1]]], '5012', 3_600_000, [self::GOODS[1]]],
            'oversized credential' => [200, ['items' => [str_repeat('x', 8_193), self::GOODS[1]]], '5012', 3_600_000, [str_repeat('x', 8_193), self::GOODS[1]]],
            'duplicate goods' => [200, ['items' => ['duplicate', 'duplicate']], '5012', 3_600_000, ['duplicate', 'duplicate']],
        ];
    }

    #[DataProvider('unknownPurchases')]
    public function test_unconfirmed_purchase_never_replays_or_delivers(?int $status, array $overrides, ?string $orderId, ?int $cost, ?array $evidence = null): void
    {
        $attempts = 0;
        [$supplier, $sku, $fulfillment] = $this->paidFixture(function () use ($status, $overrides, &$attempts) {
            $attempts++;

            return match ($status) {
                null => throw new ConnectionException('fixture timeout'),
                200 => Http::response($this->purchasePayload($overrides)),
                default => Http::response(['error' => 'unknown'], $status),
            };
        });
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $this->travel(3)->minutes();
        $service->recover();
        $service->process($fulfillment->id);

        $purchase = SupplierPurchase::sole();
        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame($orderId, $purchase->supplier_order_id);
        $this->assertSame($cost, $purchase->actual_cost_micros);
        $this->assertSame($cost === null ? 3_600_000 : 0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame($cost === null ? 2 : 0, $sku->fresh()->reserved_quantity);
        $this->assertSame($evidence, $purchase->delivery_payload);
        $this->assertNull($purchase->trusted_delivery_payload);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame(OrderStatus::Processing, $fulfillment->order->order_status);
        try {
            $service->recoverOrder($fulfillment->id, '5012');
            $this->fail('MWAPI offers no exact order lookup.');
        } catch (InvalidOrderTransition) {
            $this->assertNull($purchase->fresh()->lease_expires_at);
        }
        $this->assertSame(1, $attempts);
        Http::assertSentCount($status === null ? 2 : 3);
    }

    public static function rejectedPurchases(): array
    {
        return [[402, 'insufficient_balance'], [409, 'insufficient_stock'], [422, 'unsupported_currency']];
    }

    #[DataProvider('rejectedPurchases')]
    public function test_documented_rejection_releases_undebited_hold(int $status, string $error): void
    {
        [$supplier, $sku, $fulfillment] = $this->paidFixture(fn () => Http::response(['error' => $error], $status));
        app(SupplierFulfillmentService::class)->process($fulfillment->id);

        $this->assertSame('rejected', SupplierPurchase::sole()->state);
        $this->assertSame(25_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(0, ProductStockItem::count());
        Http::assertSentCount(3);
    }

    public function test_price_increase_in_fresh_info_releases_the_hold_without_buying(): void
    {
        [$supplier, $sku, $fulfillment] = $this->paidFixture(
            fn () => Http::response($this->purchasePayload()),
            fn () => Http::response(self::catalogPayload(['unit_price' => 1_800_001])),
        );
        app(SupplierFulfillmentService::class)->process($fulfillment->id);

        $purchase = SupplierPurchase::sole();
        $this->assertSame('rejected', $purchase->state);
        $this->assertSame('preflight_price_increased', $purchase->last_error);
        $this->assertSame(25_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public static function unsafePreflights(): array
    {
        $catalog = self::catalogPayload();
        $row = $catalog['products'][0];

        return [
            'read timeout' => [null, 'transport'],
            'wrong SKU' => [self::catalogPayload(['product_id' => 99]), 'product_unavailable'],
            'string SKU' => [self::catalogPayload(['product_id' => '12']), 'product_unavailable'],
            'duplicate SKU' => [array_replace($catalog, ['products' => [$row, $row]]), 'invalid_payload'],
            'numeric-key products object' => [array_replace($catalog, ['products' => (object) [$row]]), 'invalid_payload'],
            'oversized JSON structure' => [$catalog + ['padding' => array_fill(0, 50_001, 0)], 'invalid_payload'],
            'wrong currency' => [self::catalogPayload(['currency' => 'VND']), 'currency_mismatch'],
            'string unit price' => [self::catalogPayload(['unit_price' => '1800000']), 'invalid_payload'],
            'stock fell' => [self::catalogPayload(['available' => 1]), 'insufficient_stock'],
            'wallet balance fell' => [array_replace($catalog, ['balance_micro' => 3_599_999]), 'insufficient_balance'],
        ];
    }

    #[DataProvider('unsafePreflights')]
    public function test_preflight_failure_never_dispatches_buy(?array $payload, string $error): void
    {
        $reads = 0;
        Http::fake([
            self::BASE.'/info' => function () use (&$reads, $payload) {
                $reads++;
                if ($payload === null) {
                    throw new ConnectionException('fixture timeout');
                }

                return Http::response($payload);
            },
            self::BASE.'/buy' => Http::response($this->purchasePayload()),
        ]);
        [$supplier, $sku] = $this->adapterFixture();
        $result = app(SupplierClient::class)->purchase($supplier, $sku, 2, 'fixture', 3_600_000);

        $this->assertSame('rejected', $result->outcome);
        $this->assertSame('preflight_'.$error, $result->errorCode);
        $this->assertSame(1, $reads);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_catalog_sync_excludes_bad_names_without_dropping_valid_multibyte_rows(): void
    {
        $catalog = self::catalogPayload();
        $row = $catalog['products'][0];
        $name = str_repeat("\u{20000}", 255);
        $catalog['products'] = [
            array_replace($row, ['name' => $name]),
            array_replace($row, ['product_id' => 21, 'name' => $name.'x']),
            array_replace($row, ['product_id' => 22, 'name' => "invalid\0name"]),
            array_replace($row, ['product_id' => 23, 'name' => self::KEY]),
            array_replace($row, ['product_id' => 24, 'name' => 1.25]),
        ];
        Http::fake([self::BASE.'/info' => Http::response($catalog)]);
        $supplier = $this->supplier();

        $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier));
        $sku = SupplierCatalogItem::where('supplier_id', $supplier->id)->sole();
        $this->assertSame('12', $sku->external_id);
        $this->assertSame($name, $sku->name);
    }

    public function test_charge_above_order_cap_is_recorded_without_delivering(): void
    {
        [$supplier, $sku, $fulfillment] = $this->paidFixture(
            fn () => Http::response($this->purchasePayload(['unit_price' => 2_500_000, 'total_price' => 5_000_000])),
        );
        app(SupplierFulfillmentService::class)->process($fulfillment->id);

        $purchase = SupplierPurchase::sole();
        $this->assertSame('review', $purchase->state);
        $this->assertSame('cost_mismatch', $fulfillment->fresh()->last_error);
        $this->assertSame(20_000_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(OrderStatus::Processing, $fulfillment->order->order_status);
        $this->assertSame(0, ProductStockItem::count());
        Http::assertSentCount(3);
    }

    public function test_post_dispatch_cooldown_failure_never_proves_no_mwapi_purchase(): void
    {
        Http::fake([
            self::BASE.'/info' => Http::response(self::catalogPayload()),
            self::BASE.'/buy' => function () {
                Cache::shouldReceive('lock')->once()->andThrow(new RuntimeException('fixture cooldown failure'));

                return Http::response(['error' => 'rate limited'], 429);
            },
        ]);
        [$supplier, $sku] = $this->adapterFixture();
        $result = app(SupplierClient::class)->purchase($supplier, $sku, 2, 'fixture', 3_600_000);

        $this->assertSame('ambiguous', $result->outcome);
        Http::assertSentCount(2);
    }

    public function test_buy_requires_a_durable_cost_and_caps_quantity_before_transport(): void
    {
        Http::fake();
        [$supplier, $sku] = $this->adapterFixture();
        $client = app(SupplierClient::class);

        $this->assertSame('preflight_expected_cost_missing', $client->purchase($supplier, $sku, 2, 'fixture')->errorCode);
        $this->assertSame('unsupported_product', $client->purchase($supplier, $sku, 51, 'fixture', 91_800_000)->errorCode);
        Http::assertNothingSent();
    }

    public function test_maximum_quantity_of_bounded_credentials_is_deliverable(): void
    {
        $items = array_map(fn (int $index): string => str_pad((string) $index, 8_192, 'x'), range(1, 50));
        Http::fake([
            self::BASE.'/info' => Http::response(array_replace(self::catalogPayload(['unit_price' => 1_000_000, 'available' => 50]), ['balance_micro' => 50_000_000])),
            self::BASE.'/buy' => Http::response($this->purchasePayload(['quantity' => 50, 'items' => $items, 'unit_price' => 1_000_000, 'total_price' => 50_000_000])),
        ]);
        [$supplier, $sku] = $this->adapterFixture();
        $result = app(SupplierClient::class)->purchase($supplier, $sku, 50, 'fixture', 51_000_000);

        $this->assertSame('delivered', $result->outcome);
        $this->assertTrue($result->deliveryTrusted);
        $this->assertSame($items, $result->deliveries);
    }

    public function test_oversized_buy_response_cannot_prove_rejection(): void
    {
        [$supplier, $sku, $fulfillment] = $this->paidFixture(fn () => Http::response([
            'error' => 'insufficient_stock', 'padding' => str_repeat('x', 2_097_152),
        ], 409));
        $service = app(SupplierFulfillmentService::class);
        $service->process($fulfillment->id);
        $this->travel(3)->minutes();
        $service->process($fulfillment->id);

        $this->assertSame('ambiguous', SupplierPurchase::sole()->state);
        $this->assertSame(3_600_000, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(2, $sku->fresh()->reserved_quantity);
        Http::assertSentCount(3);
    }

    public function test_decoded_response_sink_aborts_and_closes_at_the_byte_limit(): void
    {
        $sink = new SupplierResponseSink(8);
        $sink->write('abcd');
        $sink->write('efgh');
        $this->assertSame('abcdefgh', (string) $sink);

        try {
            $sink->write('i');
            $this->fail('The next decoded byte must abort the transfer.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('invalid_payload', $exception->errorCode);
            $this->assertFalse($sink->isWritable());
        }
    }

    private function paidFixture(callable $buy, ?callable $preflight = null): array
    {
        $reads = 0;
        Http::fake([
            self::BASE.'/info' => function ($request) use (&$reads, $preflight) {
                $this->assertSame('GET', $request->method());
                $this->assertTrue($request->hasHeader('X-Api-Key', self::KEY));

                return ++$reads > 1 && $preflight !== null ? $preflight() : Http::response(self::catalogPayload());
            },
            self::BASE.'/buy' => function ($request) use ($buy) {
                $this->assertSame('POST', $request->method());
                $this->assertTrue($request->hasHeader('X-Api-Key', self::KEY));
                $this->assertFalse($request->hasHeader('Idempotency-Key'));
                $this->assertSame(['items' => [['product_id' => 12, 'quantity' => 2]]], $request->data());

                return $buy();
            },
        ]);
        $supplier = $this->supplier();
        $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier));
        $items = SupplierCatalogItem::where('supplier_id', $supplier->id)->get()->keyBy('external_id');
        $this->assertSame([12, 13], $items->keys()->sort()->values()->all());
        $this->assertFalse($items[13]->orderable);
        $sku = $items[12];
        $this->assertSame(1_800_000, $sku->unit_price_micros);
        $this->assertSame(37, $sku->stock);

        $product = Product::factory()->create(['stock' => 0, 'reserved_stock' => 0, 'price_amount' => 40_000]);
        SupplierPricePolicy::create(['product_id' => $product->id, 'mode' => 'manual', 'minimum_profit_idr' => 500, 'rounding_idr' => 1]);
        ProductSupplierSource::create(['product_id' => $product->id, 'supplier_catalog_item_id' => $sku->id, 'is_active' => true, 'priority' => 0]);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);
        $cart = Cart::factory()->create(['expires_at' => now()->addHour()]);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 2]);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        Http::assertSentCount(1);
        app(OrderLifecycle::class)->applyManualCompletion($order);

        return [$supplier, $sku, SupplierFulfillment::where('order_id', $order->id)->sole()];
    }

    private function supplier(): Supplier
    {
        return Supplier::forceCreate(['name' => 'MWAPI Reseller', 'provider' => 'mwapi', 'api_key' => self::KEY, 'currency' => 'USDT', 'currency_confirmed' => true, 'exchange_rate_idr' => 16_000, 'is_active' => true]);
    }

    private function adapterFixture(): array
    {
        $supplier = $this->supplier();
        $sku = new SupplierCatalogItem(['supplier_id' => $supplier->id, 'external_id' => '12', 'currency' => 'USDT', 'orderable' => true, 'requires_input' => false]);

        return [$supplier, $sku];
    }

    private static function catalogPayload(array $productOverrides = []): array
    {
        return ['currency' => 'USDT', 'balance_micro' => 25_000_000, 'products' => [
            array_replace(['product_id' => 12, 'name' => 'Supplier product', 'currency' => 'USDT', 'unit_price' => 1_800_000, 'list_price' => 2_000_000, 'available' => 37], $productOverrides),
            ['product_id' => 13, 'name' => 'Sold out', 'currency' => 'USDT', 'unit_price' => 2_000_000, 'available' => 0],
            ['product_id' => 15, 'name' => 'Unsupported', 'currency' => 'VND', 'unit_price' => 50_000, 'available' => 3],
        ]];
    }

    private function purchasePayload(array $overrides = []): array
    {
        return ['balance_micro' => 21_400_000, 'orders' => [array_replace([
            'order_id' => 5012, 'product_id' => 12, 'quantity' => 2, 'currency' => 'USDT',
            'unit_price' => 1_800_000, 'total_price' => 3_600_000, 'items' => self::GOODS,
        ], $overrides)]];
    }
}
