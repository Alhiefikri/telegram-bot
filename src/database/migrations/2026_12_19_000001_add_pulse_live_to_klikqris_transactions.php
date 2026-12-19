<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['payments', 'store_balance_top_ups'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->boolean('klikqris_pulse_live')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['payments', 'store_balance_top_ups'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('klikqris_pulse_live');
            });
        }
    }
};
