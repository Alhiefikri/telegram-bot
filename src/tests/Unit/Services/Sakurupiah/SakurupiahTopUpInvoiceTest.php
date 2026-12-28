<?php

namespace Tests\Unit\Services\Sakurupiah;

use App\Enums\SakurupiahEnvironment;
use App\Models\StoreBalanceTopUp;
use App\Services\Sakurupiah\SakurupiahInvoice;
use App\Services\Sakurupiah\SakurupiahInvoiceIntegrityException;
use App\Services\Sakurupiah\SakurupiahPayableInvoice;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\QrisTestPayload;
use Tests\TestCase;

final class SakurupiahTopUpInvoiceTest extends TestCase
{
    #[DataProvider('feeContracts')]
    public function test_validated_invoice_keeps_credit_separate_from_payable_total(int $payer, int $total): void
    {
        config()->set('services.sakurupiah.qris_contract.merchant_fee', $payer);

        $invoice = $this->validateInvoice([
            'merchant_fee' => $payer,
            'total' => $total,
            'qr' => QrisTestPayload::forAmount($total),
        ]);

        $this->assertSame($total, $invoice->totalAmount());
        $this->assertSame(290, $invoice->providerFee());
        $this->assertSame($payer === 2, $invoice->customerPaysFee());
    }

    public static function feeContracts(): array
    {
        return [
            'merchant fee keeps the customer total at the requested credit' => [1, 5000],
            'customer fee increases the total but not the requested credit' => [2, 5290],
        ];
    }

    #[DataProvider('invalidInvoiceFields')]
    public function test_invoice_must_pass_validation_before_its_snapshot_can_be_used(array $overrides, string $reason): void
    {
        config()->set('services.sakurupiah.qris_contract.merchant_fee', 2);

        try {
            $this->validateInvoice($overrides);
            $this->fail('Expected the provider invoice to be rejected.');
        } catch (SakurupiahInvoiceIntegrityException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }

    public static function invalidInvoiceFields(): array
    {
        return [
            'foreign merchant reference' => [['merchant_ref' => 'OTHER-TOP-UP'], 'merchant_reference'],
            'different channel' => [['payment_kode' => 'QRISC'], 'payment_method'],
            'wrong base amount' => [['amount' => 4999], 'amount'],
            'different fee payer' => [['merchant_fee' => 1], 'fee_payer'],
            'missing fee' => [['fee' => null], 'fee'],
            'total below requested credit' => [['total' => 4999], 'fee'],
            'QR encodes base amount instead of payable total' => [['qr' => QrisTestPayload::forAmount(5000)], 'qris_presentation'],
            'invoice is not pending' => [['status' => 'berhasil'], 'status'],
        ];
    }

    private function validateInvoice(array $overrides): SakurupiahPayableInvoice
    {
        $this->travelTo('2026-12-26 09:00:00 +07:00');
        $topUp = new StoreBalanceTopUp([
            'provider' => 'sakurupiah',
            'currency' => 'IDR',
            'amount' => 5000,
            'merchant_ref' => 'TOP-408',
            'sakurupiah_channel' => 'QRISMU',
        ]);
        $invoice = SakurupiahInvoice::fromPayload(array_replace([
            'trx_id' => 'trx-408',
            'merchant_ref' => 'TOP-408',
            'payment_kode' => 'QRISMU',
            'status' => 'pending',
            'amount' => 5000,
            'total' => 5290,
            'fee' => 290,
            'merchant_fee' => 2,
            'expired' => '2026-12-26 10:00:00',
            'qr' => QrisTestPayload::forAmount(5290),
        ], $overrides));

        return SakurupiahPayableInvoice::fromTopUp(
            $topUp,
            $invoice,
            CarbonImmutable::parse('2026-12-26 10:00:00 +07:00'),
            SakurupiahEnvironment::Sandbox,
        );
    }
}
