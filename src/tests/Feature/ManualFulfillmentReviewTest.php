<?php

namespace Tests\Feature;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Jobs\SendTelegramReceipt;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\User;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\CartService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ManualFulfillmentReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_late_payment_stays_paid_and_creates_one_pending_review_without_fulfillment(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $order = Order::factory()->create([
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Expired,
        ]);
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'status' => PaymentStatus::Expired,
            'amount' => 10_000,
            'provider_total_payment' => 10_016,
            'provider_reference' => 'PROVIDER-LATE-225',
        ]);

        $first = app(OrderLifecycle::class)->applyPaymentPaid($payment);
        $second = app(OrderLifecycle::class)->applyPaymentPaid($payment->fresh());

        $this->assertTrue($first->newlyApplied);
        $this->assertFalse($second->newlyApplied);
        $this->assertSame(OrderStatus::Expired, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertDatabaseCount('manual_fulfillment_reviews', 1);
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => 10_016,
            'currency' => 'IDR',
            'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
            'state' => ManualFulfillmentReview::STATE_PENDING,
            'provider_reference' => 'PROVIDER-LATE-225',
        ]);
        Queue::assertNotPushed(SendTelegramReceipt::class);
    }

    public function test_admin_queue_and_detail_are_readable_by_owner_and_forbidden_to_finance_and_support(): void
    {
        $order = Order::factory()->create([
            'order_status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::Paid,
        ]);
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'status' => PaymentStatus::Paid,
            'provider_reference' => 'LATE-DETAIL-225',
        ]);
        $review = ManualFulfillmentReview::query()->create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => 25_000,
            'currency' => 'IDR',
            'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
            'state' => ManualFulfillmentReview::STATE_PENDING,
            'provider_reference' => 'LATE-DETAIL-225',
        ]);

        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $this->actingAs($owner)
            ->get(route('admin.manual-fulfillment-reviews.index'))
            ->assertOk()
            ->assertSee($review->order->invoice_number)
            ->assertSee('Manual Fulfillment Review');
        $this->actingAs($owner)
            ->get(route('admin.manual-fulfillment-reviews.show', $review))
            ->assertOk()
            ->assertSee('LATE-DETAIL-225');

        foreach ([UserRole::Finance, UserRole::Support] as $role) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)
                ->get(route('admin.manual-fulfillment-reviews.index'))
                ->assertForbidden();
            $this->actingAs($actor)
                ->get(route('admin.manual-fulfillment-reviews.show', $review))
                ->assertForbidden()
                ->assertDontSee('refund');
        }

        $this->actingAs(User::factory()->create(['role' => null]))
            ->get(route('admin.manual-fulfillment-reviews.index'))
            ->assertForbidden();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_bsc_review_fulfillment_queues_receipt_only_when_ready(bool $manualStock): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $order = Order::factory()->create([
            'order_status' => OrderStatus::PendingPayment,
            'payment_status' => PaymentStatus::Pending,
        ]);
        if ($manualStock) {
            $product = Product::factory()->create(['manual_stock' => true, 'stock' => 1, 'reserved_stock' => 1]);
            $order->orderItems()->create([
                'product_id' => $product->id, 'product_name' => $product->name,
                'quantity' => 1, 'local_quantity' => 1, 'manual_stock' => true,
                'unit_price' => $order->total_amount, 'subtotal' => $order->total_amount,
            ]);
            InventoryMovement::create([
                'product_id' => $product->id, 'order_id' => $order->id,
                'type' => InventoryMovementType::Reservation, 'quantity' => 1,
            ]);
        }
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => 'manual',
            'method' => 'USDT_BEP20',
            'status' => PaymentStatus::Pending,
            'amount' => $order->total_amount,
            'currency' => 'USDT',
            'provider_total_payment' => $order->total_amount,
        ]);
        $detail = PaymentBscDetail::factory()->forPayment($payment)->create();
        $detail->update([
            'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
            'evidence_payload' => ['verified_review_candidate' => [
                'tx_hash' => '0x'.str_repeat('a', 64),
                'log_index' => 0,
                'receipt_status' => 'success',
                'receiver_address' => $detail->receiver_address,
                'token_contract' => $detail->token_contract,
                'amount_units' => $detail->expected_token_units,
            ]],
        ]);
        $review = ManualFulfillmentReview::query()->create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'reason' => ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
            'state' => ManualFulfillmentReview::STATE_PENDING,
            'provider_reference' => 'BSC-MANUAL-REVIEW-ONE-RECEIPT',
        ]);
        $owner = User::factory()->create(['role' => UserRole::Owner]);

        $resolved = app(ManualFulfillmentResolutionService::class)->resolve(
            $review,
            $owner,
            'fulfill',
            'BSC payment verified and fulfillment approved.',
        );

        if ($manualStock) {
            $this->assertSame($review->id, $resolved->id);
            $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_STOCK, $resolved->reason);
            $this->assertSame(ManualFulfillmentReview::STATE_PENDING, $resolved->state);
            $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
            $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
            Queue::assertNotPushed(SendTelegramReceipt::class);

            return;
        }
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $resolved->state);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        Queue::assertPushed(SendTelegramReceipt::class, 1);
    }

    public function test_owner_can_fulfill_a_late_payment_once_and_allocate_available_credential(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $product = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0]);
        $credential = ProductStockItem::query()->create(['product_id' => $product->id, 'secret' => 'credential@example.test|password']);
        $order = $this->latePaidOrder($product);
        $review = $order->manualFulfillmentReviews()->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);

        $resolved = app(ManualFulfillmentResolutionService::class)->resolve($review, $owner, 'fulfill', 'Stock checked and delivery approved.');
        $replay = app(ManualFulfillmentResolutionService::class)->resolve($review->fresh(), $owner, 'fulfill', 'retry');

        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $resolved->state);
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $replay->state);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertNotNull($credential->fresh()->order_item_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'manual_fulfillment_review.fulfilled', 'user_id' => $owner->id]);
        Queue::assertPushed(SendTelegramReceipt::class, 1);
    }

    public function test_late_unlimited_approval_after_local_stock_is_reassigned_allows_manual_completion(): void
    {
        Queue::fake();
        $product = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0, 'manual_unlimited' => true]);
        $stock = ProductStockItem::create(['product_id' => $product->id, 'secret' => 'local-account']);
        $late = $this->latePaidOrder($product);
        $cart = app(CartService::class)->activeCartFor(Customer::factory()->create());
        app(CartService::class)->addItem($cart, $product, 1);
        $other = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        $this->assertSame($other->orderItems()->sole()->id, $stock->fresh()->order_item_id);
        $this->assertSame(0, $late->orderItems()->sole()->stockItems()->count());

        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $service = app(ManualFulfillmentResolutionService::class);
        $review = $service->resolve($late->manualFulfillmentReviews()->sole(), $owner, 'fulfill', 'Approve late payment');
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_UNLIMITED, $review->reason);
        $this->assertSame(OrderStatus::Processing, $late->fresh()->order_status);
        Queue::assertNotPushed(SendTelegramReceipt::class);

        $item = $late->orderItems()->sole();
        $service->provideLocalCredentials($review, $owner, [$item->id => ['manual-account']]);
        $this->assertSame(OrderStatus::Completed, $late->fresh()->order_status);
        $this->assertSame('manual-account', $item->stockItems()->sole()->secret);
        $this->assertSame($other->orderItems()->sole()->id, $stock->fresh()->order_item_id);
        $this->assertSame(1, $product->fresh()->reserved_stock);
        $this->assertSame(1, $product->fresh()->stock);
        Queue::assertPushed(SendTelegramReceipt::class, 1);
    }

    public function test_late_unlimited_approval_reuses_local_stock_that_is_still_available(): void
    {
        Queue::fake();
        $product = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0, 'manual_unlimited' => true]);
        $stock = ProductStockItem::create(['product_id' => $product->id, 'secret' => 'available-account']);
        $order = $this->latePaidOrder($product);
        $this->assertNull($stock->fresh()->order_item_id);

        $review = app(ManualFulfillmentResolutionService::class)->resolve(
            $order->manualFulfillmentReviews()->sole(), User::factory()->create(['role' => UserRole::Owner]),
            'fulfill', 'Approve late payment',
        );

        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $review->state);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame($order->orderItems()->sole()->id, $stock->fresh()->order_item_id);
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame(0, $product->fresh()->reserved_stock);
        Queue::assertPushed(SendTelegramReceipt::class, 1);
    }

    public function test_successful_refund_retires_delivered_credential_and_never_reallocates_it(): void
    {
        $product = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0]);
        $credential = ProductStockItem::query()->create(['product_id' => $product->id, 'secret' => 'credential@example.test|password']);
        $order = $this->latePaidOrder($product);
        $review = $order->manualFulfillmentReviews()->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        app(ManualFulfillmentResolutionService::class)->resolve($review, $owner, 'fulfill', 'deliver');

        app(OrderLifecycle::class)->applyPaymentRefunded($order->payments()->sole());

        $this->assertSame(PaymentStatus::Refunded, $order->payments()->sole()->fresh()->status);
        $this->assertNotNull($credential->fresh()->retired_at);
        $this->assertSame('refunded_after_delivery', $credential->fresh()->retired_reason);
        $this->assertSame(0, $product->fresh()->availableStockItemCount());
    }

    private function latePaidOrder(Product $product): Order
    {
        $cart = app(CartService::class)->activeCartFor(Customer::factory()->create());
        app(CartService::class)->addItem($cart, $product, 1);

        $this->travelTo(now()->subMinutes(11));

        try {
            $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        } finally {
            $this->travelBack();
        }

        app(OrderLifecycle::class)->applyPendingExpiry($order);
        app(OrderLifecycle::class)->applyPaymentPaid($order->payments()->sole());

        return $order->fresh(['manualFulfillmentReviews', 'payments']);
    }
}
