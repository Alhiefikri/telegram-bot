<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Jobs\SendTelegramReceipt;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ManualFulfillmentReview;
use App\Models\Product;
use App\Models\ProductSupplierSource;
use App\Models\Supplier;
use App\Models\SupplierFulfillment;
use App\Models\SupplierPricePolicy;
use App\Models\SupplierPurchase;
use App\Models\SupplierPurchaseEvidence;
use App\Models\User;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use App\Services\Suppliers\SupplierAvailability;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierFulfillmentService;
use App\Services\Warranty\MissingFulfillmentRefundService;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Illuminate\Support\Str;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class MwApiDebitEvidenceTest extends NonTransactionalDatabaseTestCase
{
    private const BASE = 'https://telebot.mwapi.dev/api/reseller';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config(['cache.default' => 'array', 'cache.limiter' => 'array']);
        RateLimiterFacade::swap(new RateLimiter(Cache::store('array')));
    }

    public function test_owner_records_timeout_debit_once_without_delivering_and_wallet_observation_can_resume(): void
    {
        [$fulfillment, $purchase] = $this->unresolvedPurchase();
        $order = $fulfillment->order;
        $supplier = $purchase->supplier;
        $sku = $purchase->catalogItem;
        $originalObservation = $supplier->balance_observed_at;
        $this->travel(2)->minutes();
        $this->fakeInfo(22_000_000, 35);
        $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier));
        $this->assertSame(25_000_000, $supplier->fresh()->balance_micros);
        $this->assertTrue($originalObservation->equalTo($supplier->fresh()->balance_observed_at));

        $this->recordUnexpectedHttp();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $form = $this->form($purchase);
        $path = route('admin.suppliers.operate', $fulfillment);
        $refunds = app(MissingFulfillmentRefundService::class);
        try {
            $refunds->request($order->customer, $fulfillment->order_item_id);
            $this->fail('An unresolved supplier hold must block the existing refund path.');
        } catch (InvalidOrderTransition) {
            $this->assertDatabaseMissing('order_refunds', ['order_id' => $order->id]);
        }

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post($path, $form)->assertRedirect(route('admin.suppliers.purchases'));
        $this->post($path, $form)->assertRedirect(route('admin.suppliers.purchases'));
        $this->postJson($path, array_replace($form, ['proof_reference' => 'different-case']))->assertStatus(409);
        $this->postJson($path, array_replace($form, ['debit_cost_micros' => 3_800_001]))->assertStatus(409);

        $purchase->refresh();
        $this->assertSame('settled', $purchase->state);
        $this->assertSame('5012', $purchase->supplier_order_id);
        $this->assertSame(2, $purchase->observed_quantity);
        $this->assertSame(3_800_000, $purchase->actual_cost_micros);
        $this->assertNotNull($purchase->committed_at);
        $this->assertSame(21_200_000, $supplier->fresh()->balance_micros);
        $this->assertSame(0, $supplier->fresh()->reserved_balance_micros);
        $this->assertSame(0, $fulfillment->fresh()->reserved_cost_micros);
        $this->assertSame(0, $sku->fresh()->reserved_quantity);
        $this->assertSame(35, $sku->fresh()->stock);
        $evidence = $purchase->evidence()->sole();
        $this->assertSame(SupplierPurchaseEvidence::KIND_DEBIT_CONFIRMED, $evidence->kind);
        $this->assertSame('owner_provider_case', $evidence->evidence_source);
        $this->assertSame($owner->id, $evidence->actor_user_id);
        $this->assertSame($form['proof_reference'], $evidence->provider_reference);
        $this->assertSame($form['proof_note'], $evidence->note);
        $this->assertNull($evidence->history_reconciliation_id);
        $audit = AuditLog::query()->where('action', 'supplier_purchase.debit_confirmed')->sole();
        $this->assertSame($evidence->provider_reference, $audit->new_values['evidence_reference']);
        $this->assertSame('review', $fulfillment->fresh()->state);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertDatabaseHas('manual_fulfillment_reviews', ['order_id' => $order->id, 'state' => ManualFulfillmentReview::STATE_PENDING]);
        $this->assertDatabaseMissing('product_stock_items', ['order_item_id' => $fulfillment->order_item_id]);
        $this->assertDatabaseMissing('order_refunds', ['order_id' => $order->id]);
        Queue::assertNotPushed(SendTelegramReceipt::class);
        Http::assertNothingSent();

        $this->travel(2)->minutes();
        $this->fakeInfo(23_000_000, 40);
        $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier));
        $this->assertSame(23_000_000, $supplier->fresh()->balance_micros);
        $this->assertTrue($supplier->fresh()->balance_observed_at->greaterThan($originalObservation));
        $this->assertSame(40, $sku->fresh()->stock);
        Http::assertSentCount(1);

        $this->expectException(InvalidOrderTransition::class);
        $this->expectExceptionMessage('There is no missing-unit entitlement.');
        $refunds->request($order->customer, $fulfillment->order_item_id);
    }

    public function test_known_order_debit_is_owner_only_and_uses_exact_identity_instead_of_lookup(): void
    {
        [$fulfillment, $purchase] = $this->unresolvedPurchase(knownOrder: true);
        $this->assertSame('5012', $purchase->supplier_order_id);
        $page = route('admin.suppliers.purchases', ['invoice' => $fulfillment->order->invoice_number]);
        $path = route('admin.suppliers.operate', $fulfillment);
        $form = $this->form($purchase);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->withSession(['auth.password_confirmed_at' => time()]);
        $this->get($page)->assertOk()->assertDontSee('value="recover"', false)->assertDontSee('value="debit_confirmed"', false);
        $this->postJson($path, $form)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $this->get($page)->assertOk()->assertDontSee('value="recover"', false)->assertSee('Referensi kasus dukungan MWAPI');
        $this->postJson($path, array_replace($form, ['proof_reference' => null]))->assertUnprocessable()->assertJsonValidationErrors('proof_reference');
        foreach ([['supplier_order_id' => '5013'], ['debit_quantity' => 1], ['proof_reference' => '5012'], ['purchase_id' => $purchase->id + 1]] as $changes) {
            $this->postJson($path, array_replace($form, $changes))->assertStatus(409);
        }
        $this->assertNull($purchase->fresh()->committed_at);
        $this->assertSame(3_600_000, $purchase->supplier->reserved_balance_micros);
        $this->post($path, $form)->assertRedirect(route('admin.suppliers.purchases'));
        $this->assertSame(['only-a-partial-payload'], $purchase->fresh()->delivery_payload);
        $this->assertNull($purchase->fresh()->trusted_delivery_payload);
        $this->get($page)->assertOk()->assertDontSee('value="debit_confirmed"', false);
        Http::assertNothingSent();
    }

    public function test_debit_confirmation_does_not_reopen_a_completed_external_handoff(): void
    {
        [$fulfillment, $purchase] = $this->unresolvedPurchase();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $review = ManualFulfillmentReview::query()->where('order_id', $fulfillment->order_id)->sole();
        app(ManualFulfillmentResolutionService::class)->recordExternalHandoff(
            $review, $owner, $fulfillment->id, 2, 'Kedua akun sudah diserahkan langsung kepada pelanggan.',
        );
        $this->assertSame(3_600_000, $purchase->supplier->reserved_balance_micros);

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.suppliers.operate', $fulfillment), $this->form($purchase))
            ->assertRedirect(route('admin.suppliers.purchases'));

        $this->assertSame('delivered', $fulfillment->fresh()->state);
        $this->assertSame(OrderStatus::Completed, $fulfillment->order->fresh()->order_status);
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $review->fresh()->state);
        $this->assertSame(0, $purchase->supplier->fresh()->reserved_balance_micros);
        $this->assertDatabaseMissing('product_stock_items', ['order_item_id' => $fulfillment->order_item_id]);
        Queue::assertNotPushed(SendTelegramReceipt::class);
        Http::assertNothingSent();
    }

    public function test_active_claim_and_order_id_already_attributed_on_the_same_wallet_block_settlement(): void
    {
        [$fulfillment, $purchase] = $this->unresolvedPurchase();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->withSession(['auth.password_confirmed_at' => time()]);
        $path = route('admin.suppliers.operate', $fulfillment);
        $form = $this->form($purchase);

        $purchase->update(['claim_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinute()]);
        $this->postJson($path, $form)->assertStatus(409);
        $this->assertTrue($purchase->fresh()->lease_expires_at->isFuture());
        $other = $purchase->replicate(['claim_token', 'lease_expires_at', 'health_review_episode']);
        $other->forceFill([
            'reference' => (string) Str::uuid(), 'supplier_order_id' => '5012', 'state' => 'settled',
            'actual_cost_micros' => 3_800_000, 'observed_quantity' => 2, 'committed_at' => now(),
        ])->save();
        $purchase->update(['lease_expires_at' => now()->subMinute()]);
        $this->postJson($path, $form)->assertStatus(409);

        $this->assertSame('5012', $other->fresh()->supplier_order_id);
        $this->assertNull($purchase->fresh()->committed_at);
        $this->assertNull($purchase->fresh()->supplier_order_id);
        $this->assertSame(3_600_000, $purchase->supplier->reserved_balance_micros);
        $this->assertFalse($purchase->evidence()->exists());
        Http::assertNothingSent();
    }

    private function unresolvedPurchase(bool $knownOrder = false): array
    {
        $this->fakeInfo(25_000_000, 37);
        Http::fake([
            self::BASE.'/buy' => function () use ($knownOrder) {
                if (! $knownOrder) {
                    throw new ConnectionException('Fixture: the purchase response did not arrive.');
                }

                return Http::response(['orders' => [[
                    'order_id' => 5012, 'product_id' => 12, 'quantity' => 2, 'currency' => 'USDT',
                    'unit_price' => 1_800_000, 'items' => ['only-a-partial-payload'],
                ]]]);
            },
        ]);
        $supplier = Supplier::forceCreate([
            'name' => 'MWAPI fixture', 'provider' => 'mwapi', 'api_key' => 'rsk_debit_fixture',
            'currency' => 'USDT', 'currency_confirmed' => true, 'exchange_rate_idr' => 16_000, 'is_active' => true,
        ]);
        $this->assertTrue(app(SupplierCatalogSync::class)->sync($supplier));
        $sku = $supplier->catalogItems()->sole();
        $product = Product::factory()->create(['stock' => 0, 'reserved_stock' => 0, 'price_amount' => 40_000]);
        SupplierPricePolicy::create(['product_id' => $product->id, 'mode' => 'manual', 'minimum_profit_idr' => 500, 'rounding_idr' => 1]);
        ProductSupplierSource::create(['product_id' => $product->id, 'supplier_catalog_item_id' => $sku->id, 'is_active' => true, 'priority' => 0]);
        app(SupplierAvailability::class)->refreshProducts([$product->id]);
        $cart = Cart::factory()->create(['expires_at' => now()->addHour()]);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 2]);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $fulfillment = SupplierFulfillment::where('order_id', $order->id)->sole();
        app(SupplierFulfillmentService::class)->process($fulfillment->id);
        $this->recordUnexpectedHttp();

        return [$fulfillment->fresh(), SupplierPurchase::sole()];
    }

    private function fakeInfo(int $balance, int $stock): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::BASE.'/info' => fn () => Http::response(['currency' => 'USDT', 'balance_micro' => $balance, 'products' => [
            ['product_id' => 12, 'name' => 'Supplier product', 'currency' => 'USDT', 'unit_price' => 1_800_000, 'list_price' => 2_000_000, 'available' => $stock],
        ]])]);
    }

    private function recordUnexpectedHttp(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 500)]);
    }

    private function form(SupplierPurchase $purchase): array
    {
        return [
            'action' => 'debit_confirmed', 'purchase_id' => $purchase->id, 'supplier_order_id' => '5012',
            'debit_quantity' => 2, 'debit_cost_micros' => 3_800_000, 'proof_reference' => 'mwapi-case-incident-127',
            'proof_note' => 'Dukungan MWAPI mengonfirmasi order ini, dua unit, dan total debit 3,8 USDT untuk transaksi yang diperiksa.',
        ];
    }
}
