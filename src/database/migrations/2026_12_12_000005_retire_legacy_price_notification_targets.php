<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('telegram_outbound_effects')
            ->where(function ($query): void {
                $query->where('effect_type', 'price_change.notification_recipient')
                    ->orWhere(fn ($channel) => $channel->where('effect_type', 'price_change.store_channel')->where('target_type', '<>', 'store_log_group'));
            })
            ->where(function ($query): void {
                $query->whereIn('state', ['pending', 'sending', 'unknown', 'manual_review'])
                    ->orWhere(fn ($retry) => $retry->where('state', 'failed')->whereNotNull('next_attempt_at'));
            })
            ->update([
                'state' => 'failed',
                'lease_until' => null,
                'claim_token' => null,
                'next_attempt_at' => null,
                'failed_at' => $now,
                'last_error_code' => 'price_change_legacy_target_retired',
                'last_error' => 'Retail price notifications are now sent only to the Store Log Group.',
                'updated_at' => $now,
            ]);
    }

    public function down(): void
    {
        // Never reactivate cancelled customer deliveries on rollback.
    }
};
