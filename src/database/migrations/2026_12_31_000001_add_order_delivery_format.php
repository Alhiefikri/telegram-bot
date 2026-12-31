<?php

use App\Enums\OrderDeliveryFormat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'order_items'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->string('delivery_format', 32)->default(OrderDeliveryFormat::Account->value);
                $table->json('link_package_origins')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('order_items')->where('delivery_format', OrderDeliveryFormat::LinkPackage->value)->exists()) {
            throw new RuntimeException('Cannot remove delivery format snapshots while Paket Link orders exist.');
        }
        foreach (['products', 'order_items'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn(['delivery_format', 'link_package_origins']));
        }
    }
};
