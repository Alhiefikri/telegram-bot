<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_purchase_dispatches', function (Blueprint $table): void {
            $table->text('response_payload')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('supplier_purchase_dispatches')->whereNotNull('response_payload')->exists()) {
            throw new RuntimeException('Finalize captured supplier responses before dropping their journal.');
        }

        Schema::table('supplier_purchase_dispatches', function (Blueprint $table): void {
            $table->dropColumn('response_payload');
        });
    }
};
