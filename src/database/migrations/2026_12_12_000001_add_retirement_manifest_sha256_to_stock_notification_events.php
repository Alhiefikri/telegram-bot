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
            $table->string('retirement_manifest_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_notification_events')->whereNotNull('retirement_manifest_sha256')->exists()) {
            throw new LogicException('Retired legacy stock events must retain their manifest fingerprints.');
        }

        Schema::table('stock_notification_events', function (Blueprint $table): void {
            $table->dropColumn('retirement_manifest_sha256');
        });
    }
};
