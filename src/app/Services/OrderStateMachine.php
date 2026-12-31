<?php

namespace App\Services;

use App\Enums\ExternalMoneyReceiptStatus;
use App\Enums\ExternalMoneyReceiptTargetType;
use App\Enums\GuestOrderNotificationEvent;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\TelegramStarsPaymentVerifying;
use App\Jobs\DeleteAdminPendingOrderNotification;
use App\Jobs\DeleteBuyerCheckoutMessages;
use App\Jobs\SendAdminOrderExpiredNotification;
use App\Jobs\SendAdminOrderPaidNotification;
use App\Jobs\SendTelegramReceipt;
use App\Models\Customer;
use App\Models\ExternalMoneyReceiptParentClaim;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Payment;
use App\Models\ProductStockItem;
use App\Models\SalesProofPost;
use App\Models\StoreChannelSetting;
use App\Models\SupplierFulfillment;
use App\Services\Bsc\BscConfirmationGrace;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\Suppliers\SupplierFulfillmentService;
use App\Services\Telegram\SalesProofEligibility;
use App\Services\Telegram\TelegramLinkPackageDelivery;
use App\Services\Telegram\TelegramOutboundEffectDispatcher;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\TelegramStars\TelegramStarsPreCheckout;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtOrderRefundService;
use App\Support\DogfoodTiming;
use App\Support\PaymentProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class OrderStateMachine implements OrderLifecycle
{
    public function __construct(
        private readonly InventoryLedger $inventory,
        private readonly ?ProductCredentialAllocator $credentials = null,
        private readonly ?ProviderCancellationAttempts $providerCancellationAttempts = null,
        private readonly ?TelegramOutboundEffectService $outboundEffects = null,
        private readonly ?TelegramOutboundEffectDispatcher $outboundDispatcher = null,
        private readonly ?BscConfirmationGrace $bscConfirmationGrace = null,
        private readonly ?GuestOrderNotificationService $guestOrderNotifications = null,
        private readonly ?StoreBalanceLedger $storeBalance = null,
        private readonly ?OrderCredentialMailService $credentialMails = null,
    ) {}

    public function markPaymentPaid(Payment $payment): Order
    {
        return $this->applyPaymentPaid($payment)->order;
    }

    public function applyPaymentPaid(Payment $payment): OrderLifecycleResult
    {
        return DB::transaction(function () use ($payment) {
            $initial = Payment::findOrFail($payment->id);

            return $this->withLockedOrderPayments($initial->order_id, function (Order $order, $payments) use ($payment): OrderLifecycleResult {
                $lockedPayment = $payments->firstWhere('id', $payment->id);
                if (! $lockedPayment) {
                    throw new InvalidOrderTransition('Payment is not attached to order.');
                }
                if ($lockedPayment->isTelegramStars()) {
                    throw new InvalidOrderTransition('Telegram Stars settlement requires verified Telegram payment evidence.');
                }

                return $this->applyPaidTransition($lockedPayment, $order);
            });
        }, 5);
    }

    public function applyClaimedStarsPayment(Payment $payment, int $inboxId): OrderLifecycleResult
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidOrderTransition('Stars payment requires an active settlement transaction.');
        }

        return $this->withLockedOrderPayments($payment->order_id, function (Order $order, Collection $payments) use ($payment, $inboxId): OrderLifecycleResult {
            $locked = $payments->firstWhere('id', $payment->id);
            $claim = DB::table('telegram_stars_settlements as settlement')
                ->join('telegram_updates as inbox', 'inbox.id', '=', 'settlement.telegram_update_id')
                ->where('settlement.payment_id', $payment->id)->where('inbox.id', $inboxId)
                ->where('inbox.stars_event', 'successful_payment')->whereNull('inbox.processed_at')->first(['settlement.late']);
            $isLate = in_array($order->order_status, [OrderStatus::Expired, OrderStatus::Cancelled], true);
            if (! $locked?->isTelegramStars() || $claim === null || (bool) $claim->late !== $isLate) {
                throw new InvalidOrderTransition('Stars payment has no current settlement claim.');
            }

            return $this->applyPaidTransition($locked, $order);
        });
    }

    public function completeManualOrder(Order $order): Order
    {
        return $this->applyManualCompletion($order)->order;
    }

    public function applyManualCompletion(Order $order): OrderLifecycleResult
    {
        return DB::transaction(function () use ($order): OrderLifecycleResult {
            return $this->withLockedOrderPayments($order->id, function (Order $lockedOrder, $payments): OrderLifecycleResult {
                $manualPayment = $payments->where('provider', 'manual')->first();

                if ($lockedOrder->order_status === OrderStatus::Completed
                    && $lockedOrder->payment_status === PaymentStatus::Paid
                    && $manualPayment?->status === PaymentStatus::Paid) {
                    $completed = $lockedOrder->fresh(['payments']);

                    return new OrderLifecycleResult(
                        order: $completed,
                        payment: $completed->payments->firstWhere('id', $manualPayment->id),
                        newlyApplied: false,
                    );
                }

                if ($lockedOrder->order_status === OrderStatus::Processing
                    && $lockedOrder->payment_status === PaymentStatus::Paid
                    && $manualPayment?->status === PaymentStatus::Paid) {
                    return $this->applyPaidTransition($manualPayment, $lockedOrder);
                }

                $payment = $payments
                    ->where('provider', 'manual')
                    ->where('status', PaymentStatus::Pending)
                    ->first();

                if (! $this->canTransitionManualOrder($lockedOrder, $payment)) {
                    throw new InvalidOrderTransition('Only pending manual orders can be completed.');
                }
                if ($payment->method === 'USDT_BEP20' && ! ExternalMoneyReceiptParentClaim::query()
                    ->where('chain_id', 56)
                    ->where('target_type', ExternalMoneyReceiptTargetType::OrderPayment->value)
                    ->where('target_id', $payment->id)
                    ->where('status', ExternalMoneyReceiptStatus::Claimed->value)
                    ->exists()) {
                    throw new InvalidOrderTransition('Complete this BSC payment through a verified on-chain review.');
                }

                $paidOrder = $this->applyPaidTransition($payment, $lockedOrder);
                if ($paidOrder->orderStatus() !== OrderStatus::Processing || $paidOrder->paymentStatus() !== PaymentStatus::Paid || ! $paidOrder->newlyApplied) {
                    throw new InvalidOrderTransition('Only newly paid manual orders can be completed.');
                }

                $lockedOrder->refresh();
                if ($this->supplierFulfillment()->hasPending($lockedOrder)
                    || ManualFulfillmentReview::query()->where('order_id', $lockedOrder->id)
                        ->whereIn('reason', ManualFulfillmentReview::DEFERRED_CREDENTIAL_REASONS)->open()->exists()) {
                    return $paidOrder;
                }
                $lockedOrder->update(['order_status' => OrderStatus::Completed]);
                $this->recordGuestNotification($lockedOrder, GuestOrderNotificationEvent::FulfillmentCompleted);
                $this->credentialMails()->record($lockedOrder);

                $completed = $lockedOrder->fresh(['payments']);

                return new OrderLifecycleResult(
                    order: $completed,
                    payment: $completed->payments->firstWhere('id', $payment->id),
                    newlyApplied: true,
                    receiptEligible: true,
                    salesProofEligible: $paidOrder->salesProofEligible,
                );
            });
        }, 5);
    }

    public function rejectManualOrder(Order $order): Order
    {
        return $this->applyManualRejection($order)->order;
    }

    public function applyManualRejection(Order $order): OrderLifecycleResult
    {
        return DB::transaction(function () use ($order): OrderLifecycleResult {
            return $this->withLockedOrderPayments($order->id, function (Order $lockedOrder, $payments): OrderLifecycleResult {
                $payment = $payments
                    ->where('provider', 'manual')
                    ->where('status', PaymentStatus::Pending)
                    ->first();

                if (! $this->canTransitionManualOrder($lockedOrder, $payment)) {
                    throw new InvalidOrderTransition('Only pending manual orders can be rejected.');
                }

                return $this->applyReleaseTransition($lockedOrder, $payments, OrderStatus::Cancelled, PaymentStatus::Failed, false);
            });
        }, 5);
    }

    public function applyConfirmedStarsRefund(Payment $payment): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidOrderTransition('Stars refund requires a confirmation transaction.');
        }

        $this->withLockedOrderPayments($payment->order_id, function (Order $order, Collection $payments) use ($payment): void {
            $locked = $payments->firstWhere('id', $payment->id);
            $claim = DB::table('telegram_stars_refunds as refund')
                ->join('telegram_stars_settlements as settlement', 'settlement.external_money_receipt_id', '=', 'refund.external_money_receipt_id')
                ->where('refund.payment_id', $payment->id)->whereColumn('settlement.payment_id', 'refund.payment_id')
                ->where('refund.state', 'confirmed')->whereNotNull('refund.confirmed_at')->first(['refund.actor_user_id', 'refund.reason', 'refund.requested_at', 'refund.confirmation_source']);
            if ($payments->count() !== 1 || ! $locked?->isTelegramStars() || $claim === null
                || $locked->status !== PaymentStatus::Paid || $order->payment_status !== PaymentStatus::Paid) {
                throw new InvalidOrderTransition('Stars refund has no applicable confirmation.');
            }

            // Payment is reversed, not the fulfillment history. Never recycle
            // delivered credentials or touch internal balance ledgers here.
            $locked->update(['status' => PaymentStatus::Refunded]);
            $order->update(['payment_status' => PaymentStatus::Refunded]);
            ManualFulfillmentReview::where('payment_id', $payment->id)->where('currency', 'XTR')->open()->update([
                'state' => ManualFulfillmentReview::STATE_REFUNDED,
                'resolution_reason' => $claim->reason,
                'actor_user_id' => $claim->actor_user_id,
                'refund_requested_at' => $claim->requested_at,
                'refund_provider_result' => $claim->confirmation_source,
                'resolved_at' => now(),
            ]);
        });
    }

    public function markPaymentRefunded(Payment $payment): Order
    {
        return $this->applyPaymentRefunded($payment)->order;
    }

    public function applyPaymentRefunded(Payment $payment): OrderLifecycleResult
    {
        return DB::transaction(function () use ($payment) {
            $initial = Payment::findOrFail($payment->id);
            $storeBalanceCustomerId = $this->lockStoreBalanceAccount($initial);

            return $this->withLockedOrderPayments($initial->order_id, function (Order $order, $payments) use ($payment, $storeBalanceCustomerId): OrderLifecycleResult {
                $lockedPayment = $payments->firstWhere('id', $payment->id);
                if (! $lockedPayment) {
                    throw new InvalidOrderTransition('Payment is not attached to order.');
                }
                if ($lockedPayment->isTelegramStars()) {
                    throw new InvalidOrderTransition('Telegram Stars refunds require verified Telegram refund evidence.');
                }
                if (ManualFulfillmentReview::query()->where('payment_id', $lockedPayment->id)
                    ->where('state', ManualFulfillmentReview::STATE_CREDITED_TO_BALANCE)->exists()) {
                    throw new InvalidOrderTransition('Pembayaran sudah dialihkan ke saldo pelanggan.');
                }
                if ($lockedPayment->manual_alternative_at !== null) {
                    if (! in_array($lockedPayment->status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
                        throw new InvalidOrderTransition('Only received alternative-rail money can be refunded.');
                    }
                    $changed = $lockedPayment->status !== PaymentStatus::Refunded;
                    $lockedPayment->update(['status' => PaymentStatus::Refunded]);

                    return new OrderLifecycleResult(
                        order: $order->fresh(['payments']),
                        payment: $lockedPayment->fresh(),
                        newlyApplied: $changed,
                    );
                }
                if ($lockedPayment->provider === PaymentProvider::USDT_BALANCE) {
                    $customer = Customer::findOrFail($storeBalanceCustomerId);
                    app(UsdtOrderRefundService::class)->full($customer, $order, $lockedPayment);
                }

                $this->supplierFulfillment()->assertRefundable($order);
                if (! in_array($lockedPayment->provider, [PaymentProvider::STORE_BALANCE, PaymentProvider::USDT_BALANCE], true)
                    && OrderRefund::query()->where('payment_id', $lockedPayment->id)->exists()
                    && (int) OrderRefund::query()->where('payment_id', $lockedPayment->id)->where('state', 'confirmed')->sum('amount') !== $lockedPayment->amount) {
                    throw new InvalidOrderTransition('Confirm or recover every registered external refund before refunding the full Order.');
                }
                $this->refundStoreBalance($order, $lockedPayment, $storeBalanceCustomerId);
                $wasAlreadyRefunded = $lockedPayment->status === PaymentStatus::Refunded
                    && $order->payment_status === PaymentStatus::Refunded;

                $wasAlreadyCancelled = $order->order_status === OrderStatus::Cancelled;
                if (! $wasAlreadyRefunded) {
                    $this->releaseRefundedOrderResources($order);
                }

                if ($lockedPayment->status !== PaymentStatus::Refunded) {
                    $lockedPayment->update(['status' => PaymentStatus::Refunded]);
                }

                $updates = ['payment_status' => PaymentStatus::Refunded];
                if ($order->order_status !== OrderStatus::Completed) {
                    $updates['order_status'] = OrderStatus::Cancelled;
                }
                $order->update($updates);
                if ($order->order_status === OrderStatus::Cancelled && ! $wasAlreadyCancelled) {
                    $this->recordGuestNotification($order, GuestOrderNotificationEvent::OrderCancelled);
                }

                $refunded = $order->fresh(['payments']);

                return new OrderLifecycleResult(
                    order: $refunded,
                    payment: $refunded->payments->firstWhere('id', $payment->id),
                    newlyApplied: ! $wasAlreadyRefunded,
                );
            });
        }, 5);
    }

    public function markPaymentExpired(Payment $payment): ?Order
    {
        return $this->applyPaymentExpired($payment)->order;
    }

    public function applyPaymentExpired(Payment $payment): OrderLifecycleResult
    {
        $payment = Payment::query()->findOrFail($payment->id);

        return DB::transaction(function () use ($payment): OrderLifecycleResult {
            return $this->withLockedOrderPayments($payment->order_id, function (Order $order, $payments) use ($payment): OrderLifecycleResult {
                $lockedPayment = $payments->firstWhere('id', $payment->id);
                if ($lockedPayment?->manual_alternative_at !== null) {
                    $changed = $lockedPayment->status === PaymentStatus::Pending;
                    if ($changed) {
                        $lockedPayment->update(['status' => PaymentStatus::Expired]);
                    }

                    return new OrderLifecycleResult(order: $order->fresh(['payments']), payment: $lockedPayment->fresh(), newlyApplied: $changed);
                }

                return $this->applyReleaseTransition($order, $payments, OrderStatus::Expired, PaymentStatus::Expired, false);
            });
        }, 5);
    }

    public function expirePendingOrder(Order $order): ?Order
    {
        return $this->applyPendingExpiry($order)->order;
    }

    public function applyPendingExpiry(Order $order): OrderLifecycleResult
    {
        $order->loadMissing('payments');

        if ($order->payments->contains(fn (Payment $payment): bool => $payment->provider === 'manual'
            && $payment->method === 'BINANCE_PAY_ID'
            && $payment->binance_auto_verification_enabled
            && $payment->status === PaymentStatus::Pending
            && $payment->binance_verification_grace_until?->isFuture())) {
            return new OrderLifecycleResult(
                order: null,
                payment: $order->payments->first(),
                newlyApplied: false,
            );
        }

        return $this->releasePendingByOrderId($order->id, OrderStatus::Expired, PaymentStatus::Expired, true);
    }

    public function cancelPendingOrder(Order $order, bool $requireNoPaymentProof = false): Order
    {
        return $this->applyPendingCancellation($order, $requireNoPaymentProof)->order;
    }

    public function applyPendingCancellation(Order $order, bool $requireNoPaymentProof = false): OrderLifecycleResult
    {
        return $this->releasePendingByOrderId($order->id, OrderStatus::Cancelled, PaymentStatus::Failed, false, $requireNoPaymentProof);
    }

    public function project(Order $order, ?Payment $payment = null): OrderLifecycleProjection
    {
        return OrderLifecycleProjection::from($order, $payment);
    }

    private function releasePendingByOrderId(int|string $orderId, OrderStatus $orderStatus, PaymentStatus $paymentStatus, bool $mustBeDue, bool $requireNoPaymentProof = false): OrderLifecycleResult
    {
        return DB::transaction(function () use ($orderId, $orderStatus, $paymentStatus, $mustBeDue, $requireNoPaymentProof) {
            return $this->withLockedOrderPayments($orderId, function (Order $order, $payments) use ($orderStatus, $paymentStatus, $mustBeDue, $requireNoPaymentProof): OrderLifecycleResult {
                if ($requireNoPaymentProof && $order->order_status === OrderStatus::PendingPayment) {
                    if ($order->payment_status !== PaymentStatus::Pending || ! $payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::Pending)) {
                        throw new InvalidOrderTransition('Only pending payments can be cancelled by the customer.');
                    }

                    if ($payments->contains(fn (Payment $payment): bool => $payment->payment_proof_submitted_at !== null)) {
                        throw new InvalidOrderTransition('Payment proof is being processed.');
                    }
                }

                return $this->applyReleaseTransition($order, $payments, $orderStatus, $paymentStatus, $mustBeDue);
            });
        }, 5);
    }

    private function withLockedOrderPayments(int|string $orderId, callable $callback): mixed
    {
        $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
        $payments = Payment::where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();

        return $callback($order, $payments);
    }

    private function applyPaidTransition(Payment $payment, Order $order): OrderLifecycleResult
    {
        if ($payment->manual_alternative_at !== null) {
            if ($payment->status === PaymentStatus::Refunded) {
                return new OrderLifecycleResult(order: $order->fresh(['payments']), payment: $payment, newlyApplied: false);
            }
            $changed = $payment->status !== PaymentStatus::Paid;
            if ($changed) {
                $payment->update(['status' => PaymentStatus::Paid, 'paid_at' => $payment->paid_at ?? now()]);
            }
            $review = ManualFulfillmentReview::query()->firstOrCreate(
                ['payment_id' => $payment->id],
                [
                    'order_id' => $order->id,
                    'amount' => $payment->provider_total_payment ?? $payment->amount,
                    'currency' => $payment->currency,
                    'reason' => ManualFulfillmentReview::REASON_PAYMENT_AFTER_MANUAL_ALTERNATIVE,
                    'state' => ManualFulfillmentReview::STATE_PENDING,
                    'provider_reference' => $payment->provider_reference ?: $payment->merchant_ref,
                ],
            );
            $this->dispatchManualReviewNotice($review);

            return new OrderLifecycleResult(order: $order->fresh(['payments']), payment: $payment->fresh(), newlyApplied: $changed);
        }

        if ($order->order_status === OrderStatus::Expired || $order->order_status === OrderStatus::Cancelled) {
            return $this->markLatePaymentPaid($payment, $order);
        }

        if ($payment->status === PaymentStatus::Paid && in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true) && $this->inventory->hasSaleProofForOrder($order)) {
            $fresh = $order->fresh(['payments']);

            return new OrderLifecycleResult(
                order: $fresh,
                payment: $fresh->payments->firstWhere('id', $payment->id),
                newlyApplied: false,
                receiptEligible: ! $this->uniqueEmailReviewOpen($order) && ! $this->supplierFulfillment()->hasPending($order),
                salesProofEligible: ! $this->uniqueEmailReviewOpen($order) && ! $this->supplierFulfillment()->hasPending($order),
            );
        }

        if ($payment->status !== PaymentStatus::Pending || $order->order_status !== OrderStatus::PendingPayment) {
            throw new InvalidOrderTransition('Payment cannot be marked paid from current state.');
        }

        $this->inventory->recordOrderSales($order);
        $this->supplierFulfillment()->paid($order);

        $manualUnlimitedHold = $order->orderItems()->where('manual_unlimited', true)->where('deferred_local_quantity', '>', 0)->exists();
        $deferredHold = $order->orderItems()->where('deferred_local_quantity', '>', 0)->exists();
        $mixedLocalHold = ! $deferredHold && $order->orderItems()->where('manual_unlimited', true)->exists()
            && $this->supplierFulfillment()->hasMissingLocalCredentials($order);
        $manualStockHold = $order->orderItems()->where('manual_stock', true)->exists();
        $credentialHold = $manualStockHold || $deferredHold || $mixedLocalHold;

        $payment->update(['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $order->update([
            'payment_status' => PaymentStatus::Paid,
            'order_status' => $this->supplierFulfillment()->hasPending($order)
                || $credentialHold
                    ? OrderStatus::Processing : $this->paidOrderStatus($payment, $order),
        ]);
        if ($credentialHold || $this->needsLocalCredentialReview($order)) {
            $reason = match (true) {
                $manualUnlimitedHold => ManualFulfillmentReview::REASON_MANUAL_UNLIMITED,
                $manualStockHold => ManualFulfillmentReview::REASON_MANUAL_STOCK,
                $deferredHold => ManualFulfillmentReview::REASON_UNIQUE_EMAIL_UNAVAILABLE,
                $mixedLocalHold => ManualFulfillmentReview::REASON_MIXED_LOCAL_CREDENTIALS_MISSING,
                default => ManualFulfillmentReview::REASON_LOCAL_CREDENTIALS_MISSING,
            };
            $review = ManualFulfillmentReview::query()->firstOrCreate(
                ['payment_id' => $payment->id],
                [
                    'order_id' => $order->id,
                    'amount' => $payment->provider_total_payment ?? $payment->amount,
                    'currency' => $payment->currency,
                    'reason' => $reason,
                    'state' => ManualFulfillmentReview::STATE_PENDING,
                    'provider_reference' => $payment->provider_reference ?: $payment->merchant_ref,
                ],
            );
            if ($manualStockHold && $review->state === ManualFulfillmentReview::STATE_PENDING
                && in_array($review->reason, [
                    ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                    ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                    ManualFulfillmentReview::REASON_BSC_MISMATCH,
                    ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                ], true)) {
                $review->update(['reason' => $reason]);
            }
            $this->dispatchManualReviewNotice($review);
        }
        $this->recordGuestNotification($order, GuestOrderNotificationEvent::PaymentConfirmed);
        if ($order->order_status === OrderStatus::Completed) {
            $this->recordGuestNotification($order, GuestOrderNotificationEvent::FulfillmentCompleted);
        }

        $salesProofEnabled = ! $credentialHold && ! $this->supplierFulfillment()->hasPending($order)
            && ($order->api_order_claim_id === null || app(SalesProofEligibility::class)->rejectionReason($order) === null)
            && (bool) StoreChannelSetting::current()->sales_proof_enabled;

        if ($salesProofEnabled) {
            $salesProofPost = SalesProofPost::query()->firstOrCreate(
                ['order_id' => $order->id],
                ['status' => SalesProofPost::STATUS_PENDING],
            );

            $outboundEffects = $this->outboundEffects ?? app(TelegramOutboundEffectService::class);
            $effect = $outboundEffects->recordSalesProofPost($order, $salesProofPost);
            if ($effect !== null) {
                ($this->outboundDispatcher ?? app(TelegramOutboundEffectDispatcher::class))->dispatch($effect);
            }
        }

        $this->recordAndDispatchAdminOrderPaid($order);

        $paid = $order->fresh(['payments']);
        $receiptEligible = (! $credentialHold || TelegramLinkPackageDelivery::awaitingAccess($paid))
            && ! $this->supplierFulfillment()->hasPending($paid);
        if ($receiptEligible) {
            $this->dispatchReceiptMaterialization($paid);
        }
        $this->credentialMails()->record($paid);

        return new OrderLifecycleResult(
            order: $paid,
            payment: $paid->payments->firstWhere('id', $payment->id),
            newlyApplied: true,
            receiptEligible: $receiptEligible && in_array($paid->order_status, [OrderStatus::Processing, OrderStatus::Completed], true),
            salesProofEligible: $salesProofEnabled,
        );
    }

    private function uniqueEmailReviewOpen(Order $order): bool
    {
        return ManualFulfillmentReview::query()->where('order_id', $order->id)
            ->whereIn('reason', ManualFulfillmentReview::DEFERRED_CREDENTIAL_REASONS)->open()->exists();
    }

    private function needsLocalCredentialReview(Order $order): bool
    {
        return ! SupplierFulfillment::query()->where('order_id', $order->id)->exists()
            && $order->orderItems()->sum('quantity') > 0
            && ! ProductStockItem::query()
                ->whereIn('order_item_id', $order->orderItems()->select('id'))
                ->whereNull('supplier_purchase_id')
                ->exists();
    }

    private function dispatchManualReviewNotice(ManualFulfillmentReview $review): void
    {
        $effect = ($this->outboundEffects ?? app(TelegramOutboundEffectService::class))
            ->recordAdminOrderReviewNotification($review);
        if ($effect !== null) {
            ($this->outboundDispatcher ?? app(TelegramOutboundEffectDispatcher::class))->dispatch($effect);
        }
    }

    private function paidOrderStatus(Payment $payment, Order $order): OrderStatus
    {
        return strtolower((string) $payment->provider) === 'pakasir'
            || (strtolower((string) $payment->provider) !== 'manual'
                && ! ManualFulfillmentReview::query()->where('order_id', $order->id)->open()->exists()
                && app(LocalCredentialCompletion::class)->isComplete($order))
            ? OrderStatus::Completed
            : OrderStatus::Processing;
    }

    private function markLatePaymentPaid(Payment $payment, Order $order): OrderLifecycleResult
    {
        if ($payment->status === PaymentStatus::Refunded) {
            if ($order->payment_status !== PaymentStatus::Refunded) {
                $order->update(['payment_status' => PaymentStatus::Refunded]);
            }

            $fresh = $order->fresh(['payments']);

            return new OrderLifecycleResult(
                order: $fresh,
                payment: $fresh->payments->firstWhere('id', $payment->id),
                newlyApplied: false,
            );
        }

        if (! in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::Expired, PaymentStatus::Failed], true)) {
            throw new InvalidOrderTransition('Late payment cannot be marked paid from current payment state.');
        }

        $changed = false;
        if ($payment->status !== PaymentStatus::Paid) {
            $payment->update(['status' => PaymentStatus::Paid, 'paid_at' => $payment->paid_at ?? now()]);
            $changed = true;
        }

        if ($order->payment_status !== PaymentStatus::Paid) {
            $order->update(['payment_status' => PaymentStatus::Paid]);
            $changed = true;
        }

        $review = ManualFulfillmentReview::query()->firstOrCreate(
            ['payment_id' => $payment->id],
            [
                'order_id' => $order->id,
                'amount' => $payment->provider_total_payment ?? $payment->amount,
                'currency' => $payment->currency,
                'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
                'state' => ManualFulfillmentReview::STATE_PENDING,
                'provider_reference' => $payment->provider_reference ?: $payment->merchant_ref,
            ],
        );
        if ($payment->isTelegramStars() || $this->needsLocalCredentialReview($order)
            || $order->orderItems()->where(fn ($items) => $items->where('manual_unlimited', true)->orWhere('manual_stock', true))->exists()) {
            $this->dispatchManualReviewNotice($review);
        }

        if ($changed) {
            $this->dispatchAdminPendingNotificationDelete($order);
            $this->recordGuestNotification($order, GuestOrderNotificationEvent::PaymentConfirmed);
        }

        $latePaid = $order->fresh(['payments']);

        return new OrderLifecycleResult(
            order: $latePaid,
            payment: $latePaid->payments->firstWhere('id', $payment->id),
            newlyApplied: $changed,
        );
    }

    private function applyReleaseTransition(Order $order, Collection $payments, OrderStatus $orderStatus, PaymentStatus $paymentStatus, bool $mustBeDue): OrderLifecycleResult
    {
        if ($order->order_status === $orderStatus) {
            $fresh = $order->fresh(['payments']);

            return new OrderLifecycleResult(
                order: $fresh,
                payment: $fresh->payments->first(),
                newlyApplied: false,
            );
        }

        if ($order->order_status !== OrderStatus::PendingPayment) {
            throw new InvalidOrderTransition('Only pending-payment orders can be released.');
        }

        if ($mustBeDue && $order->expires_at && $order->expires_at->isFuture()) {
            return new OrderLifecycleResult(
                order: null,
                payment: $payments->first(),
                newlyApplied: false,
            );
        }

        if ($mustBeDue && $this->hasPendingManualPaymentProof($payments)) {
            return new OrderLifecycleResult(
                order: null,
                payment: $payments->first(),
                newlyApplied: false,
            );
        }

        if ($mustBeDue && $payments->contains(fn (Payment $payment): bool => $payment->provider === 'manual'
            && $payment->method === 'BINANCE_PAY_ID'
            && $payment->binance_auto_verification_enabled
            && $payment->status === PaymentStatus::Pending
            && $payment->binance_verification_grace_until?->isFuture())) {
            return new OrderLifecycleResult(
                order: null,
                payment: $payments->first(),
                newlyApplied: false,
            );
        }

        if ($mustBeDue && $payments->contains(fn (Payment $payment): bool => $this->bscConfirmationGrace()->isActive($payment, $order))) {
            return new OrderLifecycleResult(
                order: null,
                payment: $payments->first(),
                newlyApplied: false,
            );
        }

        if ($payments->contains(TelegramStarsPreCheckout::graceIsActive(...))) {
            if ($orderStatus === OrderStatus::Cancelled) {
                throw new TelegramStarsPaymentVerifying;
            }

            return new OrderLifecycleResult(order: null, payment: $payments->first(), newlyApplied: false);
        }

        $this->inventory->releaseOrderReservations($order);
        $this->supplierFulfillment()->release($order);
        $this->credentials()->release($order);

        foreach ($payments->where('status', PaymentStatus::Pending) as $payment) {
            $payment->update(['status' => $paymentStatus]);
            if ($payment->method === 'USDT_BEP20') {
                $payment->bscDetail()->update([
                    'verification_status' => $orderStatus === OrderStatus::Expired
                        ? 'expired'
                        : 'manual_review',
                    'last_verified_at' => now(),
                ]);
            }
            $this->providerCancellationAttempts()->schedule($payment);
        }
        $isStars = $payments->contains(fn (Payment $payment): bool => $payment->isTelegramStars());
        $order->update([
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            ...($orderStatus === OrderStatus::Cancelled && ! $isStars ? ['checkout_key' => null] : []),
        ]);
        // Preparation-only targets never had a customer invoice or an admin message.
        if (! $isStars) {
            if ($orderStatus === OrderStatus::Expired) {
                $this->recordGuestNotification($order, GuestOrderNotificationEvent::OrderExpired);
            } elseif ($orderStatus === OrderStatus::Cancelled) {
                $this->recordGuestNotification($order, GuestOrderNotificationEvent::OrderCancelled);
            }
            $this->dispatchAdminPendingNotificationDelete($order);
            if ($orderStatus === OrderStatus::Cancelled) {
                DeleteBuyerCheckoutMessages::dispatch((string) $order->id, now()->toISOString())
                    ->onQueue('notifications')
                    ->afterCommit();
            }
            if ($orderStatus === OrderStatus::Expired && $paymentStatus === PaymentStatus::Expired) {
                $this->recordAndDispatchAdminOrderExpired($order);
            }
        }

        $released = $order->fresh(['payments']);

        return new OrderLifecycleResult(
            order: $released,
            payment: $released->payments->first(),
            newlyApplied: true,
        );
    }

    private function hasPendingManualPaymentProof(Collection $payments): bool
    {
        return $payments->contains(fn (Payment $payment): bool => $payment->provider === 'manual'
            && $payment->method === 'QR_MANUAL'
            && $payment->status === PaymentStatus::Pending
            && $payment->payment_proof_submitted_at !== null);
    }

    private function canTransitionManualOrder(Order $order, ?Payment $payment): bool
    {
        return $order->order_status === OrderStatus::PendingPayment
            && $order->payment_status === PaymentStatus::Pending
            && $payment?->provider === 'manual'
            && $payment->status === PaymentStatus::Pending;
    }

    private function lockStoreBalanceAccount(Payment $payment): ?int
    {
        if (! in_array($payment->provider, [PaymentProvider::STORE_BALANCE, PaymentProvider::USDT_BALANCE], true)) {
            return null;
        }

        $order = Order::query()
            ->select(['id', 'customer_id'])
            ->find($payment->order_id);
        $customerId = $order?->customer_id;
        if ($customerId === null) {
            throw new InvalidOrderTransition('Store Balance refund customer is missing.');
        }

        $customer = Customer::query()->find($customerId);
        if ($customer === null) {
            throw new InvalidOrderTransition('Store Balance refund customer is missing.');
        }

        if ($payment->provider === PaymentProvider::USDT_BALANCE) {
            app(CustomerUsdtBalanceLedger::class)->lockForTransaction($customer);
        } else {
            $this->storeBalanceLedger()->lockForTransaction($customer);
        }

        return (int) $customer->getKey();
    }

    private function refundStoreBalance(Order $order, Payment $payment, ?int $lockedCustomerId): void
    {
        if (strtolower(trim((string) $payment->provider)) !== PaymentProvider::STORE_BALANCE) {
            return;
        }

        $paymentStatus = $payment->status;
        $orderPaymentStatus = $order->payment_status;
        $alreadyRefunded = $paymentStatus === PaymentStatus::Refunded
            && $orderPaymentStatus === PaymentStatus::Refunded
            && in_array($order->order_status, [OrderStatus::Cancelled, OrderStatus::Completed], true);
        $isPaid = $paymentStatus === PaymentStatus::Paid
            && $orderPaymentStatus === PaymentStatus::Paid
            && in_array($order->order_status, [OrderStatus::Processing, OrderStatus::Completed], true);

        if ($lockedCustomerId === null
            || (int) $order->customer_id !== $lockedCustomerId
            || strtoupper(trim((string) $payment->method)) !== 'STORE_BALANCE'
            || strtoupper(trim((string) $payment->currency)) !== 'IDR'
            || strtoupper(trim((string) $order->currency)) !== 'IDR'
            || (! $alreadyRefunded && ! $isPaid)
            || (int) $payment->amount !== (int) $order->total_amount
            || (int) $payment->amount <= 0) {
            throw new InvalidOrderTransition('Store Balance refund does not match the original IDR Order debit.');
        }

        $customer = Customer::query()->find($order->customer_id);
        if ($customer === null) {
            throw new InvalidOrderTransition('Store Balance refund customer is missing.');
        }

        $this->storeBalanceLedger()->refund(
            customer: $customer,
            amount: (int) $payment->amount,
            sourceType: 'order',
            sourceId: (string) $order->getKey(),
            idempotencyKey: 'order:'.$order->getKey().':refund',
        );
    }

    private function storeBalanceLedger(): StoreBalanceLedger
    {
        return $this->storeBalance ?? app(StoreBalanceLedger::class);
    }

    private function releaseRefundedOrderResources(Order $order): void
    {
        $this->supplierFulfillment()->release($order);
        if (! $this->inventory->hasSaleProofForOrder($order)) {
            $this->inventory->releaseOrderReservations($order);
            $this->credentials()->release($order);

            return;
        }

        $this->credentials()->retire($order);
    }

    private function supplierFulfillment(): SupplierFulfillmentService
    {
        return app(SupplierFulfillmentService::class);
    }

    private function credentials(): ProductCredentialAllocator
    {
        return $this->credentials ?? app(ProductCredentialAllocator::class);
    }

    private function providerCancellationAttempts(): ProviderCancellationAttempts
    {
        return $this->providerCancellationAttempts ?? app(ProviderCancellationAttempts::class);
    }

    private function bscConfirmationGrace(): BscConfirmationGrace
    {
        return $this->bscConfirmationGrace ?? app(BscConfirmationGrace::class);
    }

    private function recordGuestNotification(Order $order, GuestOrderNotificationEvent $eventType): void
    {
        ($this->guestOrderNotifications ?? app(GuestOrderNotificationService::class))->record($order, $eventType);
    }

    private function credentialMails(): OrderCredentialMailService
    {
        return $this->credentialMails ?? app(OrderCredentialMailService::class);
    }

    private function dispatchAdminPendingNotificationDelete(Order $order): void
    {
        DeleteAdminPendingOrderNotification::dispatch($order->id, now()->toISOString())->onQueue('notifications')->afterCommit();
    }

    private function dispatchAdminExpiredNotification(Order $order): void
    {
        SendAdminOrderExpiredNotification::dispatch($order->id, now()->toISOString())->onQueue('notifications')->afterCommit();
    }

    private function recordAndDispatchAdminOrderPaid(Order $order): void
    {
        $outboundEffects = $this->outboundEffects ?? app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordAdminOrderPaidNotification($order);

        if ($effect !== null) {
            ($this->outboundDispatcher ?? app(TelegramOutboundEffectDispatcher::class))->dispatch($effect);

            return;
        }

        if (! $outboundEffects->hasConfiguredAdminTarget()) {
            SendAdminOrderPaidNotification::dispatch($order->id, now()->toISOString())->onQueue('notifications')->afterCommit();
        }
    }

    private function recordAndDispatchAdminOrderExpired(Order $order): void
    {
        $outboundEffects = $this->outboundEffects ?? app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordAdminOrderExpiredNotification($order);

        if ($effect !== null) {
            ($this->outboundDispatcher ?? app(TelegramOutboundEffectDispatcher::class))->dispatch($effect);

            return;
        }

        if (! $outboundEffects->hasConfiguredAdminTarget()) {
            $this->dispatchAdminExpiredNotification($order);
        }
    }

    private function dispatchReceiptMaterialization(Order $order): void
    {
        DB::afterCommit(function () use ($order): void {
            $committedAt = now()->toISOString();

            if (DogfoodTiming::enabled()) {
                DogfoodTiming::log('dogfood.telegram.paid_committed', [
                    'order_correlation_id' => DogfoodTiming::correlation($order->getKey()),
                    'customer_correlation_id' => DogfoodTiming::correlation($order->customer?->telegram_id ?: $order->customer_id),
                    'paid_committed_at' => $committedAt,
                    'enqueue_stage' => SendTelegramReceipt::ENQUEUE_FIRST,
                    'enqueue_reason' => SendTelegramReceipt::REASON_PAID_COMMIT,
                ]);
            }
            $jobEnqueuedAt = now()->toISOString();

            try {
                SendTelegramReceipt::dispatch(
                    (string) $order->getKey(),
                    false,
                    $jobEnqueuedAt,
                    null,
                    SendTelegramReceipt::ENQUEUE_FIRST,
                    SendTelegramReceipt::REASON_PAID_COMMIT,
                )->onQueue(TelegramOutboundEffectService::RECEIPT_QUEUE);
            } catch (Throwable $exception) {
                Log::warning('telegram.receipt_handoff_dispatch_failed', [
                    'order_id' => (string) $order->getKey(),
                    'stage' => 'order_lifecycle_after_commit',
                    'status' => 'failed',
                    'error_code' => 'receipt_dispatch_failed',
                    'exception' => $exception::class,
                ]);

                throw $exception;
            }
        });
    }
}
