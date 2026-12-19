<?php

namespace App\Services\UsdtBalance;

use App\Enums\UsdtBalanceEntryKind;

final class LatePaymentUsdtCredit extends UsdtBalanceSource
{
    public function __construct(
        int $customerId,
        UsdtMicroAmount $amount,
        private readonly string $orderId,
        private readonly string $paymentId,
    ) {
        self::assertIdentifier('order id', $orderId);
        self::assertIdentifier('payment id', $paymentId);
        parent::__construct($customerId, $amount);
    }

    public function kind(): UsdtBalanceEntryKind
    {
        return UsdtBalanceEntryKind::LatePaymentCredit;
    }

    public function sourceType(): string
    {
        return 'late_payment_balance';
    }

    public function sourceId(): string
    {
        return $this->paymentId;
    }

    protected function variant(): string
    {
        return $this->sourceType();
    }

    protected function fingerprintFields(): array
    {
        return ['order_id' => $this->orderId, 'payment_id' => $this->paymentId];
    }
}
