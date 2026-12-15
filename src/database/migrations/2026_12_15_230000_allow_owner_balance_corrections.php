<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const EXISTING_MONEY = "amount > 0 AND currency IN ('IDR', 'USDT') AND (currency <> 'USDT' OR (receipt_fingerprint IS NULL AND ((category = 'owner_attested' AND source_id IS NULL) OR (category = 'reversal' AND source_id IS NOT NULL)))) AND mode = 'single_owner' AND version = 1";

    private const EXISTING_USDT_KINDS = "'funding_credit', 'owner_adjustment_credit', 'purchase_debit', 'refund_credit', 'reversal_debit'";

    public function up(): void
    {
        Schema::table('balance_adjustment_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('balance_before')->nullable();
            $table->unsignedBigInteger('target_balance')->nullable();
            $table->unsignedBigInteger('balance_cursor')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            $this->replaceConstraints(
                "category <> 'set_balance' AND balance_before IS NULL AND target_balance IS NULL AND balance_cursor IS NULL AND ".self::EXISTING_MONEY
                ." OR (category = 'set_balance' AND currency IN ('IDR', 'USDT') AND source_id IS NULL AND receipt_fingerprint IS NULL"
                .' AND balance_before IS NOT NULL AND target_balance IS NOT NULL AND balance_cursor IS NOT NULL'
                .' AND balance_before >= 0 AND target_balance >= 0 AND balance_cursor >= 0'
                ." AND amount > 0 AND amount = ABS(target_balance - balance_before) AND mode = 'single_owner' AND version = 1)",
                self::EXISTING_USDT_KINDS.", 'owner_balance_correction_credit', 'owner_balance_correction_debit'",
            );
        }
    }

    public function down(): void
    {
        if (DB::table('balance_adjustment_requests')->where('category', 'set_balance')->exists()) {
            throw new RuntimeException('Cannot roll back while balance correction history exists.');
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->replaceConstraints(self::EXISTING_MONEY, self::EXISTING_USDT_KINDS);
        }

        Schema::table('balance_adjustment_requests', function (Blueprint $table): void {
            $table->dropColumn(['balance_before', 'target_balance', 'balance_cursor']);
        });
    }

    private function replaceConstraints(string $money, string $usdtKinds): void
    {
        DB::statement('ALTER TABLE balance_adjustment_requests DROP CONSTRAINT balance_adjustment_money_check');
        DB::statement('ALTER TABLE balance_adjustment_requests ADD CONSTRAINT balance_adjustment_money_check CHECK ('.$money.')');
        DB::statement('ALTER TABLE customer_usdt_balance_entries DROP CONSTRAINT customer_usdt_balance_entries_kind_check');
        DB::statement('ALTER TABLE customer_usdt_balance_entries ADD CONSTRAINT customer_usdt_balance_entries_kind_check CHECK (kind IN ('.$usdtKinds.'))');
    }
};
