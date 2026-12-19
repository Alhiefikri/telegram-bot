<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StoreBalanceEntryKind;
use App\Enums\UsdtBalanceEntryKind;
use App\Models\CustomerUsdtBalanceEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreBalanceEntry;
use App\Services\Admin\LatePaymentBalancePosting;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class LatePaymentBalancePostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_idr_late_payment_posts_exactly_once_without_a_purchase_debit(): void
    {
        $payment = $this->paidPayment('IDR');

        $reference = $this->postCredit($payment, 10_203);
        $this->assertSame($reference, $this->postCredit($payment, 10_203));

        $entry = StoreBalanceEntry::query()->sole();
        $this->assertSame('IDR:'.$entry->id, $reference);
        $this->assertSame(StoreBalanceEntryKind::LatePaymentCredit, $entry->kind);
        $this->assertSame($payment->id, $entry->source_id);
        $this->assertNull($entry->refund_order_id);
        $this->assertSame(10_203, app(StoreBalanceLedger::class)->snapshot($payment->order->customer)->balance());
        $this->assertDatabaseCount('customer_usdt_balance_entries', 0);
    }

    public function test_usdt_late_payment_posts_the_exact_micros_and_one_balanced_event(): void
    {
        $payment = $this->paidPayment('USDT');

        $reference = $this->postCredit($payment, 1_234_567);
        $this->assertSame($reference, $this->postCredit($payment, 1_234_567));
        try {
            $this->postCredit($payment, 1_234_568);
            $this->fail('A changed amount cannot reuse a credited Payment.');
        } catch (InvalidArgumentException) {
            $entry = CustomerUsdtBalanceEntry::query()->sole();
            $this->assertSame('USDT:'.$entry->id, $reference);
            $this->assertSame(UsdtBalanceEntryKind::LatePaymentCredit, $entry->kind);
            $this->assertSame($payment->id, $entry->source_id);
            $this->assertNull($entry->original_entry_id);
            $this->assertSame(1_234_567, app(CustomerUsdtBalanceLedger::class)->snapshot($payment->order->customer)->balanceMicro());
            $this->assertDatabaseCount('store_balance_entries', 0);
            $this->assertDatabaseCount('customer_usdt_balance_accounting_events', 1);
            $this->assertDatabaseHas('customer_usdt_balance_accounting_events', [
                'customer_usdt_balance_entry_id' => $entry->id,
                'amount_micro' => 1_234_567,
                'debit_account' => 'usdt_settlement_asset',
                'credit_account' => 'customer_usdt_liability',
            ]);
        }
    }

    public function test_outer_rollback_removes_the_usdt_balance_posting_and_its_accounting_event(): void
    {
        $payment = $this->paidPayment('USDT');
        $failure = new RuntimeException('Rollback after posting');

        try {
            DB::transaction(function () use ($payment, $failure): void {
                $this->postCredit($payment, 1_234_567);

                throw $failure;
            });
            $this->fail('The outer transaction should have rolled back.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertDatabaseCount('customer_usdt_balance_accounts', 0);
            $this->assertDatabaseCount('customer_usdt_balance_entries', 0);
            $this->assertDatabaseCount('customer_usdt_balance_accounting_events', 0);
        }
    }

    private function paidPayment(string $currency): Payment
    {
        $order = Order::factory()->create([
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Paid,
        ]);

        return Payment::factory()->for($order)->create([
            'provider' => $currency === 'IDR' ? 'klikqris' : 'bsc',
            'method' => $currency === 'IDR' ? 'QRIS' : 'USDT_BEP20',
            'amount' => $currency === 'IDR' ? 10_000 : 1_234_567,
            'currency' => $currency,
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
        ]);
    }

    private function postCredit(Payment $payment, int $amount): string
    {
        return DB::transaction(function () use ($payment, $amount): string {
            $posting = app(LatePaymentBalancePosting::class);
            $posting->lock($payment->order, $payment->currency);
            $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            return $posting->credit($order, $lockedPayment, $payment->currency, $amount);
        });
    }
}
