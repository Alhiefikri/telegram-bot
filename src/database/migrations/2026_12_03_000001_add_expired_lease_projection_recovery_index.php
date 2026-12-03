<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'telegram_outbound_effects_expired_projection_idx';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY '.self::INDEX);
        }

        // Match the coordinator's literal predicate even for generic plans.
        // Terminal history is deliberately excluded from this ordered index.
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX."
            ON telegram_outbound_effects (id)
            WHERE state = 'unknown' AND last_error_code = 'lease_expired'
              AND effect_type IN (
                'admin.broadcast_recipient', 'sales_proof.post', 'stock.notification_recipient',
                'price_change.notification_recipient', 'price_change.store_channel'
              )");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
    }
};
