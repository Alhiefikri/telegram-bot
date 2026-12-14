<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('telegram_outbound_effects')
            ->where('effect_type', 'admin.order_paid_notification')
            ->where('state', 'sent')
            ->where('effect_key', 'like', '%:result')
            ->whereNotNull('telegram_message_id')
            ->where('outcome_metadata->paid_outcome->resolved', true)
            ->whereNull('outcome_metadata->local_review_cleanup_finished')
            ->whereExists(function ($previous): void {
                $previous->selectRaw('1')->from('telegram_outbound_effects as previous')
                    ->whereColumn('previous.id', 'telegram_outbound_effects.supersedes_effect_id')
                    ->whereColumn('previous.telegram_chat_id', 'telegram_outbound_effects.telegram_chat_id')
                    ->whereColumn('previous.telegram_message_id', '<>', 'telegram_outbound_effects.telegram_message_id')
                    ->where('previous.state', 'sent');
            })
            ->update(['outcome_metadata->clean_up_local_review' => true]);
    }

    public function down(): void {}
};
