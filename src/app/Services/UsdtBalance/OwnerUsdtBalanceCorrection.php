<?php

namespace App\Services\UsdtBalance;

use App\Enums\UsdtBalanceEntryKind;
use App\Models\BalanceAdjustmentRequest;

final class OwnerUsdtBalanceCorrection extends UsdtBalanceSource
{
    private readonly bool $debit;

    private readonly string $requestId;

    private readonly string $requestFingerprint;

    public function __construct(BalanceAdjustmentRequest $request)
    {
        $this->debit = $request->decreasesBalance();
        $this->requestId = $request->id;
        $this->requestFingerprint = $request->fingerprint;
        parent::__construct((int) $request->customer_id, UsdtMicroAmount::fromUnits($request->amount));
    }

    public function kind(): UsdtBalanceEntryKind
    {
        return $this->debit ? UsdtBalanceEntryKind::OwnerBalanceCorrectionDebit : UsdtBalanceEntryKind::OwnerBalanceCorrectionCredit;
    }

    public function sourceType(): string
    {
        return 'balance_adjustment';
    }

    public function sourceId(): string
    {
        return $this->requestId;
    }

    protected function variant(): string
    {
        return 'owner_balance_correction';
    }

    protected function fingerprintFields(): array
    {
        return ['request_id' => $this->requestId, 'request_fingerprint' => $this->requestFingerprint];
    }
}
