<?php

namespace App\Services\KlikQris;

use App\Enums\OrderStatus;
use App\Enums\PaymentEventType;
use App\Enums\PaymentStatus;
use App\Enums\StoreBalanceTopUpStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\StoreBalanceTopUp;
use App\Models\StoreBalanceTopUpEvent;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;
use App\Services\OrderLifecycle;
use App\Services\StoreBalance\StoreBalanceTopUpService;
use App\Support\DogfoodTiming;
use App\Support\PaymentProvider;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use UnexpectedValueException;

class KlikQrisCallbackProcessor
{
    public function __construct(
        private readonly OrderLifecycle $orders,
        private readonly KlikQrisProviderAdapter $client,
        private readonly KlikQrisPaymentEventLogger $events,
        private readonly KlikQrisNativeQrisService $nativeQris,
        private readonly StoreBalanceTopUpEventLogger $topUpEvents,
        private readonly StoreBalanceTopUpService $topUps,
        private readonly ExternalMoneyReceiptWriter $receipts,
    ) {}

    /** @param array<mixed> $payload */
    public function authenticatesCallback(array $payload): bool
    {
        try {
            $callback = KlikQrisCallback::fromPayload($payload);
        } catch (UnexpectedValueException) {
            return false;
        }

        $payment = $this->findPayment($callback->orderId());

        if ($payment !== null) {
            return filled($payment->klikqris_transaction_signature)
                && hash_equals((string) $payment->klikqris_transaction_signature, $callback->signature());
        }

        $topUp = $this->findTopUp($callback->orderId());

        return $topUp !== null
            && $topUp->providerSignature() !== null
            && hash_equals((string) $topUp->providerSignature(), $callback->signature());
    }

    /** @param array<mixed> $payload */
    public function processCallback(array $payload): PaymentEvent|StoreBalanceTopUpEvent
    {
        $callback = KlikQrisCallback::fromPayload($payload);
        $payment = $this->findPayment($callback->orderId());
        if ($payment === null) {
            $topUp = $this->findTopUp($callback->orderId());
            if ($topUp !== null) {
                return $this->processTopUpCallback($callback, $topUp);
            }
        }

        $event = $this->events->logCallback($callback, $payment);

        if (! $callback->isSupportedStatus()) {
            if ($event->processed_at === null) {
                $event->update(['processed_at' => now()]);
            }

            return $event->fresh();
        }

        if (! $this->canVerifyCallback($callback, $payment)) {
            return $event;
        }

        try {
            $processedEvent = $this->nativeQris->tryWithPaymentLock($payment, function () use ($payment, $event): PaymentEvent {
                $transaction = $this->client->transactionStatus($payment);
                $this->logProviderObservation($payment, $transaction, 'callback');

                return $this->applyAuthoritativeTransaction($payment, $transaction, $event);
            });
        } catch (RuntimeException $exception) {
            if (! $exception->getPrevious() instanceof UnexpectedValueException) {
                throw $exception;
            }

            report($exception);

            return $event->fresh();
        }

        if ($processedEvent === null) {
            return $event->fresh();
        }

        return $processedEvent;
    }

    /**
     * Keep provider time and application observation time separate. A
     * provider-paid timestamp from the payload is not when this application
     * learned about it, and neither is the later paid-commit timestamp.
     */
    private function logProviderObservation(
        Payment $payment,
        KlikQrisTransaction $transaction,
        string $source,
    ): void {
        if (! DogfoodTiming::enabled()) {
            return;
        }

        DogfoodTiming::log('dogfood.telegram.payment_observed', [
            'payment_correlation_id' => DogfoodTiming::correlation($payment->getKey()),
            'order_correlation_id' => DogfoodTiming::correlation($payment->order_id),
            'provider' => PaymentProvider::KLIKQRIS,
            'observation_source' => $source,
            'provider_status' => $transaction->status(),
            'provider_paid_at' => $transaction->paidAt()?->toISOString(),
            'application_observed_at' => now()->toISOString(),
        ]);
    }

    private function canVerifyCallback(KlikQrisCallback $callback, ?Payment $payment): bool
    {
        if ($payment === null || ! $callback->isPaidTrigger() || ! $this->isEligiblePayment($payment)) {
            return false;
        }
        if ($payment->klikqris_pulse_live && ! $this->matchesPulsePaidCallback($callback, $payment->provider_reference)) {
            return false;
        }

        if ((int) $payment->amount !== $callback->amount()->rupiah()
            || $callback->totalAmount() < (int) $payment->amount) {
            return false;
        }

        return $payment->provider_total_payment === null
            || (int) $payment->provider_total_payment === $callback->totalAmount();
    }

    private function processTopUpCallback(KlikQrisCallback $callback, StoreBalanceTopUp $topUp): StoreBalanceTopUpEvent
    {
        $event = $this->topUpEvents->findCallback($callback);
        if ($event?->processed_at !== null) {
            return $event->fresh();
        }

        if (! $callback->isSupportedStatus()) {
            $event ??= $this->topUpEvents->logCallback($callback, $topUp);
            $event->update(['processed_at' => now()]);

            return $event->fresh();
        }

        if (! $this->authenticatesTopUpCallback($callback, $topUp)) {
            return ($event ?? $this->topUpEvents->logCallback($callback, $topUp))->fresh();
        }

        if ($topUp->status === StoreBalanceTopUpStatus::Compensated) {
            return $this->topUps->recordCompensatedCallback($topUp, $callback);
        }

        if ($topUp->status === StoreBalanceTopUpStatus::Paid && $topUp->settled_provider !== PaymentProvider::MANUAL) {
            return $this->topUps->recordSettledCallback($topUp, $callback);
        }

        if (! $this->canVerifyTopUpCallback($callback, $topUp)) {
            return ($event ?? $this->topUpEvents->logCallback($callback, $topUp))->fresh();
        }

        $processedEvent = null;
        try {
            $this->nativeQris->reconcileTopUp(
                $topUp,
                function (StoreBalanceTopUp $current, KlikQrisTransaction $transaction) use ($callback, &$processedEvent): void {
                    $processedEvent = $this->topUps->settleAuthoritativeTransaction(
                        $current,
                        $transaction,
                        fn (StoreBalanceTopUp $lockedTopUp): StoreBalanceTopUpEvent => $this->topUpEvents->logCallback($callback, $lockedTopUp),
                    );
                },
            );
        } catch (RuntimeException $exception) {
            if (! $exception->getPrevious() instanceof UnexpectedValueException) {
                throw $exception;
            }

            report($exception);

            return ($event ?? $this->topUpEvents->logCallback($callback, $topUp))->fresh();
        }

        if ($processedEvent instanceof StoreBalanceTopUpEvent) {
            return $processedEvent;
        }

        $event ??= $this->topUpEvents->findCallback($callback)
            ?? $this->topUpEvents->logCallback($callback, $topUp);

        return $event->fresh();
    }

    private function authenticatesTopUpCallback(KlikQrisCallback $callback, StoreBalanceTopUp $topUp): bool
    {
        $stored = $topUp->providerSignature();

        return $stored !== null && hash_equals($stored, $callback->signature());
    }

    private function canVerifyTopUpCallback(KlikQrisCallback $callback, StoreBalanceTopUp $topUp): bool
    {
        if (! $callback->isPaidTrigger()
            || strtolower(trim((string) $topUp->provider)) !== PaymentProvider::KLIKQRIS
            || ($topUp->status === StoreBalanceTopUpStatus::Paid && $topUp->settled_provider !== PaymentProvider::MANUAL)
            || in_array($topUp->status, [
                StoreBalanceTopUpStatus::Compensated,
            ], true)) {
            return false;
        }

        if ((int) $topUp->amount !== $callback->amount()->rupiah()
            || $callback->totalAmount() < (int) $topUp->amount) {
            return false;
        }
        if ($topUp->klikqris_pulse_live && ! $this->matchesPulsePaidCallback($callback, $topUp->provider_reference)) {
            return false;
        }

        return $topUp->provider_total_payment === null
            || (int) $topUp->provider_total_payment === $callback->totalAmount();
    }

    private function matchesPulsePaidCallback(KlikQrisCallback $callback, ?string $reference): bool
    {
        $payload = $callback->sanitizedPayload();

        return $callback->status() === 'PAID'
            && ($payload['channel'] ?? null) === 'qris'
            && ($reference === null || ($payload['reference_no'] ?? null) === $reference);
    }

    public function processReconciliationForTopUp(
        StoreBalanceTopUp $topUp,
        KlikQrisTransaction $transaction,
    ): StoreBalanceTopUpEvent {
        $transaction->assertMatchesTopUp($topUp);
        $signaturePersisted = $this->nativeQris->persistAuthoritativeTopUp($topUp, $transaction);
        $topUp->refresh();

        if (! $signaturePersisted) {
            return $this->topUpEvents->logReconciliation($transaction, $topUp)->fresh();
        }

        return $this->topUps->settleAuthoritativeTransaction(
            $topUp,
            $transaction,
            fn (StoreBalanceTopUp $lockedTopUp): StoreBalanceTopUpEvent => $this->topUpEvents->logReconciliation($transaction, $lockedTopUp),
        );
    }

    public function processReconciliationForPayment(Payment $payment, KlikQrisTransaction $transaction): PaymentEvent
    {
        $transaction->assertMatches($payment);
        $this->logProviderObservation($payment, $transaction, 'reconciliation');
        $signaturePersisted = $this->nativeQris->persistAuthoritativeTransactionSignature($payment, $transaction);
        $event = $this->events->logReconciliation($transaction, $payment);

        return $signaturePersisted ? $this->applyAuthoritativeTransaction($payment, $transaction, $event) : $event->fresh();
    }

    public function reconcilePayment(Payment $payment): PaymentEvent
    {
        return $this->processReconciliationForPayment(
            $payment,
            $this->client->transactionStatus($payment),
        );
    }

    private function applyAuthoritativeTransaction(Payment $payment, KlikQrisTransaction $transaction, PaymentEvent $event): PaymentEvent
    {
        try {
            $transaction->assertMatches($payment);
        } catch (UnexpectedValueException) {
            return $event->fresh();
        }

        $pulseExpiry = KlikQrisPulse::uses($transaction->environment(), $payment)
            && $event->event_type === PaymentEventType::Reconciliation
            && $transaction->status() === 'EXPIRED';
        if (($transaction->isSuccess() || $pulseExpiry) && $transaction->totalAmount() < (int) $payment->amount) {
            return $event->fresh();
        }
        $this->nativeQris->recordAuthoritativeStatusObserved($payment, $transaction);

        if ($transaction->isSuccess()) {
            $payment = $this->persistRecoveredOutcomeUnknownSuccess($payment, $transaction);
        }

        if (! $pulseExpiry && (! $this->isProcessablePayment($payment) || ! $transaction->isSuccess())) {
            return $event->fresh();
        }

        return DB::transaction(function () use ($payment, $transaction, $event, $pulseExpiry): PaymentEvent {
            $order = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $lockedEvent = PaymentEvent::query()
                ->whereKey($event->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedEvent->processed_at !== null) {
                return $lockedEvent->fresh();
            }

            if ($pulseExpiry) {
                $transaction->assertMatches($lockedPayment);
                if ($lockedPayment->status === PaymentStatus::Pending && $order->order_status === OrderStatus::PendingPayment) {
                    $this->orders->applyPaymentExpired($lockedPayment);
                }

                $lockedEvent->update(['processed_at' => now()]);

                return $lockedEvent->fresh();
            }

            if ($lockedPayment->status === PaymentStatus::Paid) {
                $lockedEvent->update(['processed_at' => now()]);

                return $lockedEvent->fresh();
            }

            // The global receipt registry owns the physical money identity:
            // an already claimed or held receipt never marks this payment paid.
            $transaction->assertMatches($lockedPayment);
            if ($this->receipts->claimProviderPayment(
                $lockedPayment,
                verifiedPaidAt: $transaction->paidAt(),
                verifiedExpiresAt: $transaction->expiresAt(),
                environment: $transaction->environment(),
                verifiedGrossAmount: $transaction->totalAmount(),
            )->isHeld()) {
                return $lockedEvent->fresh();
            }

            $this->orders->applyPaymentPaid($lockedPayment);

            $lockedEvent->update(['processed_at' => now()]);

            return $lockedEvent->fresh();
        }, 5);
    }

    private function persistRecoveredOutcomeUnknownSuccess(Payment $payment, KlikQrisTransaction $transaction): Payment
    {
        if (! $this->isRecoverableOutcomeUnknownPayment($payment, $transaction)) {
            return $payment;
        }

        $providerTotal = $transaction->totalAmount();
        $paymentUpdates = [
            'provider_payload' => $transaction->sanitizedPayload(),
            'provider_fee' => $providerTotal >= (int) $payment->amount ? $providerTotal - (int) $payment->amount : null,
            'provider_total_payment' => $providerTotal,
            'provider_payment_method' => 'qris',
            'provider_create_state' => 'provider_SUCCESS',
            'provider_create_last_error' => null,
        ];
        if (KlikQrisPulse::uses($transaction->environment(), $payment)) {
            $paymentUpdates['provider_reference'] = $transaction->providerReference();
        }

        if (filled($transaction->qrisUrl())
            && KlikQrisTransaction::isAllowedQrisUrl($transaction->qrisUrl(), environment: $transaction->environment())) {
            $paymentUpdates['provider_qris_url'] = $transaction->qrisUrl();
        }

        $payment->update($paymentUpdates);

        return $payment->fresh();
    }

    private function isRecoverableOutcomeUnknownPayment(Payment $payment, KlikQrisTransaction $transaction): bool
    {
        return strtolower(trim((string) $payment->provider)) === PaymentProvider::KLIKQRIS
            && in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Expired, PaymentStatus::Failed], true)
            && in_array($payment->provider_create_state, ['outcome_unknown', 'provider_SUCCESS'], true)
            && $transaction->totalAmount() >= (int) $payment->amount;
    }

    private function isProcessablePayment(Payment $payment): bool
    {
        if ($this->isEligiblePayment($payment)) {
            return $payment->provider_total_payment !== null
                && (int) $payment->provider_total_payment >= (int) $payment->amount;
        }

        return strtolower(trim((string) $payment->provider)) === PaymentProvider::KLIKQRIS
            && $payment->status === PaymentStatus::Paid
            && strtolower(trim((string) $payment->provider_payment_method)) === 'qris'
            && $payment->provider_total_payment !== null;
    }

    private function isEligiblePayment(Payment $payment): bool
    {
        return strtolower(trim((string) $payment->provider)) === PaymentProvider::KLIKQRIS
            && in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Expired, PaymentStatus::Failed], true)
            && strtolower(trim((string) $payment->provider_payment_method)) === 'qris'
            && ($payment->provider_total_payment !== null || $this->nativeQris->isCustomerStatusRefreshable($payment));
    }

    private function findTopUp(string $merchantRef): ?StoreBalanceTopUp
    {
        return StoreBalanceTopUp::query()
            ->where('provider', PaymentProvider::KLIKQRIS)
            ->where('merchant_ref', $merchantRef)
            ->first();
    }

    private function findPayment(string $merchantRef): ?Payment
    {
        return Payment::query()
            ->where('provider', PaymentProvider::KLIKQRIS)
            ->where('merchant_ref', $merchantRef)
            ->first();
    }
}
