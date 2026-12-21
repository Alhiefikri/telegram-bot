<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'order_items'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->boolean('manual_stock')->default(false));
        }
    }

    public function down(): void
    {
        foreach (['products', 'order_items'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('manual_stock'));
        }
    }
};
