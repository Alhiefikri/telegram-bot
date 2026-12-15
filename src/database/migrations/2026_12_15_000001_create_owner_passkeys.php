<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_passkey_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('rp_id', 253);
            $table->string('label', 80);
            $table->string('credential_digest', 64)->unique();
            $table->text('credential_id')->nullable();
            $table->text('public_key')->nullable();
            $table->unsignedBigInteger('signature_counter')->default(0);
            $table->timestamp('created_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->index(['user_id', 'rp_id', 'revoked_at'], 'owner_passkey_active_credentials');
        });

        Schema::create('owner_passkey_challenges', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('binding', 64);
            $table->json('context');
            $table->timestamp('expires_at');
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_passkey_challenges');
        Schema::dropIfExists('owner_passkey_credentials');
    }
};
