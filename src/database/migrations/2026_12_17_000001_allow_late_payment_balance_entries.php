<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const EXISTING_USDT_KINDS = "'funding_credit', 'owner_adjustment_credit', 'purchase_debit', 'refund_credit', 'reversal_debit', 'owner_balance_correction_credit', 'owner_balance_correction_debit'";

    public function up(): void
    {
        $this->replaceUsdtKindConstraint(self::EXISTING_USDT_KINDS.", 'late_payment_credit'");
    }

    public function down(): void
    {
        if (DB::table('store_balance_entries')->where('kind', 'late_payment_credit')->exists()
            || DB::table('customer_usdt_balance_entries')->where('kind', 'late_payment_credit')->exists()) {
            throw new RuntimeException('Cannot roll back while late payment balance entries exist.');
        }

        $this->replaceUsdtKindConstraint(self::EXISTING_USDT_KINDS);
    }

    private function replaceUsdtKindConstraint(string $kinds): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE customer_usdt_balance_entries DROP CONSTRAINT customer_usdt_balance_entries_kind_check');
            DB::statement('ALTER TABLE customer_usdt_balance_entries ADD CONSTRAINT customer_usdt_balance_entries_kind_check CHECK (kind IN ('.$kinds.'))');
        }
    }
};
