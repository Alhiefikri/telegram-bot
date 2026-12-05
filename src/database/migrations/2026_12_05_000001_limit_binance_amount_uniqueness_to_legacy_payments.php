<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const INDEX = 'payments_pending_binance_auto_amount_unique';

    public function up(): void
    {
        $this->replaceIndex(legacyOnly: true);
    }

    public function down(): void
    {
        $this->replaceIndex(legacyOnly: false);
    }

    private function replaceIndex(bool $legacyOnly): void
    {
        DB::transaction(function () use ($legacyOnly): void {
            $enabled = DB::getDriverName() === 'pgsql' ? 'IS TRUE' : '= 1';
            $mode = $legacyOnly ? " AND binance_verification_mode = 'amount_unique'" : '';

            DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
            DB::statement('CREATE UNIQUE INDEX '.self::INDEX." ON payments (amount)
                WHERE provider = 'manual' AND method = 'BINANCE_PAY_ID' AND status = 'pending'
                    AND binance_auto_verification_enabled {$enabled}{$mode}");
        });
    }
};
