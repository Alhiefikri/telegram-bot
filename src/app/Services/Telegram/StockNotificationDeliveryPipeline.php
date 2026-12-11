<?php

namespace App\Services\Telegram;

use App\Enums\InventoryMovementType;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Jobs\SendProductStockNotifications;
use App\Models\InventoryMovement;
use App\Models\StockNotificationEvent;
use App\Models\StockNotificationRecipient;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Services\Admin\ProductImageOptimizer;
use App\Services\Pricing\ProductPriceTierQuote;
use App\Support\DogfoodTiming;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class StockNotificationDeliveryPipeline
{
    public const MAX_ATTEMPTS = TelegramOutboundEffectPolicy::STOCK_NOTIFICATION_MAX_ATTEMPTS;

    public const QUEUE = TelegramOutboundEffectService::STOCK_NOTIFICATION_QUEUE;

    public const JOB_BATCH_SIZE = 25;

    private const RECIPIENT_MATERIALIZATION_BATCH_SIZE = 100;

    private const RECOVERY_CANDIDATE_LIMIT = 1_000;

    private const RECOVERY_CURSOR_TTL_SECONDS = 86_400;

    public function __construct(
        private TelegramProductNotificationService $notifications,
        private TelegramBotClient $bot,
        private ProductImageOptimizer $images,
        private ?TelegramOutboundEffectService $outboundEffects = null,
        private ?TelegramOutboundEffectLedgerProtocol $ledger = null,
        private ?TelegramOutboundResponseValidator $responseValidator = null,
        private ?TelegramBroadcastRateLimiter $rateLimiter = null,
    ) {}

    public function register(int $movementId): ?StockNotificationEvent
    {
        return DB::transaction(function () use ($movementId): ?StockNotificationEvent {
            $movement = InventoryMovement::query()
                ->with('product')
                ->whereKey($movementId)
                ->lockForUpdate()
                ->first();
            if (! $movement || ! $this->isNotifiable($movement)) {
                return null;
            }

            $event = $this->eventForMovement($movement);

            return $event->retired_at === null ? $event : null;
        }, 5);
    }

    public function materialize(int $movementId): ?StockNotificationEvent
    {
        do {
            $event = $this->snapshotEvent($movementId);
            if (! $event) {
                return null;
            }
        } while ($event->recipients_snapshotted_at === null);

        while ($this->materializeRecipientEffects($movementId, (int) $event->id, 200) > 0) {
            // Continue until compatibility callers have the complete ledger snapshot.
        }

        return $event->fresh() ?? $event;
    }

    /** @return array{processed:int, transient_failures:int, retry_after_seconds:?int, has_more:bool} */
    public function deliver(int $movementId, int $batchSize = 100): array
    {
        $startedAt = DogfoodTiming::now();
        $event = $this->snapshotEvent($movementId);
        if (! $event) {
            $timingResult = [
                'sent' => 0,
                'failed' => 0,
                'skipped' => true,
                'recipient_count' => 0,
                'telegram_total_duration_ms' => 0.0,
                'per_recipient_telegram' => [],
                'duration_ms' => DogfoodTiming::elapsedMs($startedAt),
            ];
            DogfoodTiming::log('dogfood.telegram.broadcast_finished', $timingResult);

            return ['processed' => 0, 'transient_failures' => 0, 'retry_after_seconds' => null, 'has_more' => false];
        }

        if ($event->recipients_snapshotted_at === null) {
            DogfoodTiming::log('dogfood.telegram.broadcast_finished', [
                'sent' => 0,
                'failed' => 0,
                'skipped' => false,
                'materializing' => true,
                'recipient_count' => 0,
                'telegram_total_duration_ms' => 0.0,
                'per_recipient_telegram' => [],
                'duration_ms' => DogfoodTiming::elapsedMs($startedAt),
            ]);

            return ['processed' => 0, 'transient_failures' => 0, 'retry_after_seconds' => null, 'has_more' => true];
        }

        $this->materializeRecipientEffects($movementId, (int) $event->id, max(1, $batchSize));
        $effects = $this->dueEffects($event->id, $batchSize);

        $deliveryResults = [];
        $prepared = [];
        $requests = [];
        $photosByPath = [];
        $retryAfterSeconds = null;

        foreach ($effects as $effect) {
            $rateLimit = $this->rateLimiter()->tryAcquire();
            if (! $rateLimit->allowed) {
                $retryAfterSeconds = $rateLimit->retryAfterSeconds;
                break;
            }

            $claimed = DB::transaction(function () use ($event, $effect): ?TelegramOutboundEffect {
                if (! StockNotificationEvent::query()->whereKey($event->id)->whereNull('retired_at')->lockForUpdate()->first(['id'])) {
                    return null;
                }

                return $this->ledger()->claim((string) $effect->getKey());
            }, 5);
            if ($claimed === null) {
                $deliveryResults[] = ['effect' => $effect, 'outcome' => 'skipped', 'duration_ms' => 0.0];

                continue;
            }

            try {
                $recipient = StockNotificationRecipient::query()->find($claimed->source_id);
                if ($recipient === null) {
                    throw new \RuntimeException('stock_notification_recipient_missing');
                }

                if ($this->isStaleSoldOutRecipient($recipient)) {
                    $finalized = $this->ledger()->finalizeNotDeliverable(
                        (string) $claimed->getKey(),
                        (string) $claimed->claim_token,
                        'sold_out_stale',
                        'Sold-out notification is stale because the product has stock again.',
                    );
                    if ($finalized !== null) {
                        $this->synchronizeNotDeliverableProjection($finalized);
                    }
                    $deliveryResults[] = [
                        'effect' => $claimed,
                        'outcome' => $finalized === null ? 'skipped' : 'terminal_failure',
                        'duration_ms' => 0.0,
                    ];

                    continue;
                }

                $photo = null;
                if (mb_strlen((string) $recipient->text, 'UTF-8') <= 1024) {
                    $photoPath = (string) $recipient->photo_path;
                    if (! array_key_exists($photoPath, $photosByPath)) {
                        $photosByPath[$photoPath] = $this->images->telegramPhoto($recipient->photo_path);
                    }
                    $photo = $photosByPath[$photoPath];
                }

                $requestKey = 'stock-'.$claimed->getKey();
                $prepared[$requestKey] = ['effect' => $claimed];
                $options = match ($recipient->recipient_type) {
                    'store_channel' => [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_CHANNEL],
                    'store_log_group' => [TelegramBotClient::CUSTOM_EMOJI_SCOPE_OPTION => CustomEmojiCapability::SCOPE_GROUP],
                    default => [],
                };
                $requests[$requestKey] = $photo !== null
                    ? [
                        'method' => 'sendPhoto',
                        'chat_id' => $claimed->telegram_chat_id,
                        'photo_contents' => $photo['contents'],
                        'filename' => $photo['filename'],
                        'caption' => (string) $recipient->text,
                        'reply_markup' => $recipient->reply_markup ?? [],
                        'options' => $options,
                    ]
                    : [
                        'method' => 'sendMessage',
                        'chat_id' => $claimed->telegram_chat_id,
                        'text' => (string) $recipient->text,
                        'reply_markup' => $recipient->reply_markup ?? [],
                        'options' => $options,
                    ];
            } catch (Throwable $exception) {
                $deliveryResults[] = [
                    'effect' => $claimed,
                    'outcome' => $this->finalizeFailedEffect($claimed, $exception),
                    'duration_ms' => 0.0,
                ];
            }
        }

        try {
            $sendResults = $this->bot->sendConcurrently(
                $requests,
                min(max(1, $batchSize), $this->rateLimiter()->maxMessagesPerWindow()),
            );
        } catch (Throwable $exception) {
            $sendResults = [];
            foreach ($prepared as $data) {
                $deliveryResults[] = [
                    'effect' => $data['effect'],
                    'outcome' => $this->finalizeFailedEffect($data['effect'], $exception),
                    'duration_ms' => 0.0,
                ];
            }
            $prepared = [];
        }

        foreach ($prepared as $requestKey => $data) {
            $sendResult = $sendResults[$requestKey] ?? null;
            $response = $sendResult['response'] ?? new \RuntimeException('Telegram batch returned no recipient outcome.');
            $deliveryResults[] = [
                'effect' => $data['effect'],
                'outcome' => $this->finalizeResponse($data['effect'], $response),
                'duration_ms' => (float) ($sendResult['duration_ms'] ?? 0.0),
            ];
        }

        $processed = 0;
        $sent = 0;
        $failed = 0;
        $transientFailures = 0;
        $telegramTotalMs = 0.0;
        $perRecipient = [];
        foreach ($deliveryResults as $deliveryResult) {
            $effect = $deliveryResult['effect'];
            $outcome = $deliveryResult['outcome'];
            $status = match ($outcome) {
                'sent' => 'ok',
                'skipped' => 'skipped',
                'unknown' => 'unknown',
                default => 'error',
            };
            $sent += $outcome === 'sent' ? 1 : 0;
            $failed += in_array($outcome, ['transient_failure', 'terminal_failure'], true) ? 1 : 0;
            $processed += $outcome === 'skipped' ? 0 : 1;
            $transientFailures += $outcome === 'transient_failure' ? 1 : 0;

            $recipientLog = [
                'recipient_correlation_id' => DogfoodTiming::correlation($effect->telegram_chat_id),
                'status' => $status,
                'duration_ms' => $deliveryResult['duration_ms'],
            ];
            $telegramTotalMs = round($telegramTotalMs + $recipientLog['duration_ms'], 2);
            $perRecipient[] = $recipientLog;
            DogfoodTiming::log('dogfood.telegram.broadcast_recipient', $recipientLog + [
                'recipient_index' => count($perRecipient),
            ]);
        }

        $hasMore = $retryAfterSeconds !== null
            || $transientFailures > 0
            || $this->hasPendingEffects($event->id);
        if ($hasMore
            && $retryAfterSeconds === null
            && $transientFailures === 0
            && $processed >= $this->rateLimiter()->maxMessagesPerWindow()) {
            $retryAfterSeconds = 1;
        }
        $this->syncStockNotificationProjection($movementId);

        DogfoodTiming::log('dogfood.telegram.broadcast_finished', [
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => false,
            'recipient_count' => $effects->count(),
            'telegram_total_duration_ms' => $telegramTotalMs,
            'per_recipient_telegram' => $perRecipient,
            'duration_ms' => DogfoodTiming::elapsedMs($startedAt),
        ]);

        return [
            'processed' => $processed,
            'transient_failures' => $transientFailures,
            'retry_after_seconds' => $retryAfterSeconds,
            'has_more' => $hasMore,
        ];
    }

    public function reconcile(int $chunk = 100): int
    {
        $pages = app(TelegramOutboundRecoveryPage::class);
        $ledgerRecipientIds = $pages->load(
            'stock_ready_recipients',
            $this->ledger()->readyToDispatchQuery(effectType: TelegramOutboundEffectType::StockNotificationRecipient->value)
                ->where('source_type', StockNotificationRecipient::class)
                ->select(['id', 'source_id']),
            $chunk,
        )->pluck('source_id');
        $recipientMovementIds = StockNotificationRecipient::query()
            ->whereIn('id', $ledgerRecipientIds)
            ->whereHas('event', fn (Builder $event) => $event->whereNull('retired_at'))
            ->select('stock_notification_event_id')
            ->with('event:id,inventory_movement_id')
            ->get()
            ->pluck('event.inventory_movement_id')->filter()->unique()->values();
        $newestCandidates = StockNotificationRecipient::query()
            ->select(['id', 'stock_notification_event_id', 'sent_at', 'terminal_failed_at', 'attempts'])
            ->orderByDesc('id')
            ->limit(self::RECOVERY_CANDIDATE_LIMIT)
            ->get();
        $newestMissing = $this->missingRecoveryRecipients($newestCandidates);
        $newestMovementIds = $newestMissing
            ->pluck('event.inventory_movement_id')->filter()->unique()->take($chunk)->values();
        $historicalMovementIds = $this->historicalRecoveryMovementIds(
            (int) ($newestCandidates->first()?->id ?? 0),
            $chunk,
            $newestMovementIds->all(),
        );
        $unmaterializedEventMovementIds = $pages->load(
            'stock_unmaterialized_events',
            StockNotificationEvent::query()
                ->select(['id', 'inventory_movement_id'])
                ->whereNull('retired_at')
                ->whereNull('recipients_snapshotted_at'),
            $chunk,
        )->pluck('inventory_movement_id');

        $movementIds = $recipientMovementIds
            ->merge($newestMovementIds)
            ->merge($historicalMovementIds)
            ->merge($unmaterializedEventMovementIds)
            ->unique()
            ->values();

        foreach ($movementIds as $movementId) {
            SendProductStockNotifications::dispatch($movementId)->onQueue(self::QUEUE);
        }

        return $movementIds->count();
    }

    /** @param Collection<int, StockNotificationRecipient> $candidates */
    private function missingRecoveryRecipients(Collection $candidates): Collection
    {
        $eligible = $candidates->filter(fn (StockNotificationRecipient $recipient): bool => $recipient->sent_at === null
            && $recipient->terminal_failed_at === null
            && $recipient->attempts < self::MAX_ATTEMPTS);
        $materializedRecipientIds = TelegramOutboundEffect::query()
            ->where('source_type', StockNotificationRecipient::class)
            ->where('effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value)
            ->whereIn('source_id', $eligible->map(fn (StockNotificationRecipient $recipient): string => (string) $recipient->id))
            ->distinct()
            ->pluck('source_id', 'source_id');

        return $eligible
            ->reject(fn (StockNotificationRecipient $recipient): bool => $materializedRecipientIds->has((string) $recipient->id))
            ->load(['event' => fn ($event) => $event->whereNull('retired_at')->select(['id', 'inventory_movement_id'])]);
    }

    /**
     * @param  list<int>  $newestMovementIds
     * @return list<int>
     */
    private function historicalRecoveryMovementIds(int $newestRecipientId, int $limit, array $newestMovementIds): array
    {
        $cursorKey = 'telegram:recover-outbound:cursor:stock_unmaterialized_recipients';
        $cursor = Cache::get($cursorKey);
        $after = (int) ($cursor['after'] ?? 0);
        // Freeze the sweep ceiling so continuous arrivals cannot prevent wrapping to older holes.
        $through = (int) ($cursor['through'] ?? $newestRecipientId);
        $candidates = StockNotificationRecipient::query()
            ->select(['id', 'stock_notification_event_id', 'sent_at', 'terminal_failed_at', 'attempts'])
            ->where('id', '>', $after)
            ->where('id', '<=', $through)
            ->orderBy('id')
            ->limit(self::RECOVERY_CANDIDATE_LIMIT)
            ->get();
        $missing = $this->missingRecoveryRecipients($candidates)->keyBy('id');
        $movementIds = [];
        foreach ($candidates as $candidate) {
            $movementId = $missing->get($candidate->id)?->event?->inventory_movement_id;
            if ($movementId !== null
                && ! in_array($movementId, $newestMovementIds, true)
                && ! in_array($movementId, $movementIds, true)) {
                if (count($movementIds) >= $limit) {
                    break;
                }
                $movementIds[] = $movementId;
            }
            // Never move past a missing candidate rejected by this pass's output cap.
            $after = (int) $candidate->id;
        }

        if ($candidates->isEmpty() || $after >= $through
            || ($candidates->count() < self::RECOVERY_CANDIDATE_LIMIT && $after === (int) $candidates->last()->id)) {
            Cache::forget($cursorKey);
        } else {
            Cache::put($cursorKey, ['after' => $after, 'through' => $through], self::RECOVERY_CURSOR_TTL_SECONDS);
        }

        return $movementIds;
    }

    public function refreshAggregateProjection(int|string $movementId): void
    {
        $this->syncStockNotificationProjection($movementId);
    }

    /**
     * Synchronize one recovery page atomically, refreshing each affected
     * movement once. The coordinator has locked and checked these ledger rows.
     *
     * @param  Collection<int, TelegramOutboundEffect>  $effects
     */
    public function synchronizeRecoveredUnknown(Collection $effects): void
    {
        DB::transaction(function () use ($effects): void {
            $movementIds = [];
            foreach ($effects as $effect) {
                if ($effect->source_type !== StockNotificationRecipient::class
                    || $effect->effect_type !== TelegramOutboundEffectType::StockNotificationRecipient->value) {
                    continue;
                }
                $this->synchronizeUnknownProjection($effect);
                $movementId = StockNotificationRecipient::query()
                    ->whereKey($effect->source_id)
                    ->join('stock_notification_events', 'stock_notification_events.id', '=', 'stock_notification_recipients.stock_notification_event_id')
                    ->value('stock_notification_events.inventory_movement_id');
                if ($movementId !== null) {
                    $movementIds[(int) $movementId] = true;
                }
            }
            foreach (array_keys($movementIds) as $movementId) {
                $this->syncStockNotificationProjection($movementId);
            }
        }, 5);
    }

    private function snapshotEvent(int $movementId): ?StockNotificationEvent
    {
        return DB::transaction(function () use ($movementId): ?StockNotificationEvent {
            $movement = InventoryMovement::query()->with('product')->whereKey($movementId)->lockForUpdate()->first();
            if (! $movement || ! $this->isNotifiable($movement)) {
                return null;
            }

            $event = $this->eventForMovement($movement);
            if ($event->retired_at !== null) {
                return null;
            }

            if ($event->recipients_snapshotted_at === null) {
                if (in_array($movement->type, [InventoryMovementType::Adjustment, InventoryMovementType::Availability], true) && $movement->quantity > 0) {
                    $promotionSnapshotResolved = $event->log_group_chat_id !== null || $event->tier_promotion_snapshotted_at !== null;
                    $promotedTier = $promotionSnapshotResolved
                        ? $this->promotedTierFromSnapshot($event)
                        : $this->notifications->tierPromotionForStock(
                            $movement->product,
                            $movement->available_before,
                            (int) $movement->available_after,
                        );
                    if (! $promotionSnapshotResolved) {
                        $event->forceFill([
                            'tier_promotion_snapshotted_at' => now(),
                            'promoted_tier_minimum' => $promotedTier?->minimumQuantity,
                            'promoted_tier_price_amount' => $promotedTier?->priceAmount,
                            'promoted_tier_usdt_price_amount' => $promotedTier?->usdtPriceAmount,
                        ])->save();
                    }

                    $batch = $this->notifications->stockAddedDeliveryBatch(
                        $movement->product,
                        $movement->quantity,
                        $movement->available_before,
                        $movement->available_after,
                        (int) ($event->materialization_cursor ?? 0),
                        self::RECIPIENT_MATERIALIZATION_BATCH_SIZE,
                        $promotedTier,
                        true,
                        $event->log_group_chat_id,
                    );
                    $deliveries = $batch['deliveries'];
                    $event->forceFill([
                        'materialization_cursor' => $batch['next_cursor'],
                        'recipients_snapshotted_at' => $batch['has_more'] ? null : now(),
                    ])->save();
                } else {
                    $batch = $this->notifications->productSoldOutDeliveryBatch(
                        $movement->product,
                        (int) ($event->materialization_cursor ?? 0),
                        self::RECIPIENT_MATERIALIZATION_BATCH_SIZE,
                        $event->log_group_chat_id,
                    );
                    $deliveries = $batch['deliveries'];
                    $event->forceFill([
                        'materialization_cursor' => $batch['next_cursor'],
                        'recipients_snapshotted_at' => $batch['has_more'] ? null : now(),
                    ])->save();
                }

                $now = now();
                $rows = array_map(fn (array $delivery): array => [
                    'stock_notification_event_id' => $event->id,
                    'customer_id' => $delivery['customer_id'],
                    'recipient_type' => $delivery['recipient_type'],
                    'telegram_id' => $delivery['telegram_id'],
                    'locale' => $delivery['locale'],
                    'text' => $delivery['text'],
                    'reply_markup' => $delivery['reply_markup'] === [] ? null : json_encode($delivery['reply_markup'], JSON_THROW_ON_ERROR),
                    'photo_path' => $delivery['photo_path'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $deliveries);
                if ($rows !== []) {
                    StockNotificationRecipient::query()->insertOrIgnore($rows);
                }
            }

            return $event->fresh() ?? $event;
        }, 5);
    }

    private function eventForMovement(InventoryMovement $movement): StockNotificationEvent
    {
        $key = ['inventory_movement_id' => $movement->id];
        $event = StockNotificationEvent::query()->where($key)->first();
        if ($event !== null) {
            return $event;
        }

        $event = new StockNotificationEvent($key + ['kind' => $movement->type->value]);
        $event->forceFill(['log_group_chat_id' => StoreChannelSetting::current()->logGroupFor($movement->created_at)])->save();

        return $event;
    }

    private function promotedTierFromSnapshot(StockNotificationEvent $event): ?ProductPriceTierQuote
    {
        if ($event->promoted_tier_minimum === null || $event->promoted_tier_price_amount === null) {
            return null;
        }

        return new ProductPriceTierQuote(
            (int) $event->promoted_tier_minimum,
            (int) $event->promoted_tier_price_amount,
            $event->promoted_tier_usdt_price_amount === null
                ? null
                : (int) $event->promoted_tier_usdt_price_amount,
        );
    }

    private function materializeRecipientEffects(int $movementId, int $eventId, int $limit): int
    {
        return DB::transaction(function () use ($movementId, $eventId, $limit): int {
            $movement = InventoryMovement::query()->whereKey($movementId)->first();
            if ($movement === null) {
                return 0;
            }

            if (! StockNotificationEvent::query()->whereKey($eventId)->whereNull('retired_at')->lockForUpdate()->first(['id'])) {
                return 0;
            }

            $recipients = StockNotificationRecipient::query()
                ->where('stock_notification_event_id', $eventId)
                ->whereNotExists(function ($effects): void {
                    $effects
                        ->selectRaw('1')
                        ->from('telegram_outbound_effects')
                        ->where('telegram_outbound_effects.source_type', StockNotificationRecipient::class)
                        ->where('telegram_outbound_effects.effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value)
                        ->whereRaw('telegram_outbound_effects.source_id = CAST(stock_notification_recipients.id AS TEXT)');
                })
                ->orderBy('id')
                ->limit(max(1, $limit))
                ->get();

            foreach ($recipients as $recipient) {
                $this->materializeRecipientEffect($movement, $recipient);
            }

            return $recipients->count();
        }, 5);
    }

    private function dueEffects(int $eventId, int $batchSize)
    {
        return $this->ledger()->readyToDispatchQuery(effectType: TelegramOutboundEffectType::StockNotificationRecipient->value)
            ->where('source_type', StockNotificationRecipient::class)
            ->whereIn('source_id', StockNotificationRecipient::query()
                ->where('stock_notification_event_id', $eventId)
                ->selectRaw('CAST(id AS TEXT)'))
            ->orderByRaw('CAST(source_id AS BIGINT)')
            ->limit(max(1, $batchSize))
            ->get();
    }

    private function hasPendingEffects(int $eventId): bool
    {
        $ready = $this->ledger()->readyToDispatchQuery(effectType: TelegramOutboundEffectType::StockNotificationRecipient->value)
            ->where('source_type', StockNotificationRecipient::class)
            ->whereIn('source_id', StockNotificationRecipient::query()
                ->where('stock_notification_event_id', $eventId)
                ->selectRaw('CAST(id AS TEXT)'))
            ->exists();
        if ($ready) {
            return true;
        }

        return StockNotificationRecipient::query()
            ->where('stock_notification_event_id', $eventId)
            ->whereNotExists(function ($effects): void {
                $effects
                    ->selectRaw('1')
                    ->from('telegram_outbound_effects')
                    ->where('telegram_outbound_effects.source_type', StockNotificationRecipient::class)
                    ->where('telegram_outbound_effects.effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value)
                    ->whereRaw('telegram_outbound_effects.source_id = CAST(stock_notification_recipients.id AS TEXT)');
            })
            ->exists();
    }

    private function materializeRecipientEffect(
        InventoryMovement $movement,
        StockNotificationRecipient $recipient,
    ): ?TelegramOutboundEffect {
        $state = TelegramOutboundEffectState::Pending->value;
        $sentAt = null;
        $failedAt = null;
        $unknownAt = null;
        $nextAttemptAt = now();
        $lastErrorCode = null;
        $lastError = null;

        if ($recipient->sent_at !== null) {
            $state = TelegramOutboundEffectState::Sent->value;
            $sentAt = $recipient->sent_at;
            $nextAttemptAt = null;
        } elseif ($recipient->terminal_failed_at !== null) {
            $state = TelegramOutboundEffectState::Failed->value;
            $failedAt = $recipient->failed_at ?? $recipient->terminal_failed_at;
            $nextAttemptAt = null;
            $lastErrorCode = $this->legacyFailureCode($recipient->last_error, true);
            $lastError = 'Legacy stock notification delivery reached a terminal failure.';
        } elseif ($recipient->failed_at !== null) {
            $state = TelegramOutboundEffectState::Failed->value;
            $failedAt = $recipient->failed_at;
            $nextAttemptAt = (int) $recipient->attempts >= self::MAX_ATTEMPTS
                ? null
                : $recipient->failed_at->copy()->addSeconds(30);
            $lastErrorCode = (int) $recipient->attempts >= self::MAX_ATTEMPTS
                ? 'stock_notification_attempts_exhausted'
                : $this->legacyFailureCode($recipient->last_error, false);
            $lastError = 'Legacy stock notification delivery failed before completion.';
        }

        return $this->outboundEffects()->recordStockNotificationRecipient(
            recipient: $recipient,
            movementId: $movement->getKey(),
            state: $state,
            sentAt: $sentAt,
            failedAt: $failedAt,
            unknownAt: $unknownAt,
            nextAttemptAt: $nextAttemptAt,
            lastErrorCode: $lastErrorCode,
            lastError: $lastError,
        );
    }

    private function finalizeResponse(TelegramOutboundEffect $claimed, array|Throwable $response): string
    {
        try {
            if ($response instanceof Throwable) {
                throw $response;
            }

            $messageId = $this->responseValidator()->messageIdFromResponse($response, 'Telegram stock notification');
            $finalized = $this->ledger()->finalizeSent(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                (string) $messageId,
            );
            if ($finalized === null) {
                return 'skipped';
            }

            $this->synchronizeSentProjection($finalized);

            return 'sent';
        } catch (Throwable $exception) {
            return $this->finalizeFailedEffect($claimed, $exception);
        }
    }

    private function finalizeFailedEffect(TelegramOutboundEffect $claimed, Throwable $exception): string
    {
        if ($this->ledger()->isAmbiguous($exception)) {
            $finalized = $this->ledger()->finalizeUnknown(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $exception,
            );
            if ($finalized !== null) {
                $this->synchronizeUnknownProjection($finalized);
            }
            $this->logEffectFailure($claimed, $exception, 'unknown');

            return $finalized ? 'unknown' : 'skipped';
        }

        $finalized = $this->ledger()->finalizeFailed(
            (string) $claimed->getKey(),
            (string) $claimed->claim_token,
            $exception,
        );
        if (! $finalized) {
            return 'skipped';
        }

        $this->synchronizeFailedProjection($finalized, $exception);

        $fresh = TelegramOutboundEffect::query()->find($claimed->getKey());
        $terminal = $fresh !== null && $this->ledger()->isTerminalFailure($fresh);
        $this->logEffectFailure($claimed, $exception, $terminal ? 'terminal_failure' : 'transient_failure');

        return $terminal ? 'terminal_failure' : 'transient_failure';
    }

    private function isStaleSoldOutRecipient(StockNotificationRecipient $recipient): bool
    {
        if (! in_array($recipient->recipient_type, ['store_channel', 'store_log_group', 'customer'], true)) {
            return false;
        }

        $movementId = StockNotificationEvent::query()
            ->whereKey($recipient->stock_notification_event_id)
            ->value('inventory_movement_id');
        if ($movementId === null) {
            return false;
        }

        $movement = InventoryMovement::query()->with('product')->find($movementId);

        return $movement !== null
            && $movement->quantity < 0
            && $movement->became_unavailable === true
            && $movement->product !== null
            && $movement->product->availableStock() > 0;
    }

    private function synchronizeNotDeliverableProjection(TelegramOutboundEffect $effect): void
    {
        StockNotificationRecipient::query()
            ->whereKey($effect->source_id)
            ->whereNull('sent_at')
            ->update([
                'failed_at' => $effect->failed_at ?? now(),
                'terminal_failed_at' => $effect->failed_at ?? now(),
                'last_error' => $effect->last_error ?: 'Sold-out notification became stale before delivery.',
                'attempts' => (int) $effect->attempts,
                'updated_at' => now(),
            ]);
    }

    private function logEffectFailure(TelegramOutboundEffect $effect, Throwable $exception, string $status): void
    {
        Log::warning('telegram.stock_notification_effect_failed', [
            'effect_id' => $effect->id,
            'effect_type' => $effect->effect_type,
            'recipient_correlation_id' => DogfoodTiming::correlation($effect->telegram_chat_id),
            'attempts' => $effect->attempts,
            'status' => $status,
            'http_status' => $exception instanceof RequestException ? $exception->response?->status() : null,
            'exception' => $exception::class,
        ]);
    }

    private function synchronizeSentProjection(TelegramOutboundEffect $effect): void
    {
        StockNotificationRecipient::query()
            ->whereKey($effect->source_id)
            ->whereNull('sent_at')
            ->update([
                'sent_at' => $effect->sent_at ?? now(),
                'failed_at' => null,
                'terminal_failed_at' => null,
                'last_error' => null,
                'attempts' => (int) $effect->attempts,
                'updated_at' => now(),
            ]);
    }

    private function synchronizeUnknownProjection(TelegramOutboundEffect $effect): void
    {
        StockNotificationRecipient::query()
            ->whereKey($effect->source_id)
            ->whereNull('sent_at')
            ->update([
                'failed_at' => null,
                'terminal_failed_at' => null,
                'attempts' => (int) $effect->attempts,
                'last_error' => mb_substr($effect->last_error ?: 'Stock notification delivery outcome is unknown and requires review.', 0, 2000),
                'updated_at' => $effect->unknown_at ?? now(),
            ]);
    }

    private function synchronizeFailedProjection(TelegramOutboundEffect $effect, Throwable $exception): void
    {
        $terminal = $this->ledger()->isTerminalFailure($effect);
        StockNotificationRecipient::query()
            ->whereKey($effect->source_id)
            ->whereNull('sent_at')
            ->update([
                'failed_at' => $effect->failed_at ?? now(),
                'terminal_failed_at' => $terminal ? ($effect->failed_at ?? now()) : null,
                'last_error' => $this->projectionError($exception),
                'attempts' => (int) $effect->attempts,
                'updated_at' => now(),
            ]);
    }

    private function projectionError(Throwable $exception): string
    {
        return mb_substr(
            TelegramBotApiRedactor::redactText($exception::class.': '.$exception->getMessage()),
            0,
            2000,
        );
    }

    private function legacyFailureCode(?string $error, bool $terminal): string
    {
        $error = strtolower((string) $error);
        if (str_contains($error, '403')) {
            return 'telegram_http_403';
        }
        if (str_contains($error, '400')) {
            return 'telegram_http_400';
        }

        return $terminal ? 'stock_notification_terminal_failure' : 'legacy_stock_notification_failure';
    }

    private function outboundEffects(): TelegramOutboundEffectService
    {
        return $this->outboundEffects ??= app(TelegramOutboundEffectService::class);
    }

    private function ledger(): TelegramOutboundEffectLedgerProtocol
    {
        return $this->ledger ??= app(TelegramOutboundEffectLedgerProtocol::class);
    }

    private function rateLimiter(): TelegramBroadcastRateLimiter
    {
        return $this->rateLimiter ??= app(TelegramBroadcastRateLimiter::class);
    }

    private function syncStockNotificationProjection(int|string $movementId): void
    {
        if (StockNotificationEvent::query()
            ->where('inventory_movement_id', $movementId)
            ->whereNull('recipients_snapshotted_at')
            ->exists()) {
            return;
        }
        $recipientIds = StockNotificationRecipient::query()
            ->whereHas('event', fn (Builder $event) => $event->where('inventory_movement_id', $movementId))
            ->selectRaw('CAST(id AS TEXT)');
        $recipientCount = StockNotificationRecipient::query()
            ->whereHas('event', fn (Builder $event) => $event->where('inventory_movement_id', $movementId))
            ->count();
        $effects = TelegramOutboundEffect::query()
            ->where('source_type', StockNotificationRecipient::class)
            ->where('effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value)
            ->whereIn('source_id', $recipientIds);
        $effectCount = (clone $effects)->count();
        $resolvedCount = (clone $effects)
            ->where(function (Builder $resolved): void {
                $resolved
                    ->where('state', TelegramOutboundEffectState::Sent->value)
                    ->orWhere(function (Builder $terminal): void {
                        $terminal
                            ->where('state', TelegramOutboundEffectState::Failed->value)
                            ->where(function (Builder $attempts): void {
                                $attempts
                                    ->whereIn('last_error_code', [
                                        'telegram_http_400',
                                        'telegram_http_403',
                                        'stock_notification_attempts_exhausted',
                                        'stock_notification_terminal_failure',
                                        'sold_out_stale',
                                    ])
                                    ->orWhere('attempts', '>=', self::MAX_ATTEMPTS);
                            });
                    });
            })
            ->count();

        if ($effectCount === $recipientCount && $resolvedCount === $recipientCount) {
            InventoryMovement::query()
                ->whereKey($movementId)
                ->whereNull('stock_notification_sent_at')
                ->update(['stock_notification_sent_at' => now()]);
        }
    }

    private function responseValidator(): TelegramOutboundResponseValidator
    {
        return $this->responseValidator ??= app(TelegramOutboundResponseValidator::class);
    }

    private function isNotifiable(InventoryMovement $movement): bool
    {
        if ($movement->product === null) {
            return false;
        }

        if ($movement->type === InventoryMovementType::Availability) {
            return ($movement->quantity > 0 && (int) $movement->available_before === 0 && (int) $movement->available_after > 0)
                || ($movement->quantity < 0 && $movement->became_unavailable === true);
        }

        if ($movement->type === InventoryMovementType::Adjustment) {
            return $movement->quantity > 0
                || ($movement->quantity < 0 && $movement->became_unavailable === true);
        }

        return $movement->type === InventoryMovementType::Sale
            && $movement->quantity < 0
            && $movement->became_unavailable === true;
    }
}
