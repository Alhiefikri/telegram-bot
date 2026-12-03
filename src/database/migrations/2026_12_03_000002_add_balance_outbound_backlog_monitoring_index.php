<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'telegram_outbound_effects_balance_backlog_idx';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY '.self::INDEX);
        }

        // Monitoring includes every failed effect, even non-retryable failures.
        // The dispatch-family index has a narrower predicate and no age order.
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX."
            ON telegram_outbound_effects (effect_type, created_at, id) INCLUDE (state)
            WHERE state IN ('pending', 'failed')
              AND effect_type IN (
                  'usdt.top_up_receipt',
                  'usdt.refund_receipt',
                  'balance.top_up_receipt',
                  'admin.balance_top_up_owner_alert',
                  'admin.balance_top_up_paid_notification',
                  'balance.owner_compensation_notification'
              )");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
    }
};
