<?php

namespace App\Services\Telegram;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Support\DogfoodTiming;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Adapter for Order lifecycle notifications sent to the configured admin
 * chat. Eligibility, rendering, cleanup, and the Order projection stay here;
 * the ledger protocol owns every durable delivery transition.
 */
final class AdminOrderNotificationDeliveryPipeline
{
    /** @var list<string> */
    private const EFFECT_TYPES = [
        TelegramOutboundEffectType::AdminOrderPendingNotification->value,
        TelegramOutboundEffectType::AdminOrderPaidNotification->value,
        TelegramOutboundEffectType::AdminOrderExpiredNotification->value,
        TelegramOutboundEffectType::AdminOrderReviewNotification->value,
    ];

    public function __construct(
        private readonly TelegramOutboundEffectLedgerProtocol $ledger,
        private readonly TelegramAdminOrderNotifier $adminOrderNotifier,
        private readonly TelegramAdminPaidOrderNotifier $adminPaidOrderNotifier,
        private readonly TelegramOutboundResponseValidator $responseValidator,
        private readonly TelegramBotClient $bot,
    ) {}

    public function deliver(TelegramOutboundEffect $effect): void
    {
        if (! in_array((string) $effect->effect_type, self::EFFECT_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported Telegram admin notification effect type.');
        }

        if ($effect->effect_type === TelegramOutboundEffectType::AdminOrderPaidNotification->value
            && ! $this->preparePaidOutcome($effect)) {
            return;
        }

        $coverage = $effect->effect_type === TelegramOutboundEffectType::AdminOrderReviewNotification->value
            ? $this->paidReviewCoverage($effect) : 'none';
        if ($coverage === 'waiting') {
            return;
        }

        $claimed = $this->ledger->claim((string) $effect->getKey());
        if ($claimed === null) {
            return;
        }

        try {
            $sourceId = $claimed->effect_type === TelegramOutboundEffectType::AdminOrderReviewNotification->value
                ? ManualFulfillmentReview::query()->whereKey($claimed->source_id)->value('order_id')
                : $claimed->source_id;
            $order = Order::query()
                ->with(['customer', 'orderItems', 'payments'])
                ->findOrFail($sourceId);

            if (blank(config('services.telegram.token'))
                || preg_match('/^[1-9][0-9]*$/', trim((string) $claimed->telegram_chat_id)) !== 1) {
                $this->finalizeNotDeliverable($claimed, 'admin_target_missing', 'Telegram admin notification has no usable delivery target.');

                return;
            }

            if (! $this->eligible($order, (string) $claimed->effect_type)) {
                $this->finalizeNotDeliverable($claimed, 'admin_notification_not_eligible', 'Telegram admin notification was no longer eligible for delivery.');

                return;
            }

            if ($claimed->effect_type === TelegramOutboundEffectType::AdminOrderPendingNotification->value
                && TelegramOutboundEffect::query()->where('effect_group_key', $claimed->effect_group_key)
                    ->where('sequence', '>', $claimed->sequence)
                    ->where('outcome_metadata->manual_alternative', true)->exists()) {
                $this->finalizeNotDeliverable($claimed, 'admin_notification_not_eligible', 'Pending notice replaced after switching to Manual QRIS.');

                return;
            }

            if ($this->isRoutineGroupOrderNotice($claimed, $order)) {
                $this->finalizeNotDeliverable($claimed, 'admin_notification_not_eligible', 'Pending and expired order notices are not sent to the owner while Group Log is active.');
                if ($claimed->effect_type === TelegramOutboundEffectType::AdminOrderExpiredNotification->value) {
                    $this->adminOrderNotifier->deletePending($order, (string) $claimed->telegram_chat_id);
                }

                return;
            }

            if ($coverage === 'covered') {
                $this->finalizeNotDeliverable($claimed, 'admin_notification_not_eligible', 'Fulfillment review is covered by the paid order notice.');

                return;
            }

            $response = match ($claimed->effect_type) {
                TelegramOutboundEffectType::AdminOrderPendingNotification->value => $this->adminOrderNotifier->sendPendingEffect(
                    $order,
                    (string) $claimed->telegram_chat_id,
                    replaceExisting: $claimed->outcome_metadata['manual_alternative'] ?? false,
                ),
                TelegramOutboundEffectType::AdminOrderPaidNotification->value => $this->adminPaidOrderNotifier->sendEffect(
                    $order,
                    (string) $claimed->telegram_chat_id,
                    reviewNotice: isset($claimed->outcome_metadata['covered_review_id']) && ! isset($claimed->outcome_metadata['paid_outcome']),
                    outcome: $claimed->outcome_metadata['paid_outcome'] ?? null,
                    reviewId: $claimed->outcome_metadata['covered_review_id'] ?? null,
                    fixedReview: true,
                    replaceMessageId: $this->previousOutcomeMessageId($claimed),
                    compact: $claimed->outcome_metadata['compact_paid_notice'] ?? false,
                ),
                TelegramOutboundEffectType::AdminOrderReviewNotification->value => $this->adminPaidOrderNotifier->sendEffect(
                    $order,
                    (string) $claimed->telegram_chat_id,
                    reviewNotice: true,
                    reviewId: (string) $claimed->source_id,
                    replaceMessageId: $this->supersededPaidMessageId($order, $claimed),
                ),
                TelegramOutboundEffectType::AdminOrderExpiredNotification->value => $this->adminOrderNotifier->sendExpiredEffect(
                    $order,
                    (string) $claimed->telegram_chat_id,
                ),
                default => throw new InvalidArgumentException('Unsupported Telegram admin notification effect type.'),
            };
            $messageId = $this->responseValidator->messageIdFromResponse($response, 'Telegram admin notification');
            $finalized = $this->ledger->finalizeSent(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $messageId,
            );

            if ($finalized !== null) {
                $this->observeAdminNotice($claimed, $finalized, $order);
                $this->synchronizeSentProjection($finalized);
                if (in_array($finalized->effect_type, [
                    TelegramOutboundEffectType::AdminOrderPaidNotification->value,
                    TelegramOutboundEffectType::AdminOrderReviewNotification->value,
                ], true)) {
                    $this->adminOrderNotifier->deletePending($order, (string) $finalized->telegram_chat_id);
                }
                if ($finalized->outcome_metadata['clean_up_local_review'] ?? false) {
                    $this->cleanUpLocalReviewNotices($finalized);
                }
                if ($claimed->effect_type === TelegramOutboundEffectType::AdminOrderReviewNotification->value) {
                    $this->deleteSupersededPaidCard($order, $finalized);
                }
            }

            if ($claimed->effect_type === TelegramOutboundEffectType::AdminOrderExpiredNotification->value) {
                $this->adminOrderNotifier->deletePending($order);
            }
        } catch (Throwable $exception) {
            if ($this->ledger->isAmbiguous($exception)) {
                $this->ledger->finalizeUnknown(
                    (string) $claimed->getKey(),
                    (string) $claimed->claim_token,
                    $exception,
                );

                return;
            }

            $this->ledger->finalizeFailed(
                (string) $claimed->getKey(),
                (string) $claimed->claim_token,
                $exception,
            );

            throw $exception;
        }
    }

    /**
     * Repair Order projections for admin Order-notification effects already
     * finalized as sent.
     *
     * Recovery only scans sent ledger rows; it never claims or dispatches an
     * effect. Pending cleanup metadata remains authoritative when it was
     * already recorded.
     */
    public function reconcileSentProjections(int $chunk = 100): int
    {
        $repaired = 0;
        $effects = app(TelegramOutboundRecoveryPage::class)->load(
            'sent_admin_order_projections',
            TelegramOutboundEffect::query()
                ->where('source_type', Order::class)
                ->whereIn('effect_type', self::EFFECT_TYPES)
                ->where('state', TelegramOutboundEffectState::Sent->value)
                ->whereNotNull('telegram_message_id')
                // Only the newest acknowledged version may repair a projection.
                ->whereNotExists(function ($newer): void {
                    $newer
                        ->selectRaw('1')
                        ->from('telegram_outbound_effects as newer_admin_effects')
                        ->whereColumn('newer_admin_effects.source_type', 'telegram_outbound_effects.source_type')
                        ->whereColumn('newer_admin_effects.source_id', 'telegram_outbound_effects.source_id')
                        ->whereColumn('newer_admin_effects.effect_type', 'telegram_outbound_effects.effect_type')
                        ->where('newer_admin_effects.state', TelegramOutboundEffectState::Sent->value)
                        ->whereColumn('newer_admin_effects.sequence', '>', 'telegram_outbound_effects.sequence');
                }),
            max(1, $chunk),
        );

        foreach ($effects as $effect) {
            if ($this->synchronizeSentProjection($effect, preservePendingCleanup: true)) {
                $repaired++;
            }
        }

        return $repaired;
    }

    /**
     * The admin-notice boundary is the Telegram Bot API acknowledgement for
     * the paid notification. It stays separate from receipt completion and
     * from the later outcome update for an unresolved notice.
     */
    private function observeAdminNotice(
        TelegramOutboundEffect $claimed,
        TelegramOutboundEffect $finalized,
        Order $order,
    ): void {
        if ($claimed->effect_type !== TelegramOutboundEffectType::AdminOrderPaidNotification->value
            || ! DogfoodTiming::enabled()) {
            return;
        }

        DogfoodTiming::log('dogfood.telegram.admin_paid_notification_acknowledged', [
            'order_correlation_id' => DogfoodTiming::correlation($order->getKey()),
            'effect_correlation_id' => DogfoodTiming::correlation($finalized->getKey()),
            'telegram_acknowledged_at' => now()->toISOString(),
        ]);
    }

    private function preparePaidOutcome(TelegramOutboundEffect $effect): bool
    {
        return DB::transaction(function () use ($effect): bool {
            $order = Order::query()->with(['customer', 'orderItems', 'payments'])->lockForUpdate()->findOrFail($effect->source_id);
            $locked = TelegramOutboundEffect::query()->lockForUpdate()->findOrFail($effect->id);
            if (! $this->eligible($order, (string) $locked->effect_type)
                || ! in_array($locked->state, [TelegramOutboundEffectState::Pending, TelegramOutboundEffectState::Failed], true)
                || $this->ledger->isTerminalFailure($locked)) {
                return true;
            }
            $reader = app(AdminPaidOrderOutcome::class);
            $resellerResult = $locked->outcome_metadata['reseller_fulfillment_result'] ?? false;
            if ($resellerResult && ! $this->resellerFulfillmentCompleted($order)) {
                return false;
            }
            if ($order->api_order_claim_id !== null && $order->order_status === OrderStatus::Processing
                && StoreChannelSetting::current()->logGroupFor($order->created_at) !== null
                && ! ManualFulfillmentReview::query()->where('order_id', $order->id)->open()->exists()) {
                $cutoff = now()->subSeconds(AdminPaidOrderOutcome::ESCALATION_SECONDS);
                if ($order->payments->contains(fn ($payment) => $payment->status === PaymentStatus::Paid && $payment->paid_at?->gt($cutoff))) {
                    return false;
                }
            }

            $outcome = $resellerResult
                ? ['ready' => true, 'resolved' => true, 'action' => 'Order selesai. Reseller dapat mengambil akun atau kode lewat API.']
                : ($reader->applies($order) ? $reader->read($order) : null);
            if ($outcome !== null && (! $outcome['ready'] || ($locked->supersedes_effect_id !== null && ! $outcome['resolved']))) {
                return false;
            }
            $review = $this->activeFulfillmentReview($order);
            $compact = $locked->supersedes_effect_id === null && $review === null
                && ($outcome === null
                    ? $order->order_status === OrderStatus::Completed
                    : $outcome['resolved'] && ! $outcome['intervention']);
            $metadata = $locked->outcome_metadata ?? [];
            unset($metadata['paid_outcome'], $metadata['paid_notice_prepared']);
            $locked->outcome_metadata = [
                ...$metadata,
                'covered_review_id' => $review === null ? null : (string) $review->getKey(),
                'compact_paid_notice' => $compact,
                ...($outcome === null ? [] : ['paid_outcome' => $compact ? ['resolved' => true] : $outcome]),
                'clean_up_local_review' => $resellerResult || $this->isPaidOutcomeUpdate($locked)
                    || (($outcome['resolved'] ?? false) && $order->order_status === OrderStatus::Completed
                        && ManualFulfillmentReview::query()->where('order_id', $order->id)
                            ->whereIn('reason', ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE)
                            ->where(fn ($review) => $review->where('reason', ManualFulfillmentReview::REASON_LOCAL_CREDENTIALS_MISSING)
                                ->orWhereHas('order.orderItems', fn ($item) => $item->where('manual_unlimited', true)))
                            ->where('state', ManualFulfillmentReview::STATE_FULFILLED)->exists()),
            ];
            if ($locked->isDirty('outcome_metadata')) {
                $locked->save();
            }

            return true;
        });
    }

    private function activeFulfillmentReview(Order $order): ?ManualFulfillmentReview
    {
        return ManualFulfillmentReview::query()->where('order_id', $order->id)->open()
            ->whereIn('reason', ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE)
            ->whereHas('payment', fn ($payment) => $payment->where('status', PaymentStatus::Paid)->whereNull('manual_alternative_at'))
            ->oldest('id')->first();
    }

    private function paidRoot(Order $order, TelegramOutboundEffect $notice): ?TelegramOutboundEffect
    {
        return TelegramOutboundEffect::query()->where('source_type', Order::class)->where('source_id', $order->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
            ->where('telegram_chat_id', $notice->telegram_chat_id)->whereNull('supersedes_effect_id')
            ->orderByDesc('sequence')->first();
    }

    private function paidReviewCoverage(TelegramOutboundEffect $notice): string
    {
        $review = ManualFulfillmentReview::query()->with('order')->find($notice->source_id);
        if ($review === null || ! in_array($review->reason, ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE, true)) {
            return 'none';
        }
        $paid = $this->paidRoot($review->order, $notice);
        if ($paid === null || ! $this->eligible($review->order, TelegramOutboundEffectType::AdminOrderPaidNotification->value)) {
            return 'none';
        }
        if (in_array($paid->state, [TelegramOutboundEffectState::Pending, TelegramOutboundEffectState::Failed], true)
            && ! $this->ledger->isTerminalFailure($paid) && $this->preparePaidOutcome($paid)) {
            $paid->refresh();
            if (($paid->outcome_metadata['covered_review_id'] ?? null) === (string) $review->id) {
                try {
                    $this->deliver($paid);
                } catch (Throwable $exception) {
                    report($exception);
                }
                $paid->refresh();
            }
        }
        if ($paid->state === TelegramOutboundEffectState::Sending) {
            return 'waiting';
        }
        if (($paid->outcome_metadata['covered_review_id'] ?? null) !== (string) $review->id
            || $this->ledger->isTerminalFailure($paid)) {
            return 'none';
        }

        return in_array($paid->state, [TelegramOutboundEffectState::Sent, TelegramOutboundEffectState::Unknown, TelegramOutboundEffectState::ManualReview], true)
            ? 'covered' : 'waiting';
    }

    private function supersededPaidMessageId(Order $order, TelegramOutboundEffect $notice): ?int
    {
        $review = ManualFulfillmentReview::find($notice->source_id);
        if ($review === null || ! in_array($review->reason, ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE, true)) {
            return null;
        }
        $paid = $this->paidRoot($order, $notice);
        if ($paid?->state !== TelegramOutboundEffectState::Sent || isset($paid->outcome_metadata['covered_review_id'])
            || ! $this->responseValidator->isValidMessageId((string) $paid->telegram_message_id)) {
            return null;
        }

        return (int) $paid->telegram_message_id;
    }

    private function deleteSupersededPaidCard(Order $order, TelegramOutboundEffect $notice): void
    {
        $messageId = $this->supersededPaidMessageId($order, $notice);
        if ($messageId === null || $messageId === (int) $notice->telegram_message_id) {
            return;
        }
        try {
            $this->bot->deleteMessage($notice->telegram_chat_id, $messageId);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function wakePaidOrder(string $orderId): void
    {
        DB::afterCommit(function () use ($orderId): void {
            try {
                TelegramOutboundEffect::query()
                    ->where('source_type', Order::class)->where('source_id', $orderId)
                    ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
                    ->whereIn('state', ['pending', 'failed'])
                    ->each(fn ($effect) => app(TelegramOutboundEffectDispatcher::class)->dispatch($effect));
                $this->recoverPaidOutcomeUpdates(100, $orderId);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function recoverPaidOutcomeUpdates(int $chunk = 100, ?string $orderId = null): int
    {
        $effects = app(TelegramOutboundRecoveryPage::class)->load(
            'admin_paid_outcome_updates',
            TelegramOutboundEffect::query()
                ->when($orderId !== null, fn ($query) => $query->where('source_id', $orderId))
                ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
                ->where('outcome_metadata->paid_outcome->resolved', false)
                ->whereIn('state', ['sent', 'unknown', 'manual_review'])
                ->whereNotExists(function ($updates): void {
                    $updates->selectRaw('1')->from('telegram_outbound_effects as updates')
                        ->whereColumn('updates.supersedes_effect_id', 'telegram_outbound_effects.id');
                }),
            max(1, $chunk),
        );
        $count = 0;
        foreach ($effects as $effect) {
            $order = Order::query()->with(['customer', 'orderItems', 'payments'])->find($effect->source_id);
            if ($order === null || ! app(AdminPaidOrderOutcome::class)->read($order)['resolved']) {
                continue;
            }
            $update = app(TelegramOutboundEffectService::class)->recordAdminOrderPaidOutcomeUpdate($effect);
            app(TelegramOutboundEffectDispatcher::class)->dispatch($update);
            $count++;
        }

        return $count + $this->recoverResellerFulfillmentResults($chunk, $orderId);
    }

    private function recoverResellerFulfillmentResults(int $chunk, ?string $orderId): int
    {
        $eligibleNotices = fn (string $reviewKey) => TelegramOutboundEffect::query()
            ->join('manual_fulfillment_reviews as reviews', DB::raw($reviewKey), '=', 'telegram_outbound_effects.source_id')
            ->select('telegram_outbound_effects.*', 'reviews.order_id as reviewed_order_id')
            ->join('orders', 'orders.id', '=', 'reviews.order_id')
            ->whereNotNull('orders.api_order_claim_id')
            ->where('orders.order_status', OrderStatus::Completed)
            ->when($orderId !== null, fn ($query) => $query->where('reviews.order_id', $orderId))
            ->where('reviews.state', ManualFulfillmentReview::STATE_FULFILLED)
            ->whereIn('reviews.reason', [ManualFulfillmentReview::REASON_LOCAL_CREDENTIALS_MISSING, ...ManualFulfillmentReview::DEFERRED_CREDENTIAL_REASONS])
            ->where('telegram_outbound_effects.state', TelegramOutboundEffectState::Sent)
            ->whereNotNull('telegram_outbound_effects.telegram_message_id')
            ->whereNotExists(function ($updates): void {
                $updates->selectRaw('1')->from('telegram_outbound_effects as updates')
                    ->where('updates.source_type', Order::class)
                    ->where('updates.effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
                    ->whereRaw('updates.source_id = CAST(reviews.order_id AS TEXT)')
                    ->whereColumn('updates.telegram_chat_id', 'telegram_outbound_effects.telegram_chat_id')
                    ->where('updates.outcome_metadata->reseller_fulfillment_result', true);
            });

        $paidNotices = $eligibleNotices('CAST(reviews.order_id AS TEXT)')
            ->where('telegram_outbound_effects.source_type', Order::class)
            ->where('telegram_outbound_effects.effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
            ->whereRaw("telegram_outbound_effects.outcome_metadata->>'covered_review_id' = CAST(reviews.id AS TEXT)");
        $reviewNotices = $eligibleNotices('CAST(reviews.id AS TEXT)')
            ->where('telegram_outbound_effects.source_type', ManualFulfillmentReview::class)
            ->where('telegram_outbound_effects.effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value);

        $effects = app(TelegramOutboundRecoveryPage::class)->loadUnion(
            'reseller_fulfillment_results',
            [$paidNotices, $reviewNotices],
            max(1, $chunk),
        );

        $count = 0;
        foreach ($effects as $effect) {
            $order = Order::find($effect->reviewed_order_id);
            if ($order === null || ! $this->resellerFulfillmentCompleted($order)) {
                continue;
            }
            $result = app(TelegramOutboundEffectService::class)->recordResellerFulfillmentResult($effect, $order->id);
            if ($result->wasRecentlyCreated) {
                app(TelegramOutboundEffectDispatcher::class)->dispatch($result);
                $count++;
            }
        }

        return $count;
    }

    private function resellerFulfillmentCompleted(Order $order): bool
    {
        return $order->order_status === OrderStatus::Completed
            && app(SalesProofEligibility::class)->rejectionReason($order) === null;
    }

    private function isPaidOutcomeUpdate(TelegramOutboundEffect $effect): bool
    {
        return $effect->supersedes_effect_id !== null && str_ends_with($effect->effect_key, ':result');
    }

    private function previousOutcomeMessageId(TelegramOutboundEffect $result): ?int
    {
        if (! $this->isPaidOutcomeUpdate($result) && ! ($result->outcome_metadata['reseller_fulfillment_result'] ?? false)) {
            return null;
        }

        $id = TelegramOutboundEffect::query()->whereKey($result->supersedes_effect_id)
            ->where('telegram_chat_id', $result->telegram_chat_id)
            ->where('state', TelegramOutboundEffectState::Sent)
            ->value('telegram_message_id');

        return $this->responseValidator->isValidMessageId((string) $id) ? (int) $id : null;
    }

    public function recoverLocalReviewCleanup(int $chunk): int
    {
        $effects = app(TelegramOutboundRecoveryPage::class)->load(
            'local_review_notice_cleanup',
            TelegramOutboundEffect::query()->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
                ->where('state', TelegramOutboundEffectState::Sent)
                ->where('outcome_metadata->clean_up_local_review', true)
                ->whereNull('outcome_metadata->local_review_cleanup_finished'),
            max(1, min(10, $chunk)),
        );
        foreach ($effects as $effect) {
            $this->cleanUpLocalReviewNotices($effect);
        }

        return $effects->count();
    }

    private function cleanUpLocalReviewNotices(TelegramOutboundEffect $result): void
    {
        try {
            $reviewIds = ManualFulfillmentReview::query()->where('order_id', $result->source_id)
                ->where('state', ManualFulfillmentReview::STATE_FULFILLED)
                ->whereIn('reason', ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE)
                ->pluck('id')->map(fn ($id) => (string) $id);
            $notices = TelegramOutboundEffect::query()->where('state', TelegramOutboundEffectState::Sent)
                ->where('telegram_chat_id', $result->telegram_chat_id)
                ->whereNotNull('telegram_message_id')->where('telegram_message_id', '!=', $result->telegram_message_id)
                ->where(fn ($query) => $query->whereKey($result->supersedes_effect_id)
                    ->orWhere(fn ($reviews) => $reviews->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)
                        ->where('source_type', ManualFulfillmentReview::class)->whereIn('source_id', $reviewIds))
                    ->when($result->outcome_metadata['reseller_fulfillment_result'] ?? false,
                        fn ($query) => $query->orWhere(fn ($paid) => $paid
                            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
                            ->where('source_type', Order::class)->where('source_id', $result->source_id)
                            ->whereIn('outcome_metadata->covered_review_id', $reviewIds))))
                ->get();
            foreach ($notices->unique('telegram_message_id') as $notice) {
                if (! $this->responseValidator->isValidMessageId((string) $notice->telegram_message_id)) {
                    continue;
                }
                try {
                    $this->bot->deleteMessage($notice->telegram_chat_id, $notice->telegram_message_id);
                } catch (RequestException $exception) {
                    $description = strtolower((string) $exception->response->json('description'));
                    if ($exception->response->status() !== 400
                        || (! str_contains($description, 'message to delete not found') && ! str_contains($description, "message can't be deleted"))) {
                        throw $exception;
                    }
                }
            }
            $result->refresh();
            $result->update(['outcome_metadata' => array_merge($result->outcome_metadata ?? [], ['local_review_cleanup_finished' => true])]);
        } catch (Throwable $exception) {
            // The result is already acknowledged. Retry only deletion, never sending.
            Log::warning('telegram.local_review_cleanup_failed', [
                'effect_id' => $result->id,
                'exception' => $exception::class,
            ]);
        }
    }

    public function recoverMissingReviews(int $chunk = 100): int
    {
        $reviews = app(TelegramOutboundRecoveryPage::class)->load(
            'owner_review_handoffs',
            ManualFulfillmentReview::query()->ownerNotifiable()
                ->whereNotExists(function ($effects): void {
                    $effects->selectRaw('1')->from('telegram_outbound_effects')
                        ->where('source_type', ManualFulfillmentReview::class)
                        ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)
                        ->whereRaw('source_id = CAST(manual_fulfillment_reviews.id AS TEXT)');
                }),
            max(1, $chunk),
        );
        $dispatched = 0;
        foreach ($reviews as $review) {
            $effect = app(TelegramOutboundEffectService::class)->recordAdminOrderReviewNotification($review);
            if ($effect !== null) {
                app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
                $dispatched++;
            }
        }

        return $dispatched;
    }

    private function isRoutineGroupOrderNotice(TelegramOutboundEffect $effect, Order $order): bool
    {
        return in_array($effect->effect_type, [
            TelegramOutboundEffectType::AdminOrderPendingNotification->value,
            TelegramOutboundEffectType::AdminOrderExpiredNotification->value,
        ], true) && StoreChannelSetting::current()->logGroupFor($order->created_at) !== null;
    }

    private function eligible(Order $order, string $effectType): bool
    {
        return match ($effectType) {
            TelegramOutboundEffectType::AdminOrderReviewNotification->value => ManualFulfillmentReview::query()
                ->where('order_id', $order->id)->ownerNotifiable()->exists(),
            TelegramOutboundEffectType::AdminOrderPendingNotification->value => $order->order_status === OrderStatus::PendingPayment
                && $order->payment_status === PaymentStatus::Pending,
            TelegramOutboundEffectType::AdminOrderPaidNotification->value => in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true)
                && $order->payment_status === PaymentStatus::Paid,
            TelegramOutboundEffectType::AdminOrderExpiredNotification->value => $order->order_status === OrderStatus::Expired
                && $order->payment_status === PaymentStatus::Expired,
            default => false,
        };
    }

    private function synchronizeSentProjection(
        TelegramOutboundEffect $effect,
        bool $preservePendingCleanup = false,
    ): bool {
        $messageId = (string) $effect->telegram_message_id;
        if (! $this->responseValidator->isValidMessageId($messageId)) {
            return false;
        }

        $sentAt = $effect->sent_at ?? now();
        $values = match ($effect->effect_type) {
            TelegramOutboundEffectType::AdminOrderPendingNotification->value => [
                'admin_pending_order_notified_at' => $sentAt,
                'admin_pending_order_notification_chat_id' => $effect->telegram_chat_id,
                'admin_pending_order_notification_message_id' => (int) $messageId,
            ],
            TelegramOutboundEffectType::AdminOrderPaidNotification->value => [
                'admin_paid_order_notified_at' => $sentAt,
            ],
            TelegramOutboundEffectType::AdminOrderExpiredNotification->value => [
                'admin_expired_order_notified_at' => $sentAt,
            ],
            default => [],
        };

        if ($values === []) {
            return false;
        }

        if ($effect->effect_type === TelegramOutboundEffectType::AdminOrderPendingNotification->value) {
            if (! $preservePendingCleanup) {
                $values['admin_pending_order_notification_deleted_at'] = null;
            }

            return Order::query()
                ->whereKey($effect->source_id)
                ->whereNotExists(TelegramOutboundEffect::query()
                    ->where('effect_group_key', $effect->effect_group_key)
                    ->where('sequence', '>', $effect->sequence)
                    ->where('state', TelegramOutboundEffectState::Sent->value))
                ->where(function ($order) use ($effect, $messageId, $sentAt, $preservePendingCleanup): void {
                    $order
                        ->whereNull('admin_pending_order_notified_at')
                        ->orWhere('admin_pending_order_notified_at', '<>', $sentAt)
                        ->orWhereNull('admin_pending_order_notification_chat_id')
                        ->orWhere('admin_pending_order_notification_chat_id', '<>', $effect->telegram_chat_id)
                        ->orWhereNull('admin_pending_order_notification_message_id')
                        ->orWhere('admin_pending_order_notification_message_id', '<>', (int) $messageId);

                    if (! $preservePendingCleanup) {
                        $order->orWhereNotNull('admin_pending_order_notification_deleted_at');
                    }
                })
                ->update($values + ['updated_at' => now()]) === 1;
        }

        $notifiedColumn = match ($effect->effect_type) {
            TelegramOutboundEffectType::AdminOrderPaidNotification->value => 'admin_paid_order_notified_at',
            TelegramOutboundEffectType::AdminOrderExpiredNotification->value => 'admin_expired_order_notified_at',
            default => null,
        };
        if ($notifiedColumn === null) {
            return false;
        }

        return Order::query()
            ->whereKey($effect->source_id)
            ->whereNull($notifiedColumn)
            ->update($values + ['updated_at' => now()]) === 1;
    }

    private function finalizeNotDeliverable(TelegramOutboundEffect $effect, string $reason, string $message): void
    {
        $this->ledger->finalizeNotDeliverable(
            (string) $effect->getKey(),
            (string) $effect->claim_token,
            $reason,
            $message,
        );
    }
}
