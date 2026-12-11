<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_channel_settings', function (Blueprint $table): void {
            $table->string('log_group_chat_id')->nullable();
            $table->timestamp('log_group_activated_at')->nullable();
        });
        Schema::table('stock_notification_events', function (Blueprint $table): void {
            $table->string('log_group_chat_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_notification_events', function (Blueprint $table): void {
            $table->dropColumn('log_group_chat_id');
        });
        Schema::table('store_channel_settings', function (Blueprint $table): void {
            $table->dropColumn(['log_group_chat_id', 'log_group_activated_at']);
        });
    }
};
