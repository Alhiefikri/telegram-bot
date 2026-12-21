<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_supplier_sources', function (Blueprint $table): void {
            $table->softDeletes();
            $table->dropUnique('product_supplier_source_unique');
        });
        DB::statement('CREATE UNIQUE INDEX product_supplier_source_current_unique ON product_supplier_sources (product_id, supplier_catalog_item_id) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        if (DB::table('product_supplier_sources')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Cannot roll back supplier source archival while detached mappings are retained.');
        }

        DB::statement('DROP INDEX product_supplier_source_current_unique');
        Schema::table('product_supplier_sources', function (Blueprint $table): void {
            $table->unique(['product_id', 'supplier_catalog_item_id'], 'product_supplier_source_unique');
            $table->dropSoftDeletes();
        });
    }
};
