<?php

namespace Tests\Feature;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\StockNotificationEvent;
use App\Models\StockNotificationRecipient;
use App\Models\User;
use App\Services\CartService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\Telegram\StockNotificationDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Services\UsdtBalance\VerifiedUsdtFunding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TelegramBotTestSupport;

final class StockNotificationRetirementTest extends TelegramBotTestSupport
{
    private const COMMAND = 'telegram:retire-stock-events';

    private const RANGE = ['from' => '2026-07-01', 'before' => '2026-09-01'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 11)->startOfDay());
        Queue::fake();
        $this->fakeTelegramHttp();
    }

    public function test_apply_pages_by_id_without_touching_events_outside_the_requested_dates(): void
    {
        $june = $this->stockEvent('2026-06-30 23:59:59');
        $july = $this->stockEvent('2026-07-01 00:00:00');
        $august = $this->stockEvent('2026-08-31 23:59:59');
        $september = $this->stockEvent('2026-09-01 00:00:00');

        $this->artisan(self::COMMAND, self::RANGE + ['--limit' => 1, '--apply' => true])
            ->expectsOutput("next_after_id={$july->id}")->assertSuccessful();
        $sealedAt = $july->fresh()->retired_at;
        $this->assertNotNull($sealedAt);
        $this->assertNull($august->fresh()->retired_at);

        $this->travel(1)->second();
        $this->artisan(self::COMMAND, self::RANGE + ['--limit' => 1, '--apply' => true])
            ->expectsOutput("event={$july->id} status=already_retired")->assertSuccessful();
        $this->assertTrue($sealedAt->equalTo($july->fresh()->retired_at));

        $this->artisan(self::COMMAND, self::RANGE + ['--after-id' => $july->id, '--limit' => 1, '--apply' => true])
            ->expectsOutput("next_after_id={$august->id}")->assertSuccessful();
        $this->assertNotNull($august->fresh()->retired_at);
        $this->assertNull($june->fresh()->retired_at);
        $this->assertNull($september->fresh()->retired_at);
    }

    public function test_apply_rejects_recent_events_and_out_of_range_batch_sizes(): void
    {
        $old = $this->stockEvent('2026-08-01 00:00:00');
        $recent = $this->stockEvent('2026-12-01 00:00:00');
        $this->artisan(self::COMMAND, ['from' => '2026-07-01', 'before' => '2026-12-11', '--apply' => true])
            ->assertExitCode(2);
        $this->artisan(self::COMMAND, self::RANGE + ['--limit' => 21, '--apply' => true])->assertExitCode(2);
        $this->assertNull($old->fresh()->retired_at);
        $this->assertNull($recent->fresh()->retired_at);
    }

    public function test_live_stock_can_still_reach_the_same_buyer_after_historical_retirement(): void
    {
        $customer = Customer::factory()->create(['telegram_id' => 399010]);
        $closed = $this->stockEvent('2026-07-04 12:00:00');
        $live = $this->stockEvent(now()->toDateTimeString(), snapshotted: false);
        $pipeline = app(StockNotificationDeliveryPipeline::class);
        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])->assertSuccessful();

        $pipeline->deliver((int) $closed->inventory_movement_id);
        Http::assertNothingSent();
        $pipeline->deliver((int) $live->inventory_movement_id);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && (string) $this->telegramRequestField($request, 'chat_id') === (string) $customer->telegram_id);
        $this->assertNotNull($live->recipients()->sole()->sent_at);
        $this->assertNull($live->fresh()->retired_at);
    }

    public function test_retirement_preserves_paid_orders_credentials_and_both_balance_ledgers(): void
    {
        $customer = Customer::factory()->create(['telegram_id' => 399011]);
        $idr = app(StoreBalanceLedger::class);
        $usdt = app(CustomerUsdtBalanceLedger::class);
        $idr->creditTopUp($customer, 20_000, 'retirement-idr-funding', 'retirement-idr-funding');
        $usdt->creditVerifiedTopUp($customer, new VerifiedUsdtFunding(
            $customer->id, UsdtMicroAmount::fromUnits(5_000_000), 'retirement-usdt-funding', 'retirement-receipt', 'v1',
        ), 'retirement-usdt-funding');
        $product = Product::factory()->create(['stock' => 2, 'price_amount' => 5000, 'usdt_price_amount' => 2_000_000]);
        ProductStockItem::create(['product_id' => $product->id, 'secret' => 'retirement-idr-credential']);
        ProductStockItem::create(['product_id' => $product->id, 'secret' => 'retirement-usdt-credential']);
        $carts = app(CartService::class);
        $checkout = app(OrderCheckoutService::class);
        $cart = $carts->activeCartFor($customer);
        $carts->addItem($cart, $product, 1);
        $paidIdr = $checkout->checkout($cart, CheckoutPaymentIntents::storeBalance(), 'retirement-idr-order');
        $cart = $carts->activeCartFor($customer);
        $carts->addItem($cart, $product, 1);
        $paidUsdt = $checkout->checkout($cart, CheckoutPaymentIntents::usdtBalance(), 'retirement-usdt-order');
        $event = $this->stockEvent('2026-08-04 12:00:00');

        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])
            ->expectsOutput("event={$event->id} status=retired")->assertSuccessful();

        $this->assertSame(15_000, $idr->snapshot($customer)->balance());
        $this->assertSame(3_000_000, $usdt->snapshot($customer)->balanceMicro());
        foreach ([$paidIdr, $paidUsdt] as $order) {
            $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
            $this->assertSame(PaymentStatus::Paid, $order->payments()->sole()->status);
            $this->assertStringStartsWith('retirement-', $order->orderItems()->sole()->stockItems()->sole()->secret);
        }
        Http::assertNothingSent();
    }

    public static function unresolvedOutcomes(): array
    {
        return [
            'missing Telegram acknowledgement' => [TelegramOutboundEffectState::Sent, ['telegram_message_id' => null], true, true],
            'missing sent projection' => [TelegramOutboundEffectState::Sent, [], false, true],
            'lease still present' => [TelegramOutboundEffectState::Sent, ['lease_until' => '2026-12-12 00:00:00'], true, true],
            'failure still retryable' => [TelegramOutboundEffectState::Failed, ['last_error_code' => null, 'attempts' => 1], false, true],
            'audience snapshot unfinished' => [TelegramOutboundEffectState::Sent, [], true, false],
        ];
    }

    #[DataProvider('unresolvedOutcomes')]
    public function test_retirement_protects_unreconciled_deliveries(TelegramOutboundEffectState $state, array $overrides, bool $recipientSent, bool $snapshotted): void
    {
        $event = $this->stockEvent('2026-08-05 12:00:00', $snapshotted);
        $recipient = $this->stockRecipient($event);
        $recipient->forceFill(['sent_at' => $recipientSent ? now() : null, 'terminal_failed_at' => $state === TelegramOutboundEffectState::Failed ? now() : null])->save();
        $effect = app(TelegramOutboundEffectService::class)->recordStockNotificationRecipient($recipient, $event->inventory_movement_id, $state);
        $effect->forceFill($overrides + ['telegram_message_id' => '7251', 'sent_at' => now()])->save();

        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])
            ->expectsOutput("event={$event->id} status=protected")->assertSuccessful();
        $this->assertNull($event->fresh()->retired_at);
    }

    public function test_retirement_preserves_terminal_failure_evidence_and_blocks_stale_resend(): void
    {
        $event = $this->stockEvent('2026-08-06 12:00:00');
        $recipient = $this->stockRecipient($event);
        $recipient->forceFill(['terminal_failed_at' => now(), 'attempts' => 5])->save();
        $effects = app(TelegramOutboundEffectService::class);
        $effect = $effects->recordStockNotificationRecipient($recipient, $event->inventory_movement_id, TelegramOutboundEffectState::Failed, failedAt: now());

        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])
            ->expectsOutput("event={$event->id} status=retired")->assertSuccessful();
        $this->assertSame(TelegramOutboundEffectState::Failed, $effect->fresh()->state);
        $this->assertNotNull($recipient->fresh()->terminal_failed_at);

        $effect->forceFill(['state' => TelegramOutboundEffectState::Unknown])->save();
        try {
            $effects->resend($effect, User::factory()->create());
            $this->fail('A retired stock event must not create a resend version.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('retired', $exception->getMessage());
        }
        $this->assertDatabaseMissing('telegram_outbound_effects', ['supersedes_effect_id' => $effect->id]);
        Http::assertNothingSent();
    }

    public function test_migration_rollback_cannot_remove_a_live_replay_marker(): void
    {
        $event = $this->stockEvent('2026-08-07 12:00:00');
        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])->assertSuccessful();
        $migration = require database_path('migrations/2026_12_11_000001_add_retired_at_to_stock_notification_events.php');

        try {
            $migration->down();
            $this->fail('Rollback removed the protection against replay.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('replay markers', $exception->getMessage());
        }
        $this->assertNotNull($event->fresh()->retired_at);
    }

    public function test_postgres_timeout_leaves_event_unretired_and_database_usable(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Uses a PostgreSQL trigger to exercise statement cancellation.');
        }
        $event = $this->stockEvent('2026-08-08 12:00:00');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION hold_stock_event_retirement() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_sleep(3);
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER hold_stock_event_retirement BEFORE UPDATE OF retired_at ON stock_notification_events
            FOR EACH ROW EXECUTE FUNCTION hold_stock_event_retirement();
            SQL);

        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])
            ->expectsOutput("event={$event->id} status=timed_out; retry this page")->assertFailed();
        $this->assertNull($event->fresh()->retired_at);
        DB::unprepared('DROP TRIGGER hold_stock_event_retirement ON stock_notification_events');
        $this->artisan(self::COMMAND, self::RANGE + ['--apply' => true])
            ->expectsOutput("event={$event->id} status=retired")->assertSuccessful();
    }

    private function stockEvent(string $date, bool $snapshotted = true): StockNotificationEvent
    {
        $product = Product::factory()->create(['stock' => 1, 'is_active' => true]);
        $movement = InventoryMovement::create([
            'product_id' => $product->id,
            'type' => InventoryMovementType::Adjustment,
            'quantity' => 1,
            'stock_before' => 0,
            'available_before' => 0,
            'available_after' => 1,
            'notes' => 'stock retirement test',
            'created_at' => $date,
        ]);
        $event = StockNotificationEvent::create([
            'inventory_movement_id' => $movement->id,
            'kind' => InventoryMovementType::Adjustment->value,
            'recipients_snapshotted_at' => $snapshotted ? $date : null,
        ]);
        $event->forceFill(['created_at' => $date])->save();

        return $event;
    }

    private function stockRecipient(StockNotificationEvent $event): StockNotificationRecipient
    {
        return $event->recipients()->create([
            'recipient_type' => 'customer',
            'telegram_id' => '399012',
            'text' => 'Stock notification fixture',
        ]);
    }
}
