<?php

namespace App\Services\Admin;

use App\Enums\ExternalMoneyReceiptStatus;
use App\Enums\ExternalMoneyReceiptTargetType;
use App\Enums\KlikQrisEnvironment;
use App\Enums\PaymentStatus;
use App\Models\ExternalMoneyReceipt;
use App\Models\ExternalMoneyReceiptParentClaim;
use App\Models\ExternalMoneyReceiptReservation;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Bsc\BscTransactionHash;
use App\Services\Checkout\BscCheckoutPaymentPreparation;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;
use App\Services\MoneyReceipts\MoneyReceiptIdentity;
use App\Services\MoneyReceipts\ProviderPaymentTimestamp;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Support\PaymentProvider;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class LatePaymentBalanceEvidence
{
    public function __construct(private ExternalMoneyReceiptWriter $receipts) {}

    /**
     * Conversion callers hold the Order and Payment locks before locking receipt ownership.
     *
     * @return array{amount: int, currency: 'IDR'|'USDT', paid_at: CarbonImmutable, reference: string}|null
     */
    public function prove(Order $order, Payment $payment, bool $lock = false): ?array
    {
        if ($payment->order_id !== $order->id || $payment->status !== PaymentStatus::Paid
            || $payment->amount <= 0 || $order->expires_at === null) {
            return null;
        }

        $qris = $payment->currency === 'IDR' && $order->currency === 'IDR'
            && $payment->amount === $order->total_amount && $payment->provider_payment_method === 'qris'
            && in_array($payment->provider, [PaymentProvider::KLIKQRIS, PaymentProvider::PAKASIR], true);
        $bsc = $payment->currency === 'USDT' && $payment->provider === PaymentProvider::MANUAL
            && $payment->method === BscCheckoutPaymentPreparation::METHOD && $payment->expired_at !== null;
        if (! $qris && ! $bsc) {
            return null;
        }

        $claims = ExternalMoneyReceipt::query()
            ->where('target_type', ExternalMoneyReceiptTargetType::OrderPayment->value)
            ->where('target_id', $payment->id)
            ->orderBy('id')->limit(2)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
        if ($claims->count() !== 1) {
            return null;
        }

        $receipt = $claims->first();
        if ($receipt->status !== ExternalMoneyReceiptStatus::Claimed || $receipt->claimed_at === null
            || ExternalMoneyReceiptReservation::query()
                ->where('legacy_type', ExternalMoneyReceiptReservation::LEGACY_TYPE_PAYMENT)
                ->where('legacy_id', $payment->id)->whereNull('resolved_at')->exists()) {
            return null;
        }

        $payload = $receipt->evidence_payload;
        $paidAt = ProviderPaymentTimestamp::parse($payload['verified_paid_at'] ?? null);
        $verifiedDeadline = ProviderPaymentTimestamp::parse($payload['verified_expires_at'] ?? null);
        if ($paidAt === null || $paidAt->getTimestamp() > $receipt->claimed_at->getTimestamp() || $paidAt->isFuture()
            || $paidAt <= $order->expires_at
            || ($payment->expired_at !== null && $paidAt <= $payment->expired_at)
            || ($payment->provider_expires_at !== null && $paidAt <= $payment->provider_expires_at)
            || ($verifiedDeadline !== null && $paidAt <= $verifiedDeadline)) {
            return null;
        }

        $amount = $payment->amount;
        if ($qris) {
            $amount = $payload['verified_total_amount'] ?? null;
            if (! is_int($amount) || $amount < $payment->amount || $amount !== $payment->provider_total_payment
                || $verifiedDeadline === null || ! $this->matchesQris($order, $payment, $receipt)) {
                return null;
            }
        } elseif (! $this->matchesBsc($payment, $receipt, $lock)) {
            return null;
        }

        return [
            'amount' => $amount,
            'currency' => $qris ? 'IDR' : 'USDT',
            'paid_at' => $paidAt,
            'reference' => $receipt->canonical_key,
        ];
    }

    private function matchesQris(Order $order, Payment $payment, ExternalMoneyReceipt $receipt): bool
    {
        if ($receipt->provider !== $payment->provider || $receipt->identity_kind !== MoneyReceiptIdentity::KIND_PROVIDER_REFERENCE
            || $receipt->beneficiary !== 'order:'.$order->id || $receipt->currency !== 'IDR'
            || $receipt->amount_units !== (string) $payment->amount || $receipt->decimals !== 0) {
            return false;
        }

        if ($payment->provider === PaymentProvider::KLIKQRIS) {
            $environment = $receipt->evidence_payload['environment'] ?? null;
            if (! is_string($environment) || KlikQrisEnvironment::tryFrom($environment)?->isRuntimeAllowed() !== true) {
                return false;
            }
        }

        try {
            $original = $this->receipts->receiptForProviderPayment($payment);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $receipt->canonical_key === $original->canonicalKey()
            && hash_equals($receipt->fingerprint, $original->fingerprint());
    }

    private function matchesBsc(Payment $payment, ExternalMoneyReceipt $receipt, bool $lock): bool
    {
        $hash = BscTransactionHash::normalize((string) $payment->provider_reference);
        if ($receipt->provider !== 'bsc' || $receipt->identity_kind !== MoneyReceiptIdentity::KIND_BSC_LOG
            || $receipt->currency !== 'USDT' || $receipt->chain_id !== 56 || $hash === null || $receipt->tx_hash !== $hash
            || $receipt->log_index === null || $receipt->decimals === null) {
            return false;
        }

        $detail = $payment->bscDetail()->first();
        if ($detail === null || $detail->chain_id !== $receipt->chain_id || $detail->token_decimals !== $receipt->decimals
            || $detail->payable_amount_micro !== $payment->amount || $detail->expected_token_units !== $receipt->amount_units
            || strtolower((string) $detail->receiver_address) !== $receipt->beneficiary) {
            return false;
        }

        try {
            if (UsdtMicroAmount::fromRawTokenUnits($receipt->amount_units, $receipt->decimals)->units() !== $payment->amount) {
                return false;
            }
            $original = $this->receipts->receiptForBscPayment(
                $payment, $detail->chain_id, $hash, $receipt->log_index,
                $detail->receiver_address, $detail->expected_token_units, $detail->token_decimals,
            );
            if ($receipt->canonical_key !== $original->canonicalKey() || ! hash_equals($receipt->fingerprint, $original->fingerprint())) {
                return false;
            }
        } catch (InvalidArgumentException) {
            return false;
        }

        $parent = ExternalMoneyReceiptParentClaim::query()
            ->where('chain_id', $receipt->chain_id)->where('tx_hash', $hash)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        return $parent?->status === ExternalMoneyReceiptStatus::Claimed
            && $parent->target_type === ExternalMoneyReceiptTargetType::OrderPayment
            && $parent->target_id === $payment->id && (int) $parent->external_money_receipt_id === (int) $receipt->id;
    }
}
