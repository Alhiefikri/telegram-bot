<?php

namespace App\Services\Telegram;

use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Models\Order;
use App\Models\ProductPriceChangeEvent;
use App\Models\ProductPriceChangeNotificationRecipient;
use App\Models\SalesProofPost;
use App\Models\StockNotificationRecipient;
use App\Models\TelegramBroadcastRecipient;
use App\Models\TelegramOutboundEffect;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates lease recovery with family projection repair and source handoff.
 * The ledger protocol performs the only delivery-state transition; family
 * adapters own projection repair and source-specific materialization rules.
 */
final class TelegramOutboundEffectRecovery
{
    public function __construct(
        private readonly TelegramOutboundEffectLedgerProtocol $ledger,
        private readonly AdminOrderNotificationDeliveryPipeline $adminOrderNotifications,
        private readonly AdminBroadcastDeliveryPipeline $broadcasts,
        private readonly SalesProofDeliveryPipeline $salesProof,
        private readonly ManualPaymentProofDeliveryPipeline $manualPaymentProof,
        private readonly ReceiptDeliveryPipeline $receipts,
        private readonly CheckoutInstructionDeliveryPipeline $checkoutInstructions,
        private readonly StockNotificationDeliveryPipeline $stockNotifications,
        private readonly ProductPriceChangeNotificationService $priceNotifications,
        private readonly StoreBalanceTopUpOutbound $storeBalanceTopUps,
    ) {}

    /**
     * Repair completed buyer receipt projections without dispatching receipts.
     *
     * The command's cleanup reconciliation scan owns the follow-up cleanup
     * handoff so existing cleanup eligibility and claim recovery stay intact.
     *
     * @return list<string> Order IDs whose receipt marker was repaired.
     */
    public function reconcileCompletedReceiptProjections(int $chunk = 100): array
    {
        return $this->receipts->reconcileCompletedProjections($chunk, dispatchCleanup: false);
    }

    /**
     * Recover missing committed Store Balance top-up outbound effects.
     */
    public function recoverMissingStoreBalanceTopUpEffects(int $chunk = 100): int
    {
        return $this->storeBalanceTopUps->recoverMissing($chunk);
    }

    /**
     * Rebuild action-panel effects lost between receipt completion and queue
     * dispatch without touching legacy receipt groups.
     */
    public function reconcileMissingReceiptActionPanels(int $chunk = 100): int
    {
        return $this->receipts->reconcileMissingActionPanels($chunk, dispatch: false);
    }

    /**
     * Repair sent admin Order-notification projections without redispatching.
     */
    public function reconcileSentAdminOrderProjections(int $chunk = 100): int
    {
        return $this->adminOrderNotifications->reconcileSentProjections($chunk);
    }

    /**
     * Repair sent manual payment-proof projections without dispatching effects.
     */
    public function reconcileSentManualPaymentProofProjections(int $chunk = 100): int
    {
        return $this->manualPaymentProof->reconcileSentProjections($chunk);
    }

    /**
     * Repair sent Sales Proof projections without dispatching their effects.
     */
    public function reconcileSentSalesProofProjections(int $chunk = 100): int
    {
        return $this->salesProof->reconcileSentProjections($chunk);
    }

    /**
     * Repair sent Admin Broadcast recipient and aggregate projections without
     * redispatching the already-sent effects.
     */
    public function reconcileSentAdminBroadcastProjections(int $chunk = 100): int
    {
        return $this->broadcasts->reconcileSentProjections($chunk);
    }

    /**
     * Repair Order projections for checkout effects already finalized as sent.
     */
    public function reconcileSentCheckoutInstructionProjections(int $chunk = 100): int
    {
        return $this->checkoutInstructions->reconcileSentProjections($chunk);
    }

    public function recoverExpiredLeases(?CarbonInterface $before = null, int $limit = 100): int
    {
        $limit = max(1, min(25, $limit));
        $at = $before ?? now();
        $count = $this->ledger->recoverExpiredLeases($at, $limit);
        // Keep these closed literals aligned with the partial recovery index.
        // LIMIT must precede projection and due-time checks: synchronized rows,
        // missing sources, and future timestamps cannot cause an unbounded scan.
        $leaseEffects = TelegramOutboundEffect::query()->whereRaw("
            state = 'unknown' AND last_error_code = 'lease_expired'
            AND effect_type IN (
                'admin.broadcast_recipient', 'sales_proof.post', 'stock.notification_recipient',
                'price_change.notification_recipient', 'price_change.store_channel'
            )");
        app(TelegramOutboundRecoveryPage::class)->process(
            'expired_lease_projections',
            $leaseEffects,
            $limit,
            function (Collection $candidates) use ($at): void {
                if ($candidates->isEmpty()) {
                    return;
                }
                DB::transaction(function () use ($candidates, $at): void {
                    // A cursor and a previously loaded state are never authority
                    // to overwrite a concurrent operator's review decision.
                    $effects = TelegramOutboundEffect::query()
                        ->whereKey($candidates->modelKeys())
                        ->where('state', TelegramOutboundEffectState::Unknown->value)
                        ->where('last_error_code', 'lease_expired')
                        ->where(function ($query) use ($at): void {
                            $query->whereNull('unknown_at')->orWhere('unknown_at', '<=', $at);
                        })
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    $stockEffects = new Collection;
                    foreach ($effects as $effect) {
                        if (! $this->unknownProjectionNeedsRepair($effect)) {
                            continue;
                        }
                        if ($effect->effect_type === TelegramOutboundEffectType::StockNotificationRecipient->value) {
                            $stockEffects->push($effect);
                        } elseif ($effect->effect_type === TelegramOutboundEffectType::AdminBroadcastRecipient->value) {
                            $this->broadcasts->synchronizeRecoveredUnknown($effect);
                        } elseif ($effect->effect_type === TelegramOutboundEffectType::SalesProofPost->value) {
                            $this->salesProof->synchronizeRecoveredUnknown($effect);
                        } else {
                            $this->priceNotifications->synchronizeRecoveredUnknown($effect);
                        }
                    }
                    if ($stockEffects->isNotEmpty()) {
                        $this->stockNotifications->synchronizeRecoveredUnknown($stockEffects);
                    }
                }, 5);
            },
        );

        return $count;
    }

    private function unknownProjectionNeedsRepair(TelegramOutboundEffect $effect): bool
    {
        $attempts = (int) $effect->attempts;
        [$projection, $expected] = match ([$effect->source_type, $effect->effect_type]) {
            [TelegramBroadcastRecipient::class, TelegramOutboundEffectType::AdminBroadcastRecipient->value] => [
                TelegramBroadcastRecipient::query()->whereKey($effect->source_id)->lockForUpdate()->first(),
                ['attempts' => $attempts],
            ],
            [Order::class, TelegramOutboundEffectType::SalesProofPost->value] => [
                SalesProofPost::query()->where('order_id', $effect->source_id)->lockForUpdate()->first(),
                [
                    'status' => SalesProofPost::STATUS_UNKNOWN,
                    'attempts' => $attempts,
                    'last_error' => mb_substr($effect->last_error ?: 'Sales Proof delivery outcome is unknown and requires review.', 0, 1000),
                ],
            ],
            [StockNotificationRecipient::class, TelegramOutboundEffectType::StockNotificationRecipient->value] => [
                StockNotificationRecipient::query()->whereKey($effect->source_id)->lockForUpdate()->first(),
                [
                    'failed_at' => null,
                    'terminal_failed_at' => null,
                    'attempts' => $attempts,
                    'last_error' => mb_substr($effect->last_error ?: 'Stock notification delivery outcome is unknown and requires review.', 0, 2000),
                ],
            ],
            [ProductPriceChangeNotificationRecipient::class, TelegramOutboundEffectType::PriceChangeNotificationRecipient->value] => [
                ProductPriceChangeNotificationRecipient::query()->whereKey($effect->source_id)->lockForUpdate()->first(),
                [
                    'failed_at' => null,
                    'attempts' => $attempts,
                    'last_error' => $this->priceUnknownError($effect),
                ],
            ],
            [ProductPriceChangeEvent::class, TelegramOutboundEffectType::PriceChangeStoreChannel->value] => [
                ProductPriceChangeEvent::query()->whereKey($effect->source_id)->lockForUpdate()->first(),
                [
                    'store_channel_failed_at' => null,
                    'store_channel_attempts' => $attempts,
                    'store_channel_last_error' => $this->priceUnknownError($effect),
                ],
            ],
            default => [null, []],
        };
        if (! $projection instanceof Model
            || $projection->getAttribute($projection instanceof ProductPriceChangeEvent ? 'store_channel_sent_at' : 'sent_at') !== null
            || ($projection instanceof SalesProofPost
                && in_array($projection->status, [SalesProofPost::STATUS_SENT, SalesProofPost::STATUS_MANUAL_REVIEW], true))) {
            return false;
        }
        foreach ($expected as $attribute => $value) {
            if ($projection->getAttribute($attribute) !== $value) {
                return true;
            }
        }

        return false;
    }

    private function priceUnknownError(TelegramOutboundEffect $effect): string
    {
        return mb_substr(
            $effect->last_error ?: 'Price change notification delivery outcome is unknown and requires review.',
            0,
            2000,
        );
    }
}
