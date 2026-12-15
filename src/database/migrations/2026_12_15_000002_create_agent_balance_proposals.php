<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_balance_credentials', function (Blueprint $table): void {
            $table->id();
            $table->string('label', 80);
            $table->string('token_digest', 64)->unique();
            $table->foreignId('issued_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
        });

        Schema::create('agent_balance_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('credential_id')->constrained('agent_balance_credentials')->restrictOnDelete();
            $table->uuid('idempotency_key');
            $table->string('operation', 8);
            $table->string('telegram_id', 19);
            $table->string('currency', 4);
            $table->unsignedBigInteger('amount')->nullable();
            $table->uuid('source_id')->nullable();
            $table->string('reason', 500);
            $table->foreignUuid('preview_id')->nullable()->unique()->constrained('balance_adjustment_requests')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['credential_id', 'idempotency_key']);
            $table->index(['created_at', 'id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
ALTER TABLE agent_balance_credentials ADD CONSTRAINT agent_balance_credential_shape CHECK (
    token_digest ~ '^[0-9a-f]{64}$' AND expires_at > created_at
    AND ((revoked_at IS NULL) = (revoked_by_user_id IS NULL))
);
ALTER TABLE agent_balance_proposals ADD CONSTRAINT agent_balance_proposal_shape CHECK (
    currency IN ('IDR', 'USDT') AND telegram_id ~ '^[1-9][0-9]{0,18}$'
    AND ((operation = 'credit' AND amount IS NOT NULL AND amount > 0 AND source_id IS NULL)
        OR (operation = 'reversal' AND amount IS NULL AND source_id IS NOT NULL))
);
CREATE OR REPLACE FUNCTION guard_agent_balance_credential() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Agent balance credential history is immutable';
    END IF;
    IF (to_jsonb(NEW) - 'revoked_at' - 'revoked_by_user_id') IS DISTINCT FROM (to_jsonb(OLD) - 'revoked_at' - 'revoked_by_user_id')
       OR OLD.revoked_at IS NOT NULL OR NEW.revoked_at IS NULL THEN
        RAISE EXCEPTION 'Agent balance credentials may only be revoked once';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER agent_balance_credential_guard BEFORE UPDATE OR DELETE ON agent_balance_credentials
FOR EACH ROW EXECUTE FUNCTION guard_agent_balance_credential();

CREATE OR REPLACE FUNCTION guard_agent_balance_proposal() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Agent balance proposal history is immutable';
    END IF;
    IF (to_jsonb(NEW) - 'preview_id') IS DISTINCT FROM (to_jsonb(OLD) - 'preview_id')
       OR OLD.preview_id IS NOT NULL OR NEW.preview_id IS NULL THEN
        RAISE EXCEPTION 'Agent balance proposals may only be linked to one preview';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER agent_balance_proposal_guard BEFORE UPDATE OR DELETE ON agent_balance_proposals
FOR EACH ROW EXECUTE FUNCTION guard_agent_balance_proposal();
SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_balance_proposals');
        Schema::dropIfExists('agent_balance_credentials');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_agent_balance_proposal()');
            DB::statement('DROP FUNCTION guard_agent_balance_credential()');
        }
    }
};
