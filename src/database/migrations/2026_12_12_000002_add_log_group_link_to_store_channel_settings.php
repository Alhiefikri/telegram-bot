<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_channel_settings', function (Blueprint $table): void {
            $table->string('log_group_link')->nullable();
        });

        DB::table('telegram_ui_icons')->insertOrIgnore([
            'key' => 'menu.stock_updates',
            'label' => 'Update Stok',
            'fallback_emoji' => '🔔',
            'sort_order' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('telegram_ui_icons')->where('key', 'menu.stock_updates')->delete();

        Schema::table('store_channel_settings', function (Blueprint $table): void {
            $table->dropColumn('log_group_link');
        });
    }
};
