<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_notification_events', function (Blueprint $table): void {
            $table->timestamp('retired_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_notification_events')->whereNotNull('retired_at')->exists()) {
            throw new LogicException('Retired stock notification events must retain their replay markers.');
        }

        Schema::table('stock_notification_events', function (Blueprint $table): void {
            $table->dropColumn('retired_at');
        });
    }
};
