<?php

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ExternalMoneyReceiptReservation;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Services\MoneyReceipts\ExternalMoneyReceiptReservations;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;

trait BuildsLatePaymentBalanceFixture
{
    private function latePayment(string $currency = 'IDR', string $timing = 'late'): ManualFulfillmentReview
    {
        $expires = now()->subHour()->startOfSecond();
        $paidAt = match ($timing) {
            'missing' => null,
            'on-time' => $expires->copy()->subSecond(),
            'at-deadline' => $expires->copy(),
            default => $expires->copy()->addMinute(),
        };
        $usdt = $currency === 'USDT';
        $amount = $usdt ? 1_250_001 : 20_410;
        $order = Order::factory()->create([
            'expires_at' => $expires,
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Paid,
            'total_amount' => $usdt ? 20_000 : $amount,
        ]);
        $reference = $usdt ? '0x'.bin2hex(random_bytes(32)) : 'qr-'.bin2hex(random_bytes(12));
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => $usdt ? 'manual' : 'pakasir',
            'method' => $usdt ? 'USDT_BEP20' : 'QRIS',
            'provider_payment_method' => $usdt ? null : 'qris',
            'currency' => $currency,
            'amount' => $amount,
            'provider_total_payment' => $amount,
            'provider_reference' => $reference,
            'expired_at' => $expires,
            'provider_expires_at' => $usdt ? null : $expires,
            'paid_at' => now(),
            'status' => PaymentStatus::Paid,
        ]);
        $writer = app(ExternalMoneyReceiptWriter::class);
        if ($usdt) {
            $bsc = PaymentBscDetail::factory()->forPayment($payment)->create([
                'verification_status' => PaymentBscDetail::STATUS_MANUAL_REVIEW,
                'current_tx_hash' => $reference,
            ]);
            $claim = $writer->claim($writer->receiptForBscPayment(
                $payment, $bsc->chain_id, $reference, 0, $bsc->receiver_address, $bsc->expected_token_units, $bsc->token_decimals,
                verifiedPaidAt: $paidAt,
            ), ExternalMoneyReceiptReservations::SOURCE_RUNTIME, ExternalMoneyReceiptReservation::LEGACY_TYPE_PAYMENT, $payment->id);
        } else {
            $claim = $writer->claimProviderPayment($payment, verifiedPaidAt: $paidAt,
                verifiedExpiresAt: $payment->provider_expires_at, verifiedGrossAmount: $amount);
        }
        if (! $claim->allowsMoneyEffect()) {
            throw new \LogicException('Late payment fixture did not claim its receipt.');
        }

        return ManualFulfillmentReview::query()->create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => $amount,
            'currency' => $currency,
            'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
            'state' => ManualFulfillmentReview::STATE_PENDING,
            'provider_reference' => $reference,
        ]);
    }
}
