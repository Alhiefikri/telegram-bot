<?php

namespace Tests\Feature;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Exceptions\InsufficientStock;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SupplierFulfillment;
use App\Models\User;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\CartService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PostgresTestDatabase;
use Tests\Support\RunsPostgresRace;
use Tests\TestCase;

#[Group('concurrency')]
final class ManualStockPostgresConcurrencyTest extends TestCase
{
    use RunsPostgresRace;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql' || env('RUN_CONCURRENCY_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Manual stock races require the isolated PostgreSQL concurrency lane and pcntl.');
        }

        $this->assertSame(0, PostgresTestDatabase::migrateFresh());
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_migrating_existing_products_and_orders_preserves_their_stock_mode(): void
    {
        $migration = require database_path('migrations/2026_12_21_000002_add_manual_stock_fulfillment.php');
        $migration->down();
        $product = Product::factory()->create(['manual_unlimited' => true, 'stock' => 4, 'reserved_stock' => 1]);
        $item = OrderItem::factory()->for($product)->create(['manual_unlimited' => true]);

        $migration->up();

        $this->assertFalse($product->fresh()->manual_stock);
        $this->assertFalse($item->fresh()->manual_stock);
        $this->assertTrue($product->fresh()->manual_unlimited);
        $this->assertTrue($item->fresh()->manual_unlimited);
        $this->assertSame(4, $product->fresh()->stock);
        $this->assertSame(1, $product->fresh()->reserved_stock);
    }

    public function test_competing_checkout_payment_and_credential_writers_each_apply_once(): void
    {
        $product = Product::factory()->create(['manual_stock' => true, 'stock' => 1, 'reserved_stock' => 0]);
        $carts = app(CartService::class);
        $checkout = function () use ($carts, $product): callable {
            $cart = $carts->activeCartFor(Customer::factory()->create());
            $carts->addItem($cart, $product, 1);

            return function () use ($cart): string {
                try {
                    return app(OrderCheckoutService::class)
                        ->checkout(Cart::findOrFail($cart->id), CheckoutPaymentIntents::manualQris())->id;
                } catch (InsufficientStock) {
                    return 'sold_out';
                }
            };
        };

        $results = $this->race([$checkout(), $checkout()]);
        $order = Order::sole();
        $this->assertEqualsCanonicalizing(['sold_out', $order->id], $results);
        $this->assertSame(1, $product->fresh()->reserved_stock);

        $pay = fn () => app(OrderLifecycle::class)->applyManualCompletion($order)->newlyApplied;
        $this->assertEqualsCanonicalizing([true, false], $this->race([$pay, $pay]));
        $review = ManualFulfillmentReview::sole();
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_STOCK, $review->reason);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame(0, $product->fresh()->reserved_stock);
        $this->assertSame(1, InventoryMovement::where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->count());
        $this->assertFalse(SupplierFulfillment::where('order_id', $order->id)->exists());

        $item = $order->orderItems()->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $deliver = fn (string $credential) => fn () => app(ManualFulfillmentResolutionService::class)
            ->provideLocalCredentials($review, $owner, [$item->id => [$credential]])->state;
        $this->assertSame(['fulfilled', 'fulfilled'], $this->race([$deliver('fixture-a'), $deliver('fixture-b')]));
        $this->assertTrue($item->stockItems()->sole()->is_order_only);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
    }
}
