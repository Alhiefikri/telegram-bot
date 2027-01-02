<?php

namespace App\Services\UsdtTopUps;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerUsdtBalanceEntry;
use App\Models\CustomerUsdtDepositReceiver;
use App\Models\CustomerUsdtFundingReservation;
use App\Models\CustomerUsdtTopUp;
use App\Models\ManualPaymentSetting;
use App\Models\UsdtBscRailInvoice;
use App\Models\UsdtSharedTopUpReceiver;
use App\Services\Bsc\BscFinalReceiptInspection;
use App\Services\Bsc\BscInvoiceAttribution;
use App\Services\Bsc\BscRpcException;
use App\Services\Bsc\BscTokenAmount;
use App\Services\Bsc\BscTransactionInput;
use App\Services\MoneyReceipts\ExternalMoneyReceiptClaims;
use App\Services\MoneyReceipts\MoneyReceiptIdentity;
use App\Services\MoneyReceipts\MoneyReceiptParentClaim;
use App\Services\MoneyReceipts\MoneyReceiptTarget;
use App\Services\MoneyReceipts\VerifiedMoneyReceipt;
use App\Services\Telegram\UsdtTopUpOutbound;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Services\UsdtBalance\VerifiedUsdtFunding;
use App\Services\UsdtFunding\CustomerUsdtFundingReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Durable hints are not money authority. Only fenced authoritative inspection is. */
final class UsdtTopUpSettlement
{
    private const TERMINAL = ['settled', 'externally_refunded', 'resolved_by_compensation', 'rejected'];

    private const DISCOVERY_REVIEW_HOLDS = ['shared_discovery_multiple_transfers', 'shared_attribution_ambiguous', 'shared_owner_attribution_required'];

    public function __construct(
        private readonly UsdtTopUpRail $rail,
        private readonly SharedBscReceiptInspector $sharedInspector,
        private readonly SharedBscTransferDiscovery $sharedDiscovery,
        private readonly CustomerUsdtBalanceLedger $ledger,
        private readonly ExternalMoneyReceiptClaims $receipts,
        private readonly CustomerUsdtFundingReservationService $reservations,
        private readonly UsdtTopUpOutbound $outbound,
        private readonly BscInvoiceAttribution $attribution,
        private readonly BscTokenAmount $amounts,
    ) {}

    /** Trusted channel adapter supplies the authenticated Customer, never a client-selected owner. */
    public function submit(Customer $customer, string $topUpId, string $transactionHash): void
    {
        $hash = BscTransactionInput::normalize($transactionHash);
        if ($hash === null) {
            throw new InvalidArgumentException('Invalid BSC transaction hash or BscScan link.');
        }
        DB::transaction(function () use ($customer, $topUpId, $hash): void {
            $target = CustomerUsdtTopUp::query()->whereKey($topUpId)->where('customer_id', $customer->id)->lockForUpdate()->first();
            if ($target === null) {
                throw new AuthorizationException('USDT funding target unavailable.');
            }
            if ($target->rail === 'bsc_shared') {
                UsdtSharedTopUpReceiver::query()->whereKey($target->shared_receiver_id)->lockForUpdate()->firstOrFail();
            }
            $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $topUpId)->lockForUpdate()->firstOrFail();
            if (DB::table('customer_usdt_top_up_inbox')->where('top_up_id', $topUpId)->where('tx_hash', $hash)->exists()) {
                return;
            }
            // Persistent bounds supplement channel throttling. Ingestion is not
            // subject to this customer-hint budget, so spam cannot hide money.
            if (DB::table('customer_usdt_top_up_inbox')->where('top_up_id', $topUpId)->count() >= 100) {
                throw new InvalidArgumentException('USDT lookup hint budget exhausted.');
            }
            $this->insertHint($topUpId, $hash);
            DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $topUpId)->update([
                'version' => (int) $work->version + 1, 'lease_token' => null, 'lease_until' => null,
                'next_check_at' => now(), 'updated_at' => now(),
            ]);
        }, 5);
    }

    public function recover(int $limit = 25): int
    {
        $this->outsideTransaction();
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('USDT settlement batch must be between 1 and 100.');
        }
        $ids = DB::table('customer_usdt_top_up_settlement_work as work')
            ->join('customer_usdt_top_ups as targets', 'targets.id', '=', 'work.top_up_id')
            ->whereIn('targets.rail', ['bsc_usdt', 'bsc_shared'])
            ->where(fn ($query) => $query->where('targets.rail', '<>', 'bsc_shared')->orWhere('work.state', '<>', 'manual_review')
                ->orWhere(fn ($discovery) => $discovery->where('targets.payment_snapshot->auto_settle_exact', true)
                    ->where('targets.expires_at', '>', now()->subMinutes(CustomerUsdtFundingReservationService::PENDING_LOOKUP_GRACE_MINUTES))
                    ->whereNotIn('work.last_error', self::DISCOVERY_REVIEW_HOLDS))
                ->orWhereExists(fn ($inbox) => $inbox->selectRaw('1')->from('customer_usdt_top_up_inbox as inbox')
                    ->whereColumn('inbox.top_up_id', 'work.top_up_id')->where('inbox.state', 'pending')
                    ->where('inbox.next_check_at', '<=', now())))
            ->where('work.next_check_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('work.lease_until')->orWhere('work.lease_until', '<=', now()))
            ->orderBy('work.next_check_at')->orderBy('work.top_up_id')->limit($limit)->pluck('work.top_up_id');
        $processed = 0;
        foreach ($ids as $id) {
            try {
                $processed += $this->check($id) ? 1 : 0;
            } catch (Throwable) {
                // Each failed target retains its DB obligation. Never log RPC
                // endpoints, hashes, payloads or exception messages here.
                $this->deferFailed($id);
            }
        }

        return $processed;
    }

    public function check(string $topUpId): bool
    {
        $this->outsideTransaction();
        $claim = DB::transaction(function () use ($topUpId): ?array {
            // Hint insertion takes a target FK lock. Acquire it before work,
            // matching finalization instead of introducing work -> target.
            $targetQuery = CustomerUsdtTopUp::query()->whereKey($topUpId);
            $target = (DB::getDriverName() === 'pgsql' ? $targetQuery->lock('FOR UPDATE SKIP LOCKED') : $targetQuery->lockForUpdate())->first();
            if ($target === null) {
                return null;
            }
            $query = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $topUpId);
            $work = (DB::getDriverName() === 'pgsql' ? $query->lock('FOR UPDATE SKIP LOCKED') : $query->lockForUpdate())->first();
            if ($work === null || CarbonImmutable::parse($work->next_check_at)->isFuture()
                || ($work->lease_until !== null && CarbonImmutable::parse($work->lease_until)->isFuture())) {
                return null;
            }
            $isShared = $target->rail === 'bsc_shared';
            if (! in_array($target->rail, ['bsc_usdt', 'bsc_shared'], true)
                || ($isShared ? $target->shared_receiver_id === null : $target->receiver_id === null)) {
                $this->updateWork($work, ['next_check_at' => now()->addMinute(), 'last_error' => 'wrong_rail']);

                return null;
            }
            $invoice = null;
            $cursor = 0;
            $checkpoint = null;
            if (! $isShared) {
                $invoice = UsdtBscRailInvoice::query()->where('reference', $target->reference)->first();
                if ($invoice === null) {
                    $this->updateWork($work, ['next_check_at' => now()->addMinute()]);

                    return null;
                }
                $observations = DB::table('usdt_bsc_transfer_observations')->where('receiver_id', $target->receiver_id)
                    ->where('id', '>', $work->observation_cursor)->orderBy('id')->limit(25)->get();
                $cursor = (int) $work->observation_cursor;
                foreach ($observations as $observation) {
                    $this->insertHint($topUpId, $observation->tx_hash);
                    $cursor = (int) $observation->id;
                }
                $checkpoint = DB::table('usdt_bsc_scan_checkpoints')->where('receiver_id', $target->receiver_id)->first();
            }
            $inbox = DB::table('customer_usdt_top_up_inbox')->where('top_up_id', $topUpId)
                ->where('state', 'pending')->where('next_check_at', '<=', now())->orderBy('next_check_at')->orderBy('id')->first();
            $canStillDiscover = ($target->payment_snapshot['auto_settle_exact'] ?? false) === true
                && $target->expires_at->gt(now()->subMinutes(CustomerUsdtFundingReservationService::PENDING_LOOKUP_GRACE_MINUTES))
                && ! in_array($work->last_error, self::DISCOVERY_REVIEW_HOLDS, true);
            if ($isShared && $inbox === null && $work->state === 'manual_review' && ! $canStillDiscover) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $this->updateWork($work, [
                'observation_cursor' => $cursor, 'lease_token' => $token, 'lease_until' => now()->addMinutes(2),
                'attempts' => (int) $work->attempts + 1,
            ]);

            return ['target' => $target, 'invoice' => $invoice, 'inbox' => $inbox, 'token' => $token,
                'is_shared' => $isShared, 'version' => (int) $work->version + 1, 'checkpoint_version' => $checkpoint?->version];
        }, 5);
        if ($claim === null) {
            return false;
        }
        $discovered = null;
        $discoveryError = null;
        $target = $claim['target'];
        $inspection = $claim['inbox'] === null ? null
            : ($claim['is_shared']
                ? $this->sharedInspector->inspect(
                    (string) $claim['inbox']->tx_hash,
                    is_array($claim['target']->payment_snapshot) ? $claim['target']->payment_snapshot : [],
                    (int) $claim['target']->payable_micro,
                    allowLate: ($claim['target']->payment_snapshot['requires_owner_attribution'] ?? false) !== true,
                )
                : $this->rail->inspect(Customer::query()->findOrFail($claim['target']->customer_id),
                    $claim['target']->reference, $claim['inbox']->tx_hash, allowLate: true));
        $autoSettle = ($target->payment_snapshot['auto_settle_exact'] ?? false) === true;
        $withinDiscoveryGrace = $target->expires_at->gt(now()->subMinutes(CustomerUsdtFundingReservationService::PENDING_LOOKUP_GRACE_MINUTES));
        if (($target->payment_snapshot['detect_unique_amount'] ?? false) === true && $withinDiscoveryGrace
            && ($claim['inbox'] === null || ($autoSettle && $inspection?->verified()))
            && ! DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->exists()) {
            try {
                $discovered = $this->sharedDiscovery->find($target->payment_snapshot, (int) $target->payable_micro);
            } catch (BscRpcException) {
                $discoveryError = 'shared_discovery_unavailable';
            }
        }
        $this->apply($claim, $inspection, $discovered, $discoveryError);

        return true;
    }

    private function apply(array $claim, ?BscFinalReceiptInspection $inspection, ?array $discovered, ?string $discoveryError): void
    {
        DB::transaction(function () use ($claim, $inspection, $discovered, $discoveryError): void {
            $target = $claim['target'];
            $isShared = (bool) ($claim['is_shared'] ?? false);
            $snapshot = is_array($target->payment_snapshot) ? $target->payment_snapshot : [];
            // Compatible funding graph: Customer -> currency account -> immutable
            // target/receiver -> work -> reservation/resolution -> receipt.
            $customer = Customer::query()->whereKey($target->customer_id)->lockForUpdate()->firstOrFail();
            if ($isShared && ManualPaymentSetting::query()->orderByDesc('is_active')->orderBy('id')->lockForUpdate()->first() === null) {
                return;
            }
            $this->ledger->lockForTransaction($customer);
            CustomerUsdtTopUp::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            $receiver = $isShared ? null
                : CustomerUsdtDepositReceiver::query()->whereKey($target->receiver_id)->lockForUpdate()->firstOrFail();
            $sharedReceiver = $isShared
                ? UsdtSharedTopUpReceiver::query()->whereKey($target->shared_receiver_id)->lockForUpdate()->first()
                : null;
            $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $target->id)->lockForUpdate()->firstOrFail();
            if ($work->lease_token !== $claim['token'] || (int) $work->version !== $claim['version']
                || $work->lease_until === null || CarbonImmutable::parse($work->lease_until)->isPast()) {
                return;
            }
            $reservation = CustomerUsdtFundingReservation::query()->whereKey($target->reservation_id)->lockForUpdate()->firstOrFail();
            $resolution = DB::table('customer_usdt_top_up_resolutions')->where('top_up_id', $target->id)->first();
            $checkpoint = $isShared ? null
                : DB::table('usdt_bsc_scan_checkpoints')->where('receiver_id', $target->receiver_id)->lockForUpdate()->first();
            if (! $isShared && ($checkpoint?->version) !== $claim['checkpoint_version']) {
                $this->finish($work, ['next_check_at' => now()->addSeconds(5), 'last_error' => 'evidence_version_changed']);

                return;
            }
            $state = $resolution?->kind ?? $work->state;
            if ($reservation->resolved_at !== null && $reservation->state->value === 'released' && $resolution === null) {
                $state = match ($reservation->resolution_kind) {
                    'compensated' => 'resolved_by_compensation',
                    'externally_returned' => 'externally_refunded',
                    default => 'rejected',
                };
                DB::table('customer_usdt_top_up_resolutions')->insert([
                    'top_up_id' => $target->id, 'kind' => $state, 'created_at' => now(),
                ]);
            }
            if ($state === 'awaiting_payment' && $target->expires_at->isPast()) {
                $state = 'expired_unresolved';
            }
            if ($inspection === null) {
                $nextCheck = now()->addMinute();
                if ($resolution === null && ! in_array($state, self::TERMINAL, true)) {
                    if (count($discovered ?? []) > 1) {
                        $state = 'manual_review';
                        $discoveryError = 'shared_discovery_multiple_transfers';
                    } elseif (count($discovered ?? []) === 1
                        && ! DB::table('customer_usdt_top_up_inbox')->where('top_up_id', $target->id)->where('tx_hash', $discovered[0])->exists()) {
                        $this->insertHint($target->id, $discovered[0]);
                        $nextCheck = now();
                    }
                }
                $this->finish($work, [
                    'state' => $state, 'next_check_at' => $nextCheck,
                    'last_error' => $discoveryError ?? ($discovered === null || $state === 'manual_review' ? $work->last_error : null),
                ]);

                return;
            }
            $invoice = $claim['invoice'];
            if (! $isShared && $inspection?->evidence?->blockTimestamp !== null && CustomerUsdtTopUp::query()
                ->where('receiver_id', $target->receiver_id)->where('id', '<>', $target->id)
                ->where('intent_id', '>', $target->intent_id)
                ->where('created_at', '<=', $inspection->evidence->blockTimestamp->copy()->setTimezone(config('app.timezone')))->exists()) {
                $inspection = new BscFinalReceiptInspection('review', 'later_target_attribution_required');
            }
            if ($isShared) {
                $sharedValid = $sharedReceiver !== null
                    && (int) $target->shared_receiver_id === (int) $sharedReceiver->getKey()
                    && $target->receiver_id === null
                    && (int) ($snapshot['shared_receiver_id'] ?? 0) === (int) $sharedReceiver->getKey()
                    && (string) ($snapshot['receiver_address'] ?? '') === (string) $sharedReceiver->address_normalized
                    && (int) ($snapshot['chain_id'] ?? 0) === (int) $sharedReceiver->chain_id
                    && (string) ($snapshot['token_contract'] ?? '') === (string) $sharedReceiver->token_contract
                    && (int) ($snapshot['token_decimals'] ?? 0) === (int) $sharedReceiver->token_decimals
                    && ($snapshot['requires_finalized_block'] ?? false) === true;
                if (! $sharedValid) {
                    $inspection = new BscFinalReceiptInspection('review', 'snapshot_or_receiver_on_review');
                }
                $expectedChainId = (int) ($snapshot['chain_id'] ?? 0);
                $expectedContract = (string) ($snapshot['token_contract'] ?? '');
                $expectedReceiver = (string) ($snapshot['receiver_address'] ?? '');
                $expectedDecimals = (int) ($snapshot['token_decimals'] ?? 0);
                $expectedStarts = (int) ($snapshot['starts_at_epoch'] ?? 0);
                $expectedExpires = (int) ($snapshot['expires_at_epoch'] ?? 0);
                $expectedMinConfirmations = (int) ($snapshot['minimum_confirmations'] ?? 0);
            } else {
                if ((int) $receiver->customer_id !== (int) $customer->id || $receiver->address_normalized !== $invoice->receiver_address
                    || $receiver->verified_at === null || $checkpoint?->review_reason !== null
                    || $invoice->customer_id !== (int) $customer->id || $invoice->receiver_id !== (int) $target->receiver_id
                    || $invoice->payable_micro !== (int) $target->payable_micro
                    || $invoice->receiver_address !== $target->payment_snapshot['receiver_address']
                    || $invoice->token_contract !== $target->payment_snapshot['token_contract']
                    || $invoice->minimum_confirmations !== $target->payment_snapshot['minimum_confirmations']
                    || $invoice->chain_id !== $target->payment_snapshot['chain_id']
                    || $invoice->token_decimals !== $target->payment_snapshot['token_decimals']
                    || $invoice->custody_namespace !== $target->payment_snapshot['custody_namespace']
                    || ! $invoice->requires_finalized_block) {
                    $inspection = new BscFinalReceiptInspection('review', 'snapshot_or_receiver_on_review');
                }
                $expectedChainId = (int) $invoice->chain_id;
                $expectedContract = (string) $invoice->token_contract;
                $expectedReceiver = (string) $invoice->receiver_address;
                $expectedDecimals = (int) $invoice->token_decimals;
                $expectedStarts = (int) $invoice->starts_at_epoch;
                $expectedExpires = (int) $invoice->expires_at_epoch;
                $expectedMinConfirmations = (int) $invoice->minimum_confirmations;
            }
            $ownerAttribution = $isShared && ($snapshot['requires_owner_attribution'] ?? false) === true;
            $autoSettle = $ownerAttribution && ($snapshot['auto_settle_exact'] ?? false) === true;
            if ($autoSettle && $inspection->verified() && $discovered === [$inspection->evidence?->txHash]
                && $work->last_error !== 'shared_discovery_multiple_transfers') {
                $ownerAttribution = false;
            }
            if ($ownerAttribution && $inspection->verified()) {
                $inspection = $autoSettle && $discoveryError !== null
                    ? new BscFinalReceiptInspection('pending', $discoveryError)
                    : new BscFinalReceiptInspection('review', 'shared_owner_attribution_required', $inspection->evidence);
            } elseif (! $ownerAttribution && ($inspection->verified() || $inspection->reason === 'canonical_final_amount_mismatch')
                && $inspection->evidence !== null) {
                $evidence = $inspection->evidence;
                if ($isShared && (DB::table('customer_usdt_top_up_inbox')->where('tx_hash', $evidence->txHash)
                    ->where('top_up_id', '<>', $target->id)->exists()
                    || ($evidence->blockTimestamp !== null && $this->attribution->hasConflict(
                        $expectedReceiver, $expectedContract, $evidence->amountUnits,
                        $this->amounts->expectedTokenUnits((int) $target->payable_micro, $expectedDecimals),
                        $expectedDecimals, $evidence->blockTimestamp, topUpIntentId: (string) $target->intent_id,
                    )))) {
                    $inspection = new BscFinalReceiptInspection('review', 'shared_attribution_ambiguous', $evidence);
                } elseif ($inspection->reason === 'canonical_final_amount_mismatch') {
                    try {
                        $actual = UsdtMicroAmount::fromRawTokenUnits($evidence->amountUnits, $expectedDecimals)->units();
                        $expected = (int) $target->payable_micro;
                        if (abs($actual - $expected) <= 100_000 && $actual > (int) $target->fee_micro) {
                            $inspection = new BscFinalReceiptInspection('verified', 'canonical_final_within_tolerance', $evidence);
                        }
                    } catch (InvalidArgumentException) {
                        $inspection = new BscFinalReceiptInspection('review', 'amount_not_representable', $evidence);
                    }
                }
            }
            $evidenceVersion = (int) $work->evidence_version + 1;
            $evidenceId = DB::table('customer_usdt_top_up_evidence')->insertGetId([
                'top_up_id' => $target->id, 'inbox_id' => $claim['inbox']->id, 'version' => $evidenceVersion,
                'status' => $inspection->status, 'reason' => $inspection->reason,
                'chain_evidence' => json_encode($inspection->evidence?->sanitizedPayload() ?? [], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            $inboxState = $inspection->status === 'pending' ? 'pending' : 'review';
            $error = $inspection->reason;
            if (! $ownerAttribution && ($inspection->verified() || $inspection->reason === 'canonical_final_amount_mismatch')
                && $inspection->evidence !== null) {
                $evidence = $inspection->evidence;
                $amount = UsdtMicroAmount::fromRawTokenUnits($evidence->amountUnits, $expectedDecimals);
                if (($inspection->verified() && (abs($amount->units() - (int) $target->payable_micro) > 100_000
                    || $amount->units() <= (int) $target->fee_micro)) || $evidence->txHash !== $claim['inbox']->tx_hash
                    || $evidence->tokenContract !== $expectedContract || $evidence->receiverAddress !== $expectedReceiver
                    || $evidence->blockTimestamp === null || $evidence->blockTimestamp->getTimestamp() < $expectedStarts
                    || $evidence->blockHash === null || ($evidence->confirmations ?? 0) < $expectedMinConfirmations) {
                    throw new RuntimeException('Verified USDT evidence does not match its immutable target.');
                }
                $receipt = new VerifiedMoneyReceipt(
                    MoneyReceiptIdentity::bscLog($expectedChainId, $evidence->txHash, $evidence->logIndex),
                    'customer:'.$customer->id, 'USDT', $evidence->amountUnits, $expectedDecimals,
                    MoneyReceiptTarget::customerUsdtTopUp($target->id), $evidence->sanitizedPayload(),
                    parentClaim: MoneyReceiptParentClaim::for($expectedChainId, $evidence->txHash),
                );
                $outcome = $this->receipts->claim($receipt);
                if ($outcome->allowsMoneyEffect()) {
                    $receiptId = DB::table('external_money_receipts')->where('canonical_key', $receipt->canonicalKey())->value('id');
                    if (! $inspection->verified()) {
                        // Claim actual funds once, but leave the invoice and
                        // balance untouched until an authorized resolution.
                        $error = $inspection->reason;
                    } elseif (! in_array($state, self::TERMINAL, true) && $reservation->resolved_at === null) {
                        $entry = $this->ledger->creditVerifiedTopUp($customer,
                            new VerifiedUsdtFunding($customer->id, UsdtMicroAmount::fromUnits($amount->units() - (int) $target->fee_micro),
                                $target->id, (string) $receiptId, (string) $evidenceId), 'usdt-top-up:'.$target->id);
                        $entry = CustomerUsdtBalanceEntry::query()->findOrFail($entry->entryId);
                        $late = $target->expires_at->isPast() || $evidence->blockTimestamp->getTimestamp() > $expectedExpires;
                        DB::table('customer_usdt_top_up_resolutions')->insert([
                            'top_up_id' => $target->id, 'kind' => 'settled', 'receipt_id' => $receiptId, 'entry_id' => $entry->id,
                            'evidence_id' => $evidenceId, 'late' => $late, 'created_at' => now(),
                        ]);
                        if ($target->fee_micro > 0) {
                            DB::table('customer_usdt_top_up_fee_events')->insert([
                                'top_up_id' => $target->id, 'receipt_id' => $receiptId, 'amount_micro' => $target->fee_micro, 'created_at' => now(),
                            ]);
                        }
                        $this->reservations->markSettled($customer, $target->reservation_id, $entry->id, $target->id);
                        AuditLog::create(['action' => 'usdt_top_up.settled', 'subject_type' => CustomerUsdtTopUp::class,
                            'subject_id' => $target->id, 'new_values' => ['currency' => 'USDT', 'amount_micro' => (string) $entry->amount_micro,
                                'entry_id' => $entry->id, 'receipt_id' => $receiptId, 'late' => $late]]);
                        $this->outbound->recordReceipt($target, $entry, $late);
                        $state = 'settled';
                        $inboxState = 'settled';
                        $error = null;
                    } else {
                        // New money after resolution stays visible as a claimed,
                        // unresolved receipt for U2/U8. Never reopen or credit it.
                        $error = 'receipt_after_resolution';
                    }
                } else {
                    $error = 'receipt_'.$outcome->value;
                }
            }
            if ($inboxState === 'review' && ! in_array($state, self::TERMINAL, true)) {
                $state = 'manual_review';
            }
            $attempts = (int) $claim['inbox']->attempts + 1;
            DB::table('customer_usdt_top_up_inbox')->where('id', $claim['inbox']->id)->update([
                'state' => $inboxState, 'attempts' => $attempts,
                'next_check_at' => now()->addSeconds(min(300, 5 * (2 ** min(6, $attempts)))),
            ]);
            $this->finish($work, ['state' => $state, 'evidence_version' => $evidenceVersion,
                'next_check_at' => now()->addSeconds(5), 'last_error' => $error]);
        }, 5);
    }

    private function insertHint(string $id, string $hash): void
    {
        DB::table('customer_usdt_top_up_inbox')->insertOrIgnore([
            'top_up_id' => $id, 'tx_hash' => $hash, 'state' => 'pending', 'attempts' => 0,
            'next_check_at' => now(), 'created_at' => now(),
        ]);
    }

    private function finish(object $work, array $values): void
    {
        $this->updateWork($work, ['lease_token' => null, 'lease_until' => null, ...$values]);
    }

    private function updateWork(object $work, array $values): void
    {
        DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $work->top_up_id)->update([
            'version' => (int) $work->version + 1, 'updated_at' => now(), ...$values,
        ]);
    }

    private function deferFailed(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $work = DB::table('customer_usdt_top_up_settlement_work')->where('top_up_id', $id)->lockForUpdate()->first();
            // A live owner (possibly another worker) must never be unfenced.
            if ($work !== null && ($work->lease_until === null || CarbonImmutable::parse($work->lease_until)->isPast())) {
                $this->finish($work, ['next_check_at' => now()->addMinute(), 'last_error' => 'settlement_unresolved']);
            }
        }, 5);
    }

    private function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('USDT inspection cannot run inside a transaction.');
        }
    }
}
