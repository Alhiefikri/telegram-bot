<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE balance_adjustment_requests DROP CONSTRAINT balance_adjustment_money_check');
            DB::statement("ALTER TABLE balance_adjustment_requests ADD CONSTRAINT balance_adjustment_money_check CHECK (amount > 0 AND currency IN ('IDR', 'USDT') AND (currency <> 'USDT' OR (receipt_fingerprint IS NULL AND ((category = 'owner_attested' AND source_id IS NULL) OR (category = 'reversal' AND source_id IS NOT NULL)))) AND mode = 'single_owner' AND version = 1)");
        }
    }

    public function down(): void
    {
        if (DB::table('balance_adjustment_requests')->where('currency', 'USDT')->where('category', 'reversal')->exists()) {
            throw new RuntimeException('Cannot roll back while USDT reversal history exists.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE balance_adjustment_requests DROP CONSTRAINT balance_adjustment_money_check');
            DB::statement("ALTER TABLE balance_adjustment_requests ADD CONSTRAINT balance_adjustment_money_check CHECK (amount > 0 AND currency IN ('IDR', 'USDT') AND (currency <> 'USDT' OR (category = 'owner_attested' AND source_id IS NULL AND receipt_fingerprint IS NULL)) AND mode = 'single_owner' AND version = 1)");
        }
    }
};
