<?php

namespace App\Console\Commands;

use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Models\StockNotificationEvent;
use App\Models\StockNotificationRecipient;
use App\Services\Telegram\StockNotificationDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectPolicy;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RetireStockNotificationEvents extends Command
{
    protected $signature = 'telegram:retire-stock-events
        {from : Inclusive date in application time (YYYY-MM-DD)}
        {before : Exclusive date in application time (YYYY-MM-DD)}
        {--after-id=0 : Continue after this event ID}
        {--limit=10 : Maximum events examined, 1 through 20}
        {--apply : Permanently retire eligible events; does not delete data}';

    protected $description = 'Preview or seal completed historical stock notification events against replay';

    public function handle(): int
    {
        $input = Validator::make([
            'from' => $this->argument('from'),
            'before' => $this->argument('before'),
            'after' => $this->option('after-id'),
            'limit' => $this->option('limit'),
        ], [
            'from' => ['required', 'date_format:Y-m-d'],
            'before' => ['required', 'date_format:Y-m-d', 'after:from', 'before_or_equal:'.now()->subDays(30)->toDateString()],
            'after' => ['required', 'integer', 'min:0'],
            'limit' => ['required', 'integer', 'between:1,20'],
        ]);
        if ($input->fails()) {
            $this->error($input->errors()->first());

            return self::INVALID;
        }

        $range = $input->validated();
        $apply = (bool) $this->option('apply');
        $events = StockNotificationEvent::query()
            ->where('created_at', '>=', $range['from'])
            ->where('created_at', '<', $range['before'])
            ->where('id', '>', $range['after'])
            ->orderBy('id')->limit((int) $range['limit'])->pluck('id');

        foreach ($events as $id) {
            try {
                $result = DB::transaction(function () use ($id, $apply): string {
                    if (DB::getDriverName() === 'pgsql') {
                        DB::statement("SET LOCAL lock_timeout = '250ms'");
                        DB::statement("SET LOCAL statement_timeout = '2s'");
                    }
                    $query = StockNotificationEvent::query()->whereKey($id);
                    $event = ($apply ? $query->lockForUpdate() : $query)->firstOrFail();
                    if ($event->retired_at !== null) {
                        return 'already_retired';
                    }
                    if ($event->recipients_snapshotted_at === null || $this->hasUnresolvedDelivery($id)) {
                        return 'protected';
                    }
                    if (! $apply) {
                        return 'eligible';
                    }

                    $event->forceFill(['retired_at' => now()])->save();

                    return 'retired';
                });
            } catch (QueryException $exception) {
                if (! in_array((string) $exception->getCode(), ['55P03', '57014'], true)) {
                    throw $exception;
                }
                $this->warn("event={$id} status=timed_out; retry this page");

                return self::FAILURE;
            }
            $this->line("event={$id} status={$result}");
        }

        $this->line('next_after_id='.($events->last() ?? $range['after']));

        return self::SUCCESS;
    }

    private function hasUnresolvedDelivery(int $eventId): bool
    {
        return DB::table('stock_notification_recipients as recipients')
            ->leftJoin('telegram_outbound_effects as effects', function (JoinClause $join): void {
                $join->on('effects.source_id', '=', DB::raw('CAST(recipients.id AS TEXT)'))
                    ->where('effects.source_type', StockNotificationRecipient::class)
                    ->where('effects.effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value);
            })
            ->where('recipients.stock_notification_event_id', $eventId)
            ->where(function (Builder $unresolved): void {
                $unresolved->whereNull('effects.id')
                    ->orWhereNotNull('effects.claim_token')
                    ->orWhereNotNull('effects.lease_until')
                    ->orWhereNotNull('effects.next_attempt_at')
                    ->orWhereNot(fn (Builder $terminal) => $terminal
                        ->where(fn (Builder $sent) => $sent
                            ->where('effects.state', TelegramOutboundEffectState::Sent->value)
                            ->whereNotNull('effects.telegram_message_id')
                            ->whereNotNull('effects.sent_at')
                            ->whereNotNull('recipients.sent_at'))
                        ->orWhere(fn (Builder $failed) => $failed
                            ->where('effects.state', TelegramOutboundEffectState::Failed->value)
                            ->whereNotNull('recipients.terminal_failed_at')
                            ->where(fn (Builder $reason) => $reason
                                ->where('effects.attempts', '>=', StockNotificationDeliveryPipeline::MAX_ATTEMPTS)
                                ->orWhere(fn (Builder $nonRetryable) => $nonRetryable
                                    ->whereNotNull('effects.last_error_code')
                                    ->whereIn('effects.last_error_code', TelegramOutboundEffectPolicy::nonRetryableFailureCodes())))));
            })->exists();
    }
}
