<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_fulfillment_reviews', function (Blueprint $table): void {
            $table->string('balance_credit_reference', 96)->nullable()->unique();
            $table->index(['order_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::table('manual_fulfillment_reviews', function (Blueprint $table): void {
            $table->dropUnique(['balance_credit_reference']);
            $table->dropIndex(['order_id', 'state']);
            $table->dropColumn('balance_credit_reference');
        });
    }
};
