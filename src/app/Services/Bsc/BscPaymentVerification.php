<?php

namespace App\Services\Bsc;

use App\Enums\ExternalMoneyReceiptClaimOutcome;
use App\Enums\ExternalMoneyReceiptTargetType;
use App\Enums\OrderStatus;
use App\Enums\PaymentEventType;
use App\Enums\PaymentStatus;
use App\Models\BscPaymentTransferEvidence;
use App\Models\ExternalMoneyReceiptParentClaim;
use App\Models\ExternalMoneyReceiptReservation;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Services\MoneyReceipts\ExternalMoneyReceiptReservations;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;
use App\Services\OrderLifecycle;
use App\Services\OrderLifecycleResult;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BscPaymentVerification
{
    private const LOOKUP_LEASE_SECONDS = 600;

    private const SCAN_BUDGET_SECONDS = 80;

    public function __construct(
        private readonly BscVerificationRpcClientInterface $rpc,
        private readonly BscTokenTransferReader $reader,
        private readonly OrderLifecycle $orders,
        private readonly BscVerificationQueue $queue,
        private readonly BscConfirmationGrace $confirmationGrace,
        private readonly ExternalMoneyReceiptWriter $receipts,
    ) {}

    public function enabled(): bool
    {
        return (array) config('services.bsc.rpc_urls', []) !== []
            && (int) config('services.bsc.chain_id', 56) === 56
            && strtolower(trim((string) config('services.bsc.usdt_contract'))) === BscReadiness::APPROVED_USDT_CONTRACT;
    }

    public function status(Payment $payment): BscVerificationStatus
    {
        $payment->loadMissing('order');
        $detail = $payment->bscDetail()->first();
        $status = (string) ($detail?->verification_status ?? PaymentBscDetail::STATUS_AWAITING_TRANSFER);
        $outcome = $payment->status === PaymentStatus::Paid
            ? (in_array($payment->order?->order_status, [OrderStatus::Expired, OrderStatus::Cancelled], true)
                ? BscVerificationOutcome::ManualReview
                : BscVerificationOutcome::Confirmed)
            : (BscVerificationOutcome::tryFrom($status) ?? BscVerificationOutcome::NotConfigured);

        return new BscVerificationStatus(
            outcome: $outcome,
            status: $status,
            transactionHash: $detail?->current_tx_hash,
            confirmations: $detail?->current_confirmations,
            attempts: (int) ($detail?->tx_attempts ?? 0),
            version: (int) ($detail?->tx_submission_version ?? 0),
            requiredConfirmations: $this->minimumConfirmations($detail),
            verificationMode: (string) ($detail?->verification_mode
                ?? PaymentBscDetail::VERIFICATION_MODE_TRANSACTION_HASH),
        );
    }

    /**
     * Queue verification for interactive status refreshes. The
     * caller receives only persisted state; authoritative RPC reads remain in
     * VerifyBscPayment on the shared verification queue.
     */
    public function queueForStatusRefresh(Payment $payment): bool
    {
        $payment->load(['bscDetail', 'order']);
        $detail = $payment->bscDetail;
        if ($payment->status !== PaymentStatus::Pending
            || $payment->order?->order_status !== OrderStatus::PendingPayment
            || $payment->provider !== 'manual'
            || $payment->method !== 'USDT_BEP20'
            || $detail === null) {
            return false;
        }

        if (! $detail->submitted_tx_pending && ! in_array($detail->verification_status, [
            PaymentBscDetail::STATUS_AWAITING_TRANSFER,
            PaymentBscDetail::STATUS_TX_SUBMITTED,
            PaymentBscDetail::STATUS_CONFIRMING,
            PaymentBscDetail::STATUS_NOT_FOUND,
            PaymentBscDetail::STATUS_PROVIDER_ERROR,
        ], true)) {
            return false;
        }

        $cooldown = $detail->verification_status === PaymentBscDetail::STATUS_PROVIDER_ERROR ? 5 : 1;
        if ($detail->last_verified_at?->gt(now()->subMinutes($cooldown))) {
            return false;
        }

        if ($this->isAmountUnique($detail)) {
            $this->queue->dispatch($payment, (int) $detail->tx_submission_version);
        } else {
            if (! filled($detail->current_tx_hash)) {
                return false;
            }
            $this->queue->dispatchForHash($payment);
        }

        return true;
    }

    /**
     * Persist a customer-submitted hash and enqueue verification. This method
     * deliberately performs no RPC call; the queue job is the only transport
     * boundary for authoritative chain reads.
     */
    public function submitTransactionHash(string $orderId, string $candidate): BscVerificationSubmissionResult
    {
        $normalized = BscTransactionInput::normalize($candidate);
        if ($normalized === null) {
            return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::Invalid);
        }

        $result = DB::transaction(function () use ($orderId, $normalized): BscVerificationSubmissionResult {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $payment = $order->payments()
                ->where('provider', 'manual')
                ->where('method', 'USDT_BEP20')
                ->whereHas('bscDetail')
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::NotConfigured);
            }

            $detail = PaymentBscDetail::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $detail) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::NotConfigured);
            }
            if ($payment->status === PaymentStatus::Paid) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::AlreadyPaid, $payment->fresh());
            }

            if ($payment->status !== PaymentStatus::Pending || $order->order_status !== OrderStatus::PendingPayment) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::OrderNotPending, $payment->fresh());
            }

            $deadline = $this->deadline($payment, $order);
            if ($deadline === null) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::Expired, $payment->fresh());
            }

            $graceUntil = $detail->verification_grace_until;
            $activeGrace = $this->confirmationGrace->isActive($payment, $order);
            if ($graceUntil !== null && $graceUntil->isPast()) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::GraceExpired, $payment->fresh());
            }

            if ($deadline->isPast() && ! $activeGrace) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::Expired, $payment->fresh());
            }

            if ($this->isAmountUnique($detail) && $order->manualFulfillmentReviews()->where('payment_id', $payment->id)
                ->where('state', '!=', ManualFulfillmentReview::STATE_PENDING)->exists()) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::OrderNotPending, $payment->fresh());
            }

            $amountUnique = $this->isAmountUnique($detail);
            $lastSubmittedHash = $amountUnique ? $detail->submitted_tx_hash : $detail->current_tx_hash;
            $sameHash = BscTransactionHash::normalize((string) $lastSubmittedHash) === $normalized;
            if ($sameHash && (int) $detail->tx_submission_version > 0) {
                return BscVerificationSubmissionResult::of(
                    BscVerificationSubmissionOutcome::Accepted,
                    $payment->fresh(),
                    (int) $detail->tx_submission_version,
                    false,
                );
            }

            $existingEvidence = BscPaymentTransferEvidence::query()
                ->where('tx_hash', $normalized)
                ->lockForUpdate()
                ->first();
            if ($existingEvidence !== null && (string) $existingEvidence->payment_id !== (string) $payment->id) {
                if ($amountUnique) {
                    // A pasted historical hash must not put this invoice on hold.
                    return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::TransactionAlreadyUsed, $payment->fresh());
                }

                $detail->update([
                    'verification_status' => PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
                    'last_verified_at' => now(),
                    'current_tx_hash' => $normalized,
                    'evidence_payload' => [
                        'reason' => 'transaction_already_used',
                        'tx_hash' => $normalized,
                    ],
                ]);
                $this->ensureManualFulfillmentReview(
                    payment: $payment,
                    reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                    providerReference: $normalized,
                );

                return BscVerificationSubmissionResult::of(
                    BscVerificationSubmissionOutcome::TransactionAlreadyUsed,
                    $payment->fresh(),
                );
            }

            if ($this->transactionClaimedByAnotherTarget($payment, $detail, $normalized)) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::TransactionAlreadyUsed, $payment->fresh());
            }

            $attemptLimit = ManualPaymentSetting::current()?->bscHashAttemptLimit()
                ?? ManualPaymentSetting::DEFAULT_BSC_HASH_ATTEMPT_LIMIT;
            if ((int) $detail->tx_attempts >= $attemptLimit) {
                return BscVerificationSubmissionResult::of(BscVerificationSubmissionOutcome::Limit, $payment->fresh());
            }

            $version = (int) $detail->tx_submission_version + 1;
            $detail->update([
                ...($amountUnique
                    ? ['submitted_tx_hash' => $normalized, 'submitted_tx_pending' => true]
                    : ['current_tx_hash' => $normalized, 'verification_status' => PaymentBscDetail::STATUS_TX_SUBMITTED]),
                'tx_submission_version' => $version,
                'tx_attempts' => (int) $detail->tx_attempts + 1,
                'last_verified_at' => null,
            ]);

            return BscVerificationSubmissionResult::of(
                BscVerificationSubmissionOutcome::Accepted,
                $payment->fresh(),
                $version,
                true,
            );
        }, 5);

        if (! $result->accepted() || ! $result->dispatchRequired || $result->payment === null) {
            return $result;
        }

        try {
            $this->queue->dispatch($result->payment, $result->version);
        } catch (Throwable $exception) {
            report($exception);
            $this->recordQueueFailure($result->payment, $result->version);

            return BscVerificationSubmissionResult::of(
                BscVerificationSubmissionOutcome::Accepted,
                $result->payment->fresh(),
                $result->version,
                true,
                true,
            );
        }

        return $result;
    }

    public function submitTxHash(string $orderId, string $candidate): BscVerificationSubmissionResult
    {
        return $this->submitTransactionHash($orderId, $candidate);
    }

    public function verify(Payment|string $payment, ?string $submittedHash = null, ?int $submissionVersion = null): BscVerificationResult
    {
        $paymentId = $payment instanceof Payment ? $payment->getKey() : $payment;

        return $this->withLookupLease($paymentId, fn () => $this->verifyUnderLease($payment, $submittedHash, $submissionVersion))
            ?? BscVerificationResult::of(BscVerificationOutcome::VerificationInProgress);
    }

    public function expirePendingOrder(Payment $payment): ?OrderLifecycleResult
    {
        return $this->withLookupLease($payment->id, function () use ($payment): ?OrderLifecycleResult {
            $fresh = Payment::query()->with(['order', 'bscDetail'])->findOrFail($payment->id);
            $version = (int) $fresh->bscDetail?->tx_submission_version;
            $verification = $this->verifyUnderLease($fresh, null, null);
            if (in_array($verification->outcome, [
                BscVerificationOutcome::ProviderError,
                BscVerificationOutcome::NotConfigured,
                BscVerificationOutcome::StaleSubmission,
            ], true)) {
                return null;
            }

            return DB::transaction(function () use ($fresh, $version): ?OrderLifecycleResult {
                $order = Order::query()->whereKey($fresh->order_id)->lockForUpdate()->firstOrFail();
                if ($order->order_status !== OrderStatus::PendingPayment
                    || ! $this->submissionIsCurrent($fresh->id, $version)) {
                    return null;
                }

                return $this->orders->applyPendingExpiry($order);
            }, 5);
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T|null
     */
    private function withLookupLease(string $paymentId, Closure $action): mixed
    {
        $lock = Cache::lock('bsc:payment:verify:'.$paymentId, self::LOOKUP_LEASE_SECONDS);
        if (! $lock->get()) {
            return null;
        }

        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    private function verifyUnderLease(Payment|string $payment, ?string $submittedHash, ?int $submissionVersion): BscVerificationResult
    {
        $submissionVersionBound = $submissionVersion !== null;
        $payment = is_string($payment)
            ? Payment::query()->findOrFail($payment)
            : $payment;
        $payment->loadMissing(['order', 'bscDetail']);

        $detail = $payment->bscDetail;
        $submissionVersion ??= (int) ($detail?->tx_submission_version ?? 0);
        $lateHash = $submittedHash !== null
            ? BscTransactionHash::normalize($submittedHash)
            : BscTransactionHash::normalize((string) $detail?->current_tx_hash);
        if ($detail !== null && ! $this->submissionIsCurrent($detail->payment_id, $submissionVersion)) {
            return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
        }
        $terminalOrder = in_array($payment->order?->order_status, [OrderStatus::Expired, OrderStatus::Cancelled], true);
        $reviewableLatePayment = in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Expired, PaymentStatus::Failed], true);
        // A terminal Order never starts an amount-unique history scan. Only an explicit TX hash can take the manual-review path.
        if ($payment->provider === 'manual'
            && $payment->method === 'USDT_BEP20'
            && $terminalOrder
            && $reviewableLatePayment
            && $detail !== null
            && $lateHash !== null) {
            $result = $this->verifyLateCandidate($payment, $detail, $lateHash, $submissionVersion);

            return $this->staleIfSubmissionChanged($detail, $submissionVersion, $result);
        }

        $guard = $this->guard($payment);
        if ($guard !== null) {
            return $guard;
        }

        if (! $detail) {
            return BscVerificationResult::of(BscVerificationOutcome::NotConfigured, retryable: false);
        }

        $configuredContract = strtolower(trim((string) config('services.bsc.usdt_contract')));
        $configuredChainId = (int) config('services.bsc.chain_id', 56);
        if ($configuredChainId !== 56
            || $configuredContract !== BscReadiness::APPROVED_USDT_CONTRACT
            || (int) $detail->chain_id !== 56
            || strtolower((string) $detail->token_contract) !== $configuredContract
            || (int) $detail->token_decimals < 6) {
            $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_PROVIDER_ERROR, $submissionVersion, null, [
                'reason' => 'configured_bsc_contract_or_chain_is_invalid',
            ]);

            return $this->staleIfSubmissionChanged(
                $detail,
                $submissionVersion,
                BscVerificationResult::of(BscVerificationOutcome::NotConfigured, retryable: false),
            );
        }

        $hash = $submittedHash !== null
            ? BscTransactionHash::normalize($submittedHash)
            : BscTransactionHash::normalize((string) $detail->current_tx_hash);
        if ($submittedHash !== null && $hash === null) {
            return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
        }
        if ($submissionVersionBound
            && ((int) $detail->tx_submission_version !== $submissionVersion
                || (! $this->isAmountUnique($detail)
                    && ($hash === null || $detail->current_tx_hash !== $hash)))) {
            return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
        }

        if ($hash === null && ! $this->isAmountUnique($detail)) {
            if ($this->automaticWindowClosed($payment, $detail)) {
                $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_EXPIRED, $submissionVersion, null, [
                    'reason' => 'payment_window_closed',
                ]);

                return $this->staleIfSubmissionChanged(
                    $detail,
                    $submissionVersion,
                    BscVerificationResult::of(BscVerificationOutcome::Expired, retryable: false),
                );
            }

            return $this->staleIfSubmissionChanged(
                $detail,
                $submissionVersion,
                BscVerificationResult::of(BscVerificationOutcome::AwaitingTransfer, retryable: true),
            );
        }

        $hint = $this->isAmountUnique($detail) && $detail->submitted_tx_pending
            ? BscTransactionHash::normalize((string) $detail->submitted_tx_hash)
            : null;
        $reviewHeld = in_array($detail->verification_status, [
            PaymentBscDetail::STATUS_MANUAL_REVIEW,
            PaymentBscDetail::STATUS_MISMATCH,
            PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
        ], true);
        if ($hint === null && $reviewHeld && $this->isAmountUnique($detail)) {
            return BscVerificationResult::of(BscVerificationOutcome::from($detail->verification_status), retryable: false);
        }

        try {
            $chainId = $this->rpc->chainId();
            if ($chainId !== 56 || $chainId !== (int) $detail->chain_id) {
                if ($hint !== null) {
                    throw new BscRpcException('BSC RPC returned the wrong chain for the submitted transaction.');
                }
                $result = $this->mismatch($payment, $detail, $submissionVersion, $hash, null, 'wrong_chain');

                return $this->staleIfSubmissionChanged($detail, $submissionVersion, $result);
            }

            if ($hint !== null) {
                $receipt = $this->rpc->transactionReceipt($hint);
                if ($receipt !== null) {
                    $result = $this->verifyCheckoutHashHint($payment, $detail, $hint, $receipt, $submissionVersion);
                    if ($result?->outcome !== BscVerificationOutcome::Confirming) {
                        $this->updateHintLookup($detail, $submissionVersion, ['submitted_tx_pending' => false]);
                    }
                    if ($result !== null && $result->outcome !== BscVerificationOutcome::TransactionAlreadyUsed) {
                        return $this->staleIfSubmissionChanged($detail, $submissionVersion, $result);
                    }
                }
                if ($reviewHeld) {
                    $this->updateHintLookup($detail, $submissionVersion, ['last_verified_at' => now()]);

                    return $this->staleIfSubmissionChanged(
                        $detail,
                        $submissionVersion,
                        BscVerificationResult::of(BscVerificationOutcome::from($detail->verification_status)),
                    );
                }
            }

            if ($hash === null) {
                $inspection = $this->scanAmountUniqueTransfers($payment, $detail);
                if ($inspection->exactTransfers === []) {
                    if ($this->automaticWindowClosed($payment, $detail)) {
                        $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_EXPIRED, $submissionVersion, null, [
                            'reason' => 'payment_window_closed',
                        ]);

                        return $this->staleIfSubmissionChanged(
                            $detail,
                            $submissionVersion,
                            BscVerificationResult::of(BscVerificationOutcome::Expired, retryable: false),
                        );
                    }

                    $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_NOT_FOUND, $submissionVersion, null, [
                        'reason' => 'amount_unique_transfer_not_found',
                    ]);

                    return $this->staleIfSubmissionChanged(
                        $detail,
                        $submissionVersion,
                        BscVerificationResult::of(BscVerificationOutcome::NotFound, retryable: true),
                    );
                }
                if (count($inspection->exactTransfers) !== 1) {
                    $result = $this->ambiguousAmountUniqueTransfer(
                        $payment,
                        $detail,
                        $submissionVersion,
                        $inspection,
                    );

                    return $this->staleIfSubmissionChanged($detail, $submissionVersion, $result);
                }

                $hash = $inspection->exactTransfers[0]->txHash;
            }

            if ($hash === null) {
                return BscVerificationResult::of(BscVerificationOutcome::AwaitingTransfer, retryable: true);
            }

            $result = $this->verifySubmittedHash($payment, $detail, $hash, $submissionVersion);

            return $this->staleIfSubmissionChanged($detail, $submissionVersion, $result);
        } catch (BscRpcException $exception) {
            report($exception);
            $this->recordVerificationError($payment, $detail, $submissionVersion, $hash, 'rpc_error', $hint !== null && $reviewHeld);

            return $this->staleIfSubmissionChanged(
                $detail,
                $submissionVersion,
                BscVerificationResult::of(BscVerificationOutcome::ProviderError, retryable: $exception->retryable),
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->recordVerificationError($payment, $detail, $submissionVersion, $hash, 'unexpected_verification_error', $hint !== null && $reviewHeld);

            return $this->staleIfSubmissionChanged(
                $detail,
                $submissionVersion,
                BscVerificationResult::of(BscVerificationOutcome::ProviderError, retryable: false),
            );
        }
    }

    private function recordVerificationError(
        Payment $payment,
        PaymentBscDetail $detail,
        int $version,
        ?string $hash,
        string $reason,
        bool $preserveReview,
    ): void {
        if ($preserveReview) {
            $this->updateHintLookup($detail, $version, ['last_verified_at' => now()]);

            return;
        }

        $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_PROVIDER_ERROR, $version, $hash, ['reason' => $reason]);
    }

    private function updateHintLookup(PaymentBscDetail $detail, int $version, array $updates): void
    {
        PaymentBscDetail::query()->whereKey($detail->payment_id)
            ->where('tx_submission_version', $version)
            ->update($updates);
    }

    private function verifyCheckoutHashHint(
        Payment $payment,
        PaymentBscDetail $detail,
        string $hash,
        array $receipt,
        int $submissionVersion,
    ): ?BscVerificationResult {
        if ($this->transactionClaimedByAnotherTarget($payment, $detail, $hash)) {
            return BscVerificationResult::of(BscVerificationOutcome::TransactionAlreadyUsed, retryable: false);
        }
        if (BscTransactionHash::normalize((string) ($receipt['transactionHash'] ?? '')) !== $hash) {
            return null;
        }
        $inspection = $this->reader->inspectReceipt(
            receipt: $receipt,
            expectedContract: (string) $detail->token_contract,
            expectedReceiver: (string) $detail->receiver_address,
            expectedAmountUnits: (string) $detail->expected_token_units,
            submittedHash: $hash,
        );
        if (! $inspection->successfulReceipt() || count($inspection->exactTransfers) !== 1) {
            return null;
        }

        return $this->evaluateExactTransfer(
            $payment, $detail, $inspection->exactTransfers[0], $receipt, $submissionVersion, checkoutHint: true,
        );
    }

    private function transactionClaimedByAnotherTarget(Payment $payment, PaymentBscDetail $detail, string $hash): bool
    {
        return ExternalMoneyReceiptParentClaim::query()
            ->where('chain_id', $detail->chain_id)
            ->where('tx_hash', $hash)
            ->where(fn ($target) => $target->where('target_type', '!=', ExternalMoneyReceiptTargetType::OrderPayment->value)
                ->orWhere('target_id', '!=', $payment->getKey()))
            ->exists();
    }

    public function verifyPayment(string $paymentId, ?int $submissionVersion = null): BscVerificationResult
    {
        return $this->verify($paymentId, null, $submissionVersion);
    }

    public function retry(Payment|string $payment, ?int $submissionVersion = null): BscVerificationResult
    {
        return $this->verify($payment, null, $submissionVersion);
    }

    public function retryPayment(string $paymentId, ?int $submissionVersion = null): BscVerificationResult
    {
        return $this->retry($paymentId, $submissionVersion);
    }

    public function recordOutcome(Payment $payment, BscVerificationResult $result, ?int $submissionVersion = null): void
    {
        if (in_array($result->outcome, [
            BscVerificationOutcome::StaleSubmission,
            BscVerificationOutcome::OrderNotPending,
            BscVerificationOutcome::AlreadyPaid,
            BscVerificationOutcome::VerificationInProgress,
        ], true)) {
            return;
        }

        $status = match ($result->outcome) {
            BscVerificationOutcome::Confirmed => PaymentBscDetail::STATUS_CONFIRMED,
            BscVerificationOutcome::AwaitingTransfer => PaymentBscDetail::STATUS_AWAITING_TRANSFER,
            BscVerificationOutcome::TxSubmitted => PaymentBscDetail::STATUS_TX_SUBMITTED,
            BscVerificationOutcome::Confirming => PaymentBscDetail::STATUS_CONFIRMING,
            BscVerificationOutcome::NotFound => PaymentBscDetail::STATUS_NOT_FOUND,
            BscVerificationOutcome::Mismatch => PaymentBscDetail::STATUS_MISMATCH,
            BscVerificationOutcome::TransactionAlreadyUsed => PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
            BscVerificationOutcome::ProviderError => PaymentBscDetail::STATUS_PROVIDER_ERROR,
            BscVerificationOutcome::ManualReview => PaymentBscDetail::STATUS_MANUAL_REVIEW,
            BscVerificationOutcome::Expired => PaymentBscDetail::STATUS_EXPIRED,
            default => PaymentBscDetail::STATUS_PROVIDER_ERROR,
        };
        $detail = PaymentBscDetail::query()->whereKey($payment->id)->first();
        if ($detail !== null) {
            $submissionVersion ??= (int) $detail->tx_submission_version;
            if (! $this->submissionIsCurrent($detail->payment_id, $submissionVersion)) {
                return;
            }
            $this->persistStatus($payment, $detail, $status, $submissionVersion, $result->evidence?->txHash, evidence: $result->evidence);
        }
    }

    public function recordQueueFailure(Payment $payment, ?int $submissionVersion = null): BscVerificationResult
    {
        $payment = Payment::query()->with('order')->find($payment->id);
        if ($payment === null
            || $payment->status !== PaymentStatus::Pending
            || $payment->order?->order_status !== OrderStatus::PendingPayment) {
            return BscVerificationResult::of(BscVerificationOutcome::OrderNotPending, retryable: false);
        }

        $detail = PaymentBscDetail::query()->whereKey($payment->id)->first();
        if (! $detail) {
            return BscVerificationResult::of(BscVerificationOutcome::NotConfigured, retryable: false);
        }

        $submissionVersion ??= (int) $detail->tx_submission_version;

        $updated = PaymentBscDetail::query()
            ->whereKey($payment->id)
            ->whereIn('verification_status', [
                PaymentBscDetail::STATUS_AWAITING_TRANSFER,
                PaymentBscDetail::STATUS_TX_SUBMITTED,
                PaymentBscDetail::STATUS_CONFIRMING,
                PaymentBscDetail::STATUS_NOT_FOUND,
                PaymentBscDetail::STATUS_PROVIDER_ERROR,
            ])
            ->where('tx_submission_version', $submissionVersion)
            ->update([
                'verification_status' => PaymentBscDetail::STATUS_PROVIDER_ERROR,
                'last_verified_at' => now(),
            ]);

        return $updated === 1
            ? BscVerificationResult::of(BscVerificationOutcome::ProviderError)
            : BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
    }

    private function verifyLateCandidate(
        Payment $payment,
        PaymentBscDetail $detail,
        string $hash,
        int $submissionVersion,
    ): BscVerificationResult {
        if (! $this->enabled()) {
            return BscVerificationResult::of(BscVerificationOutcome::OrderNotPending, retryable: false);
        }
        if (! $this->submissionIsCurrent($detail->payment_id, $submissionVersion)) {
            return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
        }
        if (! $this->validConfiguredSnapshot($detail)) {
            $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_PROVIDER_ERROR, $submissionVersion, $hash, [
                'reason' => 'late_transfer_invalid_bsc_snapshot',
            ]);

            return BscVerificationResult::of(BscVerificationOutcome::NotConfigured, retryable: false);
        }

        try {
            if ($this->rpc->chainId() !== (int) $detail->chain_id || (int) $detail->chain_id !== 56) {
                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::ManualReview,
                    detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                    hash: $hash,
                    evidence: null,
                    metadata: ['reason' => 'late_transfer_wrong_chain'],
                );
            }

            $receipt = $this->rpc->transactionReceipt($hash);
            if ($receipt === null) {
                return BscVerificationResult::of(BscVerificationOutcome::Expired, retryable: false);
            }

            $inspection = $this->reader->inspectReceipt(
                receipt: $receipt,
                expectedContract: (string) $detail->token_contract,
                expectedReceiver: (string) $detail->receiver_address,
                expectedAmountUnits: (string) $detail->expected_token_units,
                submittedHash: $hash,
            );
            $inspection = $this->withTolerantMatches($inspection, $detail);
            if ($inspection->exactTransfers === []) {
                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::ManualReview,
                    detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    reason: ManualFulfillmentReview::REASON_BSC_MISMATCH,
                    hash: null,
                    evidence: null,
                    metadata: ['reason' => 'late_transfer_did_not_match_payment'],
                );
            }

            if (count($inspection->exactTransfers) !== 1) {
                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::ManualReview,
                    detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                    hash: null,
                    evidence: null,
                    metadata: ['reason' => 'late_transfer_multiple_matching_logs'],
                );
            }

            $evidence = $inspection->exactTransfers[0];
            if ($this->evidenceBelongsToAnotherPayment($payment, $evidence)) {
                $this->receipts->reservePayment(
                    $payment,
                    ExternalMoneyReceiptReservation::REASON_REGISTRY_CONFLICT,
                    ['tx_hash' => $evidence->txHash, 'reason' => 'legacy_evidence_owner'],
                );

                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::TransactionAlreadyUsed,
                    detailStatus: PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
                    reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                    hash: $hash,
                    evidence: $evidence,
                    metadata: ['reason' => 'late_transaction_already_used'],
                );
            }

            $block = $this->rpc->blockByNumber($evidence->blockNumber);
            $latest = $this->rpc->blockByNumber('latest');
            $blockNumber = $this->blockNumber($block['number'] ?? null);
            $latestNumber = $this->blockNumber($latest['number'] ?? null);
            $blockTimestamp = $this->blockTimestamp($block['timestamp'] ?? null);
            if ($block === null || $latest === null || $blockNumber === null || $latestNumber === null || $blockTimestamp === null) {
                throw new BscRpcException('BSC RPC returned incomplete late-payment block facts.');
            }

            $receiptBlockHash = BscTransactionHash::normalize((string) ($receipt['blockHash'] ?? ''));
            $blockHash = BscTransactionHash::normalize((string) ($block['hash'] ?? ''));
            if ($blockNumber !== $evidence->blockNumber
                || $latestNumber < $blockNumber
                || ($receiptBlockHash !== null && $blockHash !== null && ! hash_equals($receiptBlockHash, $blockHash))) {
                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::ManualReview,
                    detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                    hash: $hash,
                    evidence: $evidence,
                    metadata: ['reason' => 'late_transfer_reorg_or_invalid_block'],
                );
            }

            if ($payment->created_at !== null
                && ($blockTimestamp->timestamp < $payment->created_at->timestamp || $blockTimestamp->isFuture())) {
                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::ManualReview,
                    detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                    hash: $hash,
                    evidence: $evidence,
                    metadata: [
                        'reason' => $blockTimestamp->isFuture()
                            ? 'late_transfer_future_block'
                            : 'late_transfer_before_payment_window',
                    ],
                );
            }

            $evidence = $evidence
                ->withBlockHash($blockHash ?? $receiptBlockHash ?? $evidence->blockHash)
                ->withChainFacts($blockTimestamp, $latestNumber - $blockNumber + 1);
            if ($this->attributionConflict($payment, $detail, $evidence)) {
                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::ManualReview,
                    detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                    hash: null,
                    evidence: null,
                    metadata: ['reason' => 'transfer_matches_another_invoice'],
                );
            }

            return $this->recordLatePayment(
                $payment,
                $evidence,
                $submissionVersion,
                $this->verifiedLateBlockTime($detail, $evidence, $receipt, $blockHash),
            );
        } catch (BscRpcException $exception) {
            report($exception);
            $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_PROVIDER_ERROR, $submissionVersion, $hash, [
                'reason' => 'late_transfer_rpc_error',
            ]);

            return BscVerificationResult::of(BscVerificationOutcome::ProviderError, retryable: $exception->retryable);
        } catch (Throwable $exception) {
            report($exception);
            $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_PROVIDER_ERROR, $submissionVersion, $hash, [
                'reason' => 'late_transfer_verification_error',
            ]);

            return BscVerificationResult::of(BscVerificationOutcome::ProviderError, retryable: false);
        }
    }

    private function verifySubmittedHash(
        Payment $payment,
        PaymentBscDetail $detail,
        string $hash,
        int $submissionVersion,
    ): BscVerificationResult {
        if (! $this->submissionIsCurrent($detail->payment_id, $submissionVersion)) {
            return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
        }

        $receipt = $this->rpc->transactionReceipt($hash);
        if ($receipt === null) {
            if ($this->automaticWindowClosed($payment, $detail)) {
                $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_EXPIRED, $submissionVersion, $hash, [
                    'reason' => 'payment_window_closed_without_receipt',
                ]);

                return BscVerificationResult::of(BscVerificationOutcome::Expired, retryable: false);
            }

            $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_NOT_FOUND, $submissionVersion, $hash, [
                'reason' => 'receipt_not_found',
            ]);

            return BscVerificationResult::of(BscVerificationOutcome::NotFound, retryable: true);
        }

        $inspection = $this->reader->inspectReceipt(
            receipt: $receipt,
            expectedContract: (string) $detail->token_contract,
            expectedReceiver: (string) $detail->receiver_address,
            expectedAmountUnits: (string) $detail->expected_token_units,
            submittedHash: $hash,
        );
        $inspection = $this->withTolerantMatches($inspection, $detail);

        if (! $inspection->successfulReceipt()) {
            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::Mismatch,
                detailStatus: PaymentBscDetail::STATUS_MISMATCH,
                reason: ManualFulfillmentReview::REASON_BSC_MISMATCH,
                hash: $hash,
                evidence: null,
                metadata: [
                    'reason' => $inspection->receiptState === 'failed' ? 'failed_receipt' : 'invalid_receipt',
                    'receipt_status' => $inspection->receiptState,
                ],
            );
        }

        if ($inspection->transfers === []) {
            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::Mismatch,
                detailStatus: PaymentBscDetail::STATUS_MISMATCH,
                reason: ManualFulfillmentReview::REASON_BSC_MISMATCH,
                hash: $hash,
                evidence: null,
                metadata: ['reason' => 'no_transfer_log'],
            );
        }

        if ($inspection->exactTransfers === []) {
            $evidence = $inspection->transfers[0];
            if ($this->evidenceBelongsToAnotherPayment($payment, $evidence)) {
                $this->receipts->reservePayment(
                    $payment,
                    ExternalMoneyReceiptReservation::REASON_REGISTRY_CONFLICT,
                    ['tx_hash' => $evidence->txHash, 'reason' => 'legacy_evidence_owner'],
                );

                return $this->flagForManualReview(
                    payment: $payment,
                    detail: $detail,
                    submissionVersion: $submissionVersion,
                    outcome: BscVerificationOutcome::TransactionAlreadyUsed,
                    detailStatus: PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
                    reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                    hash: $hash,
                    evidence: $evidence,
                    metadata: ['reason' => 'transaction_already_used'],
                );
            }
            if ($evidence->tokenContract === strtolower((string) $detail->token_contract)
                && $evidence->receiverAddress === strtolower((string) $detail->receiver_address)) {
                $block = $this->rpc->blockByNumber($evidence->blockNumber);
                $timestamp = $this->blockTimestamp($block['timestamp'] ?? null);
                if ($timestamp === null || $this->blockNumber($block['number'] ?? null) !== $evidence->blockNumber) {
                    throw new BscRpcException('BSC RPC returned incomplete transfer-block facts.');
                }
                $timedEvidence = $evidence->withChainFacts($timestamp, 0);
                if ($this->attributionConflict($payment, $detail, $timedEvidence)) {
                    return $this->flagForManualReview(
                        payment: $payment,
                        detail: $detail,
                        submissionVersion: $submissionVersion,
                        outcome: BscVerificationOutcome::ManualReview,
                        detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                        reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                        hash: null,
                        evidence: null,
                        metadata: ['reason' => 'transfer_matches_another_invoice'],
                    );
                }
            }

            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::Mismatch,
                detailStatus: PaymentBscDetail::STATUS_MISMATCH,
                reason: ManualFulfillmentReview::REASON_BSC_MISMATCH,
                hash: $hash,
                evidence: $evidence,
                metadata: ['reason' => 'transfer_predicate_mismatch'],
            );
        }

        if (count($inspection->exactTransfers) !== 1) {
            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                hash: null,
                evidence: null,
                metadata: [
                    'reason' => 'multiple_matching_transfer_logs',
                    'matching_log_count' => count($inspection->exactTransfers),
                ],
            );
        }

        return $this->evaluateExactTransfer(
            $payment,
            $detail,
            $inspection->exactTransfers[0],
            $receipt,
            $submissionVersion,
        ) ?? BscVerificationResult::of(BscVerificationOutcome::NotConfigured, retryable: false);
    }

    /** @param array<string, mixed> $receipt */
    private function evaluateExactTransfer(
        Payment $payment,
        PaymentBscDetail $detail,
        BscTransferEvidence $evidence,
        array $receipt,
        int $submissionVersion,
        bool $checkoutHint = false,
    ): ?BscVerificationResult {
        $block = $this->rpc->blockByNumber($evidence->blockNumber);
        $latest = $this->rpc->blockByNumber('latest');
        $blockNumber = $this->blockNumber($block['number'] ?? null);
        $latestNumber = $this->blockNumber($latest['number'] ?? null);
        $blockTimestamp = $this->blockTimestamp($block['timestamp'] ?? null);
        if ($block === null || $latest === null || $blockNumber === null || $latestNumber === null || $blockTimestamp === null) {
            throw new BscRpcException('BSC RPC returned incomplete block facts.');
        }
        if ($blockNumber !== $evidence->blockNumber || $latestNumber < $blockNumber) {
            if ($checkoutHint) {
                throw new BscRpcException('BSC RPC returned inconsistent block numbers for the submitted transaction.');
            }

            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                hash: $evidence->txHash,
                evidence: $evidence,
                metadata: ['reason' => 'reorg_or_invalid_block_number'],
            );
        }

        $receiptBlockHash = BscTransactionHash::normalize((string) ($receipt['blockHash'] ?? ''));
        $blockHash = BscTransactionHash::normalize((string) ($block['hash'] ?? ''));
        if ($checkoutHint && ($receiptBlockHash === null || $blockHash === null
            || ! hash_equals($receiptBlockHash, $blockHash))) {
            throw new BscRpcException('BSC RPC could not establish the canonical block for the submitted transaction.');
        }
        if ($receiptBlockHash !== null && $blockHash !== null && ! hash_equals($receiptBlockHash, $blockHash)) {
            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                hash: $evidence->txHash,
                evidence: $evidence,
                metadata: ['reason' => 'receipt_block_hash_changed'],
            );
        }

        $evidence = $evidence
            ->withBlockHash($blockHash ?? $receiptBlockHash ?? $evidence->blockHash)
            ->withChainFacts($blockTimestamp, $latestNumber - $blockNumber + 1);
        $deadline = $this->deadline($payment, $payment->order);
        $createdAt = $payment->created_at;
        if ($deadline === null || $createdAt === null) {
            return BscVerificationResult::of(BscVerificationOutcome::NotConfigured, $evidence, retryable: false);
        }

        if ($blockTimestamp->timestamp < $createdAt->timestamp
            || $blockTimestamp->timestamp > $deadline->timestamp
            || $blockTimestamp->isFuture()) {
            if ($checkoutHint) {
                return null;
            }
            if ($blockTimestamp->timestamp > $deadline->timestamp
                && $payment->status === PaymentStatus::Pending
                && $payment->order?->order_status === OrderStatus::PendingPayment) {
                if (! $this->applyPendingExpiryForSubmission($payment, $submissionVersion)) {
                    return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
                }

                $payment->refresh();

                return $this->recordLatePayment(
                    $payment,
                    $evidence,
                    $submissionVersion,
                    $this->verifiedLateBlockTime($detail, $evidence, $receipt, $blockHash),
                );
            }

            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                hash: $evidence->txHash,
                evidence: $evidence,
                metadata: [
                    'reason' => $blockTimestamp->isFuture()
                        ? 'future_block_timestamp'
                        : ($blockTimestamp->timestamp > $deadline->timestamp ? 'late_transfer' : 'transfer_before_payment_window'),
                ],
            );
        }
        if ($this->evidenceBelongsToAnotherPayment($payment, $evidence)) {
            if ($checkoutHint) {
                return BscVerificationResult::of(BscVerificationOutcome::TransactionAlreadyUsed, retryable: false);
            }
            $this->receipts->reservePayment(
                $payment,
                ExternalMoneyReceiptReservation::REASON_REGISTRY_CONFLICT,
                ['tx_hash' => $evidence->txHash, 'reason' => 'legacy_evidence_owner'],
            );

            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::TransactionAlreadyUsed,
                detailStatus: PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
                reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                hash: $evidence->txHash,
                evidence: $evidence,
                metadata: ['reason' => 'transaction_already_used'],
            );
        }

        if ($this->attributionConflict($payment, $detail, $evidence)) {
            $submittedExactHash = $evidence->amountUnits === (string) $detail->expected_token_units
                && ($checkoutHint || ! $this->isAmountUnique($detail));
            $verifiedCandidate = $submittedExactHash && $this->readyForAttributionReview($detail, $evidence);
            if ($submittedExactHash && ! $verifiedCandidate && ($checkoutHint || ! $this->automaticWindowClosed($payment, $detail))) {
                if ($checkoutHint) {
                    $this->updateHintLookup($detail, $submissionVersion, ['last_verified_at' => now()]);
                } else {
                    $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_CONFIRMING, $submissionVersion, $evidence->txHash, evidence: $evidence);
                }

                return BscVerificationResult::of(BscVerificationOutcome::Confirming, $evidence);
            }

            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                hash: null,
                evidence: null,
                metadata: [
                    'reason' => 'transfer_matches_another_invoice',
                    ...($verifiedCandidate ? ['verified_review_candidate' => $evidence->sanitizedPayload()] : []),
                ],
            );
        }

        $graceUntil = $detail->verification_grace_until;
        if ($graceUntil === null && $blockTimestamp->timestamp <= $deadline->timestamp) {
            $graceUntil = $deadline->copy()->addMinutes($this->confirmationGraceMinutes($detail));
            $updated = PaymentBscDetail::query()
                ->whereKey($detail->payment_id)
                ->where('tx_submission_version', $submissionVersion)
                ->whereNull('verification_grace_until')
                ->update(['verification_grace_until' => $graceUntil]);
            if ($updated === 0) {
                $currentDetail = PaymentBscDetail::query()->whereKey($detail->payment_id)->first();
                if ($currentDetail === null || (int) $currentDetail->tx_submission_version !== $submissionVersion) {
                    return BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
                }

                $graceUntil = $currentDetail->verification_grace_until;
            }
        }

        if ($graceUntil !== null && $graceUntil->isPast() && $evidence->confirmations < $this->minimumConfirmations($detail)) {
            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                hash: $evidence->txHash,
                evidence: $evidence,
                metadata: ['reason' => 'confirmation_grace_expired'],
            );
        }

        if ($evidence->amountUnits === (string) $detail->expected_token_units && ! $checkoutHint) {
            $this->persistEvidence($payment, $evidence, PaymentBscDetail::STATUS_CONFIRMING, $submissionVersion);
        }

        if (($evidence->confirmations ?? 0) < $this->minimumConfirmations($detail)) {
            if ($checkoutHint) {
                $this->persistEvidence($payment, $evidence, PaymentBscDetail::STATUS_CONFIRMING, $submissionVersion);
            }
            $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_CONFIRMING, $submissionVersion, $evidence->txHash, [
                'reason' => 'confirmation_threshold_not_reached',
                'required_confirmations' => $this->minimumConfirmations($detail),
            ], $evidence);

            return BscVerificationResult::of(BscVerificationOutcome::Confirming, $evidence, retryable: true);
        }

        if ($this->requiresFinalizedBlock($detail)) {
            $finalized = $this->rpc->blockByNumber('finalized');
            $finalizedNumber = $this->blockNumber($finalized['number'] ?? null);
            if ($finalized === null || $finalizedNumber === null || $finalizedNumber < $blockNumber) {
                if ($checkoutHint) {
                    $this->persistEvidence($payment, $evidence, PaymentBscDetail::STATUS_CONFIRMING, $submissionVersion);
                }
                $this->persistStatus($payment, $detail, PaymentBscDetail::STATUS_CONFIRMING, $submissionVersion, $evidence->txHash, [
                    'reason' => 'finalized_block_not_reached',
                    'required_confirmations' => $this->minimumConfirmations($detail),
                ], $evidence);

                return BscVerificationResult::of(BscVerificationOutcome::Confirming, $evidence, retryable: true);
            }
        }

        if ($graceUntil !== null && $graceUntil->isPast() && $blockTimestamp->timestamp <= $deadline->timestamp && $payment->status === PaymentStatus::Pending) {
            // A transfer that was included before expiry is safe to claim only
            // while the short confirmation grace remains open.
            return $this->flagForManualReview(
                payment: $payment,
                detail: $detail,
                submissionVersion: $submissionVersion,
                outcome: BscVerificationOutcome::ManualReview,
                detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
                reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                hash: $evidence->txHash,
                evidence: $evidence,
                metadata: ['reason' => 'confirmation_grace_expired'],
            );
        }

        return $this->claim($payment, $detail, $evidence, $submissionVersion, $checkoutHint);
    }

    private function readyForAttributionReview(PaymentBscDetail $detail, BscTransferEvidence $evidence): bool
    {
        if ($evidence->confirmations < $this->minimumConfirmations($detail)) {
            return false;
        }
        if (! $this->requiresFinalizedBlock($detail)) {
            return true;
        }

        $finalized = $this->rpc->blockByNumber('finalized');
        $finalizedNumber = $this->blockNumber($finalized['number'] ?? null);

        return $finalizedNumber !== null && $finalizedNumber >= $evidence->blockNumber;
    }

    private function verifiedLateBlockTime(
        PaymentBscDetail $detail,
        BscTransferEvidence $evidence,
        array $receipt,
        ?string $blockHash,
    ): ?Carbon {
        // The late-review lifecycle also accepts observations that are not safe to credit.
        if ($blockHash === null || BscChainFacts::hash($receipt['blockHash'] ?? null) !== $blockHash
            || BscChainFacts::hash($receipt['transactionHash'] ?? null) !== $evidence->txHash
            || $evidence->amountUnits !== $detail->expected_token_units) {
            return null;
        }

        $found = false;
        foreach ($receipt['logs'] as $log) {
            if (! is_array($log) || BscChainFacts::quantity($log['logIndex'] ?? null) !== $evidence->logIndex) {
                continue;
            }
            if ($found || BscChainFacts::hash($log['blockHash'] ?? null) !== $blockHash
                || ($log['topics'][0] ?? null) !== BscRpcClient::TRANSFER_TOPIC
                || strtolower((string) ($log['address'] ?? '')) !== $evidence->tokenContract
                || ($log['removed'] ?? false) !== false) {
                return null;
            }
            $found = true;
        }

        return $found && $this->readyForAttributionReview($detail, $evidence) ? $evidence->blockTimestamp : null;
    }

    private function applyPendingExpiryForSubmission(Payment $payment, int $submissionVersion): bool
    {
        return DB::transaction(function () use ($payment, $submissionVersion): bool {
            $order = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $detail = PaymentBscDetail::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ((int) $detail->tx_submission_version !== $submissionVersion) {
                return false;
            }

            $this->orders->applyPendingExpiry($order);

            return true;
        }, 5);
    }

    private function recordLatePayment(
        Payment $payment,
        BscTransferEvidence $evidence,
        int $submissionVersion,
        ?Carbon $verifiedPaidAt,
    ): BscVerificationResult {
        try {
            $outcome = DB::transaction(function () use ($payment, $evidence, $submissionVersion, $verifiedPaidAt): BscVerificationOutcome {
                $order = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $lockedDetail = PaymentBscDetail::query()->whereKey($locked->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === PaymentStatus::Paid) {
                    return BscVerificationOutcome::AlreadyPaid;
                }

                if ((int) $lockedDetail->tx_submission_version !== $submissionVersion) {
                    return BscVerificationOutcome::StaleSubmission;
                }
                $setting = ManualPaymentSetting::query()->where('is_active', true)->oldest('id')->lockForUpdate()->first()
                    ?? ManualPaymentSetting::query()->oldest('id')->lockForUpdate()->first();
                if (($setting === null && $evidence->amountUnits !== (string) $lockedDetail->expected_token_units)
                    || $this->attributionConflict($locked, $lockedDetail, $evidence)) {
                    $lockedDetail->update([
                        'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                        'last_verified_at' => now(),
                        'evidence_payload' => ['reason' => 'transfer_matches_another_invoice'],
                    ]);
                    $this->ensureManualFulfillmentReview($locked, ManualFulfillmentReview::REASON_BSC_AMBIGUOUS, $evidence->txHash);

                    return BscVerificationOutcome::ManualReview;
                }

                $existing = BscPaymentTransferEvidence::query()
                    ->where('tx_hash', $evidence->txHash)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null && (string) $existing->payment_id !== (string) $locked->id) {
                    $this->receipts->reservePayment(
                        $locked,
                        ExternalMoneyReceiptReservation::REASON_REGISTRY_CONFLICT,
                        ['tx_hash' => $evidence->txHash, 'owner_payment_id' => (string) $existing->payment_id],
                    );

                    return BscVerificationOutcome::TransactionAlreadyUsed;
                }

                $held = $this->claimBscReceipt($locked, $lockedDetail, $evidence, verifiedPaidAt: $verifiedPaidAt);
                if ($held !== null) {
                    return $held;
                }

                if ($existing === null) {
                    BscPaymentTransferEvidence::query()->create($this->evidenceAttributes(
                        $locked->id,
                        $evidence,
                        PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    ));
                } else {
                    $existing->update([
                        'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                        'confirmations' => $evidence->confirmations,
                        'last_verified_at' => now(),
                    ]);
                }

                $locked->update([
                    'provider_reference' => $evidence->txHash,
                    'provider_payload' => [
                        'reason' => 'late_payment',
                        ...$evidence->sanitizedPayload(),
                    ],
                ]);
                $lockedDetail->update([
                    'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                    'last_verified_at' => now(),
                    'current_tx_hash' => $evidence->txHash,
                    'current_confirmations' => $evidence->confirmations,
                    'current_block_number' => $evidence->blockNumber,
                    'current_from_address' => $evidence->fromAddress,
                    'evidence_payload' => [
                        'reason' => 'late_payment',
                        ...$evidence->sanitizedPayload(),
                    ],
                ]);

                // OrderLifecycle deliberately keeps the terminal Order
                // terminal, marks the financially valid Payment paid, and
                // creates the existing ManualFulfillmentReview boundary.
                $this->orders->applyPaymentPaid($locked);
                $review = ManualFulfillmentReview::query()
                    ->where('payment_id', $locked->id)
                    ->lockForUpdate()
                    ->first();
                if ($review !== null
                    && $review->state === ManualFulfillmentReview::STATE_PENDING
                    && $review->reason !== ManualFulfillmentReview::REASON_LATE_PAYMENT) {
                    $review->update([
                        'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
                        'provider_reference' => $evidence->txHash,
                    ]);
                }

                $receivedAt = now();
                PaymentEvent::query()->firstOrCreate(
                    [
                        'provider' => 'bsc',
                        'event_type' => PaymentEventType::Reconciliation->value,
                        'idempotency_key' => $this->eventIdempotencyKey($evidence->txHash),
                    ],
                    [
                        'payment_id' => $locked->id,
                        'merchant_ref' => $locked->merchant_ref,
                        'provider_reference' => $evidence->txHash,
                        'provider_status' => 'LATE_PAYMENT',
                        'raw_payload' => [
                            'reason' => 'late_payment',
                            ...$evidence->sanitizedPayload(),
                        ],
                        'received_at' => $receivedAt,
                        'last_received_at' => $receivedAt,
                        'received_count' => 1,
                        'processed_at' => $receivedAt,
                    ],
                );

                return BscVerificationOutcome::ManualReview;
            }, 5);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            $this->ensureManualFulfillmentReview(
                payment: $payment,
                reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                providerReference: $evidence->txHash,
            );

            return BscVerificationResult::of(BscVerificationOutcome::TransactionAlreadyUsed, $evidence, retryable: false);
        }

        return BscVerificationResult::of($outcome, $evidence, retryable: false);
    }

    /**
     * Claim the BSC log receipt in the global registry before the money
     * effect. Claimed/Replayed allows the effect; Conflict and Review never
     * move money and are recorded as blocking reservations for review.
     */
    private function claimBscReceipt(
        Payment $locked,
        PaymentBscDetail $lockedDetail,
        BscTransferEvidence $evidence,
        bool $checkoutHint = false,
        ?Carbon $verifiedPaidAt = null,
    ): ?BscVerificationOutcome {
        $receipt = $this->receipts->receiptForBscPayment(
            $locked,
            (int) ($lockedDetail->chain_id ?: config('services.bsc.chain_id', 56)),
            $evidence->txHash,
            $evidence->logIndex,
            $evidence->receiverAddress,
            $evidence->amountUnits,
            $lockedDetail->token_decimals === null ? null : (int) $lockedDetail->token_decimals,
            verifiedPaidAt: $verifiedPaidAt,
            verifiedExpiresAt: $locked->expired_at,
        );

        $claim = $this->receipts->claim(
            $receipt,
            ExternalMoneyReceiptReservations::SOURCE_RUNTIME,
            ExternalMoneyReceiptReservation::LEGACY_TYPE_PAYMENT,
            (string) $locked->getKey(),
            reserveConflict: ! $checkoutHint,
        );

        if ($claim === ExternalMoneyReceiptClaimOutcome::Conflict) {
            if ($checkoutHint) {
                return BscVerificationOutcome::TransactionAlreadyUsed;
            }
            $lockedDetail->update([
                'verification_status' => PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
                'last_verified_at' => now(),
                'current_tx_hash' => $evidence->txHash,
                'evidence_payload' => [
                    'reason' => 'external_money_receipt_conflict',
                    'tx_hash' => $evidence->txHash,
                ],
            ]);
            $this->ensureManualFulfillmentReview(
                payment: $locked,
                reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                providerReference: $evidence->txHash,
            );

            return BscVerificationOutcome::TransactionAlreadyUsed;
        }

        if ($claim === ExternalMoneyReceiptClaimOutcome::Review) {
            $lockedDetail->update([
                'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                'last_verified_at' => now(),
                'current_tx_hash' => $evidence->txHash,
                'evidence_payload' => [
                    'reason' => 'external_money_receipt_review',
                    'tx_hash' => $evidence->txHash,
                ],
            ]);
            $this->ensureManualFulfillmentReview(
                payment: $locked,
                reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                providerReference: $evidence->txHash,
            );

            return BscVerificationOutcome::ManualReview;
        }

        return null;
    }

    private function claim(
        Payment $payment,
        PaymentBscDetail $detail,
        BscTransferEvidence $evidence,
        int $submissionVersion,
        bool $checkoutHint = false,
    ): BscVerificationResult {
        try {
            $outcome = DB::transaction(function () use ($payment, $evidence, $submissionVersion, $checkoutHint): BscVerificationOutcome {
                $order = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $lockedDetail = PaymentBscDetail::query()->whereKey($locked->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === PaymentStatus::Paid) {
                    return BscVerificationOutcome::AlreadyPaid;
                }
                if ((int) $lockedDetail->tx_submission_version !== $submissionVersion) {
                    return BscVerificationOutcome::StaleSubmission;
                }
                if ($checkoutHint && $locked->manualFulfillmentReview()->where('state', '!=', ManualFulfillmentReview::STATE_PENDING)->exists()) {
                    return BscVerificationOutcome::OrderNotPending;
                }
                if ($locked->status !== PaymentStatus::Pending || $order->order_status !== OrderStatus::PendingPayment) {
                    $existingLateEvidence = BscPaymentTransferEvidence::query()
                        ->where('tx_hash', $evidence->txHash)
                        ->where('payment_id', $locked->id)
                        ->lockForUpdate()
                        ->first();
                    if ($existingLateEvidence !== null) {
                        $existingLateEvidence->update([
                            'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                            'last_verified_at' => now(),
                        ]);
                        $lockedDetail->update([
                            'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                            'last_verified_at' => now(),
                            'evidence_payload' => [
                                'reason' => 'transfer_found_after_order_lifecycle_closed',
                                ...$evidence->sanitizedPayload(),
                            ],
                        ]);
                        $this->ensureManualFulfillmentReview(
                            payment: $locked,
                            reason: ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                            providerReference: $evidence->txHash,
                        );

                        return BscVerificationOutcome::ManualReview;
                    }

                    return BscVerificationOutcome::OrderNotPending;
                }
                $items = $order->orderItems()->orderBy('product_id')->lockForUpdate()->get();
                InventoryMovement::query()->where('order_id', $order->id)->lockForUpdate()->get();
                Product::withTrashed()->whereIn('id', $items->pluck('product_id'))->orderBy('id')
                    ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->get();
                $setting = ManualPaymentSetting::query()->where('is_active', true)->oldest('id')->lockForUpdate()->first()
                    ?? ManualPaymentSetting::query()->oldest('id')->lockForUpdate()->first();
                if (($setting === null && $evidence->amountUnits !== (string) $lockedDetail->expected_token_units)
                    || $this->attributionConflict($locked, $lockedDetail, $evidence)) {
                    $lockedDetail->update([
                        'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                        'last_verified_at' => now(),
                        'evidence_payload' => [
                            'reason' => 'transfer_matches_another_invoice',
                            ...(($checkoutHint || ! $this->isAmountUnique($lockedDetail))
                                && $evidence->amountUnits === (string) $lockedDetail->expected_token_units
                                ? ['verified_review_candidate' => $evidence->sanitizedPayload()]
                                : []),
                        ],
                    ]);
                    $this->ensureManualFulfillmentReview($locked, ManualFulfillmentReview::REASON_BSC_AMBIGUOUS, $evidence->txHash);

                    return BscVerificationOutcome::ManualReview;
                }

                $existing = BscPaymentTransferEvidence::query()
                    ->where('tx_hash', $evidence->txHash)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null && (string) $existing->payment_id !== (string) $locked->id) {
                    if ($checkoutHint) {
                        return BscVerificationOutcome::TransactionAlreadyUsed;
                    }
                    $this->receipts->reservePayment(
                        $locked,
                        ExternalMoneyReceiptReservation::REASON_REGISTRY_CONFLICT,
                        ['tx_hash' => $evidence->txHash, 'owner_payment_id' => (string) $existing->payment_id],
                    );
                    $lockedDetail->update([
                        'verification_status' => PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED,
                        'last_verified_at' => now(),
                        'current_tx_hash' => $evidence->txHash,
                        'evidence_payload' => [
                            'reason' => 'transaction_already_used',
                            'tx_hash' => $evidence->txHash,
                        ],
                    ]);
                    $this->ensureManualFulfillmentReview(
                        payment: $locked,
                        reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                        providerReference: $evidence->txHash,
                    );

                    return BscVerificationOutcome::TransactionAlreadyUsed;
                }

                $held = $this->claimBscReceipt($locked, $lockedDetail, $evidence, $checkoutHint);
                if ($held !== null) {
                    return $held;
                }

                if ($existing === null) {
                    BscPaymentTransferEvidence::query()->create($this->evidenceAttributes($locked->id, $evidence, PaymentBscDetail::STATUS_CONFIRMED));
                } else {
                    $existing->update([
                        'verification_status' => PaymentBscDetail::STATUS_CONFIRMED,
                        'confirmations' => $evidence->confirmations,
                        'last_verified_at' => now(),
                    ]);
                }

                $locked->update([
                    'provider_reference' => $evidence->txHash,
                    'provider_payload' => $evidence->sanitizedPayload(),
                ]);
                $lockedDetail->update([
                    'verification_status' => PaymentBscDetail::STATUS_CONFIRMED,
                    'last_verified_at' => now(),
                    'current_tx_hash' => $evidence->txHash,
                    'current_confirmations' => $evidence->confirmations,
                    'current_block_number' => $evidence->blockNumber,
                    'current_from_address' => $evidence->fromAddress,
                    'evidence_payload' => $evidence->sanitizedPayload(),
                    'submitted_tx_pending' => false,
                ]);

                // Replace a provisional chain-evidence review with the normal
                // paid lifecycle. That lifecycle may need its own review row.
                $supersededReview = ManualFulfillmentReview::query()
                    ->where('payment_id', $locked->id)
                    ->where('state', ManualFulfillmentReview::STATE_PENDING)
                    ->whereIn('reason', [
                        ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
                        ManualFulfillmentReview::REASON_BSC_MANUAL_REVIEW,
                        ManualFulfillmentReview::REASON_BSC_MISMATCH,
                        ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                    ])->lockForUpdate()->first();
                $supersededReview?->delete();

                $this->orders->applyPaymentPaid($locked);

                $receivedAt = now();
                PaymentEvent::create([
                    'payment_id' => $locked->id,
                    'provider' => 'bsc',
                    'event_type' => PaymentEventType::Reconciliation,
                    'merchant_ref' => $locked->merchant_ref,
                    'provider_reference' => $evidence->txHash,
                    'provider_status' => 'CONFIRMED',
                    'raw_payload' => [
                        ...$evidence->sanitizedPayload(),
                        ...($supersededReview === null ? [] : [
                            'superseded_review_id' => $supersededReview->id,
                            'superseded_review_reason' => $supersededReview->reason,
                        ]),
                    ],
                    'idempotency_key' => $this->eventIdempotencyKey($evidence->txHash),
                    'received_at' => $receivedAt,
                    'last_received_at' => $receivedAt,
                    'received_count' => 1,
                    'processed_at' => $receivedAt,
                ]);

                return BscVerificationOutcome::Confirmed;
            }, 5);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = BscPaymentTransferEvidence::query()->where('tx_hash', $evidence->txHash)->first();
            if ($existing !== null && (string) $existing->payment_id === (string) $payment->id
                && Payment::query()->whereKey($payment->id)->where('status', PaymentStatus::Paid->value)->exists()) {
                return BscVerificationResult::of(BscVerificationOutcome::AlreadyPaid, $evidence, retryable: false);
            }

            $this->ensureManualFulfillmentReview(
                payment: $payment,
                reason: ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
                providerReference: $evidence->txHash,
            );

            return BscVerificationResult::of(BscVerificationOutcome::TransactionAlreadyUsed, $evidence, retryable: false);
        }

        return BscVerificationResult::of($outcome, $evidence, retryable: false);
    }

    private function isAmountUnique(PaymentBscDetail $detail): bool
    {
        return (string) ($detail->verification_mode ?? PaymentBscDetail::VERIFICATION_MODE_TRANSACTION_HASH)
            === PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE;
    }

    private function scanAmountUniqueTransfers(
        Payment $payment,
        PaymentBscDetail $detail,
    ): BscTransferInspection {
        $stopAt = hrtime(true) + self::SCAN_BUDGET_SECONDS * 1_000_000_000;
        if (! $this->rpc instanceof BscTransferLogRpcClientInterface) {
            throw new BscRpcException('BSC RPC client does not support transfer log scanning.', retryable: false);
        }

        $latest = $this->rpc->blockByNumber('latest');
        $latestNumber = $this->blockNumber($latest['number'] ?? null);
        if ($latest === null || $latestNumber === null) {
            throw new BscRpcException('BSC RPC returned incomplete latest-block facts.');
        }

        $createdAt = $payment->created_at;
        if ($createdAt === null) {
            throw new BscRpcException('BSC payment has no creation timestamp.', retryable: false);
        }

        $clockSkew = max(0, (int) config('services.bsc.log_scan_clock_skew_seconds', 120));
        $blocksPerSecond = max(1, (int) config('services.bsc.log_scan_blocks_per_second', 3));
        $reorgBuffer = max(0, (int) config('services.bsc.log_scan_reorg_buffer_blocks', 12));
        $requiredBlocks = (int) ceil(max(0, now()->timestamp - $createdAt->timestamp + $clockSkew) * $blocksPerSecond)
            + $reorgBuffer;
        $maxBlocks = max(1, (int) config('services.bsc.log_scan_max_blocks', 250_000));
        if ($requiredBlocks > $maxBlocks) {
            throw new BscRpcException('BSC amount-unique scan window exceeds the configured safety bound.', retryable: false);
        }

        $chunkSize = max(1, (int) config('services.bsc.log_scan_chunk_blocks', 1_000));
        $fromBlock = max(0, $latestNumber - $requiredBlocks);
        $logs = [];
        for ($chunkStart = $fromBlock; $chunkStart <= $latestNumber; $chunkStart += $chunkSize) {
            $this->assertScanTimeRemaining($stopAt);
            $chunkEnd = min($latestNumber, $chunkStart + $chunkSize - 1);
            $logs = [...$logs, ...$this->rpc->transferLogs(
                tokenContract: (string) $detail->token_contract,
                receiverAddress: (string) $detail->receiver_address,
                fromBlock: $chunkStart,
                toBlock: $chunkEnd,
            )];
        }

        $inspection = $this->reader->inspectTransferLogs(
            logs: $logs,
            expectedContract: (string) $detail->token_contract,
            expectedReceiver: (string) $detail->receiver_address,
            expectedAmountUnits: (string) $detail->expected_token_units,
        );

        // Older transfers in the scan's clock-skew window must not compete
        // with this invoice's deposit, even when an amount is eventually reused.
        $blockTimestamps = [];
        $exactTransfers = [];
        foreach ($inspection->transfers as $transfer) {
            if ($transfer->tokenContract !== strtolower((string) $detail->token_contract)
                || $transfer->receiverAddress !== strtolower((string) $detail->receiver_address)
                || ! BscInvoiceAttribution::matches($transfer->amountUnits, (string) $detail->expected_token_units, (int) $detail->token_decimals)) {
                continue;
            }
            if (! isset($blockTimestamps[$transfer->blockNumber])) {
                $this->assertScanTimeRemaining($stopAt);
                $block = $this->rpc->blockByNumber($transfer->blockNumber);
                $timestamp = $this->blockTimestamp($block['timestamp'] ?? null);
                if ($timestamp === null || $this->blockNumber($block['number'] ?? null) !== $transfer->blockNumber) {
                    throw new BscRpcException('BSC RPC returned incomplete transfer-block facts.');
                }
                $blockTimestamps[$transfer->blockNumber] = $timestamp->timestamp;
            }
            if ($blockTimestamps[$transfer->blockNumber] >= $createdAt->timestamp) {
                $exactTransfers[] = $transfer;
            }
        }

        return $this->withTolerantMatches(new BscTransferInspection($inspection->receiptState, $exactTransfers, []), $detail);
    }

    private function assertScanTimeRemaining(int $stopAt): void
    {
        if (hrtime(true) >= $stopAt) {
            throw new BscRpcException('BSC transfer discovery exceeded its verification time budget.');
        }
    }

    private function withTolerantMatches(BscTransferInspection $inspection, PaymentBscDetail $detail): BscTransferInspection
    {
        if ($inspection->exactTransfers !== []) {
            return $inspection;
        }

        $matches = array_values(array_filter($inspection->transfers, static fn (BscTransferEvidence $transfer): bool => hash_equals(strtolower((string) $detail->token_contract), $transfer->tokenContract)
            && hash_equals(strtolower((string) $detail->receiver_address), $transfer->receiverAddress)
            && BscInvoiceAttribution::matches($transfer->amountUnits, (string) $detail->expected_token_units, (int) $detail->token_decimals)
        ));
        $exact = array_values(array_filter($matches, static fn (BscTransferEvidence $transfer): bool => $transfer->amountUnits === (string) $detail->expected_token_units
        ));
        if ($exact !== []) {
            $matches = $exact;
        }

        return new BscTransferInspection($inspection->receiptState, $inspection->transfers, $matches);
    }

    private function attributionConflict(Payment $payment, PaymentBscDetail $detail, BscTransferEvidence $evidence): bool
    {
        return app(BscInvoiceAttribution::class)->hasConflict(
            $evidence->receiverAddress,
            $evidence->tokenContract,
            $evidence->amountUnits,
            (string) $detail->expected_token_units,
            (int) $detail->token_decimals,
            $evidence->blockTimestamp,
            paymentId: (string) $payment->id,
            checkoutTxHash: $detail->verification_mode === PaymentBscDetail::VERIFICATION_MODE_TRANSACTION_HASH
                ? $evidence->txHash
                : null,
        );
    }

    private function ambiguousAmountUniqueTransfer(
        Payment $payment,
        PaymentBscDetail $detail,
        int $submissionVersion,
        BscTransferInspection $inspection,
    ): BscVerificationResult {
        return $this->flagForManualReview(
            payment: $payment,
            detail: $detail,
            submissionVersion: $submissionVersion,
            outcome: BscVerificationOutcome::ManualReview,
            detailStatus: PaymentBscDetail::STATUS_MANUAL_REVIEW,
            reason: ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
            hash: null,
            evidence: null,
            metadata: [
                'reason' => 'amount_unique_multiple_matching_transfers',
                'match_count' => count($inspection->exactTransfers),
            ],
        );
    }

    private function guard(Payment $payment): ?BscVerificationResult
    {
        if (! $this->enabled()) {
            return BscVerificationResult::of(BscVerificationOutcome::NotConfigured, retryable: false);
        }
        if ($payment->provider !== 'manual' || $payment->method !== 'USDT_BEP20') {
            return BscVerificationResult::of(BscVerificationOutcome::OrderNotPending, retryable: false);
        }
        if ($payment->status === PaymentStatus::Paid) {
            return BscVerificationResult::of(BscVerificationOutcome::AlreadyPaid, retryable: false);
        }
        if ($payment->status !== PaymentStatus::Pending || $payment->order?->order_status !== OrderStatus::PendingPayment) {
            return BscVerificationResult::of(BscVerificationOutcome::OrderNotPending, retryable: false);
        }

        return null;
    }

    private function mismatch(
        Payment $payment,
        PaymentBscDetail $detail,
        int $submissionVersion,
        ?string $hash,
        ?BscTransferEvidence $evidence,
        string $reason,
    ): BscVerificationResult {
        return $this->flagForManualReview(
            payment: $payment,
            detail: $detail,
            submissionVersion: $submissionVersion,
            outcome: BscVerificationOutcome::Mismatch,
            detailStatus: PaymentBscDetail::STATUS_MISMATCH,
            reason: ManualFulfillmentReview::REASON_BSC_MISMATCH,
            hash: $hash,
            evidence: $evidence,
            metadata: ['reason' => $reason],
        );
    }

    /**
     * Persist the BSC evidence state and create the one review task that an
     * owner can act on. The payment-level unique key makes retries and
     * reconciliation idempotent while the submission-version predicate keeps
     * stale verification work from creating a review for a newer hash.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function flagForManualReview(
        Payment $payment,
        PaymentBscDetail $detail,
        int $submissionVersion,
        BscVerificationOutcome $outcome,
        string $detailStatus,
        string $reason,
        ?string $hash,
        ?BscTransferEvidence $evidence,
        array $metadata = [],
    ): BscVerificationResult {
        DB::transaction(function () use ($payment, $detail, $detailStatus, $submissionVersion, $hash, $metadata, $evidence, $reason): void {
            // Keep the provisional review and its status atomic with respect to
            // a concurrent settlement, which also locks this detail row.
            Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            if (Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail()->status === PaymentStatus::Paid) {
                return;
            }
            $persisted = $this->persistStatus(
                payment: $payment,
                detail: $detail,
                status: $detailStatus,
                submissionVersion: $submissionVersion,
                hash: $hash,
                metadata: $metadata,
                evidence: $evidence,
            );
            if (! $persisted) {
                return;
            }
            if ($evidence !== null) {
                $this->persistEvidence($payment, $evidence, $detailStatus, $submissionVersion);
            }
            $this->ensureManualFulfillmentReview($payment, $reason, $evidence?->txHash ?? $hash);
        }, 5);

        return BscVerificationResult::of($outcome, $evidence, retryable: false);
    }

    private function ensureManualFulfillmentReview(
        Payment $payment,
        string $reason,
        ?string $providerReference = null,
    ): ?ManualFulfillmentReview {
        $payment->loadMissing('order');
        $providerReference ??= $payment->provider_reference ?: $payment->merchant_ref;

        try {
            return DB::transaction(
                fn (): ManualFulfillmentReview => ManualFulfillmentReview::query()->firstOrCreate(
                    ['payment_id' => $payment->id],
                    [
                        'order_id' => $payment->order_id,
                        'amount' => $payment->provider_total_payment ?? $payment->amount,
                        'currency' => $payment->currency,
                        'reason' => $reason,
                        'state' => ManualFulfillmentReview::STATE_PENDING,
                        'provider_reference' => $providerReference,
                    ],
                ),
                attempts: 5,
            );
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return ManualFulfillmentReview::query()->where('payment_id', $payment->id)->first();
        }
    }

    private function evidenceBelongsToAnotherPayment(Payment $payment, BscTransferEvidence $evidence): bool
    {
        return BscPaymentTransferEvidence::query()
            ->where('tx_hash', $evidence->txHash)
            ->where('payment_id', '!=', $payment->id)
            ->exists();
    }

    private function submissionIsCurrent(string $paymentId, int $submissionVersion): bool
    {
        return PaymentBscDetail::query()
            ->whereKey($paymentId)
            ->where('tx_submission_version', $submissionVersion)
            ->exists();
    }

    private function staleIfSubmissionChanged(
        PaymentBscDetail $detail,
        int $submissionVersion,
        BscVerificationResult $result,
    ): BscVerificationResult {
        return $this->submissionIsCurrent($detail->payment_id, $submissionVersion)
            ? $result
            : BscVerificationResult::of(BscVerificationOutcome::StaleSubmission, retryable: false);
    }

    private function persistEvidence(
        Payment $payment,
        BscTransferEvidence $evidence,
        string $status,
        int $submissionVersion,
    ): ?BscPaymentTransferEvidence {
        try {
            return DB::transaction(function () use ($payment, $evidence, $status, $submissionVersion): ?BscPaymentTransferEvidence {
                $detail = PaymentBscDetail::query()
                    ->whereKey($payment->id)
                    ->lockForUpdate()
                    ->first();
                if ($detail === null || $detail->verification_status === PaymentBscDetail::STATUS_CONFIRMED
                    || (int) $detail->tx_submission_version !== $submissionVersion) {
                    return null;
                }

                $existing = BscPaymentTransferEvidence::query()
                    ->where('tx_hash', $evidence->txHash)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    if ((string) $existing->payment_id === (string) $payment->id) {
                        $existing->update([
                            'verification_status' => $status,
                            'confirmations' => $evidence->confirmations,
                            'last_verified_at' => now(),
                        ]);
                    }

                    return $existing;
                }

                return BscPaymentTransferEvidence::query()->create($this->evidenceAttributes($payment->id, $evidence, $status));
            }, 5);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return BscPaymentTransferEvidence::query()->where('tx_hash', $evidence->txHash)->first();
        }
    }

    /** @return array<string, mixed> */
    private function evidenceAttributes(string $paymentId, BscTransferEvidence $evidence, string $status): array
    {
        return [
            'payment_id' => $paymentId,
            'tx_hash' => $evidence->txHash,
            'token_contract' => $evidence->tokenContract,
            'receiver_address' => $evidence->receiverAddress,
            'from_address' => $evidence->fromAddress,
            'amount_units' => $evidence->amountUnits,
            'block_number' => $evidence->blockNumber,
            'block_hash' => $evidence->blockHash,
            'block_timestamp' => $evidence->blockTimestamp,
            'receipt_status' => $evidence->receiptStatus,
            'log_index' => $evidence->logIndex,
            'confirmations' => $evidence->confirmations,
            'verification_status' => $status,
            'evidence_payload' => $evidence->sanitizedPayload(),
            'first_seen_at' => now(),
            'last_verified_at' => now(),
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function persistStatus(
        Payment $payment,
        PaymentBscDetail $detail,
        string $status,
        int $submissionVersion,
        ?string $hash,
        array $metadata = [],
        ?BscTransferEvidence $evidence = null,
    ): bool {
        $payload = $metadata;
        if ($evidence !== null) {
            $payload = [...$payload, ...$evidence->sanitizedPayload()];
        }

        $updates = [
            'verification_status' => $status,
            'last_verified_at' => now(),
            'evidence_payload' => $payload === [] ? null : $payload,
        ];
        if ($hash !== null) {
            $updates['current_tx_hash'] = $hash;
        }
        if ($evidence !== null) {
            $updates['current_confirmations'] = $evidence->confirmations;
            $updates['current_block_number'] = $evidence->blockNumber;
            $updates['current_from_address'] = $evidence->fromAddress;
        }

        $query = PaymentBscDetail::query()
            ->whereKey($detail->payment_id)
            ->where('verification_status', '!=', PaymentBscDetail::STATUS_CONFIRMED)
            ->where('tx_submission_version', $submissionVersion);

        return $query->update($updates) === 1;
    }

    private function deadline(Payment $payment, ?Order $order = null): ?Carbon
    {
        $order ??= $payment->order;

        return $payment->expired_at ?? $order?->expires_at;
    }

    private function automaticWindowClosed(Payment $payment, PaymentBscDetail $detail): bool
    {
        $deadline = $this->deadline($payment, $payment->order);
        if ($deadline === null) {
            return true;
        }

        if ($this->confirmationGrace->isActive($payment, $payment->order)) {
            return false;
        }

        return $deadline->isPast();
    }

    private function minimumConfirmations(?PaymentBscDetail $detail = null): int
    {
        return max(
            ManualPaymentSetting::DEFAULT_BSC_MIN_CONFIRMATIONS,
            min(
                100,
                (int) ($detail?->required_confirmations ?: ManualPaymentSetting::DEFAULT_BSC_MIN_CONFIRMATIONS),
            ),
        );
    }

    private function confirmationGraceMinutes(?PaymentBscDetail $detail = null): int
    {
        return max(
            0,
            min(
                60,
                (int) ($detail?->confirmation_grace_minutes ?? ManualPaymentSetting::DEFAULT_BSC_CONFIRMATION_GRACE_MINUTES),
            ),
        );
    }

    private function requiresFinalizedBlock(?PaymentBscDetail $detail = null): bool
    {
        return (bool) ($detail?->requires_finalized_block ?? false);
    }

    private function blockNumber(mixed $value): ?int
    {
        $value = strtolower(trim((string) $value));
        if (preg_match('/^0x[0-9a-f]+$/', $value) !== 1) {
            return null;
        }

        $hex = ltrim(substr($value, 2), '0');
        if ($hex === '') {
            return 0;
        }
        if (strlen($hex) > 16) {
            return null;
        }

        return hexdec($hex);
    }

    private function blockTimestamp(mixed $value): ?Carbon
    {
        $seconds = $this->blockNumber($value);
        if ($seconds === null || $seconds < 0) {
            return null;
        }

        return Carbon::createFromTimestampUTC($seconds);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? ''), ['23000', '23505'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }

    private function eventIdempotencyKey(string $transactionHash): string
    {
        return substr(hash('sha256', strtolower($transactionHash)), 0, 64);
    }

    private function validConfiguredSnapshot(PaymentBscDetail $detail): bool
    {
        return (int) config('services.bsc.chain_id', 56) === 56
            && strtolower(trim((string) config('services.bsc.usdt_contract'))) === BscReadiness::APPROVED_USDT_CONTRACT
            && (int) $detail->chain_id === 56
            && strtolower((string) $detail->token_contract) === BscReadiness::APPROVED_USDT_CONTRACT
            && (int) $detail->token_decimals >= 6;
    }
}
