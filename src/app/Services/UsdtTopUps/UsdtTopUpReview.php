<?php

namespace App\Services\UsdtTopUps;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerUsdtBalanceEntry;
use App\Models\CustomerUsdtDepositReceiver;
use App\Models\CustomerUsdtFundingReservation;
use App\Models\CustomerUsdtTopUp;
use App\Models\UsdtBscRailInvoice;
use App\Models\UsdtSharedTopUpReceiver;
use App\Models\UsdtTopUpReviewRequest;
use App\Models\User;
use App\Services\Binance\BinancePayTransaction;
use App\Services\Binance\BinanceTransactionHistoryReader;
use App\Services\Bsc\BscChainFacts;
use App\Services\Bsc\BscFinalReceiptInspector;
use App\Services\Bsc\BscReadiness;
use App\Services\Bsc\BscTokenAmount;
use App\Services\Bsc\BscTransactionHash;
use App\Services\Bsc\BscTransferEvidence;
use App\Services\Bsc\BscVerificationRpcClientInterface;
use App\Services\MoneyReceipts\ExternalMoneyReceiptClaims;
use App\Services\MoneyReceipts\MoneyReceiptAlias;
use App\Services\MoneyReceipts\MoneyReceiptIdentity;
use App\Services\MoneyReceipts\MoneyReceiptParentClaim;
use App\Services\MoneyReceipts\MoneyReceiptTarget;
use App\Services\MoneyReceipts\VerifiedMoneyReceipt;
use App\Services\StoreBalance\BalanceAdjustmentPasswordConfirmation;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\Telegram\UsdtTopUpOutbound;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Services\UsdtBalance\VerifiedUsdtFunding;
use App\Services\UsdtFunding\CustomerUsdtFundingReservationService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** One Owner-confirmed resolution backed by freshly verified external money. */
final class UsdtTopUpReview
{
    public function __construct(
        private readonly BscVerificationRpcClientInterface $rpc,
        private readonly BscFinalReceiptInspector $inspector,
        private readonly SharedBscReceiptInspector $sharedInspector,
        private readonly BscTokenAmount $amounts,
        private readonly BalanceAdjustmentPasswordConfirmation $passwords,
        private readonly CustomerUsdtBalanceLedger $ledger,
        private readonly ExternalMoneyReceiptClaims $receipts,
        private readonly CustomerUsdtFundingReservationService $reservations,
        private readonly UsdtTopUpOutbound $outbound,
        private readonly BinanceTransactionHistoryReader $binanceHistory,
        private readonly TelegramOutboundEffectService $effects,
    ) {}

    /** Trusted authenticated Customer adapter supplies actor; Owner cannot choose a beneficiary. */
    public function authorizeExternalReturn(Customer $actor, string $topUpId, string $amountDecimal,
        string $destinationAddress, string $nonce): object
    {
        $this->outsideTransaction();
        $amount = UsdtMicroAmount::fromDecimalString($amountDecimal);
        $destinationAddress = strtolower($destinationAddress);
        if (preg_match('/\A0x[0-9a-f]{40}\z/', $destinationAddress) !== 1
            || $destinationAddress === '0x'.str_repeat('0', 40) || preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/', $nonce) !== 1) {
            throw new DomainException('Invalid Customer return destination or nonce.');
        }

        return DB::transaction(function () use ($actor, $topUpId, $amount, $destinationAddress, $nonce): object {
            Customer::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $target = CustomerUsdtTopUp::query()->whereKey($topUpId)->where('customer_id', $actor->id)->lockForUpdate()->first();
            if ($target === null) {
                throw new AuthorizationException('Customer does not own this USDT target.');
            }
            if ($target->rail === 'bsc_shared') {
                throw new DomainException('Shared BSC review does not support external returns.');
            }
            $existing = DB::table('usdt_top_up_external_return_authorizations')->where('customer_id', $actor->id)->where('nonce', $nonce)->first();
            if ($existing !== null) {
                if ($existing->top_up_id !== $topUpId || (int) $existing->amount_micro !== $amount->units()
                    || $existing->destination_address !== $destinationAddress) {
                    throw new DomainException('Customer external-return authorization nonce replay differs.');
                }

                return $existing;
            }
            if (DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $topUpId)->exists()) {
                throw new DomainException('USDT target already resolved.');
            }
            $invoice = $this->invoice($target);
            if ($destinationAddress === $invoice->receiver_address) {
                throw new DomainException('External return must leave the custody receiver.');
            }
            $id = (string) Str::uuid();
            DB::table('usdt_top_up_external_return_authorizations')->insert(['id' => $id, 'top_up_id' => $topUpId,
                'customer_id' => $actor->id, 'amount_micro' => $amount->units(), 'chain_id' => $invoice->chain_id,
                'token_contract' => $invoice->token_contract, 'destination_address' => $destinationAddress,
                'nonce' => $nonce, 'created_at' => now()]);

            return DB::table('usdt_top_up_external_return_authorizations')->where('id', $id)->firstOrFail();
        }, 5);
    }

    public function requestShared(User $actor, string $topUpId, string $reason, ?string $transactionHash = null): UsdtTopUpReviewRequest
    {
        $this->outsideTransaction();
        $this->owner($actor);
        $target = CustomerUsdtTopUp::query()->findOrFail($topUpId);
        if ($target->rail !== 'bsc_shared') {
            throw new DomainException('Shared BSC target required.');
        }
        $candidates = DB::table('customer_usdt_top_up_inbox as inbox')
            ->join('customer_usdt_top_up_evidence as evidence', 'evidence.inbox_id', '=', 'inbox.id')
            ->where('inbox.top_up_id', $topUpId)->where('evidence.top_up_id', $topUpId)
            ->where('evidence.reason', 'canonical_final_amount_mismatch');
        if ($transactionHash !== null) {
            $candidates->where('inbox.tx_hash', $this->hash($transactionHash));
        }
        $rows = $candidates->orderByDesc('evidence.id')->get(['inbox.tx_hash', 'evidence.chain_evidence']);
        if ($rows->pluck('tx_hash')->unique()->count() !== 1) {
            throw new DomainException('A single Customer-submitted finalized mismatch is required; select a transaction if ambiguous.');
        }
        $row = $rows->first();
        $payload = json_decode($row->chain_evidence, true, 512, JSON_THROW_ON_ERROR);
        $amount = UsdtMicroAmount::fromRawTokenUnits((string) ($payload['amount_units'] ?? ''), 18);

        return $this->request($actor, $topUpId, 'settled', $amount->decimal(), $row->tx_hash, $reason);
    }

    public function request(User $actor, string $topUpId, string $decision, string $amountDecimal,
        string $transactionHash, string $reason, ?string $refundTransactionHash = null,
        ?string $refundAuthorizationId = null): UsdtTopUpReviewRequest
    {
        $this->outsideTransaction();
        $actor = $this->owner($actor);
        $target = CustomerUsdtTopUp::query()->findOrFail($topUpId);
        if ($target->rail === 'binance_pay') {
            if ($refundTransactionHash !== null || $refundAuthorizationId !== null) {
                throw new DomainException('Binance review does not support external refund evidence.');
            }

            return $this->requestBinance($actor, $target, $decision, $amountDecimal, $transactionHash, $reason);
        }
        if ($target->rail === 'bsc_shared' && ($decision !== 'settled' || $refundTransactionHash !== null || $refundAuthorizationId !== null)) {
            throw new DomainException('Shared BSC review supports deposit settlement only.');
        }
        if ($target->rail === 'bsc_shared' && mb_strlen(trim($reason)) < 20) {
            throw new DomainException('An Owner attribution basis describing independent corroboration is required.');
        }
        if (! in_array($decision, ['settled', 'resolved_by_compensation', 'externally_refunded'], true)
            || trim($reason) === '' || mb_strlen($reason) > 1000) {
            throw new DomainException('Invalid USDT review decision or reason.');
        }
        $amount = UsdtMicroAmount::fromDecimalString($amountDecimal);
        $hash = $this->hash($transactionHash);
        $refundAddress = null;
        if ($decision === 'externally_refunded') {
            $refundTransactionHash = $this->hash($refundTransactionHash ?? '');
            $authorization = DB::table('usdt_top_up_external_return_authorizations')->where('id', $refundAuthorizationId)
                ->where('top_up_id', $topUpId)->where('amount_micro', $amount->units())->first();
            if ($authorization === null) {
                throw new DomainException('Authenticated Customer external-return authorization required.');
            }
            $refundAddress = $authorization->destination_address;
            if (preg_match('/\A0x[0-9a-f]{40}\z/', $refundAddress) !== 1 || $hash === $refundTransactionHash) {
                throw new DomainException('External refund requires a distinct outbound transaction and sender address.');
            }
        } elseif ($refundTransactionHash !== null || $refundAuthorizationId !== null) {
            throw new DomainException('Outbound evidence is only valid for external refund.');
        }
        $invoice = $this->invoice($target);
        if ($decision !== 'externally_refunded' && $amount->units() <= (int) $target->fee_micro) {
            throw new DomainException('Actual deposit does not cover the original application fee.');
        }
        $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->firstOrFail();
        $checkpoint = DB::table('usdt_bsc_scan_checkpoints')->where('receiver_id', $target->receiver_id)->first();
        $evidence = $target->rail === 'bsc_shared'
            ? $this->inspectShared($target, $hash, $amount)
            : $this->inspect($invoice, $hash, $amount, $invoice->receiver_address);
        $this->attribution($target, $evidence);
        $refund = null;
        if ($decision === 'externally_refunded') {
            if ((int) $authorization->customer_id !== (int) $target->customer_id
                || (int) $authorization->chain_id !== $invoice->chain_id || $authorization->token_contract !== $invoice->token_contract) {
                throw new DomainException('External-return authorization does not match the immutable target.');
            }
            $refund = $this->inspect($invoice, $refundTransactionHash, $amount, $refundAddress,
                $evidence->blockTimestamp->timestamp);
            if ($refund->fromAddress !== $invoice->receiver_address) {
                throw new DomainException('External refund must originate from the permanently bound receiver.');
            }
        }
        $attributes = ['id' => (string) Str::uuid(), 'top_up_id' => $target->id,
            'owner_user_id' => $actor->id, 'decision' => $decision, 'amount_micro' => $amount->units(),
            'transaction_hash' => $hash, 'refund_transaction_hash' => $refundTransactionHash,
            'refund_address' => $refundAddress, 'refund_authorization_id' => $refundAuthorizationId, 'reason' => trim($reason), 'version' => 1,
            'work_version' => (int) $work->version, 'checkpoint_version' => $checkpoint?->version,
            'target_fingerprint' => $target->request_fingerprint,
            'session_binding' => hash('sha256', request()->session()->getId()),
            'credential_binding' => hash('sha256', $actor->password),
            'chain_evidence' => $evidence->sanitizedPayload(), 'refund_evidence' => $refund?->sanitizedPayload(),
            'created_at' => now(), 'expires_at' => now()->addMinutes(5)];
        $attributes['fingerprint'] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $target, $attributes): UsdtTopUpReviewRequest {
            $this->owner($actor);
            Customer::query()->whereKey($target->customer_id)->lockForUpdate()->firstOrFail();
            CustomerUsdtTopUp::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            if ($target->rail === 'bsc_shared') {
                $this->sharedBinding($target, $attributes['transaction_hash'], true);
            } else {
                $receiver = CustomerUsdtDepositReceiver::query()->whereKey($target->receiver_id)->lockForUpdate()->firstOrFail();
                if ((int) $receiver->customer_id !== (int) $target->customer_id || $receiver->verified_at === null
                    || $receiver->address_normalized !== $target->payment_snapshot['receiver_address']) {
                    throw new DomainException('Permanent receiver binding unavailable.');
                }
            }
            $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->lockForUpdate()->firstOrFail();
            $reservation = CustomerUsdtFundingReservation::query()->whereKey($target->reservation_id)->lockForUpdate()->firstOrFail();
            $checkpoint = DB::table('usdt_bsc_scan_checkpoints')->where('receiver_id', $target->receiver_id)->lockForUpdate()->first();
            if ($reservation->resolved_at !== null || (int) $work->version !== $attributes['work_version']
                || ($checkpoint?->version) != $attributes['checkpoint_version'] || $checkpoint?->review_reason !== null
                || DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->exists()) {
                throw new DomainException('USDT target resolved or evidence changed; request a fresh preview.');
            }
            $preview = new UsdtTopUpReviewRequest;
            $preview->forceFill($attributes)->save();

            return $preview;
        }, 5);
    }

    public function confirm(User $actor, string $requestId, string $fingerprint, int $version, string $password): object
    {
        $this->outsideTransaction();
        $preview = UsdtTopUpReviewRequest::query()->findOrFail($requestId);
        $this->binding($actor, $preview, $fingerprint, $version);
        $existing = DB::table('customer_usdt_top_up_resolutions')->where('review_request_id', $requestId)->first();
        if ($existing !== null) {
            return $existing;
        }
        $target = CustomerUsdtTopUp::query()->findOrFail($preview->top_up_id);
        if ($target->rail === 'binance_pay') {
            return $this->confirmBinance($actor, $preview, $target, $fingerprint, $version, $password);
        }
        $invoice = $this->invoice($target);
        $amount = UsdtMicroAmount::fromUnits($preview->amount_micro);
        // Fresh RPC before KDF/money locks, never in retry closures.
        $evidence = $target->rail === 'bsc_shared'
            ? $this->inspectShared($target, $preview->transaction_hash, $amount)
            : $this->inspect($invoice, $preview->transaction_hash, $amount, $invoice->receiver_address);
        $this->attribution($target, $evidence);
        $refund = $preview->decision === 'externally_refunded'
            ? $this->inspect($invoice, $preview->refund_transaction_hash, $amount, $preview->refund_address,
                $evidence->blockTimestamp->timestamp) : null;
        if (! $this->matchesPreviewEvidence($evidence, $preview->chain_evidence)
            || ! $this->matchesPreviewEvidence($refund, $preview->refund_evidence)) {
            throw new DomainException('External evidence changed; request a fresh preview.');
        }
        $authority = $this->passwords->verify($this->owner($actor), $password, $preview);
        try {
            return DB::transaction(function () use ($actor, $preview, $fingerprint, $version, $authority, $target, $invoice, $evidence, $refund, $amount): object {
                $freshActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->binding($freshActor, $preview, $fingerprint, $version);
                $authority->assertMatches($preview);
                $customer = Customer::query()->whereKey($target->customer_id)->lockForUpdate()->firstOrFail();
                $this->ledger->lockForTransaction($customer);
                $lockedTarget = CustomerUsdtTopUp::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                $receiver = $target->rail === 'bsc_shared' ? null
                    : CustomerUsdtDepositReceiver::query()->whereKey($target->receiver_id)->lockForUpdate()->firstOrFail();
                $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->lockForUpdate()->firstOrFail();
                $reservation = CustomerUsdtFundingReservation::query()->whereKey($target->reservation_id)->lockForUpdate()->firstOrFail();
                $checkpoint = DB::table('usdt_bsc_scan_checkpoints')->where('receiver_id', $target->receiver_id)->lockForUpdate()->first();
                $existing = DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->first();
                if ($existing !== null) {
                    if ($existing->review_request_id === $preview->id) {
                        $this->passwords->consume($freshActor, $authority->token);

                        return $existing;
                    }
                    throw new DomainException('USDT target already has an economic resolution.');
                }
                if ($reservation->resolved_at !== null || (int) $work->version !== $preview->work_version
                    || ($checkpoint?->version) != $preview->checkpoint_version || $checkpoint?->review_reason !== null
                    || $lockedTarget->request_fingerprint !== $preview->target_fingerprint
                    || ($receiver !== null && ((int) $receiver->customer_id !== (int) $customer->id || $receiver->verified_at === null
                        || $receiver->address_normalized !== $invoice->receiver_address))) {
                    throw new DomainException('USDT review evidence or receiver changed.');
                }
                if ($target->rail === 'bsc_shared') {
                    $this->sharedBinding($lockedTarget, $evidence->txHash, true);
                }
                $this->attribution($lockedTarget, $evidence);
                $this->passwords->consume($freshActor, $authority->token);
                DB::table('customer_usdt_top_up_inbox')->insertOrIgnore(['top_up_id' => $target->id,
                    'tx_hash' => $evidence->txHash, 'state' => 'review', 'attempts' => 0, 'next_check_at' => now(), 'created_at' => now()]);
                $inbox = DB::table('customer_usdt_top_up_inbox')->where('top_up_id', $target->id)->where('tx_hash', $evidence->txHash)->firstOrFail();
                $evidenceId = DB::table('customer_usdt_top_up_evidence')->insertGetId(['top_up_id' => $target->id,
                    'inbox_id' => $inbox->id, 'version' => (int) $work->evidence_version + 1, 'status' => 'verified',
                    'reason' => 'owner_verified_resolution', 'chain_evidence' => json_encode($evidence->sanitizedPayload(), JSON_THROW_ON_ERROR), 'created_at' => now()]);
                $receiptId = $this->claim($customer, $target, $invoice, $evidence);
                $refundReceiptId = $refund === null ? null : $this->claim($customer, $target, $invoice, $refund, true);
                $entry = null;
                if ($refund === null) {
                    // Revised amount is actual received principal less immutable application fee.
                    $principal = UsdtMicroAmount::fromUnits($amount->units() - (int) $target->fee_micro);
                    $result = $this->ledger->creditVerifiedTopUp($customer,
                        new VerifiedUsdtFunding($customer->id, $principal, $target->id, (string) $receiptId, (string) $evidenceId, $preview->id, $authority),
                        'usdt-top-up:'.$target->id);
                    $entry = CustomerUsdtBalanceEntry::query()->findOrFail($result->entryId);
                }
                $late = $target->expires_at->isPast() || $evidence->blockTimestamp->timestamp > $invoice->expires_at_epoch;
                DB::table('customer_usdt_top_up_resolutions')->insert(['top_up_id' => $target->id,
                    'kind' => $preview->decision, 'receipt_id' => $receiptId, 'refund_receipt_id' => $refundReceiptId,
                    'entry_id' => $entry?->id, 'evidence_id' => $evidenceId, 'review_request_id' => $preview->id,
                    'resolved_amount_micro' => $amount->units(), 'late' => $late, 'created_at' => now()]);
                if ($entry !== null) {
                    if ($target->fee_micro > 0) {
                        DB::table('customer_usdt_top_up_fee_events')->insert(['top_up_id' => $target->id,
                            'receipt_id' => $receiptId, 'amount_micro' => $target->fee_micro, 'created_at' => now()]);
                    }
                    $this->reservations->markReviewedSettled($customer, $target->reservation_id, $entry->id, $target->id, $preview->id);
                    $this->outbound->recordReceipt($target, $entry, $late);
                } else {
                    $reservation->forceFill(['state' => 'released', 'resolved_at' => now(),
                        'resolution_kind' => 'externally_returned', 'resolution_reference' => $preview->id,
                        'resolution_actor' => 'owner:'.$freshActor->id])->save();
                }
                DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->update([
                    'state' => $preview->decision, 'version' => (int) $work->version + 1,
                    'evidence_version' => (int) $work->evidence_version + 1, 'lease_token' => null, 'lease_until' => null,
                    'last_error' => null, 'next_check_at' => now()->addMinute(), 'updated_at' => now()]);
                AuditLog::create(['user_id' => $freshActor->id, 'action' => 'usdt_top_up.review_resolved',
                    'subject_type' => CustomerUsdtTopUp::class, 'subject_id' => $target->id,
                    'new_values' => ['request_id' => $preview->id, 'decision' => $preview->decision,
                        'amount_micro' => (string) $amount->units(), 'entry_id' => $entry?->id, 'receipt_id' => $receiptId]]);

                return DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->firstOrFail();
            }, 5);
        } catch (Throwable $exception) {
            $this->passwords->release($actor, $authority->token);
            throw $exception;
        }
    }

    private function requestBinance(User $actor, CustomerUsdtTopUp $target, string $decision,
        string $amountDecimal, string $orderId, string $reason): UsdtTopUpReviewRequest
    {
        $orderId = trim($orderId);
        if (! in_array($decision, ['settled', 'rejected'], true) || trim($reason) === ''
            || mb_strlen($reason) > 1000 || $orderId === '' || strlen($orderId) > 191) {
            throw new DomainException('Invalid Binance review decision, Order ID or reason.');
        }
        $amount = UsdtMicroAmount::fromDecimalString($amountDecimal);
        $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->firstOrFail();
        $inspection = $this->inspectBinance($target, $orderId, $amount, $decision);
        $attributes = ['id' => (string) Str::uuid(), 'top_up_id' => $target->id,
            'owner_user_id' => $actor->id, 'decision' => $decision, 'amount_micro' => $amount->units(),
            'transaction_hash' => null, 'provider_reference' => $orderId, 'reason' => trim($reason), 'version' => 1,
            'work_version' => (int) $work->version, 'target_fingerprint' => $target->request_fingerprint,
            'session_binding' => hash('sha256', request()->session()->getId()),
            'credential_binding' => hash('sha256', $actor->password), 'chain_evidence' => $inspection['evidence'],
            'created_at' => now(), 'expires_at' => now()->addMinutes(5)];
        $attributes['fingerprint'] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $target, $attributes): UsdtTopUpReviewRequest {
            $this->owner($actor);
            Customer::query()->whereKey($target->customer_id)->lockForUpdate()->firstOrFail();
            CustomerUsdtTopUp::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->lockForUpdate()->firstOrFail();
            $reservation = CustomerUsdtFundingReservation::query()->whereKey($target->reservation_id)->lockForUpdate()->firstOrFail();
            $this->assertBinanceReviewable($target, $work, $reservation, $attributes['work_version']);
            $preview = new UsdtTopUpReviewRequest;
            $preview->forceFill($attributes)->save();

            return $preview;
        }, 5);
    }

    private function inspectBinance(CustomerUsdtTopUp $target, string $orderId, UsdtMicroAmount $amount, string $decision): array
    {
        try {
            // Late deposits require an extended lookup, not relaxed automatic settlement.
            $history = $this->binanceHistory->read($target->created_at->getTimestampMs(), now()->getTimestampMs(), fresh: true);
        } catch (Throwable $error) {
            throw new DomainException('Fresh Binance verification unavailable.', previous: $error);
        }
        if (! $history->complete) {
            throw new DomainException('Fresh Binance history is incomplete.');
        }
        $matches = [];
        foreach ($history->transactions as $payload) {
            $transaction = BinancePayTransaction::fromPayload($payload);
            if ($transaction !== null && $transaction->matchesSubmittedOrderId($orderId) !== false) {
                $rawStatus = $payload['status'] ?? $payload['transactionStatus'] ?? '';
                $status = is_string($rawStatus) ? strtoupper(trim($rawStatus)) : '';
                $matches[] = ['transaction' => $transaction, 'evidence' => $transaction->sanitizedPayload() + [
                    'order_identity' => hash('sha256', $transaction->orderId()),
                    'transaction_identity' => hash('sha256', $transaction->transactionId()),
                    'status' => $status]];
            }
        }
        if (count($matches) !== 1) {
            throw new DomainException('One fresh authoritative Binance Order ID is required.');
        }
        $inspection = $matches[0];
        $transaction = $inspection['transaction'];
        if ($transaction->amountMicro() !== $amount->units()) {
            throw new DomainException('Review amount differs from the fresh provider amount.');
        }
        if ($decision === 'settled') {
            $snapshot = $target->payment_snapshot;
            if (! in_array($inspection['evidence']['status'], ['SUCCESS', 'COMPLETED', 'PAID'], true)
                || $transaction->currency() !== 'USDT'
                || ! $transaction->isIncomingToConfiguredReceiver($snapshot['receiver_pay_id'] ?? null, $snapshot['receiver_uid'] ?? null)
                || $transaction->transactionTimeMs() < $target->created_at->getTimestampMs()
                || $transaction->transactionTimeMs() > now()->getTimestampMs()
                || $amount->units() <= (int) $target->fee_micro) {
                throw new DomainException('Binance transfer is not eligible for reviewed credit.');
            }
            if (CustomerUsdtTopUp::query()->where('customer_id', $target->customer_id)->where('rail', 'binance_pay')
                ->where('intent_id', '>', $target->intent_id)
                ->where('created_at', '<=', CarbonImmutable::createFromTimestampMs($transaction->transactionTimeMs()))->exists()) {
                throw new DomainException('Binance transfer belongs to a later payment window.');
            }
        }

        return $inspection;
    }

    private function assertBinanceReviewable(CustomerUsdtTopUp $target, object $work,
        CustomerUsdtFundingReservation $reservation, int $workVersion): void
    {
        if (! in_array($work->state, ['manual_review', 'expired_unresolved'], true)
            || (int) $work->version !== $workVersion || $reservation->resolved_at !== null
            || DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->exists()) {
            throw new DomainException('Binance target resolved or evidence changed; request a fresh preview.');
        }
    }

    private function confirmBinance(User $actor, UsdtTopUpReviewRequest $preview, CustomerUsdtTopUp $target,
        string $fingerprint, int $version, string $password): object
    {
        $amount = UsdtMicroAmount::fromUnits($preview->amount_micro);
        $inspection = $this->inspectBinance($target, $preview->provider_reference, $amount, $preview->decision);
        if ($inspection['evidence'] !== $preview->chain_evidence) {
            throw new DomainException('Binance evidence changed; request a fresh preview.');
        }
        $authority = $this->passwords->verify($this->owner($actor), $password, $preview);
        try {
            return DB::transaction(function () use ($actor, $preview, $target, $fingerprint, $version, $amount, $inspection, $authority): object {
                $freshActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->binding($freshActor, $preview, $fingerprint, $version);
                $authority->assertMatches($preview);
                $customer = Customer::query()->whereKey($target->customer_id)->lockForUpdate()->firstOrFail();
                if ($preview->decision === 'settled') {
                    $this->ledger->lockForTransaction($customer);
                }
                $lockedTarget = CustomerUsdtTopUp::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->lockForUpdate()->firstOrFail();
                $reservation = CustomerUsdtFundingReservation::query()->whereKey($target->reservation_id)->lockForUpdate()->firstOrFail();
                $existing = DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->first();
                if ($existing !== null && $existing->review_request_id === $preview->id) {
                    $this->passwords->consume($freshActor, $authority->token);

                    return $existing;
                }
                $this->assertBinanceReviewable($lockedTarget, $work, $reservation, $preview->work_version);
                if ($lockedTarget->request_fingerprint !== $preview->target_fingerprint) {
                    throw new DomainException('Binance target binding changed.');
                }
                $this->passwords->consume($freshActor, $authority->token);
                $transaction = $inspection['transaction'];
                DB::table('customer_usdt_top_up_inbox')->insertOrIgnore(['top_up_id' => $target->id,
                    'provider_reference' => $preview->provider_reference, 'tx_hash' => null,
                    'state' => 'review', 'attempts' => 0, 'next_check_at' => now(), 'created_at' => now()]);
                $inbox = DB::table('customer_usdt_top_up_inbox')->where('top_up_id', $target->id)
                    ->where('provider_reference', $preview->provider_reference)->firstOrFail();
                $evidenceId = DB::table('customer_usdt_top_up_evidence')->insertGetId(['top_up_id' => $target->id,
                    'inbox_id' => $inbox->id, 'version' => (int) $work->evidence_version + 1,
                    'status' => $preview->decision === 'settled' ? 'verified' : 'review',
                    'reason' => 'owner_verified_'.$preview->decision,
                    'chain_evidence' => json_encode($inspection['evidence'], JSON_THROW_ON_ERROR), 'created_at' => now()]);
                $receiptId = null;
                $entry = null;
                $late = $target->expires_at->isPast() || $transaction->transactionTimeMs() > $target->expires_at->getTimestampMs();
                $snapshot = $target->payment_snapshot;
                $claimable = $transaction->currency() === 'USDT'
                    && in_array($inspection['evidence']['status'], ['SUCCESS', 'COMPLETED', 'PAID'], true)
                    && $transaction->isIncomingToConfiguredReceiver($snapshot['receiver_pay_id'] ?? null, $snapshot['receiver_uid'] ?? null)
                    && $transaction->transactionTimeMs() <= now()->getTimestampMs();
                if ($claimable) {
                    $payId = $snapshot['receiver_pay_id'] ?? null;
                    $type = filled($payId) ? 'pay_id' : 'uid';
                    $receiver = filled($payId) ? $payId : ($snapshot['receiver_uid'] ?? '');
                    $identity = MoneyReceiptIdentity::binancePay($type, $receiver, $transaction->transactionId());
                    $aliases = $transaction->orderId() !== '' && $transaction->orderId() !== $transaction->transactionId()
                        ? [new MoneyReceiptAlias('binance_order_id', MoneyReceiptIdentity::binancePay($type, $receiver, $transaction->orderId()))] : [];
                    $receipt = new VerifiedMoneyReceipt($identity, 'customer:'.$customer->id, 'USDT',
                        (string) $amount->units(), 6, MoneyReceiptTarget::customerUsdtTopUp($target->id),
                        $transaction->sanitizedPayload(), $aliases);
                    if (! $this->receipts->claim($receipt)->allowsMoneyEffect()) {
                        throw new DomainException('Binance receipt is claimed for another economic target.');
                    }
                    $receiptId = DB::table('external_money_receipts')->where('canonical_key', $receipt->canonicalKey())->value('id');
                }
                if ($preview->decision === 'settled') {
                    $result = $this->ledger->creditVerifiedTopUp($customer,
                        new VerifiedUsdtFunding($customer->id, UsdtMicroAmount::fromUnits($amount->units() - $target->fee_micro),
                            $target->id, (string) $receiptId, (string) $evidenceId, $preview->id, $authority), 'usdt-top-up:'.$target->id);
                    $entry = CustomerUsdtBalanceEntry::query()->findOrFail($result->entryId);
                }
                DB::table('customer_usdt_top_up_resolutions')->insert(['top_up_id' => $target->id,
                    'kind' => $preview->decision, 'receipt_id' => $receiptId, 'entry_id' => $entry?->id,
                    'evidence_id' => $evidenceId, 'review_request_id' => $preview->id,
                    'resolved_amount_micro' => $amount->units(), 'late' => $late, 'created_at' => now()]);
                if ($entry !== null) {
                    if ($target->fee_micro > 0) {
                        DB::table('customer_usdt_top_up_fee_events')->insert(['top_up_id' => $target->id,
                            'receipt_id' => $receiptId, 'amount_micro' => $target->fee_micro, 'created_at' => now()]);
                    }
                    $this->reservations->markReviewedSettled($customer, $target->reservation_id, $entry->id, $target->id, $preview->id);
                    $this->outbound->recordReceipt($target, $entry, $late);
                } else {
                    $reservation->forceFill(['state' => 'released', 'resolved_at' => now(), 'resolution_kind' => 'rejected',
                        'resolution_reference' => $preview->id, 'resolution_actor' => 'owner:'.$freshActor->id])->save();
                }
                DB::table('customer_usdt_top_up_inbox')->where('id', $inbox->id)->update(['state' => $preview->decision]);
                DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->update([
                    'state' => $preview->decision, 'version' => (int) $work->version + 1,
                    'evidence_version' => (int) $work->evidence_version + 1, 'lease_token' => null, 'lease_until' => null,
                    'last_error' => null, 'next_check_at' => now()->addMinute(), 'updated_at' => now()]);
                AuditLog::create(['user_id' => $freshActor->id, 'action' => 'usdt_top_up.review_resolved',
                    'subject_type' => CustomerUsdtTopUp::class, 'subject_id' => $target->id,
                    'new_values' => ['request_id' => $preview->id, 'decision' => $preview->decision, 'rail' => 'binance_pay',
                        'amount_micro' => (string) $amount->units(), 'provider_currency' => $transaction->currency(),
                        'entry_id' => $entry?->id, 'receipt_id' => $receiptId]]);
                if ($entry === null) {
                    $this->effects->recordBalanceAdjustmentNotice('usdt-review:'.$preview->id, 'owner',
                        'Resolusi Binance USDT '.$target->id.': '.$preview->decision.'. Nominal provider '.$amount->decimal().' '.$transaction->currency().'.');
                }

                return DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->firstOrFail();
            }, 5);
        } catch (Throwable $error) {
            $this->passwords->release($actor, $authority->token);
            throw $error;
        }
    }

    private function inspect(UsdtBscRailInvoice $invoice, string $hash, UsdtMicroAmount $amount,
        string $receiver, ?int $startsAt = null): BscTransferEvidence
    {
        if ($this->rpc->chainId() !== $invoice->chain_id || $this->rpc->tokenDecimals($invoice->token_contract) !== $invoice->token_decimals) {
            throw new DomainException('RPC network/token mismatch.');
        }
        $receipt = $this->rpc->transactionReceipt($hash);
        $number = BscChainFacts::quantity($receipt['blockNumber'] ?? null);
        if ($number === null) {
            throw new DomainException('Authentic mined receipt required.');
        }
        $block = $this->rpc->blockByNumber($number);
        $head = $this->rpc->blockByNumber('latest');
        $finalized = $this->rpc->blockByNumber('finalized');
        $final = BscChainFacts::block($finalized);
        if ($final === null || BscChainFacts::block($this->rpc->blockByNumber($final['number'])) !== $final) {
            throw new DomainException('Canonical finality required.');
        }
        $inspection = $this->inspector->inspect($hash, $receipt, $block, $head, $finalized,
            $invoice->token_contract, $receiver, $this->amounts->expectedTokenUnits($amount->units(), $invoice->token_decimals),
            $invoice->token_decimals, $startsAt ?? $invoice->starts_at_epoch, PHP_INT_MAX, $invoice->minimum_confirmations);
        if (! $inspection->verified() || $inspection->evidence === null) {
            throw new DomainException('USDT review requires one authentic exactly representable finalized transfer: '.$inspection->reason);
        }

        return $inspection->evidence;
    }

    /** Confirmation count is a moving chain fact; transaction identity/finality facts remain bound. */
    private function matchesPreviewEvidence(?BscTransferEvidence $evidence, ?array $previewEvidence): bool
    {
        if ($evidence === null || $previewEvidence === null) {
            return $evidence === null && $previewEvidence === null;
        }

        $current = $evidence->sanitizedPayload();
        unset($current['confirmations'], $previewEvidence['confirmations']);

        return $current === $previewEvidence;
    }

    private function inspectShared(CustomerUsdtTopUp $target, string $hash, UsdtMicroAmount $amount): BscTransferEvidence
    {
        $this->sharedBinding($target, $hash, false);
        $inspection = $this->sharedInspector->inspect($hash, $target->payment_snapshot, $amount->units(), allowLate: true);
        if (! $inspection->verified() || $inspection->evidence === null) {
            throw new DomainException('USDT review requires one authentic exactly representable finalized transfer: '.$inspection->reason);
        }
        $stored = DB::table('customer_usdt_top_up_evidence as evidence')
            ->join('customer_usdt_top_up_inbox as inbox', 'inbox.id', '=', 'evidence.inbox_id')
            ->where('inbox.top_up_id', $target->id)->where('evidence.top_up_id', $target->id)
            ->where('inbox.tx_hash', $hash)->where('evidence.reason', 'canonical_final_amount_mismatch')
            ->orderByDesc('evidence.id')->value('evidence.chain_evidence');
        $payload = $stored === null ? null : json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        if (! $this->matchesPreviewEvidence($inspection->evidence, $payload)) {
            throw new DomainException('Customer-submitted transfer evidence changed; review is held.');
        }

        return $inspection->evidence;
    }

    private function sharedBinding(CustomerUsdtTopUp $target, ?string $hash, bool $lock): void
    {
        $snapshot = $target->payment_snapshot;
        $query = UsdtSharedTopUpReceiver::query()->whereKey($target->shared_receiver_id);
        $receiver = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! is_array($snapshot) || $receiver === null || $target->receiver_id !== null
            || (int) ($snapshot['shared_receiver_id'] ?? 0) !== (int) $receiver->getKey()
            || ($snapshot['receiver_address'] ?? null) !== $receiver->address_normalized
            || (int) ($snapshot['chain_id'] ?? 0) !== (int) $receiver->chain_id
            || ($snapshot['token_contract'] ?? null) !== $receiver->token_contract
            || (int) ($snapshot['token_decimals'] ?? 0) !== (int) $receiver->token_decimals
            || ($snapshot['requires_finalized_block'] ?? false) !== true) {
            throw new DomainException('Shared BSC receiver snapshot mismatch.');
        }
        if ($hash === null) {
            return;
        }
        $evidence = DB::table('customer_usdt_top_up_inbox as inbox')
            ->join('customer_usdt_top_up_evidence as evidence', 'evidence.inbox_id', '=', 'inbox.id')
            ->where('inbox.top_up_id', $target->id)->where('evidence.top_up_id', $target->id)
            ->where('inbox.tx_hash', $hash)->where('evidence.reason', 'canonical_final_amount_mismatch')->exists();
        $ambiguous = DB::table('customer_usdt_top_up_inbox')->where('tx_hash', $hash)
            ->where('top_up_id', '<>', $target->id)->exists();
        $receipt = DB::table('external_money_receipts')->where('chain_id', $snapshot['chain_id'])
            ->where('tx_hash', $hash)->where('target_type', MoneyReceiptTarget::customerUsdtTopUp($target->id)->type->value)
            ->where('target_id', $target->id)->where('beneficiary', 'customer:'.$target->customer_id)
            ->where('status', 'claimed')->first();
        $parent = $receipt === null ? null : DB::table('external_money_receipt_parent_claims')
            ->where('chain_id', $snapshot['chain_id'])->where('tx_hash', $hash)
            ->where('external_money_receipt_id', $receipt->id)->where('status', 'claimed')
            ->where('target_id', $target->id)->where('target_type', $receipt->target_type)->first();
        if (! $evidence || $ambiguous || $parent === null) {
            throw new DomainException('Customer submission or unambiguous receipt attribution unavailable.');
        }
    }

    private function invoice(CustomerUsdtTopUp $target): UsdtBscRailInvoice
    {
        if ($target->rail === 'bsc_shared') {
            $this->sharedBinding($target, null, false);
            $snapshot = $target->payment_snapshot;
            $invoice = new UsdtBscRailInvoice;
            $invoice->forceFill($snapshot);

            return $invoice;
        }
        $invoice = UsdtBscRailInvoice::query()->where('reference', $target->reference)->firstOrFail();
        $snapshot = $target->payment_snapshot;
        foreach (['chain_id', 'token_contract', 'token_decimals', 'custody_namespace', 'minimum_confirmations'] as $field) {
            if ($snapshot[$field] !== $invoice->$field) {
                throw new DomainException('Immutable invoice snapshot mismatch.');
            }
        }
        if ($invoice->receiver_address !== $snapshot['receiver_address'] || $invoice->customer_id !== (int) $target->customer_id
            || $invoice->receiver_id !== (int) $target->receiver_id || $invoice->payable_micro !== (int) $target->payable_micro
            || $invoice->chain_id !== 56 || $invoice->token_contract !== BscReadiness::APPROVED_USDT_CONTRACT
            || $invoice->token_decimals !== 18 || ! $invoice->requires_finalized_block) {
            throw new DomainException('USDT review requires a known immutable BSC invoice.');
        }

        return $invoice;
    }

    private function attribution(CustomerUsdtTopUp $target, BscTransferEvidence $evidence): void
    {
        if ($target->rail === 'bsc_shared') {
            $this->sharedBinding($target, $evidence->txHash, false);
            $at = $evidence->blockTimestamp->copy()->setTimezone(config('app.timezone'));
            $recent = $at->copy()->subHours(24);
            $actual = UsdtMicroAmount::fromRawTokenUnits($evidence->amountUnits, (int) $target->payment_snapshot['token_decimals'])->units();
            $otherTopUp = DB::table('customer_usdt_top_ups as targets')
                ->leftJoin('customer_usdt_top_up_resolutions as resolutions', 'resolutions.top_up_id', '=', 'targets.id')
                ->where('targets.rail', 'bsc_shared')->where('targets.id', '<>', $target->id)
                ->where('targets.payable_micro', $actual)->where('targets.created_at', '<=', $at)
                ->where(fn ($query) => $query->where('targets.created_at', '>=', $recent)->orWhereNull('resolutions.top_up_id'))
                ->exists();
            $otherIntent = DB::table('customer_usdt_funding_intents')
                ->where('rail', 'bsc_shared')->where('id', '<>', $target->intent_id)
                ->where('payable_micro', $actual)->where('created_at', '<=', $at)
                ->where(fn ($query) => $query->where('created_at', '>=', $recent)->orWhere('state', 'pending'))
                ->exists();
            $checkout = DB::table('payments')->where('provider', 'manual')->where('method', 'USDT_BEP20')
                ->where('currency', 'USDT')->where('amount', $actual)->where('created_at', '<=', $at)
                ->where(fn ($query) => $query->where('created_at', '>=', $recent)->orWhere('status', 'pending'))
                ->exists();
            if ($otherTopUp || $otherIntent || $checkout) {
                throw new DomainException('Transfer amount conflicts with another shared invoice or checkout; attribution is ambiguous.');
            }

            return;
        }
        if (CustomerUsdtTopUp::query()->where('receiver_id', $target->receiver_id)->where('intent_id', '>', $target->intent_id)
            ->where('created_at', '<=', $evidence->blockTimestamp->copy()->setTimezone(config('app.timezone')))->exists()) {
            throw new DomainException('Receipt belongs to a later receiver payment window.');
        }
    }

    private function claim(Customer $customer, CustomerUsdtTopUp $target, UsdtBscRailInvoice $invoice, BscTransferEvidence $evidence, bool $outbound = false): int
    {
        $payload = $evidence->sanitizedPayload();
        if ($outbound) {
            $payload['direction'] = 'external_refund';
        }
        $receipt = new VerifiedMoneyReceipt(MoneyReceiptIdentity::bscLog($invoice->chain_id, $evidence->txHash, $evidence->logIndex),
            'customer:'.$customer->id, 'USDT', $evidence->amountUnits, $invoice->token_decimals,
            MoneyReceiptTarget::customerUsdtTopUp($target->id), $payload,
            parentClaim: MoneyReceiptParentClaim::for($invoice->chain_id, $evidence->txHash));
        if (! $this->receipts->claim($receipt)->allowsMoneyEffect()) {
            throw new DomainException('External receipt is claimed for another economic target.');
        }

        return (int) DB::table('external_money_receipts')->where('canonical_key', $receipt->canonicalKey())->value('id');
    }

    private function binding(User $actor, UsdtTopUpReviewRequest $preview, string $fingerprint, int $version): void
    {
        $actor = $this->owner($actor);
        if ((int) $preview->owner_user_id !== (int) $actor->id || ! hash_equals($preview->fingerprint, $fingerprint)
            || $preview->version !== $version || now()->gte($preview->expires_at)
            || $preview->credential_binding !== hash('sha256', $actor->password)
            || $preview->session_binding !== hash('sha256', request()->session()->getId())) {
            throw new AuthorizationException('USDT review confirmation binding expired or changed.');
        }
    }

    private function owner(User $actor): User
    {
        $fresh = $actor->fresh();
        if ($fresh === null || (int) Auth::id() !== (int) $actor->id || $fresh->role !== UserRole::Owner
            || ! $fresh->canAccessAdmin() || ! request()->hasSession()) {
            throw new AuthorizationException('Authenticated Owner session required.');
        }

        return $fresh;
    }

    private function hash(string $hash): string
    {
        $normalized = BscTransactionHash::normalize($hash);
        if ($normalized === null || strlen($hash) !== 66) {
            throw new DomainException('Invalid BSC transaction hash.');
        }

        return $normalized;
    }

    private function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new DomainException('USDT review network/password work requires an independent transaction.');
        }
    }
}
