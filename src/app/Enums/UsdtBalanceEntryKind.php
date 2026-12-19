<?php

namespace App\Enums;

enum UsdtBalanceEntryKind: string
{
    case FundingCredit = 'funding_credit';
    case OwnerAdjustmentCredit = 'owner_adjustment_credit';
    case OwnerBalanceCorrectionCredit = 'owner_balance_correction_credit';
    case OwnerBalanceCorrectionDebit = 'owner_balance_correction_debit';
    case PurchaseDebit = 'purchase_debit';
    case RefundCredit = 'refund_credit';
    case ReversalDebit = 'reversal_debit';
    case LatePaymentCredit = 'late_payment_credit';

    public function direction(): int
    {
        return match ($this) {
            self::FundingCredit, self::RefundCredit, self::OwnerAdjustmentCredit,
            self::OwnerBalanceCorrectionCredit, self::LatePaymentCredit => 1,
            self::PurchaseDebit, self::ReversalDebit, self::OwnerBalanceCorrectionDebit => -1,
        };
    }

    public function isCredit(): bool
    {
        return $this->direction() === 1;
    }

    public static function debitValues(): array
    {
        return array_values(array_map(
            static fn (self $kind): string => $kind->value,
            array_filter(self::cases(), static fn (self $kind): bool => $kind->direction() < 0),
        ));
    }
}
