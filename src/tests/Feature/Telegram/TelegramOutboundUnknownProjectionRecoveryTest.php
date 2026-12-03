<?php

namespace Tests\Feature\Telegram;

use App\Enums\InventoryMovementType;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductPriceChangeEvent;
use App\Models\ProductPriceChangeNotificationRecipient;
use App\Models\SalesProofPost;
use App\Models\StockNotificationEvent;
use App\Models\StockNotificationRecipient;
use App\Models\TelegramBroadcast;
use App\Models\TelegramBroadcastRecipient;
use App\Models\TelegramOutboundEffect;
use App\Services\Telegram\TelegramOutboundEffectRecovery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\NonTransactionalDatabaseTestCase;

class TelegramOutboundUnknownProjectionRecoveryTest extends NonTransactionalDatabaseTestCase
{
    private const CURSOR = 'telegram:recover-outbound:cursor:expired_lease_projections';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(self::CURSOR);
        Http::fake();
        Queue::fake();
    }

    public function test_stock_recovery_coalesces_aggregates_and_repeated_pages_do_not_write_or_recount(): void
    {
        [$movement, $recipients, $effects] = $this->stockPage(3);
        $writes = 0;
        $counts = 0;
        DB::listen(function (QueryExecuted $query) use (&$writes, &$counts): void {
            if (str_starts_with($query->sql, 'update "stock_notification_recipients"')) {
                $writes++;
            }
            if ($this->isStockAggregate($query)) {
                $counts++;
            }
        });

        $this->recover();
        $this->assertSame(3, $writes);
        $this->assertSame(2, $counts, 'One movement needs one effect count and one resolved count, not one pair per recipient.');
        foreach ($recipients as $recipient) {
            $this->assertSame(2, $recipient->fresh()->attempts);
            $this->assertSame('Lease outcome needs review.', $recipient->fresh()->last_error);
            $this->assertNull($recipient->fresh()->terminal_failed_at);
            $this->assertNull($recipient->fresh()->sent_at);
        }
        $writes = $counts = 0;
        $this->recover();
        $this->assertSame(0, $writes);
        $this->assertSame(0, $counts);
        $this->assertNull($movement->fresh()->stock_notification_sent_at);
        foreach ($effects as $effect) {
            $this->assertSame(TelegramOutboundEffectState::Unknown, $effect->fresh()->state);
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_missing_sources_in_all_five_families_can_reappear_and_be_repaired_without_resend(): void
    {
        [, $stockRecipients, $stockEffects] = $this->stockPage(1);
        $customer = Customer::factory()->create();
        $broadcast = TelegramBroadcast::create(['broadcast_key' => (string) str()->uuid(), 'message' => 'Recovery fixture']);
        $broadcastRecipient = TelegramBroadcastRecipient::create([
            'broadcast_id' => $broadcast->id, 'customer_id' => $customer->id, 'telegram_id' => (string) $customer->telegram_id,
        ]);
        $order = Order::factory()->create();
        $post = SalesProofPost::create(['order_id' => $order->id, 'status' => SalesProofPost::STATUS_PENDING, 'attempts' => 0]);
        $product = Product::factory()->create();
        $priceEvent = ProductPriceChangeEvent::create([
            'event_key' => (string) str()->uuid(), 'product_id' => $product->id, 'product_name' => $product->name,
            'old_price_amount' => 30000, 'new_price_amount' => 25000, 'recipients_materialized_at' => now(),
        ]);
        $priceRecipient = ProductPriceChangeNotificationRecipient::create([
            'event_id' => $priceEvent->id, 'customer_id' => $customer->id, 'telegram_id' => (string) $customer->telegram_id,
        ]);
        $effects = [
            ...$stockEffects,
            $this->effect(2, $broadcastRecipient, TelegramOutboundEffectType::AdminBroadcastRecipient),
            $this->effect(3, $order, TelegramOutboundEffectType::SalesProofPost),
            $this->effect(4, $priceRecipient, TelegramOutboundEffectType::PriceChangeNotificationRecipient),
            $this->effect(5, $priceEvent, TelegramOutboundEffectType::PriceChangeStoreChannel),
        ];
        // Parent event precedes its recipient when the source projection returns.
        $projections = [$stockRecipients[0], $broadcastRecipient, $post, $priceEvent, $priceRecipient];
        $snapshots = array_map(fn (Model $model): array => [$model->getTable(), $model->getAttributes()], $projections);
        foreach (array_reverse($projections) as $projection) {
            DB::table($projection->getTable())->where('id', $projection->getKey())->delete();
        }

        $this->recover();
        foreach ($effects as $effect) {
            $this->assertSame(TelegramOutboundEffectState::Unknown, $effect->fresh()->state);
        }
        foreach ($snapshots as [$table, $attributes]) {
            DB::table($table)->insert($attributes);
        }
        $this->recover();
        foreach ([$stockRecipients[0], $broadcastRecipient, $post, $priceRecipient] as $projection) {
            $this->assertSame(2, $projection->fresh()->attempts);
        }
        $this->assertSame(SalesProofPost::STATUS_UNKNOWN, $post->fresh()->status);
        $this->assertSame(2, $priceEvent->fresh()->store_channel_attempts);
        foreach ([$stockRecipients[0], $post, $priceRecipient] as $projection) {
            $this->assertSame('Lease outcome needs review.', $projection->fresh()->last_error);
        }
        $this->assertSame('Lease outcome needs review.', $priceEvent->fresh()->store_channel_last_error);

        // A repair is not a permanent marker: later missing error fields or
        // stale attempts must remain repairable after a completed sweep.
        foreach ([$stockRecipients[0], $broadcastRecipient, $post, $priceRecipient] as $projection) {
            $projection->fresh()->forceFill(['attempts' => 0])->save();
        }
        $priceEvent->fresh()->forceFill(['store_channel_last_error' => null])->save();
        $this->recover();
        foreach ([$stockRecipients[0], $broadcastRecipient, $post, $priceRecipient] as $projection) {
            $this->assertSame(2, $projection->fresh()->attempts);
        }
        $this->assertSame('Lease outcome needs review.', $priceEvent->fresh()->store_channel_last_error);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_aggregate_failure_rolls_back_the_whole_page_and_does_not_acknowledge_its_cursor(): void
    {
        [, $recipients, $effects] = $this->stockPage(2);
        $fail = true;
        DB::listen(function (QueryExecuted $query) use (&$fail): void {
            if ($fail && $this->isStockAggregate($query)) {
                $fail = false;
                throw new RuntimeException('aggregate statement interrupted');
            }
        });
        try {
            $this->recover(2);
            $this->fail('Expected the interrupted aggregate to abort the recovery page.');
        } catch (RuntimeException $exception) {
            $this->assertSame('aggregate statement interrupted', $exception->getMessage());
        }
        $this->assertNull(Cache::get(self::CURSOR));
        foreach ($recipients as $recipient) {
            $this->assertSame(0, $recipient->fresh()->attempts);
            $this->assertNull($recipient->fresh()->last_error);
        }
        $this->recover(2);
        $this->assertSame($effects[1]->id, Cache::get(self::CURSOR));
        foreach ($recipients as $recipient) {
            $this->assertSame(2, $recipient->fresh()->attempts);
        }
    }

    public function test_operator_review_between_candidate_load_and_projection_repair_is_not_overwritten(): void
    {
        [, $recipients, $effects] = $this->stockPage(1);
        $review = true;
        DB::listen(function (QueryExecuted $query) use (&$review, $effects): void {
            if ($review && str_contains($query->sql, "state = 'unknown' AND last_error_code = 'lease_expired'")) {
                $review = false;
                $effects[0]->forceFill(['state' => TelegramOutboundEffectState::ManualReview, 'manual_review_at' => now()])->save();
            }
        });
        $this->recover();
        $this->assertSame(TelegramOutboundEffectState::ManualReview, $effects[0]->fresh()->state);
        $this->assertSame(0, $recipients[0]->fresh()->attempts);
        $this->assertNull($recipients[0]->fresh()->last_error);
        Http::assertNothingSent();
    }

    public function test_synchronized_missing_and_future_sources_do_not_starve_later_holes_and_cursor_loss_is_safe(): void
    {
        [, $recipients, $effects] = $this->stockPage(4);
        $recipients[0]->forceFill(['attempts' => 2, 'last_error' => 'Lease outcome needs review.'])->save();
        $snapshot = $recipients[1]->getAttributes();
        DB::table('stock_notification_recipients')->where('id', $recipients[1]->id)->delete();
        $effects[2]->forceFill(['unknown_at' => now()->addHour()])->save();
        for ($page = 0; $page < 4; $page++) {
            $this->recover(1);
        }
        $this->assertSame(0, $recipients[2]->fresh()->attempts);
        $this->assertSame(2, $recipients[3]->fresh()->attempts);
        DB::table('stock_notification_recipients')->insert($snapshot);
        Cache::forget(self::CURSOR);
        $this->recover(1);
        $this->recover(1);
        $this->assertSame(2, $recipients[1]->fresh()->attempts);
        $this->travel(2)->hours();
        $this->recover(1);
        $this->assertSame(2, $recipients[2]->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_sent_projections_and_explicit_sales_proof_review_are_preserved(): void
    {
        [, $recipients] = $this->stockPage(1);
        $recipients[0]->forceFill(['sent_at' => now(), 'attempts' => 7, 'last_error' => 'operator decision'])->save();
        $order = Order::factory()->create();
        $post = SalesProofPost::create([
            'order_id' => $order->id, 'status' => SalesProofPost::STATUS_MANUAL_REVIEW, 'attempts' => 7, 'last_error' => 'operator decision',
        ]);
        $this->effect(2, $order, TelegramOutboundEffectType::SalesProofPost);
        $this->recover();
        $this->assertSame(7, $recipients[0]->fresh()->attempts);
        $this->assertSame('operator decision', $recipients[0]->fresh()->last_error);
        $this->assertSame(SalesProofPost::STATUS_MANUAL_REVIEW, $post->fresh()->status);
        $this->assertSame(7, $post->fresh()->attempts);
        Http::assertNothingSent();
    }

    private function recover(int $limit = 25): void
    {
        app(TelegramOutboundEffectRecovery::class)->recoverExpiredLeases(limit: $limit);
    }

    private function stockPage(int $count): array
    {
        $movement = InventoryMovement::factory()->create(['order_id' => null]);
        $event = StockNotificationEvent::create([
            'inventory_movement_id' => $movement->id, 'kind' => InventoryMovementType::Adjustment->value, 'recipients_snapshotted_at' => now(),
        ]);
        $recipients = $effects = [];
        for ($id = 1; $id <= $count; $id++) {
            $recipient = StockNotificationRecipient::create([
                'stock_notification_event_id' => $event->id, 'telegram_id' => (string) (9000 + $id), 'locale' => 'id', 'text' => 'Stock fixture',
            ]);
            $recipients[] = $recipient;
            $effects[] = $this->effect($id, $recipient, TelegramOutboundEffectType::StockNotificationRecipient);
        }

        return [$movement, $recipients, $effects];
    }

    private function effect(int $id, Model $source, TelegramOutboundEffectType $type): TelegramOutboundEffect
    {
        return TelegramOutboundEffect::factory()->create([
            'id' => sprintf('00000000-0000-0000-0000-%012d', $id),
            'effect_type' => $type->value, 'source_type' => $source::class, 'source_id' => (string) $source->getKey(),
            'state' => TelegramOutboundEffectState::Unknown, 'attempts' => 2, 'unknown_at' => now()->subMinute(),
            'last_error_code' => 'lease_expired', 'last_error' => 'Lease outcome needs review.', 'next_attempt_at' => null,
        ]);
    }

    private function isStockAggregate(QueryExecuted $query): bool
    {
        return str_contains($query->sql, 'count(*)')
            && str_contains($query->sql, '"telegram_outbound_effects"')
            && in_array(StockNotificationRecipient::class, $query->bindings, true);
    }
}
