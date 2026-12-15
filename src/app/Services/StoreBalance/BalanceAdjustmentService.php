<?php

namespace App\Services\StoreBalance;

use App\Enums\ExternalMoneyReceiptTargetType;
use App\Enums\StoreBalanceEntryKind;
use App\Enums\UsdtBalanceEntryKind;
use App\Enums\UserRole;
use App\Exceptions\BalanceAdjustmentRejected;
use App\Exceptions\InsufficientStoreBalance;
use App\Exceptions\InsufficientUsdtBalance;
use App\Models\BalanceAdjustmentRequest;
use App\Models\Customer;
use App\Models\CustomerBalanceAccount;
use App\Models\CustomerUsdtBalanceAccount;
use App\Models\CustomerUsdtBalanceEntry;
use App\Models\OrderRefund;
use App\Models\StoreBalanceEntry;
use App\Models\StoreBalanceTopUp;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MoneyReceipts\ExternalMoneyReceiptReservations;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;
use App\Services\MoneyReceipts\MoneyReceiptTarget;
use App\Services\MoneyReceipts\VerifiedMoneyReceipt;
use App\Services\Telegram\TelegramLocale;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\UsdtBalance\ApprovedUsdtReversal;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\OwnerUsdtAdjustment;
use App\Services\UsdtBalance\UsdtBalanceMutationResult;
use App\Services\UsdtBalance\UsdtMicroAmount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class BalanceAdjustmentService
{
    public function __construct(
        private readonly StoreBalanceLedger $ledger,
        private readonly CustomerUsdtBalanceLedger $usdtLedger,
        private readonly BalanceAdjustmentPasswordConfirmation $passwords,
        private readonly AuditLogger $audit,
        private readonly TelegramOutboundEffectService $outbound,
        private readonly ExternalMoneyReceiptWriter $receipts,
        private readonly StoreBalanceOwnerCompensationService $compensation,
        private readonly BalanceAdjustmentRefundRecovery $refunds,
        private readonly TelegramLocale $locale,
    ) {}

    /**
     * Resolve a Customer for the Owner adjustment screen without coercing the
     * Telegram ID through a floating-point or integer form.
     */
    public function findRegisteredCustomerByTelegramId(User $actor, mixed $telegramId): ?Customer
    {
        $this->owner($actor);

        return $this->registeredCustomer($telegramId);
    }

    public function request(User $actor, mixed $telegramId, mixed $amount, string $reason,
        string $category = 'owner_attested', ?string $sourceId = null, ?VerifiedMoneyReceipt $receipt = null,
        string $currency = 'IDR'): BalanceAdjustmentRequest
    {
        $actor = $this->owner($actor);
        if (! in_array($currency, ['IDR', 'USDT'], true)) {
            throw new BalanceAdjustmentRejected('invalid_currency');
        }
        if ($currency === 'USDT') {
            if ($category !== 'owner_attested' || $sourceId !== null || $receipt !== null) {
                throw new BalanceAdjustmentRejected('invalid_source');
            }
            try {
                if (! is_string($amount) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?\z/', $amount) !== 1) {
                    throw new InvalidArgumentException('USDT amount must be a decimal string with at most six decimal places.');
                }
                $amount = UsdtMicroAmount::fromDecimalString($amount)->units();
            } catch (InvalidArgumentException $error) {
                throw new BalanceAdjustmentRejected('invalid_amount_or_reason');
            }
        } else {
            $amount = $this->exactAmount($amount);
        }
        $customer = $this->registeredCustomer($telegramId);
        if ($customer === null) {
            throw new BalanceAdjustmentRejected('customer_not_registered');
        }
        $reason = trim($reason);
        if ($amount <= 0 || $reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/u', $reason)) {
            throw new BalanceAdjustmentRejected('invalid_amount_or_reason');
        }
        if (! in_array($category, ['owner_attested', 'funded_transfer', 'promotional_grant', 'correction', 'top_up_recovery', 'refund_recovery'], true)
            || (! in_array($category, ['top_up_recovery', 'refund_recovery'], true) && $sourceId !== null)
            || ($category !== 'funded_transfer' && $receipt !== null)) {
            throw new BalanceAdjustmentRejected('invalid_source');
        }
        if ($category === 'top_up_recovery' && ($sourceId === null || preg_match('/^[1-9][0-9]{0,18}$/D', $sourceId) !== 1)) {
            throw new BalanceAdjustmentRejected('invalid_original_top_up');
        }
        if ($category === 'refund_recovery' && ($sourceId === null || ! Str::isUuid($sourceId))) {
            throw new BalanceAdjustmentRejected('invalid_original_refund');
        }
        $id = (string) Str::uuid();
        $receipt = $receipt === null ? null : $this->bindReceipt($receipt, $id, $customer->id, $amount);
        if ($category === 'funded_transfer' && $receipt === null) {
            throw new BalanceAdjustmentRejected('verified_receipt_required');
        }
        if ($category === 'top_up_recovery') {
            $topUp = StoreBalanceTopUp::find($sourceId);
            if ($topUp === null || (int) $topUp->customer_id !== (int) $customer->id || (int) $topUp->amount !== $amount
                || $topUp->currency !== 'IDR' || ! $topUp->isEligibleForOwnerCompensation()) {
                throw new BalanceAdjustmentRejected('invalid_original_top_up');
            }
        }
        if ($category === 'refund_recovery') {
            $refund = OrderRefund::find($sourceId);
            if ($refund === null || (int) $refund->customer_id !== (int) $customer->id || $refund->amount !== $amount
                || $refund->currency !== 'IDR' || $refund->state !== 'requested' || $refund->external_reference_hash !== null) {
                throw new BalanceAdjustmentRejected('invalid_original_refund');
            }
        }
        $attributes = [
            'id' => $id, 'customer_id' => $customer->id, 'telegram_id' => (string) $customer->telegram_id,
            'username' => $customer->username, 'owner_user_id' => $actor->id,
            'session_binding' => $this->sessionBinding(), 'credential_binding' => hash('sha256', $actor->password),
            'mode' => 'single_owner', 'currency' => $currency, 'amount' => $amount, 'reason' => $reason,
            'category' => $category, 'source_id' => $sourceId, 'receipt_fingerprint' => $receipt?->fingerprint(),
            'version' => 1, 'state' => 'pending', 'expires_at' => now()->addMinutes(5),
        ];
        $attributes['fingerprint'] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        return $this->persistPreview($actor, $attributes);
    }

    public function requestBalanceTarget(User $actor, mixed $telegramId, mixed $target, string $reason, string $currency): BalanceAdjustmentRequest
    {
        $actor = $this->owner($actor);
        if (! in_array($currency, ['IDR', 'USDT'], true)) {
            throw new BalanceAdjustmentRejected('invalid_currency');
        }
        $target = $this->exactTarget($target, $currency);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/u', $reason)) {
            throw new BalanceAdjustmentRejected('invalid_target_or_reason');
        }
        $customer = $this->registeredCustomer($telegramId);
        if ($customer === null) {
            throw new BalanceAdjustmentRejected('customer_not_registered');
        }

        if ($currency === 'USDT') {
            $snapshot = $this->usdtLedger->snapshot($customer);
            if (! $snapshot->isAvailable() || $snapshot->isFrozen()) {
                throw new BalanceAdjustmentRejected('balance_target_unavailable');
            }
            $before = $snapshot->balanceMicro();
        } else {
            $snapshot = $this->ledger->snapshot($customer);
            if (! $snapshot->isAvailable()) {
                throw new BalanceAdjustmentRejected('balance_target_unavailable');
            }
            $before = $snapshot->balance();
        }
        if ($before === $target) {
            throw new BalanceAdjustmentRejected('balance_target_unchanged');
        }

        $attributes = [
            'id' => (string) Str::uuid(), 'customer_id' => $customer->id, 'telegram_id' => (string) $customer->telegram_id,
            'username' => $customer->username, 'owner_user_id' => $actor->id,
            'session_binding' => $this->sessionBinding(), 'credential_binding' => hash('sha256', $actor->password),
            'mode' => 'single_owner', 'currency' => $currency, 'amount' => abs($target - $before), 'reason' => $reason,
            'category' => 'set_balance', 'source_id' => null, 'receipt_fingerprint' => null,
            'balance_before' => $before, 'target_balance' => $target, 'balance_cursor' => $snapshot->cursor,
            'version' => 1, 'state' => 'pending', 'expires_at' => now()->addMinutes(5),
        ];
        $attributes['fingerprint'] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        return $this->persistPreview($actor, $attributes);
    }

    public function passkeyPreview(User $actor, string $id, string $fingerprint, int $version): BalanceAdjustmentRequest
    {
        $preview = $this->boundRequest($this->owner($actor), $id, $fingerprint, $version);
        if ($preview->state !== 'pending' || now()->gte($preview->expires_at)) {
            throw new BalanceAdjustmentRejected('preview_unavailable');
        }

        return $preview;
    }

    /**
     * Canonical full reversal request for one applied adjustment. The original
     * entry, customer, currency and exact amount are verified server-side; the
     * Owner never supplies the reversed amount.
     */
    public function requestReversal(User $actor, mixed $telegramId, string $originalRequestId, ?string $reason = null): BalanceAdjustmentRequest
    {
        $actor = $this->owner($actor);
        $customer = $this->registeredCustomer($telegramId);
        if ($customer === null) {
            throw new BalanceAdjustmentRejected('customer_not_registered');
        }
        if (! Str::isUuid($originalRequestId)) {
            throw new BalanceAdjustmentRejected('invalid_original_adjustment');
        }
        $original = BalanceAdjustmentRequest::query()->whereKey($originalRequestId)->first();
        if ($original === null || (int) $original->customer_id !== (int) $customer->id || ! self::isReversibleOriginal($original)) {
            throw new BalanceAdjustmentRejected('invalid_original_adjustment');
        }
        if ($this->hasPostedReversal($original)) {
            throw new BalanceAdjustmentRejected('original_already_reversed');
        }
        if ($this->openReversalSourceIds([$original->id]) !== []) {
            throw new BalanceAdjustmentRejected('reversal_already_open');
        }
        if ($original->currency === 'USDT' && $reason === null) {
            throw new BalanceAdjustmentRejected('invalid_reversal_reason');
        }
        $reason = $reason === null ? mb_substr('Reversal penuh: '.$original->reason, 0, 500) : trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/u', $reason)) {
            throw new BalanceAdjustmentRejected('invalid_reversal_reason');
        }
        $attributes = [
            'id' => (string) Str::uuid(), 'customer_id' => $customer->id, 'telegram_id' => (string) $customer->telegram_id,
            'username' => $customer->username, 'owner_user_id' => $actor->id,
            'session_binding' => $this->sessionBinding(), 'credential_binding' => hash('sha256', $actor->password),
            'mode' => 'single_owner', 'currency' => $original->currency, 'amount' => $original->amount,
            'reason' => $reason,
            'category' => 'reversal', 'source_id' => $original->id, 'receipt_fingerprint' => null,
            'version' => 1, 'state' => 'pending', 'expires_at' => now()->addMinutes(5),
        ];
        $attributes['fingerprint'] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        return $this->persistPreview($actor, $attributes);
    }

    public function confirm(User $actor, string $id, string $fingerprint, int $version, #[\SensitiveParameter] string|array $password,
        ?VerifiedMoneyReceipt $receipt = null): StoreBalanceMutationResult|UsdtBalanceMutationResult
    {
        $actor = $this->owner($actor);
        $identity = $this->boundRequest($actor, $id, $fingerprint, $version);
        if ($identity->category === 'set_balance' && is_string($password)) {
            throw new BalanceAdjustmentRejected('passkey_required');
        }
        $approval = $this->passwords->verify($actor, $password, $identity);
        $token = $approval->token;
        $confirmationMethod = is_array($password) ? 'passkey' : 'password';
        try {
            $result = DB::transaction(function () use ($actor, $identity, $fingerprint, $version, $token, $receipt, $approval, $confirmationMethod): StoreBalanceMutationResult|UsdtBalanceMutationResult|BalanceAdjustmentRejected {
                // Recheck persisted authority and password rotation under a shared lock.
                $freshActor = User::query()->whereKey($actor->id)->sharedLock()->firstOrFail();
                $this->owner($freshActor);
                if ($freshActor->password !== $actor->password) {
                    throw new BalanceAdjustmentRejected('credentials_changed');
                }
                $this->passwords->consume($freshActor, $token);
                $customer = Customer::query()->whereKey($identity->customer_id)->lockForUpdate()->firstOrFail();
                if ($identity->currency === 'USDT') {
                    $this->usdtLedger->lockForTransaction($customer);
                } else {
                    $this->ledger->lockForTransaction($customer);
                }
                $preview = $this->boundRequest($freshActor, $identity->id, $fingerprint, $version, true);
                if ((string) $customer->telegram_id !== $preview->telegram_id) {
                    throw new BalanceAdjustmentRejected('recipient_changed');
                }
                if ($preview->category === 'funded_transfer') {
                    if ($receipt === null) {
                        throw new BalanceAdjustmentRejected('verified_receipt_required');
                    }
                    $verified = $this->bindReceipt($receipt, $preview->id, $customer->id, $preview->amount);
                    if ($verified->fingerprint() !== $preview->receipt_fingerprint) {
                        throw new BalanceAdjustmentRejected('receipt_changed');
                    }
                } elseif ($receipt !== null) {
                    throw new BalanceAdjustmentRejected('unexpected_receipt');
                }
                if ($preview->state === 'applied') {
                    return $preview->currency === 'USDT'
                        ? UsdtBalanceMutationResult::replayed(CustomerUsdtBalanceEntry::findOrFail($preview->usdt_ledger_entry_id))
                        : StoreBalanceMutationResult::replayed(StoreBalanceEntry::findOrFail($preview->ledger_entry_id));
                }
                if ($preview->state !== 'pending' || now()->gte($preview->expires_at)) {
                    throw new BalanceAdjustmentRejected('preview_unavailable');
                }
                if (isset($verified) && $this->receipts->claim($verified, ExternalMoneyReceiptReservations::SOURCE_RUNTIME, 'balance_adjustment', $preview->id)->isHeld()) {
                    return new BalanceAdjustmentRejected('receipt_unavailable');
                }
                $preview->forceFill(['state' => 'approved'])->save();
                $reversalOriginal = null;
                if ($preview->category === 'top_up_recovery') {
                    $topUp = StoreBalanceTopUp::query()->whereKey($preview->source_id)->lockForUpdate()->firstOrFail();
                    if ((int) $topUp->customer_id !== (int) $customer->id || (int) $topUp->amount !== $preview->amount || $topUp->currency !== 'IDR') {
                        throw new BalanceAdjustmentRejected('original_top_up_changed');
                    }
                    $recovery = $this->compensation->release($preview->source_id, $freshActor, $topUp->provider_reference ?: 'owner-adjustment:'.$preview->id, $preview->reason);
                    if (! $recovery->applied) {
                        throw new BalanceAdjustmentRejected('original_source_already_resolved');
                    }
                    $mutation = StoreBalanceMutationResult::applied(StoreBalanceEntry::findOrFail($recovery->compensation->ledger_entry_id));
                    if ($this->outbound->recordOwnerCompensationNotification($recovery->compensation, $customer) === null) {
                        throw new BalanceAdjustmentRejected('original_top_up_notification_unavailable');
                    }
                } elseif ($preview->category === 'refund_recovery') {
                    $mutation = $this->refunds->apply($customer, $preview, $approval);
                } elseif ($preview->category === 'reversal') {
                    $reversalOriginal = BalanceAdjustmentRequest::query()->whereKey($preview->source_id)->lockForUpdate()->first();
                    if ($reversalOriginal === null || $reversalOriginal->currency !== $preview->currency
                        || (int) $reversalOriginal->customer_id !== (int) $customer->id
                        || $reversalOriginal->amount !== $preview->amount || ! self::isReversibleOriginal($reversalOriginal)) {
                        throw new BalanceAdjustmentRejected('invalid_original_adjustment');
                    }
                    if ($preview->currency === 'USDT' && $this->hasPostedReversal($reversalOriginal)) {
                        throw new BalanceAdjustmentRejected('original_already_reversed');
                    }
                    try {
                        $mutation = $preview->currency === 'USDT'
                            ? $this->usdtLedger->reverseApprovedEntry($customer, new ApprovedUsdtReversal(
                                (int) $customer->id, UsdtMicroAmount::fromUnits($preview->amount),
                                (int) $reversalOriginal->usdt_ledger_entry_id, $preview->id,
                            ), 'balance-adjustment-reversal:'.$preview->id)
                            : $this->ledger->reverseApprovedAdjustment($preview, $reversalOriginal, $approval);
                    } catch (InsufficientStoreBalance|InsufficientUsdtBalance) {
                        throw new BalanceAdjustmentRejected('reversal_insufficient_funds');
                    }
                    if (! $mutation->applied) {
                        throw new BalanceAdjustmentRejected('original_already_reversed');
                    }
                } elseif ($preview->category === 'set_balance') {
                    $mutation = $preview->currency === 'USDT'
                        ? $this->usdtLedger->postApprovedBalanceCorrection($customer, $preview, $approval)
                        : $this->ledger->postApprovedBalanceCorrection($customer, $preview, $approval);
                } elseif ($preview->currency === 'USDT') {
                    $mutation = $this->usdtLedger->creditOwnerAdjustment($customer, new OwnerUsdtAdjustment(
                        (int) $customer->id, UsdtMicroAmount::fromUnits($preview->amount), $preview->id, $preview->fingerprint, $approval,
                    ));
                } else {
                    $mutation = $this->ledger->creditApprovedAdjustment($preview, $approval);
                }
                $preview->forceFill([
                    'state' => 'applied',
                    $preview->currency === 'USDT' ? 'usdt_ledger_entry_id' : 'ledger_entry_id' => $mutation->entryId,
                    'resolved_at' => now(),
                ])->save();
                if ($preview->currency === 'IDR') {
                    $isDebit = $preview->category === 'reversal' || ($preview->category === 'set_balance' && $preview->decreasesBalance());
                    $counterpart = match ($preview->category) {
                        'reversal' => $this->reversalCounterpartAccount($reversalOriginal),
                        'funded_transfer' => 'verified_settlement_asset',
                        'promotional_grant' => 'promotional_expense',
                        'refund_recovery' => 'sale_refund',
                        'correction', 'set_balance' => 'correction_suspense',
                        default => 'owner_attested_adjustment_suspense',
                    };
                    DB::table('balance_adjustment_accounting_events')->insert([
                        'request_id' => $preview->id, 'ledger_entry_id' => $mutation->entryId, 'currency' => 'IDR', 'amount' => $preview->amount,
                        'debit_account' => $isDebit ? 'customer_idr_liability' : $counterpart,
                        'credit_account' => $isDebit ? $counterpart : 'customer_idr_liability',
                        'source_fingerprint' => $preview->fingerprint, 'created_at' => now(),
                    ]);
                }
                $this->audit->logWithResolvedContext('balance.adjustment.applied', $preview,
                    new: $this->auditValues($preview) + ['confirmation_method' => $confirmationMethod], user: $freshActor);
                $displayAmount = self::displayAmount($preview->currency, $preview->amount);
                if ($preview->category === 'reversal') {
                    $key = $preview->currency === 'USDT' ? 'balance.adjustment.usdt_reversal' : 'balance.adjustment.reversal';
                    $this->outbound->recordBalanceAdjustmentNotice($preview->id, 'customer', $this->locale->translate($customer, $key, ['amount' => $displayAmount]), $customer);
                } elseif ($preview->category === 'set_balance') {
                    $change = ($preview->decreasesBalance() ? '−' : '+').$displayAmount;
                    $balance = self::displayAmount($preview->currency, $preview->target_balance);
                    $text = $this->locale->translate($customer, 'balance.adjustment.set_balance', ['change' => $change, 'balance' => $balance]);
                    $this->outbound->recordBalanceAdjustmentNotice($preview->id, 'customer', $text, $customer);
                } elseif ($preview->category !== 'top_up_recovery') {
                    $key = $preview->currency === 'USDT' ? 'balance.adjustment.usdt_credit' : 'balance.adjustment.credit';
                    $this->outbound->recordBalanceAdjustmentNotice($preview->id, 'customer', $this->locale->translate($customer, $key, ['amount' => $displayAmount]), $customer);
                }
                $this->outbound->recordBalanceAdjustmentNotice($preview->id, 'owner', implode("\n", [
                    match ($preview->category) {
                        'reversal' => 'Reversal saldo berhasil diterapkan.',
                        'set_balance' => 'Koreksi saldo berhasil diterapkan.',
                        default => 'Penambahan saldo berhasil diterapkan.',
                    },
                    'Pelanggan: '.(trim((string) $customer->first_name) ?: 'Tanpa nama').' (Telegram ID: '.$preview->telegram_id.')',
                    $preview->category === 'set_balance'
                        ? 'Perubahan: '.$change.'; saldo akhir: '.$balance
                        : 'Jumlah: '.$displayAmount,
                    'Alasan: '.$preview->reason,
                ]));

                return $mutation;
            }, 5);
            if ($result instanceof BalanceAdjustmentRejected) {
                throw $result;
            }

            return $result;
        } catch (BalanceAdjustmentRejected $error) {
            if ($error->reason === 'reversal_insufficient_funds') {
                $reversal = BalanceAdjustmentRequest::query()->find($identity->id);
                if ($reversal !== null) {
                    $this->audit->logWithResolvedContext('balance.adjustment.reversal_review', $reversal,
                        new: ['reason' => $error->reason, 'currency' => $reversal->currency, 'amount' => $reversal->amount], user: $actor);
                }
            }

            throw $error;
        } finally {
            $this->passwords->release($actor, $token);
        }
    }

    public function close(User $actor, string $id, string $fingerprint, int $version, string $decision): BalanceAdjustmentRequest
    {
        if (! in_array($decision, ['rejected', 'cancelled', 'expired'], true)) {
            throw new BalanceAdjustmentRejected('invalid_decision');
        }
        $actor = $this->owner($actor);

        return DB::transaction(function () use ($actor, $id, $fingerprint, $version, $decision): BalanceAdjustmentRequest {
            $actor = $this->owner(User::query()->whereKey($actor->id)->sharedLock()->firstOrFail());
            $preview = $this->boundRequest($actor, $id, $fingerprint, $version, true);
            if ($preview->state === $decision) {
                return $preview;
            }
            if ($preview->state !== 'pending' || ($decision === 'expired' && now()->lt($preview->expires_at))) {
                throw new BalanceAdjustmentRejected('preview_unavailable');
            }
            $preview->forceFill(['state' => $decision, 'resolved_at' => now()])->save();
            $this->audit->logWithResolvedContext('balance.adjustment.'.$decision, $preview, new: $this->auditValues($preview), user: $actor);

            return $preview;
        }, 5);
    }

    private function owner(User $actor): User
    {
        $fresh = User::find($actor->id);
        if ($fresh === null || (int) Auth::id() !== (int) $fresh->id || $fresh->role !== UserRole::Owner || ! $fresh->canAccessAdmin()) {
            throw new BalanceAdjustmentRejected('owner_required');
        }
        $this->sessionBinding();

        return $fresh;
    }

    private function sessionBinding(): string
    {
        if (! request()->hasSession() || ! request()->session()->isStarted()) {
            throw new BalanceAdjustmentRejected('authenticated_session_required');
        }

        return hash('sha256', request()->session()->getId());
    }

    private function boundRequest(User $actor, string $id, string $fingerprint, int $version, bool $lock = false): BalanceAdjustmentRequest
    {
        $query = BalanceAdjustmentRequest::query()->whereKey($id);
        $preview = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($preview === null || (int) $preview->owner_user_id !== (int) $actor->id || $preview->version !== $version
            || ! hash_equals($preview->fingerprint, $fingerprint) || $preview->session_binding !== $this->sessionBinding()
            || $preview->credential_binding !== hash('sha256', $actor->password)) {
            throw new BalanceAdjustmentRejected('preview_binding_mismatch');
        }

        return $preview;
    }

    private function bindReceipt(VerifiedMoneyReceipt $receipt, string $id, int $customerId, int $amount): VerifiedMoneyReceipt
    {
        if ($receipt->target->type !== ExternalMoneyReceiptTargetType::BalanceAdjustment) {
            throw new BalanceAdjustmentRejected('receipt_target_mismatch');
        }
        if ($receipt->currency !== 'IDR' || $receipt->amountUnits !== (string) $amount || $receipt->decimals !== 0
            || ($receipt->evidence['customer_id'] ?? null) !== $customerId
            || ($receipt->evidence['ownership_verified'] ?? false) !== true) {
            throw new BalanceAdjustmentRejected('receipt_customer_or_money_mismatch');
        }

        return new VerifiedMoneyReceipt($receipt->identity, $receipt->beneficiary, 'IDR', (string) $amount, 0,
            MoneyReceiptTarget::balanceAdjustment($id), $receipt->evidence, $receipt->aliases, $receipt->parentClaim);
    }

    private function persistPreview(User $actor, array $attributes): BalanceAdjustmentRequest
    {
        return DB::transaction(function () use ($attributes, $actor): BalanceAdjustmentRequest {
            $actor = $this->owner(User::query()->whereKey($actor->id)->sharedLock()->firstOrFail());
            if ($attributes['credential_binding'] !== hash('sha256', $actor->password)) {
                throw new BalanceAdjustmentRejected('credentials_changed');
            }
            $preview = new BalanceAdjustmentRequest;
            $preview->forceFill($attributes)->save();
            $this->audit->logWithResolvedContext('balance.adjustment.requested', $preview, new: $this->auditValues($preview), user: $actor);

            return $preview;
        }, 5);
    }

    /**
     * One applied adjustment credit can be reversed exactly once; linked
     * Top-up/refund recovery credits are reversible without reopening their
     * original economic resolution.
     */
    public static function isReversibleOriginal(BalanceAdjustmentRequest $original): bool
    {
        if ($original->state !== 'applied') {
            return false;
        }
        if ($original->currency === 'USDT') {
            if ($original->category !== 'owner_attested' || $original->usdt_ledger_entry_id === null) {
                return false;
            }

            return CustomerUsdtBalanceEntry::query()
                ->whereKey($original->usdt_ledger_entry_id)
                ->where('kind', UsdtBalanceEntryKind::OwnerAdjustmentCredit)
                ->where('amount_micro', $original->amount)
                ->where('source_type', 'balance_adjustment')
                ->where('source_id', $original->id)
                ->whereIn('customer_usdt_balance_account_id', CustomerUsdtBalanceAccount::query()->select('id')->where('customer_id', $original->customer_id))
                ->exists();
        }

        $expectedKind = StoreBalanceEntryKind::forAdjustmentCategory($original->category);
        if ($original->currency !== 'IDR' || $original->ledger_entry_id === null || $expectedKind === null) {
            return false;
        }
        $entry = StoreBalanceEntry::query()->whereKey($original->ledger_entry_id)->first();
        $accountId = CustomerBalanceAccount::query()->where('customer_id', $original->customer_id)->value('id');

        return $entry !== null && $entry->kind === $expectedKind && (int) $entry->amount === (int) $original->amount
            && $accountId !== null && (int) $entry->customer_balance_account_id === (int) $accountId;
    }

    private function hasPostedReversal(BalanceAdjustmentRequest $original): bool
    {
        return $original->currency === 'USDT'
            ? CustomerUsdtBalanceEntry::query()->where('original_entry_id', $original->usdt_ledger_entry_id)->where('kind', UsdtBalanceEntryKind::ReversalDebit)->exists()
            : StoreBalanceEntry::query()->where('source_type', 'balance_adjustment')->where('source_id', $original->id)
                ->where('kind', StoreBalanceEntryKind::AdminAdjustmentReversal)->exists();
    }

    /**
     * Live reversal previews (approved, applied or unexpired pending) for a
     * set of original adjustment ids. Concurrent preview creation is still
     * resolved safely by the unique ledger claim at confirmation.
     *
     * @param  list<string>  $originalIds
     * @return list<string>
     */
    public function openReversalSourceIds(array $originalIds): array
    {
        if ($originalIds === []) {
            return [];
        }

        return BalanceAdjustmentRequest::query()
            ->where('category', 'reversal')
            ->whereIn('source_id', $originalIds)
            ->where(function ($query): void {
                $query->whereIn('state', ['approved', 'applied'])
                    ->orWhere(fn ($pending) => $pending->where('state', 'pending')->where('expires_at', '>', now()));
            })
            ->pluck('source_id')
            ->all();
    }

    /**
     * Reversal mirrors the original counterpart, except for a funded transfer:
     * the verified external money was not returned, so the settlement asset
     * must not be de-recognized as if it had been refunded.
     */
    private function reversalCounterpartAccount(BalanceAdjustmentRequest $original): string
    {
        if ($original->category === 'funded_transfer') {
            return 'adjustment_reversal_gain';
        }

        return DB::table('balance_adjustment_accounting_events')->where('request_id', $original->id)->value('debit_account')
            ?? 'owner_attested_adjustment_suspense';
    }

    public static function displayAmount(string $currency, int $amount): string
    {
        return $currency === 'USDT'
            ? UsdtMicroAmount::formatUnits($amount).' USDT'
            : 'Rp '.preg_replace('/\B(?=(?:\d{3})+(?!\d))/', '.', (string) $amount);
    }

    private function exactTarget(mixed $target, string $currency): int
    {
        if (! is_string($target)) {
            throw new BalanceAdjustmentRejected('invalid_target_or_reason');
        }
        try {
            if ($currency === 'IDR') {
                return $target === '0' ? 0 : $this->exactAmount($target);
            }
            if (preg_match('/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,6})?\z/', $target) === 1) {
                return preg_match('/\A0(?:\.0+)?\z/', $target) === 1 ? 0 : UsdtMicroAmount::fromDecimalString($target)->units();
            }
        } catch (BalanceAdjustmentRejected|InvalidArgumentException) {
            throw new BalanceAdjustmentRejected('invalid_target_or_reason');
        }

        throw new BalanceAdjustmentRejected('invalid_target_or_reason');
    }

    private function exactAmount(mixed $amount): int
    {
        if ((! is_int($amount) && ! is_string($amount)) || preg_match('/^[1-9][0-9]{0,18}$/D', (string) $amount) !== 1
            || (strlen((string) $amount) === strlen((string) PHP_INT_MAX) && strcmp((string) $amount, (string) PHP_INT_MAX) > 0)) {
            throw new BalanceAdjustmentRejected('invalid_amount_or_reason');
        }

        return (int) $amount;
    }

    private function registeredCustomer(mixed $telegramId): ?Customer
    {
        if (! is_string($telegramId)
            || ! preg_match('/^[1-9][0-9]{0,18}$/D', $telegramId)
            || strlen($telegramId) > strlen((string) PHP_INT_MAX)
            || (strlen($telegramId) === strlen((string) PHP_INT_MAX) && strcmp($telegramId, (string) PHP_INT_MAX) > 0)) {
            throw new BalanceAdjustmentRejected('invalid_telegram_id');
        }

        return Customer::query()->where('telegram_id', $telegramId)->first();
    }

    private function auditValues(BalanceAdjustmentRequest $preview): array
    {
        return $preview->only(['customer_id', 'owner_user_id', 'currency', 'amount', 'reason', 'category', 'source_id', 'fingerprint', 'state', 'ledger_entry_id', 'usdt_ledger_entry_id'])
            + ($preview->category === 'set_balance'
                ? ['balance_before' => $preview->balance_before, 'target_balance' => $preview->target_balance, 'balance_cursor' => $preview->balance_cursor,
                    'delta' => $preview->target_balance - $preview->balance_before]
                : []);
    }
}
