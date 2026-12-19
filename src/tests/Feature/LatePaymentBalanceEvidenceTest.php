<?php

namespace Tests\Feature;

use App\Enums\ExternalMoneyReceiptClaimOutcome;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ExternalMoneyReceiptReservation;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Services\Admin\LatePaymentBalanceEvidence;
use App\Services\KlikQris\KlikQrisCallbackProcessor;
use App\Services\KlikQris\KlikQrisTransaction;
use App\Services\MoneyReceipts\ExternalMoneyReceiptReservations;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;
use App\Services\Pakasir\PakasirCallbackProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LatePaymentBalanceEvidenceTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('klikQrisPaidTimes')]
    public function test_verified_klikqris_gross_requires_a_provider_payment_after_both_deadlines(mixed $paidAt, bool $late): void
    {
        $this->travelTo('2026-12-17 10:30:00 UTC');
        Queue::fake();
        $order = $this->expiredOrder();
        $payment = Payment::factory()->for($order)->create([
            'provider' => 'klikqris',
            'method' => 'QRIS',
            'provider_payment_method' => 'qris',
            'amount' => 20_000,
            'provider_total_payment' => 20_410,
            'provider_expires_at' => now()->subMinutes(10),
            'expired_at' => $order->expires_at,
            'status' => PaymentStatus::Expired,
        ]);
        $status = KlikQrisTransaction::fromStatusPayload([
            'order_id' => $payment->merchant_ref,
            'amount' => 20_000,
            'total_amount' => 20_410,
            'status' => 'SUCCESS',
            'expired_at' => '2026-12-17T10:20:00Z',
            'paid_at' => $paidAt,
        ]);

        app(KlikQrisCallbackProcessor::class)->processReconciliationForPayment($payment, $status);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);

        $evidence = app(LatePaymentBalanceEvidence::class);
        $proof = $evidence->prove($order->fresh(), $payment);
        if (! $late) {
            $this->assertNull($proof);

            return;
        }

        $this->assertSame(20_410, $proof['amount']);
        $this->assertSame('IDR', $proof['currency']);
        $this->assertSame('2026-12-17T10:20:01+00:00', $proof['paid_at']->toIso8601String());
        $payment->update(['provider_total_payment' => 20_411]);
        $this->assertNull($evidence->prove($order->fresh(), $payment));
    }

    public static function klikQrisPaidTimes(): array
    {
        return [
            'latest deadline passed' => ['2026-12-17T17:20:01+07:00', true],
            'exactly on provider deadline' => ['2026-12-17T10:20:00Z', false],
            'after order but before provider deadline' => ['2026-12-17T10:19:59Z', false],
            'not an absolute instant' => ['now', false],
            'malformed paid time' => ['not-a-date', false],
            'non scalar paid time' => [['2026-12-17T10:20:01Z'], false],
            'settlement time unavailable' => [null, false],
        ];
    }

    #[DataProvider('pakasirProviderResponses')]
    public function test_pakasir_uses_transaction_detail_time_and_does_not_infer_gross(string $providerPaidAt, int $fee, bool $eligible): void
    {
        $this->travelTo('2026-12-17 10:30:00 UTC');
        Queue::fake();
        config([
            'services.pakasir.slug' => 'test-project',
            'services.pakasir.api_key' => 'test-key',
            'services.pakasir.base_url' => 'https://app.pakasir.com',
        ]);
        $order = $this->expiredOrder();
        $payment = Payment::factory()->for($order)->create([
            'provider' => 'pakasir',
            'provider_payment_method' => 'qris',
            'amount' => 20_000,
            'provider_fee' => $fee,
            'provider_total_payment' => 20_000 + $fee,
            'provider_expires_at' => $order->expires_at,
            'expired_at' => $order->expires_at,
            'status' => PaymentStatus::Expired,
        ]);
        $callback = [
            'order_id' => $payment->merchant_ref,
            'project' => 'test-project',
            'amount' => 20_000,
            'status' => 'completed',
            'payment_method' => 'qris',
            'completed_at' => '2026-12-17T10:25:00Z',
        ];
        Http::preventStrayRequests();
        Http::fake(['https://app.pakasir.com/api/transactiondetail*' => Http::response([
            'transaction' => array_replace($callback, ['completed_at' => $providerPaidAt]),
        ])]);

        app(PakasirCallbackProcessor::class)->processCallback($callback);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $proof = app(LatePaymentBalanceEvidence::class)->prove($order->fresh(), $payment);

        if ($eligible) {
            $this->assertSame(20_000, $proof['amount']);
            $this->assertSame('2026-12-17T10:12:00+00:00', $proof['paid_at']->toIso8601String());
        } else {
            $this->assertNull($proof);
        }
    }

    public static function pakasirProviderResponses(): array
    {
        return [
            'verified no-fee payment' => ['2026-12-17T10:12:00Z', 0, true],
            'callback claims late but provider says on time' => ['2026-12-17T10:09:59Z', 0, false],
            'provider status does not prove the fee-inclusive amount' => ['2026-12-17T10:12:00Z', 410, false],
        ];
    }

    public function test_bsc_proof_uses_original_micros_and_fails_if_the_parent_transaction_is_held(): void
    {
        $this->travelTo('2026-12-17 10:30:00 UTC');
        $writer = app(ExternalMoneyReceiptWriter::class);
        $order = $this->expiredOrder();
        $hash = '0x'.str_repeat('f', 64);
        $payment = Payment::factory()->for($order)->create([
            'provider' => 'manual',
            'method' => 'USDT_BEP20',
            'currency' => 'USDT',
            'amount' => 1_200_001,
            'provider_reference' => $hash,
            'status' => PaymentStatus::Paid,
            'expired_at' => $order->expires_at,
        ]);
        $detail = PaymentBscDetail::factory()->forPayment($payment)->create();
        $receipt = $writer->receiptForBscPayment(
            $payment, 56, $hash, 3, $detail->receiver_address, $detail->expected_token_units, $detail->token_decimals,
            verifiedPaidAt: now()->subMinute(),
        );
        $writer->claim($receipt, ExternalMoneyReceiptReservations::SOURCE_RUNTIME,
            ExternalMoneyReceiptReservation::LEGACY_TYPE_PAYMENT, $payment->id);

        $evidence = app(LatePaymentBalanceEvidence::class);
        $proof = $evidence->prove($order, $payment);
        $this->assertSame(1_200_001, $proof['amount']);
        $this->assertSame('USDT', $proof['currency']);
        $this->assertSame($receipt->canonicalKey(), $proof['reference']);

        $other = Payment::factory()->create();
        $conflicting = $writer->receiptForBscPayment(
            $other, 56, $hash, 4, $detail->receiver_address, $detail->expected_token_units, $detail->token_decimals,
        );
        $this->assertSame(ExternalMoneyReceiptClaimOutcome::Review, $writer->claim($conflicting,
            ExternalMoneyReceiptReservations::SOURCE_RUNTIME, ExternalMoneyReceiptReservation::LEGACY_TYPE_PAYMENT, $other->id));
        $this->assertNull($evidence->prove($order, $payment));
    }

    private function expiredOrder(): Order
    {
        return Order::factory()->create([
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Expired,
            'total_amount' => 20_000,
            'currency' => 'IDR',
            'expires_at' => now()->subMinutes(20),
        ]);
    }
}
