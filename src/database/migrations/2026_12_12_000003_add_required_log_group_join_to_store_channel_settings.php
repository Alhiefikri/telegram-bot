<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_channel_settings', function (Blueprint $table): void {
            $table->boolean('require_log_group_join')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('store_channel_settings', function (Blueprint $table): void {
            $table->dropColumn('require_log_group_join');
        });
    }
};
