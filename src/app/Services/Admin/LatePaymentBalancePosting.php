<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidOrderTransition;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\LatePaymentUsdtCredit;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Support\PaymentProvider;
use Illuminate\Support\Facades\DB;
use LogicException;

final class LatePaymentBalancePosting
{
    public function __construct(
        private readonly StoreBalanceLedger $idr,
        private readonly CustomerUsdtBalanceLedger $usdt,
    ) {}

    /** Acquire the balance lock before locking the Order and Payment. */
    public function lock(Order $order, string $currency): void
    {
        $this->assertTransaction();
        $customer = $this->customer($order);

        match ($currency) {
            'IDR' => $this->idr->lockForTransaction($customer),
            'USDT' => $this->usdt->lockForTransaction($customer),
            default => throw new InvalidOrderTransition('Late payment balance must be IDR or USDT.'),
        };
    }

    /** Use the locked Order and Payment after review has authorized the exact external amount. */
    public function credit(Order $order, Payment $payment, string $currency, int $amount): string
    {
        $this->assertTransaction();
        if ($payment->order_id !== $order->id || $payment->status !== PaymentStatus::Paid
            || $payment->currency !== $currency || $amount <= 0
            || in_array($payment->provider, [PaymentProvider::STORE_BALANCE, PaymentProvider::USDT_BALANCE], true)) {
            throw new InvalidOrderTransition('Balance posting requires the Order’s paid external Payment and matching currency.');
        }

        $customer = $this->customer($order);
        $entry = match ($currency) {
            'IDR' => $this->idr->creditLatePayment($customer, $payment->id, $amount),
            'USDT' => $this->usdt->creditLatePayment($customer, new LatePaymentUsdtCredit(
                (int) $customer->id,
                UsdtMicroAmount::fromUnits($amount),
                $order->id,
                $payment->id,
            )),
            default => throw new InvalidOrderTransition('Late payment balance must be IDR or USDT.'),
        };

        return $currency.':'.$entry->entryId;
    }

    private function customer(Order $order): Customer
    {
        return $order->customer ?? throw new InvalidOrderTransition('Late payment balance requires an Order with a Customer.');
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Late payment balance posting requires the review transaction.');
        }
    }
}
