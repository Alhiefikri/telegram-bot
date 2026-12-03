<?php

namespace Tests\Feature\Telegram;

use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Models\TelegramOutboundEffect;
use App\Services\Telegram\AdminOrderNotificationDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectLedgerProtocol;
use App\Services\Telegram\TelegramOutboundEffectRecovery;
use App\Services\Telegram\TelegramOutboundRecoveryPage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

class TelegramOutboundRecoveryPageTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = [
        TelegramOutboundEffectType::AdminOrderPaidNotification->value,
        TelegramOutboundEffectType::ReceiptCredentials->value,
        TelegramOutboundEffectType::SakurupiahCheckoutInstructions->value,
    ];

    public function test_global_pages_preserve_order_and_do_not_skip_later_members_of_a_family(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->effect($i, self::TYPES[($i - 1) % 3]);
        }
        $pages = app(TelegramOutboundRecoveryPage::class);
        $seen = [];
        for ($page = 0; $page < 3; $page++) {
            $seen = [...$seen, ...$pages->loadUnion('ordered_families', $this->families(), 3)->modelKeys()];
        }

        $this->assertSame(array_map($this->id(...), range(1, 9)), $seen);
        // A full final page wraps on the next empty read, not into lost work.
        $this->assertSame([$this->id(1), $this->id(2), $this->id(3)],
            $pages->loadUnion('ordered_families', $this->families(), 3)->modelKeys());
    }

    public function test_losing_the_cursor_rediscovers_work_without_changing_delivery_authority(): void
    {
        $first = $this->effect(1, self::TYPES[0]);
        $second = $this->effect(2, self::TYPES[1]);
        $pages = app(TelegramOutboundRecoveryPage::class);
        $this->assertSame([$first->id], $pages->loadUnion('lost_cursor', $this->families(), 1)->modelKeys());
        Cache::forget('telegram:recover-outbound:cursor:lost_cursor');
        $this->assertSame([$first->id], $pages->loadUnion('lost_cursor', $this->families(), 1)->modelKeys());

        $protocol = app(TelegramOutboundEffectLedgerProtocol::class);
        $claim = $protocol->claim($first->id);
        $this->assertNotNull($claim);
        $this->assertNull($protocol->claim($first->id));
        $this->assertSame([$second->id], $pages->loadUnion('lost_cursor', $this->families(), 1)->modelKeys());
    }

    public function test_union_preserves_due_retry_terminal_and_receipt_predecessor_rules(): void
    {
        $this->effect(1, self::TYPES[0], ['state' => 'unknown']);
        $this->effect(2, self::TYPES[0], ['state' => 'manual_review']);
        $this->effect(3, self::TYPES[0], ['state' => 'failed', 'last_error_code' => 'telegram_http_403']);
        $this->effect(4, self::TYPES[0], ['next_attempt_at' => now()->addHour()]);
        $this->effect(5, self::TYPES[0], ['attempts' => 3]);
        $this->effect(6, self::TYPES[1], ['effect_group_key' => 'blocked', 'state' => 'unknown']);
        $this->effect(7, self::TYPES[1], ['effect_group_key' => 'blocked', 'sequence' => 2]);
        $ready = $this->effect(8, self::TYPES[0], ['state' => 'failed', 'attempts' => 1]);
        $checkout = $this->effect(9, self::TYPES[2]);

        $this->assertSame([$ready->id, $checkout->id],
            app(TelegramOutboundRecoveryPage::class)->loadUnion('eligibility', $this->families(), 25)->modelKeys());
        $this->assertSame(TelegramOutboundEffectState::Unknown, TelegramOutboundEffect::findOrFail($this->id(6))->state);
    }

    public function test_process_does_not_advance_the_cursor_when_its_consumer_fails(): void
    {
        $this->effect(1, self::TYPES[0]);
        $next = $this->effect(2, self::TYPES[0]);
        $cursorKey = 'telegram:recover-outbound:cursor:failed_consumer';
        Cache::put($cursorKey, $this->id(1));
        try {
            app(TelegramOutboundRecoveryPage::class)->process(
                'failed_consumer', TelegramOutboundEffect::query(), 1,
                function ($page): void {
                    DB::transaction(function () use ($page): void {
                        $page->first()->forceFill(['attempts' => 9])->save();
                        throw new RuntimeException('projection statement timeout');
                    });
                },
            );
            $this->fail('Expected the page consumer to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('projection statement timeout', $exception->getMessage());
        }
        $this->assertSame($this->id(1), Cache::get($cursorKey));
        $this->assertSame(0, $next->fresh()->attempts);
    }

    public function test_process_waits_for_the_enclosing_transaction_and_discards_its_cursor_on_rollback(): void
    {
        $effect = $this->effect(1, self::TYPES[0]);
        $cursorKey = 'telegram:recover-outbound:cursor:rolled_back_consumer';
        Cache::forget($cursorKey);
        DB::beginTransaction();
        try {
            app(TelegramOutboundRecoveryPage::class)->process(
                'rolled_back_consumer', TelegramOutboundEffect::query(), 1,
                fn ($page) => DB::transaction(fn () => $page->first()->forceFill(['attempts' => 9])->save()),
            );
            $this->assertNull(Cache::get($cursorKey));
        } finally {
            DB::rollBack();
        }
        $this->assertNull(Cache::get($cursorKey));
        $this->assertSame(0, $effect->fresh()->attempts);
    }

    public function test_postgres_page_does_not_read_every_ready_effect_before_applying_its_limit(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires actual PostgreSQL execution plans.');
        }
        foreach (self::TYPES as $i => $type) {
            DB::insert("INSERT INTO telegram_outbound_effects
                (id, effect_key, effect_type, source_type, source_id, telegram_chat_id, telegram_method, state, attempts)
                SELECT md5(? || n)::uuid, ? || n, ?, 'fixture', n::text, '1', 'sendMessage', 'pending', 0
                FROM generate_series(1, 10000) n", ["family-$i-", "family-$i-", $type]);
        }
        DB::statement('ANALYZE telegram_outbound_effects');
        $captured = null;
        DB::listen(function (QueryExecuted $event) use (&$captured): void {
            if (str_contains($event->sql, 'union all') && ! str_starts_with($event->sql, 'EXPLAIN')) {
                $captured = $event;
            }
        });
        $page = app(TelegramOutboundRecoveryPage::class)->loadUnion('large_backlog', $this->families(), 25);
        $this->assertCount(25, $page);
        $this->assertNotNull($captured);
        /** @var QueryExecuted $captured */
        $plan = json_decode(DB::selectOne('EXPLAIN (ANALYZE, FORMAT JSON) '.$captured->sql, $captured->bindings)->{'QUERY PLAN'}, true)[0]['Plan'];
        $this->assertLessThanOrEqual(75, $this->rowsRead($plan), 'A 25-row page must not read all 30,000 ready effects.');
    }

    #[Group('postgres-release')]
    public function test_postgres_local_review_cleanup_uses_a_partial_index_for_empty_pages(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires actual PostgreSQL execution plans.');
        }

        DB::insert("INSERT INTO telegram_outbound_effects
            (id, effect_key, effect_type, source_type, source_id, telegram_chat_id, telegram_method, state, attempts)
            SELECT md5('cleanup-' || n)::uuid, 'cleanup-' || n, ?, 'fixture', n::text, '1', 'sendMessage', 'sent', 0
            FROM generate_series(1, 20000) n", [TelegramOutboundEffectType::AdminOrderPaidNotification->value]);
        DB::statement('ANALYZE telegram_outbound_effects');
        DB::statement('SET LOCAL plan_cache_mode = force_generic_plan');

        $captured = null;
        DB::listen(function (QueryExecuted $event) use (&$captured): void {
            if (str_contains($event->sql, 'local_review_cleanup_finished') && ! str_starts_with($event->sql, 'EXPLAIN')) {
                $captured = $event;
            }
        });

        $this->assertSame(0, app(AdminOrderNotificationDeliveryPipeline::class)->recoverLocalReviewCleanup(10));
        $this->assertNotNull($captured);
        /** @var QueryExecuted $captured */
        $plan = DB::select('EXPLAIN (ANALYZE) '.$captured->sql, $captured->bindings);
        $this->assertStringContainsString('telegram_outbound_effects_local_review_cleanup_idx', implode("\n", array_column($plan, 'QUERY PLAN')));
    }

    #[Group('postgres-release')]
    public function test_postgres_expired_projection_pages_use_the_small_partial_index_with_generic_plans(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires actual PostgreSQL execution plans.');
        }
        foreach (['sent', 'excluded', 'eligible'] as $fixture) {
            DB::insert("INSERT INTO telegram_outbound_effects
                (id, effect_key, effect_type, source_type, source_id, telegram_chat_id, telegram_method, state, attempts, last_error_code)
                SELECT md5(? || n)::uuid, ? || n, ?, 'fixture', n::text, '1', 'sendMessage', ?, 0, 'lease_expired'
                FROM generate_series(1, 20000) n", [
                $fixture, $fixture,
                $fixture === 'excluded' ? TelegramOutboundEffectType::AdminOrderPaidNotification->value : TelegramOutboundEffectType::StockNotificationRecipient->value,
                $fixture === 'sent' ? 'sent' : 'unknown',
            ]);
        }
        DB::statement('ANALYZE telegram_outbound_effects');
        DB::statement('SET LOCAL plan_cache_mode = force_generic_plan');
        $captured = null;
        DB::listen(function (QueryExecuted $event) use (&$captured): void {
            if (str_contains($event->sql, "state = 'unknown' AND last_error_code = 'lease_expired'")
                && ! str_starts_with($event->sql, 'EXPLAIN')) {
                $captured = $event;
            }
        });
        app(TelegramOutboundEffectRecovery::class)->recoverExpiredLeases(limit: 25);
        $this->assertNotNull($captured);
        /** @var QueryExecuted $captured */
        $plan = json_decode(DB::selectOne('EXPLAIN (ANALYZE, FORMAT JSON) '.$captured->sql, $captured->bindings)->{'QUERY PLAN'}, true)[0]['Plan'];
        $this->assertStringContainsString('telegram_outbound_effects_expired_projection_idx', json_encode($plan));
        $this->assertLessThanOrEqual(25, $this->rowsRead($plan));

        DB::table('telegram_outbound_effects')->where('state', 'unknown')
            ->where('effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value)->delete();
        DB::statement('ANALYZE telegram_outbound_effects');
        $plan = DB::select('EXPLAIN (ANALYZE) '.$captured->sql, $captured->bindings);
        $this->assertStringContainsString('telegram_outbound_effects_expired_projection_idx', implode("\n", array_column($plan, 'QUERY PLAN')));
    }

    private function rowsRead(array $node): int
    {
        $rows = ($node['Relation Name'] ?? '') === 'telegram_outbound_effects'
            ? (int) ($node['Actual Rows'] * $node['Actual Loops']) : 0;
        foreach ($node['Plans'] ?? [] as $child) {
            $rows += $this->rowsRead($child);
        }

        return $rows;
    }

    private function families(): array
    {
        return array_map(fn (string $type) => app(TelegramOutboundEffectLedgerProtocol::class)->readyToDispatchQuery(now(), $type), self::TYPES);
    }

    private function effect(int $id, string $type, array $attributes = []): TelegramOutboundEffect
    {
        return TelegramOutboundEffect::factory()->create(array_merge([
            'id' => $this->id($id), 'effect_type' => $type, 'next_attempt_at' => null,
        ], $attributes));
    }

    private function id(int $id): string
    {
        return sprintf('00000000-0000-0000-0000-%012d', $id);
    }
}
