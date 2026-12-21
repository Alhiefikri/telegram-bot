<?php

namespace Tests\Feature;

use App\Enums\SupplierProvider;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Services\Suppliers\SupplierClient;
use App\Services\Suppliers\SupplierPricing;
use App\Services\Suppliers\SupplierUnavailable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'cache.limiter' => 'array']);
        Cache::flush();
        \Illuminate\Support\Facades\RateLimiter::swap(new RateLimiter(Cache::store('array')));
        Http::preventStrayRequests();
    }

    private function fake(?callable $callback = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($callback);
    }

    private function supplier(string $provider): Supplier
    {
        return (new Supplier)->forceFill([
            'id' => 123, 'name' => 'Private test supplier', 'provider' => $provider,
            'api_key' => 'fixture-key-not-live', 'currency' => $provider === 'prodseller' ? 'USDT' : 'USD',
            'currency_confirmed' => true, 'is_active' => true,
        ]);
    }

    private function item(Supplier $supplier, array $overrides = []): SupplierCatalogItem
    {
        return (new SupplierCatalogItem)->forceFill(array_replace([
            'id' => 77, 'supplier_id' => $supplier->id, 'external_id' => 'sku-1',
            'currency' => $supplier->currency, 'orderable' => true, 'requires_input' => false,
        ], $overrides));
    }

    private static function fixture(string $provider): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Unit/Suppliers/fixtures/'.$provider.'.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function test_catalog_snapshot_respects_the_callers_expired_transport_budget(): void
    {
        $this->fake(fn () => Http::response(['unexpected' => true]));
        foreach (['prodseller', 'akunding'] as $provider) {
            $supplier = $this->supplier($provider)->forceFill(['currency' => 'USDT']);
            try {
                app(SupplierClient::class)->snapshot($supplier, hrtime(true) - 1);
                $this->fail('An expired transport budget cannot start supplier HTTP.');
            } catch (SupplierUnavailable $exception) {
                $this->assertSame('snapshot_timeout', $exception->errorCode);
            }
        }
        Http::assertNothingSent();
    }

    public function test_csxstore_completed_purchase_and_exact_order_read_are_trusted(): void
    {
        $supplier = $this->supplier('csxstore');
        $this->fake(fn () => Http::response([
            'success' => true, 'status' => 'completed', 'order_id' => 'cs-test-order',
            'service_id' => 'sku-1', 'quantity' => 1, 'total_cost' => '0.01',
            'products' => ['synthetic-account-unit'],
        ]));
        $client = app(SupplierClient::class);
        foreach ([$client->purchase($supplier, $this->item($supplier), 1, 'checkout-1'), $client->order($supplier, 'cs-test-order', 'sku-1')] as $result) {
            $this->assertSame('delivered', $result->outcome);
            $this->assertTrue($result->identityTrusted);
            $this->assertTrue($result->deliveryTrusted);
            $this->assertSame(10000, $result->costMicros);
        }
    }

    public function test_csxstore_completed_without_success_or_matching_identity_does_not_authorize_delivery(): void
    {
        $supplier = $this->supplier('csxstore');
        foreach ([['success' => false], ['success' => null], ['service_id' => 'wrong-sku'], ['order_id' => 'wrong-order']] as $override) {
            $this->fake(fn () => Http::response(array_replace([
                'success' => true, 'status' => 'completed', 'order_id' => 'cs-test-order',
                'service_id' => 'sku-1', 'quantity' => 1, 'total_cost' => '0.01',
                'products' => ['synthetic-account-unit'],
            ], $override)));
            $result = app(SupplierClient::class)->order($supplier, 'cs-test-order', 'sku-1');
            $this->assertSame('ambiguous', $result->outcome);
            $this->assertFalse($result->identityTrusted);
            $this->assertFalse($result->deliveryTrusted);
        }
    }

    public static function providers(): array
    {
        // Provider-specific contracts are covered by their dedicated suites.
        return array_map(static fn ($provider) => [$provider->value], array_filter(SupplierProvider::cases(), fn ($provider) => ! in_array($provider, [SupplierProvider::Canboso, SupplierProvider::Nastele, SupplierProvider::MiraiApi, SupplierProvider::Akunding, SupplierProvider::MwApi], true)));
    }

    #[DataProvider('providers')]
    public function test_catalog_purchase_and_known_order_contracts(string $provider): void
    {
        $supplier = $this->supplier($provider);
        $fixture = self::fixture($provider);
        $base = $provider === 'toolorax'
            ? 'https://toolorax.shop/shop-api/v1'
            : SupplierProvider::from($provider)->baseUrl();
        $purchasePath = in_array($provider, ['prodseller', 'toolorax'], true) ? '/orders' : '/order';
        $externalId = $provider === 'toolorax' ? '4' : 'sku-1';
        $this->fake(function ($request, $options) use ($base, $fixture, $provider, $purchasePath) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($request->hasHeader($provider === 'toolorax' ? 'X-Shop-API-Key' : 'X-API-Key', 'fixture-key-not-live'));
            if ($request->method() === 'POST') {
                $this->assertSame($base.$purchasePath, $request->url());
                $this->assertSame(2, $request['quantity']);
                $bodyKey = match ($provider) {
                    'prodseller' => 'productId',
                    'toolorax' => 'product_id',
                    default => 'service_id',
                };
                $this->assertSame($provider === 'toolorax' ? 4 : 'sku-1', $request[$bodyKey]);
                if ($provider === 'prodseller' || $provider === 'nystore') {
                    $this->assertTrue($request->hasHeader('Idempotency-Key', 'checkout-1'));
                } else {
                    $this->assertFalse($request->hasHeader('Idempotency-Key'));
                }
                if ($provider === 'nystore') {
                    $this->assertFalse($request['precheck']);
                    $this->assertFalse($request['include_proofs']);
                } elseif ($provider === 'aivault') {
                    $this->assertSame('checkout-1', $request['external_order_id']);
                    $this->assertArrayNotHasKey('accept_normal_price', $request->data());
                } else {
                    $this->assertArrayNotHasKey('external_order_id', $request->data());
                }

                return Http::response($fixture['purchase'], 201);
            }

            return Http::response(match ($request->url()) {
                $base.'/me', $base.'/balance' => $fixture['account'],
                $base.'/products' => $fixture['catalog'],
                $base.'/products/sku-1' => $fixture['product_detail'],
                $base.$purchasePath.'/order-1' => $fixture['order'],
            });
        });
        $client = app(SupplierClient::class);
        $snapshot = $client->snapshot($supplier);
        $this->assertSame($fixture['balance_micros'], $snapshot->balanceMicros);
        $this->assertSame($supplier->currency, $snapshot->currency);
        $product = $snapshot->products[0];
        $this->assertSame($externalId, $product->externalId);
        $this->assertSame($fixture['stock'], $product->stock);
        $this->assertSame($fixture['price_micros'], $product->unitPriceMicros);
        $this->assertTrue($product->orderable);
        if ($provider === 'warzone' || $provider === 'aivault') {
            $this->assertSame(450_000, $product->priceTiers[1]['unit_price_micros']);
        }
        if ($provider === 'aivault') {
            $this->assertSame([['min' => 500, 'percent_basis_points' => 500]], $product->bulkDiscounts);
        }
        $purchase = $client->purchase($supplier, $this->item($supplier, ['external_id' => $externalId]), 2, 'checkout-1');
        $this->assertSame('delivered', $purchase->outcome);
        $this->assertSame('order-1', $purchase->orderId);
        $this->assertSame(2, $purchase->quantity);
        $this->assertSame($fixture['cost_micros'], $purchase->costMicros);
        $this->travel(2)->seconds();
        $known = $client->order($supplier, 'order-1');
        $this->assertSame('delivered', $known->outcome);
        $this->assertSame($purchase->deliveries, $known->deliveries);
        $this->assertSame($purchase->costMicros, $known->costMicros);
        Http::assertSentCount($provider === 'prodseller' ? 5 : 4);
    }

    #[DataProvider('providers')]
    public function test_transport_conflicts_and_unknown_server_failures_are_one_shot_ambiguous(string $provider): void
    {
        $supplier = $this->supplier($provider);
        $item = $this->item($supplier, $provider === 'toolorax' ? ['external_id' => '4'] : []);
        $client = app(SupplierClient::class);
        foreach ([409, 500, 502] as $status) {
            Cache::flush();
            $this->fake(fn () => Http::response(['error' => 'unverified failure fixture-key-not-live'], $status));
            $result = $client->purchase($supplier, $item, 1, 'checkout-1');
            $this->assertSame('ambiguous', $result->outcome);
            $this->assertStringNotContainsString('fixture-key-not-live', json_encode($result));
            Http::assertSentCount(1);
        }
        Cache::flush();
        $this->fake(fn () => throw new ConnectionException('secret fixture-key-not-live / full response'));
        $result = $client->purchase($supplier, $item, 1, 'checkout-1');
        $this->assertSame('ambiguous', $result->outcome);
        $this->assertSame('transport', $result->errorCode);
        Http::assertSentCount(0);
    }

    public function test_documented_warzone_no_purchase_failures_allow_safe_rejection(): void
    {
        $supplier = $this->supplier('warzone');
        foreach ([400, 429, 503] as $status) {
            Cache::flush();
            $this->fake(fn () => Http::response(['error' => 'private provider diagnostic'], $status));
            $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1');
            $this->assertSame('rejected', $result->outcome);
            Http::assertSentCount(1);
        }
    }

    public function test_documented_aivault_atomic_rollback_and_buffer_conflict_are_rejected_without_override(): void
    {
        $supplier = $this->supplier('aivault');
        foreach ([[500, 'internal_error'], [409, 'Buffer Stock Conflict']] as [$status, $error]) {
            Cache::flush();
            $this->fake(fn () => Http::response(['error' => $error], $status));
            $this->assertSame('rejected', app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1')->outcome);
            Http::assertSent(fn ($request) => ! array_key_exists('accept_normal_price', $request->data()));
            Http::assertSentCount(1);
        }
    }

    public function test_nystore_pending_purchase_keeps_saved_order_identity_for_recovery(): void
    {
        $supplier = $this->supplier('nystore');
        $this->fake(fn () => Http::response([
            'success' => true, 'order_id' => 'order-9', 'order_status' => 'pending',
            'requested_quantity' => 1, 'delivered_quantity' => 0, 'charged_amount' => 1.0, 'products' => [],
        ]));
        $client = app(SupplierClient::class);
        $pending = $client->purchase($supplier, $this->item($supplier), 1, 'checkout-1');
        $this->assertSame('pending', $pending->outcome);
        $this->assertSame('order-9', $pending->orderId);
        $this->assertTrue($pending->identityTrusted);
        $this->assertFalse($pending->deliveryTrusted);

        $this->travel(2)->seconds();
        $this->fake(fn () => Http::response(['success' => true, 'order' => [
            'order_id' => 'order-9', 'service_id' => 'sku-1', 'quantity' => 1, 'amount' => 1.0,
            'status' => 'success', 'delivered_products' => ['DELIVERED-UNIT'],
        ]]));
        $read = $client->order($supplier, 'order-9', 'sku-1');
        $this->assertSame('delivered', $read->outcome);
        $this->assertSame(['DELIVERED-UNIT'], $read->deliveries);
    }

    public function test_nystore_503_verification_pending_keeps_the_saved_order_identity(): void
    {
        $supplier = $this->supplier('nystore');
        $this->fake(fn () => Http::response([
            'success' => false, 'error' => 'Paid order is still being verified', 'error_code' => 'DELIVERY_VERIFICATION_PENDING',
            'order_id' => 'order-7', 'order_status' => 'pending',
        ], 503));
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 2, 'checkout-1');
        $this->assertSame('ambiguous', $result->outcome);
        $this->assertSame('order-7', $result->orderId);
        $this->assertTrue($result->identityTrusted);
    }

    public function test_nystore_documented_rejections_are_safe_and_conflicts_are_not(): void
    {
        $supplier = $this->supplier('nystore');
        foreach ([400, 401, 403, 404, 415, 429] as $status) {
            Cache::flush();
            $this->fake(fn () => Http::response(['success' => false, 'error' => 'private diagnostic'], $status));
            $this->assertSame('rejected', app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1')->outcome);
        }
        foreach ([409, 503] as $status) {
            Cache::flush();
            $this->fake(fn () => Http::response(['success' => false, 'error' => 'private diagnostic'], $status));
            $this->assertSame('ambiguous', app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1')->outcome);
        }
    }

    public function test_toolorax_documented_pre_purchase_conflicts_are_safe_rejections(): void
    {
        $supplier = $this->supplier('toolorax');
        foreach ([
            [409, ['balance' => 0.0, 'error' => 'Insufficient balance.', 'required' => 0.04, 'shortfall' => 0.04]],
            [409, ['error' => 'Quantity is outside the available range.']],
            [400, ['error' => 'product_id and quantity are required']],
            [404, ['error' => 'Product not found']],
        ] as [$status, $body]) {
            Cache::flush();
            $this->fake(fn () => Http::response($body, $status));
            $this->assertSame('rejected', app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 1, 'checkout-1')->outcome);
        }
        Cache::flush();
        $this->fake(fn () => Http::response(['error' => 'unexpected conflict'], 409));
        $this->assertSame('ambiguous', app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 1, 'checkout-1')->outcome);
    }

    public function test_toolorax_history_accepts_minute_precision_without_inventing_seconds_evidence(): void
    {
        $supplier = $this->supplier('toolorax');
        $this->fake(fn () => Http::response(['ok' => true, 'count' => 1, 'orders' => [[
            'order_code' => 'minute-order', 'product_id' => 4, 'quantity' => 3, 'total' => '3',
            'status' => 'fulfilled', 'created_at' => '2026-10-18 10:23',
        ]]]));
        $history = app(SupplierClient::class)->orderHistory($supplier, 'Asia/Jakarta');
        $this->assertSame('minute-order', $history->orders[0]['order_id']);
        $this->assertSame('2026-10-18 10:23:00', $history->orders[0]['created_at']->format('Y-m-d H:i:s'));
        $this->assertSame('minute', $history->orders[0]['timestamp_precision']);
    }

    #[DataProvider('providers')]
    public function test_post_dispatch_cooldown_failure_never_proves_no_purchase(string $provider): void
    {
        $supplier = $this->supplier($provider);
        $item = $this->item($supplier, $provider === 'toolorax' ? ['external_id' => '4'] : []);
        $this->fake(function () {
            Cache::shouldReceive('lock')->once()->andThrow(new \RuntimeException('Disposable cache outage after POST'));

            return Http::response(['error' => 'Rate limited'], 429);
        });
        $result = app(SupplierClient::class)->purchase($supplier, $item, 1, 'original-reference');
        $this->assertSame('ambiguous', $result->outcome);
        Http::assertSentCount(1);
    }

    public function test_toolorax_create_envelope_without_status_hydrates_the_saved_order(): void
    {
        $supplier = $this->supplier('toolorax');
        $this->fake(function ($request) {
            if ($request->method() === 'POST') {
                return Http::response(['ok' => true, 'order_code' => 'order-5']);
            }

            return Http::response(['ok' => true, 'order' => [
                'order_code' => 'order-5', 'product_id' => 4, 'quantity' => 2,
                'status' => 'fulfilled', 'total' => 1.14, 'delivered_keys' => ['ONE', 'TWO'],
            ]]);
        });
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 2, 'checkout-1');
        $this->assertSame('delivered', $result->outcome);
        $this->assertSame(['ONE', 'TWO'], $result->deliveries);
        $this->assertSame(1_140_000, $result->costMicros);
        Http::assertSentCount(2);
    }

    public function test_toolorax_documented_create_delivery_requires_correlated_exact_order_evidence(): void
    {
        $supplier = $this->supplier('toolorax');
        $this->assertFalse(SupplierProvider::ToolOrax->supportsIdempotency());
        foreach ([null, 'unknown-status'] as $status) {
            Cache::flush();
            $this->fake(function ($request) use ($status) {
                $this->assertFalse($request->hasHeader('Idempotency-Key'));
                if ($request->method() === 'POST') {
                    $body = [
                        'ok' => true, 'order_code' => 'order-5', 'quantity' => 2,
                        'total' => 1.14, 'balance_after' => 8.86, 'channel' => 'api',
                        'delivered_keys' => ['ONE', 'TWO'],
                    ];
                    if ($status !== null) {
                        $body['status'] = $status;
                    }

                    return Http::response($body);
                }
                $this->assertSame('GET', $request->method());
                $this->assertSame(SupplierProvider::ToolOrax->baseUrl().'/orders/order-5', $request->url());

                return Http::response(['ok' => true, 'order' => [
                    'order_code' => 'order-5', 'product_id' => 4, 'quantity' => 2,
                    'status' => 'fulfilled', 'total' => 1.14, 'delivered_keys' => ['ONE', 'TWO'],
                ]]);
            });
            $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 2, 'checkout-1');
            $this->assertSame('delivered', $result->outcome);
            $this->assertSame('order-5', $result->orderId);
            $this->assertSame(2, $result->quantity);
            $this->assertSame(1_140_000, $result->costMicros);
            $this->assertSame(['ONE', 'TWO'], $result->deliveries);
            $this->assertTrue($result->identityTrusted);
            $this->assertTrue($result->deliveryTrusted);
            Http::assertSentCount(2);
        }
    }

    public function test_toolorax_failed_exact_read_preserves_only_the_known_order_identity(): void
    {
        $supplier = $this->supplier('toolorax');
        $this->fake(function ($request) {
            if ($request->method() === 'POST') {
                return Http::response([
                    'ok' => true, 'order_code' => 'order-5', 'quantity' => 2,
                    'total' => 1.14, 'delivered_keys' => ['ONE', 'TWO'],
                ]);
            }
            $this->assertSame('GET', $request->method());
            $this->assertSame(SupplierProvider::ToolOrax->baseUrl().'/orders/order-5', $request->url());

            return Http::response(['error' => 'temporary failure'], 503);
        });
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 2, 'checkout-1');
        $this->assertSame('ambiguous', $result->outcome);
        $this->assertSame('delivery_pending', $result->errorCode);
        $this->assertSame('order-5', $result->orderId);
        $this->assertTrue($result->identityTrusted);
        $this->assertFalse($result->deliveryTrusted);
        $this->assertSame([], $result->deliveries);
        Http::assertSentCount(2);
    }

    #[DataProvider('tooloraxHydrationConflicts')]
    public function test_toolorax_conflicting_create_and_exact_order_evidence_remains_held(array $createChanges, array $orderChanges): void
    {
        $supplier = $this->supplier('toolorax');
        $this->fake(function ($request) use ($createChanges, $orderChanges) {
            if ($request->method() === 'POST') {
                return Http::response(array_replace([
                    'ok' => true, 'order_code' => 'order-5', 'quantity' => 2,
                    'total' => 1.14, 'delivered_keys' => ['ONE', 'TWO'],
                ], $createChanges));
            }
            $this->assertSame('GET', $request->method());
            $this->assertSame(SupplierProvider::ToolOrax->baseUrl().'/orders/order-5', $request->url());

            return Http::response(['ok' => true, 'order' => array_replace([
                'order_code' => 'order-5', 'product_id' => 4, 'quantity' => 2,
                'status' => 'fulfilled', 'total' => 1.14, 'delivered_keys' => ['ONE', 'TWO'],
            ], $orderChanges)]);
        });
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 2, 'checkout-1');
        $this->assertSame('ambiguous', $result->outcome);
        $this->assertSame('payload_mismatch', $result->errorCode);
        $this->assertSame('order-5', $result->orderId);
        $this->assertTrue($result->identityTrusted);
        $this->assertFalse($result->deliveryTrusted);
        $this->assertSame([], $result->deliveries);
        $this->assertNull($result->costMicros);
        $this->assertNull($result->quantity);
        Http::assertSentCount(2);
    }

    public static function tooloraxHydrationConflicts(): array
    {
        return [
            'different exact order' => [[], ['order_code' => 'other-order']],
            'different SKU' => [[], ['product_id' => 8]],
            'missing SKU identity' => [[], ['product_id' => null]],
            'different GET quantity' => [[], ['quantity' => 1, 'delivered_keys' => ['ONE']]],
            'missing GET quantity' => [[], ['quantity' => null]],
            'different GET debit' => [[], ['total' => 1.15]],
            'missing GET debit' => [[], ['total' => null]],
            'different create debit' => [['total' => 1.15], []],
            'different GET units' => [[], ['delivered_keys' => ['OTHER', 'TWO']]],
            'different create units' => [['delivered_keys' => ['OTHER', 'TWO']], []],
            'incomplete GET units' => [[], ['delivered_keys' => ['ONE']]],
            'duplicate GET units' => [[], ['delivered_keys' => ['ONE', 'ONE']]],
        ];
    }

    public function test_toolorax_invalid_create_identity_and_unknown_conflicts_never_trigger_hydration(): void
    {
        $supplier = $this->supplier('toolorax');
        foreach ([
            [200, ['ok' => true, 'quantity' => 2, 'total' => 1.14, 'delivered_keys' => ['ONE', 'TWO']]],
            [200, ['ok' => true, 'order_code' => 'order-5', 'product_id' => 8]],
            [200, ['ok' => true, 'order_code' => 'order-5', 'external_order_id' => 'other-reference']],
            [200, ['ok' => true, 'order_code' => 'order-5', 'quantity' => 1, 'delivered_keys' => ['ONE', 'TWO']]],
            [200, ['ok' => true, 'order_code' => 'order-5', 'quantity' => 3, 'delivered_keys' => ['ONE', 'TWO']]],
            [409, ['error' => 'unknown conflict', 'order_code' => 'order-5']],
        ] as [$status, $body]) {
            Cache::flush();
            $this->fake(function ($request) use ($status, $body) {
                $this->assertSame('POST', $request->method());
                $this->assertFalse($request->hasHeader('Idempotency-Key'));

                return Http::response($body, $status);
            });
            $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, ['external_id' => '4']), 2, 'checkout-1');
            $this->assertSame('ambiguous', $result->outcome);
            $this->assertFalse($result->identityTrusted);
            $this->assertFalse($result->deliveryTrusted);
            Http::assertSentCount(1);
        }
    }

    public function test_toolorax_non_numeric_sku_never_dispatches(): void
    {
        $this->fake();
        $supplier = $this->supplier('toolorax');
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1');
        $this->assertSame('rejected', $result->outcome);
        $this->assertSame('unsupported_product', $result->errorCode);
        Http::assertNothingSent();
    }

    public function test_redirects_never_follow_or_produce_delivery_and_error_is_private(): void
    {
        $supplier = $this->supplier('prodseller');
        $this->fake(function ($request, $options) {
            $this->assertFalse($options['allow_redirects']);

            return Http::response('fixture-key-not-live secret', 302, ['Location' => 'https://untrusted.example.test']);
        });
        $client = app(SupplierClient::class);
        $this->assertSame('ambiguous', $client->purchase($supplier, $this->item($supplier), 1, 'checkout-1')->outcome);
        try {
            $client->snapshot($supplier);
            $this->fail('Redirect must fail closed.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('redirect', $exception->errorCode);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('fixture-key-not-live', $exception->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_prodseller_does_not_start_details_if_the_snapshot_cannot_fit_the_read_budget(): void
    {
        $this->freezeTime();
        $limiter = app(RateLimiter::class);
        $limiter->increment('supplier:budget:prodseller:reads', 900, 237);
        $this->fake(fn ($request) => Http::response(match (basename($request->url())) {
            'balance' => ['balance' => '10'],
            'products' => ['products' => [
                ['id' => 'sku-1', 'name' => 'First', 'price' => '1'],
                ['id' => 'sku-2', 'name' => 'Second', 'price' => '1'],
            ]],
            default => ['id' => basename($request->url()), 'stock' => 3],
        }));
        $supplier = $this->supplier('prodseller');
        $client = app(SupplierClient::class);

        try {
            $client->snapshot($supplier);
            $this->fail('The snapshot needs two detail reads, but only one is available.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('rate_limited', $exception->errorCode);
        }
        Http::assertSentCount(2);

        $this->travel(900)->seconds();
        $limiter->increment('supplier:budget:prodseller:reads', 900, 236);
        $this->assertSame([3, 3], array_column($client->snapshot($supplier)->products, 'stock'));
        Http::assertSentCount(6);
        $this->expectException(SupplierUnavailable::class);
        $this->expectExceptionMessage('rate_limited');
        $client->snapshot($supplier);
    }

    public function test_upstream_rate_limit_defers_all_accounts_until_retry_after_without_more_http(): void
    {
        $this->freezeTime();
        $supplier = $this->supplier('prodseller');
        $other = $this->supplier('prodseller')->forceFill(['id' => 124, 'api_key' => 'another-fixture-key']);
        $this->fake(fn () => Http::response([], 429, ['Retry-After' => '120']));
        $client = app(SupplierClient::class);
        foreach ([$supplier, $other, $supplier] as $connection) {
            try {
                $client->snapshot($connection);
                $this->fail('Rate-limited snapshots must fail closed.');
            } catch (SupplierUnavailable $exception) {
                $this->assertSame('rate_limited', $exception->errorCode);
            }
        }
        Http::assertSentCount(1);
        $this->travel(120)->seconds();
        $fixture = self::fixture('prodseller');
        $this->fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
            '/v1/balance' => $fixture['account'],
            '/v1/products' => $fixture['catalog'],
            default => $fixture['product_detail'],
        }));
        $this->assertSame(47, $client->snapshot($supplier)->products[0]->stock);
        Http::assertSentCount(3);
    }

    public function test_http_date_retry_after_defers_requests_until_the_advertised_instant(): void
    {
        $this->freezeTime();
        $supplier = $this->supplier('prodseller');
        $this->fake(fn () => Http::response([], 429, ['Retry-After' => now()->addSeconds(180)->utc()->format(DATE_RFC7231)]));
        $client = app(SupplierClient::class);
        foreach ([0, 179] as $seconds) {
            $this->travel($seconds)->seconds();
            try {
                $client->snapshot($supplier);
                $this->fail('The advertised cooldown must suppress the request.');
            } catch (SupplierUnavailable $exception) {
                $this->assertSame('rate_limited', $exception->errorCode);
                $this->assertSame(180 - $seconds, $exception->retryAfterSeconds);
            }
        }
        Http::assertSentCount(1);
        $this->travel(1)->seconds();
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/balance') ? ['balance' => '10'] : ['products' => []]));
        $this->assertSame(10_000_000, $client->snapshot($supplier)->balanceMicros);
        Http::assertSentCount(2);
    }

    public function test_pooled_detail_rate_limit_stops_subsequent_supplier_reads(): void
    {
        $supplier = $this->supplier('prodseller');
        $this->fake(fn ($request) => match (parse_url($request->url(), PHP_URL_PATH)) {
            '/v1/balance' => Http::response(['balance' => '10']),
            '/v1/products' => Http::response(['products' => [['id' => 'sku-1', 'name' => 'Fixture', 'price' => '1']]]),
            default => Http::response([], 429, ['Retry-After' => '300']),
        });
        $client = app(SupplierClient::class);
        foreach ([0, 1] as $attempt) {
            try {
                $client->snapshot($supplier);
                $this->fail('A rate-limited detail must not produce a snapshot.');
            } catch (SupplierUnavailable $exception) {
                $this->assertSame('rate_limited', $exception->errorCode);
            }
        }
        Http::assertSentCount(3);
    }

    public function test_read_budget_is_shared_across_accounts_but_retains_purchase_capacity(): void
    {
        $supplier = $this->supplier('warzone');
        $other = $this->supplier('warzone')->forceFill(['id' => 124, 'api_key' => 'another-fixture-key']);
        $fixture = self::fixture('warzone');
        $this->fake(fn ($request) => Http::response($request->method() === 'POST' ? $fixture['purchase'] : $fixture['order']));
        $client = app(SupplierClient::class);
        $this->assertSame('delivered', $client->order($supplier, 'order-1')->outcome);
        $this->assertSame('delivered', $client->order($other, 'order-1')->outcome);
        try {
            $client->order($supplier, 'order-1');
            $this->fail('Catalog/read budget must stop before consuming purchase capacity.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('rate_limited', $exception->errorCode);
        }
        $this->assertSame('delivered', $client->purchase($supplier, $this->item($supplier), 2, 'checkout-1')->outcome);
        $this->assertSame('rejected', $client->purchase($other, $this->item($other), 2, 'checkout-2')->outcome);
        Http::assertSentCount(3);
    }

    public static function unsupportedPurchases(): array
    {
        return [
            ['requires_input', true, 1, 'checkout-1'], ['orderable', false, 1, 'checkout-1'],
            ['external_id', '../escape', 1, 'checkout-1'], ['currency', 'USDT', 1, 'checkout-1'],
            ['supplier_id', 999, 1, 'checkout-1'], ['orderable', true, 0, 'checkout-1'],
            ['orderable', true, 10_001, 'checkout-1'], ['orderable', true, 1, "key\r\nInjected: true"],
            ['orderable', true, 1, str_repeat('x', 101)],
        ];
    }

    #[DataProvider('unsupportedPurchases')]
    public function test_unsupported_inputs_never_dispatch(string $field, mixed $value, int $quantity, string $reference): void
    {
        $this->fake();
        $supplier = $this->supplier('aivault');
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, [$field => $value]), $quantity, $reference);
        $this->assertSame('rejected', $result->outcome);
        Http::assertNothingSent();
    }

    public static function incompleteResults(): array
    {
        return [
            ['quantity', 3], ['products', ['ONLY-ONE']], ['products', ['ONE', 'TWO', 'EXTRA']],
            ['products', [['key' => 'unsupported-object'], 'TWO']], ['products', ['', 'TWO']],
            ['products', [str_repeat('x', 16_001), 'TWO']], ['total_cost', '-1'],
            ['total_cost', '9223372036854.775808'], ['order_id', '../escape'],
            ['service_id', 'another-sku'], ['external_order_id', 'another-checkout'], ['currency', 'USDT'],
            ['quantity', null], ['total_cost', null], ['status', 'failed'],
        ];
    }

    #[DataProvider('incompleteResults')]
    public function test_partial_invalid_or_mismatched_purchase_evidence_is_never_complete(string $field, mixed $value): void
    {
        $supplier = $this->supplier('aivault');
        $payload = array_replace(self::fixture('aivault')['purchase'], [$field => $value]);
        $this->fake(fn () => Http::response($payload, 201));
        $this->assertSame('ambiguous', app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 2, 'checkout-1')->outcome);
        Http::assertSentCount(1);
    }

    public function test_partial_evidence_is_retained_and_queued_order_is_pending(): void
    {
        $supplier = $this->supplier('aivault');
        $payload = array_replace(self::fixture('aivault')['purchase'], ['products' => ['ONLY-ONE']]);
        $this->fake(fn () => Http::response($payload, 201));
        $client = app(SupplierClient::class);
        $partial = $client->purchase($supplier, $this->item($supplier), 2, 'checkout-1');
        $this->assertSame(['ONLY-ONE'], $partial->deliveries);
        $this->assertSame('order-1', $partial->orderId);
        $this->fake(fn () => Http::response(['order_id' => 'order-1', 'status' => 'queued', 'products' => []]));
        $pending = $client->order($supplier, 'order-1');
        $this->assertSame('pending', $pending->outcome);
        $this->assertNull($pending->costMicros);
        $this->assertNull($pending->quantity);
    }

    public function test_snapshot_excludes_email_manual_and_unpriced_products(): void
    {
        $supplier = $this->supplier('prodseller');
        $products = [
            ['id' => 'email', 'name' => 'Email activation', 'price' => '1', 'stock' => 2, 'requiresEmailActivation' => true],
            ['id' => 'manual', 'name' => 'Manual activation', 'price' => '1', 'stock' => null, 'delivery' => ['type' => 'custom']],
            ['id' => 'unpriced', 'name' => 'Unpriced', 'price' => null, 'stock' => 2, 'orderable' => false],
        ];
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/balance') ? ['balance' => '1'] : ['products' => $products]));
        $catalog = app(SupplierClient::class)->snapshot($supplier);
        $this->assertFalse($catalog->products[0]->orderable);
        $this->assertTrue($catalog->products[0]->requiresInput);
        $this->assertFalse($catalog->products[1]->orderable);
        $this->assertTrue($catalog->products[1]->requiresInput);
        $this->assertFalse($catalog->products[2]->orderable);
    }

    public function test_currency_confirmation_and_header_controls_fail_before_network(): void
    {
        $this->fake();
        foreach ([['currency_confirmed' => false], ['api_key' => "key\r\nInjected: yes"], ['currency' => 'EUR']] as $overrides) {
            $supplier = $this->supplier('arrs')->forceFill($overrides);
            try {
                app(SupplierClient::class)->snapshot($supplier);
                $this->fail('Unsafe connection must be rejected.');
            } catch (SupplierUnavailable $exception) {
                $this->assertContains($exception->errorCode, ['currency_mismatch', 'invalid_key']);
                $this->assertNull($exception->getPrevious());
            }
        }
        Http::assertNothingSent();
    }

    public function test_unreadable_stored_credential_reports_a_distinct_safe_error(): void
    {
        $this->fake();
        $supplier = $this->supplier('nystore');
        $attributes = $supplier->getAttributes();
        $attributes['api_key'] = 'not-a-valid-ciphertext';
        $supplier->setRawAttributes($attributes, true);
        try {
            app(SupplierClient::class)->snapshot($supplier);
            $this->fail('An unreadable credential must fail closed.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('credential_unreadable', $exception->errorCode);
            $this->assertStringNotContainsString('not-a-valid-ciphertext', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        Http::assertNothingSent();
    }

    public function test_client_never_runs_http_inside_a_financial_transaction(): void
    {
        $this->fake();
        DB::beginTransaction();
        try {
            $supplier = $this->supplier('aivault');
            $this->assertSame('financial_lock', app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1')->errorCode);
        } finally {
            DB::rollBack();
        }
        Http::assertNothingSent();
    }

    public function test_download_limit_stops_progress_and_never_preserves_original_exception(): void
    {
        $supplier = $this->supplier('aivault');
        $this->fake(function ($request, $options) {
            $options['progress'](0, 2_097_153);

            return Http::response([]);
        });
        try {
            app(SupplierClient::class)->snapshot($supplier);
            $this->fail('Oversized transfer must stop.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('transport', $exception->errorCode);
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_bounded_json_body_and_catalog_counts_fail_closed(): void
    {
        $supplier = $this->supplier('aivault');
        foreach ([str_repeat('x', 2_097_153), '{invalid', '{"balance":1,"products":'.json_encode(array_fill(0, 501, ['service_id' => 'sku', 'name' => 'Sku', 'stock' => 1, 'price' => 1])).'}'] as $body) {
            Cache::flush();
            $this->fake(fn () => Http::response($body));
            try {
                app(SupplierClient::class)->snapshot($supplier);
                $this->fail('Unbounded or invalid payload must fail closed.');
            } catch (SupplierUnavailable $exception) {
                $this->assertSame('invalid_payload', $exception->errorCode);
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    public function test_json_decimal_tokens_are_exact_and_float_artifacts_round_conservatively(): void
    {
        $supplier = $this->supplier('arrs');
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/me')
            ? '{"wallet_balance":0.040000000000000036}'
            : '{"services":[{"service_id":"sku-1","name":"License","price":0.580000000000000071,"stock":2}]}'));
        $snapshot = app(SupplierClient::class)->snapshot($supplier);
        $this->assertSame(40_000, $snapshot->balanceMicros);
        $this->assertSame(580_001, $snapshot->products[0]->unitPriceMicros);
        $this->travel(2)->seconds();
        $this->fake(fn () => Http::response('{"success":true,"order_id":"order-1","quantity":2,"total_cost":9007199254.740991,"products":["ONE","TWO"]}'));
        $this->assertSame(9_007_199_254_740_991, app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 2, 'checkout-1')->costMicros);
    }

    public function test_decimal_looking_delivery_and_description_strings_are_unchanged(): void
    {
        $supplier = $this->supplier('aivault');
        $description = 'Account 0.58:secret1e3 "quoted 1.2" and slash \\ 4.2';
        $catalog = ['products' => [['service_id' => 'sku-1', 'name' => 'Plan 1.2', 'description' => $description, 'price' => '0.58', 'stock' => 2]]];
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/me') ? ['balance' => '100'] : $catalog));
        $this->assertSame($description, app(SupplierClient::class)->snapshot($supplier)->products[0]->description);
        $deliveries = ['https://delivery.example.test/0.58?q=1.2', 'account:pass1e3"1.2"\\0.58'];
        $payload = array_replace(self::fixture('aivault')['purchase'], ['products' => $deliveries]);
        $this->fake(fn () => Http::response($payload, 201));
        $this->assertSame($deliveries, app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 2, 'checkout-1')->deliveries);
    }

    public function test_secret_echoes_are_never_retained_in_catalog_or_delivery(): void
    {
        $supplier = $this->supplier('aivault');
        $catalog = ['products' => [['service_id' => 'sku-1', 'name' => 'Echo fixture-key-not-live', 'price' => '1', 'stock' => 2]]];
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/me') ? ['balance' => '100'] : $catalog));
        try {
            app(SupplierClient::class)->snapshot($supplier);
            $this->fail('API key echo must not enter catalog storage.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('invalid_payload', $exception->errorCode);
            $this->assertStringNotContainsString('fixture-key-not-live', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $payload = array_replace(self::fixture('aivault')['purchase'], ['products' => ['fixture-key-not-live', 'OTHER']]);
        $this->fake(fn () => Http::response($payload, 201));
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 2, 'checkout-1');
        $this->assertSame('ambiguous', $result->outcome);
        $this->assertSame([], $result->deliveries);
    }

    public function test_catalog_detail_work_is_bounded_and_never_returns_partial_snapshot(): void
    {
        $supplier = $this->supplier('prodseller');
        $rows = array_map(static fn ($number) => ['id' => 'sku-'.$number, 'name' => 'License', 'price' => '1'], range(1, 101));
        $this->fake(function ($request) use ($rows) {
            if (str_ends_with($request->url(), '/balance')) {
                return Http::response(['balance' => '100']);
            }
            if (str_ends_with($request->url(), '/products')) {
                return Http::response(['products' => $rows]);
            }

            return Http::response(['id' => basename($request->url()), 'name' => 'License', 'price' => '1', 'stock' => 2]);
        });
        try {
            app(SupplierClient::class)->snapshot($supplier);
            $this->fail('Incomplete bounded catalog must not be applied.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('catalog_limit', $exception->errorCode);
        }
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sku-101'));
    }

    public function test_prodseller_stock_details_use_async_reads_and_keep_every_product(): void
    {
        $supplier = $this->supplier('prodseller');
        $rows = array_map(static fn ($number) => ['id' => 'sku-'.$number, 'name' => 'License', 'price' => '1'], range(1, 6));
        $synchronous = [];
        $this->fake(function ($request, $options) use ($rows, &$synchronous) {
            if (str_ends_with($request->url(), '/balance')) {
                return Http::response(['balance' => '100']);
            }
            if (str_ends_with($request->url(), '/products')) {
                return Http::response(['products' => $rows]);
            }
            $synchronous[] = (bool) ($options['synchronous'] ?? false);

            return Http::response(['id' => basename($request->url()), 'name' => 'License', 'price' => '1', 'stock' => 2]);
        });
        $snapshot = app(SupplierClient::class)->snapshot($supplier);
        $this->assertCount(6, $snapshot->products);
        $this->assertSame(array_fill(0, 6, false), $synchronous);
        $this->assertSame(array_column($rows, 'id'), array_map(fn ($product) => $product->externalId, $snapshot->products));
        Http::assertSentCount(8);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_a_rejected_detail_discards_the_snapshot_and_stops_before_the_next_batch(): void
    {
        $supplier = $this->supplier('prodseller');
        $rows = array_map(static fn ($number) => ['id' => 'sku-'.$number, 'name' => 'License', 'price' => '1'], range(1, 6));
        $this->fake(function ($request) use ($rows) {
            if (str_ends_with($request->url(), '/balance')) {
                return Http::response(['balance' => '100']);
            }
            if (str_ends_with($request->url(), '/products')) {
                return Http::response(['products' => $rows]);
            }
            if (str_ends_with($request->url(), '/sku-2')) {
                return Http::response(['error' => 'fixture-key-not-live'], 401);
            }

            return Http::response(['id' => basename($request->url()), 'name' => 'License', 'price' => '1', 'stock' => 2]);
        });
        try {
            app(SupplierClient::class)->snapshot($supplier);
            $this->fail('A rejected detail must not return a partial catalog.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('authentication', $exception->errorCode);
            $this->assertStringNotContainsString('fixture-key-not-live', $exception->getMessage());
        }
        Http::assertSentCount(7);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sku-6') || $request->method() !== 'GET');
    }

    public function test_exponent_economic_input_and_invalid_tiers_are_rejected(): void
    {
        $supplier = $this->supplier('aivault');
        foreach ([
            '{"products":[{"service_id":"sku-1","name":"License","price":1e-3,"stock":2}]}',
            '{"products":[{"service_id":"sku-1","name":"License","stock":2,"pricing_tiers":[{"min":10,"max":5,"price":1}]}]}',
            '{"currency":"USDT","products":[]}',
        ] as $catalog) {
            Cache::flush();
            $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/me') ? '{"balance":100}' : $catalog));
            try {
                app(SupplierClient::class)->snapshot($supplier);
                $this->fail('Unsupported economics must fail closed.');
            } catch (SupplierUnavailable $exception) {
                $this->assertContains($exception->errorCode, ['invalid_payload', 'currency_mismatch']);
            }
        }
    }

    public function test_aivault_live_overlapping_tier_boundary_matches_supplier_first_match_semantics(): void
    {
        $supplier = $this->supplier('aivault');
        $catalog = ['currency' => 'USD', 'products' => [[
            'service_id' => 'service_1790855554',
            'name' => 'ChatGPT Plus UPI (24H)',
            'stock' => 10,
            'custom_pricing' => false,
            'pricing_tiers' => [
                ['min' => 1, 'max' => 3, 'price' => 5.0],
                ['min' => 4, 'max' => 7, 'price' => 4.6],
                ['min' => 7, 'max' => 1000, 'price' => 4.2],
            ],
            'bulk_discounts' => [],
        ]]];
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/me')
            ? ['chat_id' => 1, 'balance' => 0.0, 'currency' => 'USD']
            : $catalog));

        $snapshot = app(SupplierClient::class)->snapshot($supplier);
        $product = $snapshot->products[0];
        $this->assertSame([
            ['min' => 1, 'max' => 3, 'unit_price_micros' => 5_000_000],
            ['min' => 4, 'max' => 7, 'unit_price_micros' => 4_600_000],
            ['min' => 8, 'max' => 1000, 'unit_price_micros' => 4_200_000],
        ], $product->priceTiers);

        $item = $this->item($supplier, [
            'external_id' => 'service_1790855554',
            'unit_price_micros' => 5_000_000,
            'stock' => 10,
            'price_tiers' => $product->priceTiers,
            'bulk_discounts' => [],
        ]);
        $pricing = app(SupplierPricing::class);
        // Supplier quote: 7 units use the 4-7 slab (4.6), 8 units use 7-1000 (4.2).
        $this->assertSame(32_200_000, $pricing->costMicros($item, 7));
        $this->assertSame(33_600_000, $pricing->costMicros($item, 8));
    }

    public function test_aivault_fully_shadowed_tiers_are_dropped_without_overflow(): void
    {
        $supplier = $this->supplier('aivault');
        $catalog = ['currency' => 'USD', 'products' => [[
            'service_id' => 'service_shadowed',
            'name' => 'Shadowed tiers',
            'stock' => 10,
            'pricing_tiers' => [
                ['min' => 1, 'max' => null, 'price' => 1.0],
                ['min' => 10, 'max' => null, 'price' => 0.5],
            ],
            'bulk_discounts' => [],
        ]]];
        $this->fake(fn ($request) => Http::response(str_ends_with($request->url(), '/me')
            ? ['balance' => 0.0, 'currency' => 'USD']
            : $catalog));

        $tiers = app(SupplierClient::class)->snapshot($supplier)->products[0]->priceTiers;

        $this->assertSame([
            ['min' => 1, 'max' => null, 'unit_price_micros' => 1_000_000],
        ], $tiers);
    }

    public function test_known_order_recovery_survives_disabled_connection_and_nested_delivery_variants(): void
    {
        $supplier = $this->supplier('csxstore')->forceFill(['is_active' => false]);
        $this->fake(fn () => Http::response([
            'success' => true, 'order' => ['order_id' => 'order-1', 'status' => 'success'],
            'delivered_products' => ['account@example.test:password'],
        ]));
        $client = app(SupplierClient::class);
        $result = $client->order($supplier, 'order-1');
        $this->assertSame('delivered', $result->outcome);
        $this->assertSame(['account@example.test:password'], $result->deliveries);
        $this->assertNull($result->quantity);
        $this->assertNull($result->costMicros);
        $this->assertSame('inactive', $client->purchase($supplier, $this->item($supplier), 1, 'checkout-1')->errorCode);
        Http::assertSentCount(1);
    }

    public function test_wrong_known_order_and_path_dot_segments_fail_closed(): void
    {
        $supplier = $this->supplier('aivault');
        $this->fake(fn () => Http::response(['order_id' => 'another-order', 'status' => 'delivered', 'products' => ['SECRET-OTHER-ORDER']]));
        $client = app(SupplierClient::class);
        $this->assertSame('ambiguous', $client->order($supplier, 'order-1')->outcome);
        try {
            $client->order($supplier, '..');
            $this->fail('Path dot segments must not reach HTTP.');
        } catch (SupplierUnavailable $exception) {
            $this->assertSame('invalid_identifier', $exception->errorCode);
        }
        Http::assertSentCount(1);
    }

    public function test_content_length_limit_stops_download_before_reading_response_body(): void
    {
        $supplier = $this->supplier('aivault');
        $this->fake(function ($request, $options) {
            $options['on_headers'](new Response(200, ['Content-Length' => '2097153']));

            return Http::response([]);
        });
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier), 1, 'checkout-1');
        $this->assertSame('ambiguous', $result->outcome);
        $this->assertSame('transport', $result->errorCode);
    }

    public static function providerSpecificFailures(): array
    {
        return [
            ['prodseller', 402, 'rejected'], ['csxstore', 402, 'ambiguous'],
            ['arrs', 401, 'ambiguous'], ['arrs', 402, 'ambiguous'],
            ['warzone', 403, 'rejected'], ['aivault', 502, 'ambiguous'],
            ['aivault', 503, 'ambiguous'], ['nystore', 403, 'rejected'],
            ['nystore', 409, 'ambiguous'], ['nystore', 500, 'ambiguous'],
            ['toolorax', 402, 'rejected'], ['toolorax', 409, 'ambiguous'],
            ['toolorax', 500, 'ambiguous'],
        ];
    }

    #[DataProvider('providerSpecificFailures')]
    public function test_undocumented_failure_codes_do_not_authorize_another_purchase(string $provider, int $status, string $outcome): void
    {
        $supplier = $this->supplier($provider);
        $this->fake(fn () => Http::response(['error' => 'private diagnostic'], $status));
        $result = app(SupplierClient::class)->purchase($supplier, $this->item($supplier, $provider === 'toolorax' ? ['external_id' => '4'] : []), 1, 'checkout-1');
        $this->assertSame($outcome, $result->outcome);
        Http::assertSentCount(1);
    }
}
