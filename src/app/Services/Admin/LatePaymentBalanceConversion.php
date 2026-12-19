<?php

namespace App\Services\Admin;

use App\Enums\GuestOrderNotificationEvent;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderNotificationEvent;
use App\Models\OrderRefund;
use App\Models\Payment;
use App\Models\SupplierFulfillment;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Suppliers\SupplierFulfillmentService;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class LatePaymentBalanceConversion
{
    public function __construct(
        private readonly LatePaymentBalanceEvidence $evidence,
        private readonly LatePaymentBalancePosting $posting,
        private readonly SupplierFulfillmentService $suppliers,
        private readonly AuditLogger $audit,
    ) {}

    public function preview(ManualFulfillmentReview $review): ?array
    {
        return $this->quote($review, $review->order, $review->payment);
    }

    public function convert(ManualFulfillmentReview $review, User $actor, string $password, string $reason, ?string $ip): void
    {
        abort_unless($actor->role === UserRole::Owner, 403);
        if (! filled($actor->password) || strlen($password) > 1024 || ! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Password Owner tidak sesuai.']);
        }
        $initial = $review->loadMissing(['order', 'payment']);
        $currency = $initial->currency;
        if (! in_array($currency, ['IDR', 'USDT'], true)) {
            throw $this->ineligible();
        }

        DB::transaction(function () use ($initial, $actor, $currency, $reason, $ip): void {
            $this->posting->lock($initial->order, $currency);
            $order = Order::query()->lockForUpdate()->findOrFail($initial->order_id);
            $payments = $order->payments()->reorder('id')->lockForUpdate()->get();
            $this->suppliers->lockForReview($order);
            $review = ManualFulfillmentReview::query()->lockForUpdate()->findOrFail($initial->id);
            $owner = User::query()->lockForUpdate()->find($actor->id);
            abort_unless($owner?->role === UserRole::Owner && hash_equals((string) $owner->password, $actor->password), 403);

            $payment = $payments->firstWhere('id', $review->payment_id);
            if ($review->state === ManualFulfillmentReview::STATE_CREDITED_TO_BALANCE) {
                return;
            }
            if ($payment === null || $review->currency !== $currency || $order->customer_id !== $initial->order->customer_id
                || $payments->contains(fn (Payment $other): bool => $other->id !== $payment->id && in_array($other->status, [PaymentStatus::Pending, PaymentStatus::Paid, PaymentStatus::Refunded], true))) {
                throw $this->ineligible();
            }
            $quote = $this->quote($review, $order, $payment, lock: true);
            if ($quote === null) {
                throw $this->ineligible();
            }

            $reference = $this->posting->credit($order, $payment, $currency, $quote['amount']);
            $review->update([
                'state' => ManualFulfillmentReview::STATE_CREDITED_TO_BALANCE,
                'balance_credit_reference' => $reference,
                'resolution_reason' => $reason,
                'actor_user_id' => $owner->id,
                'resolved_at' => now(),
            ]);
            $this->audit->log('manual_fulfillment_review.credited_to_balance', $review,
                old: ['state' => ManualFulfillmentReview::STATE_PENDING],
                new: ['state' => $review->state, 'payment_id' => $payment->id, 'amount' => $quote['amount'],
                    'currency' => $currency, 'payment_evidence_reference' => $quote['reference'],
                    'provider_paid_at' => $quote['paid_at']->format(DATE_ATOM), 'balance_credit_reference' => $reference,
                    'resolution_reason' => $reason],
                user: $owner, ip: $ip);
        }, attempts: 5);
    }

    private function quote(ManualFulfillmentReview $review, Order $order, Payment $payment, bool $lock = false): ?array
    {
        if ($review->state !== ManualFulfillmentReview::STATE_PENDING
            || $review->reason !== ManualFulfillmentReview::REASON_LATE_PAYMENT
            || $review->order_id !== $order->id || $payment->order_id !== $order->id
            || $review->payment_id !== $payment->id || $order->customer_id === null
            || $order->order_status !== OrderStatus::Expired || $order->payment_status !== PaymentStatus::Paid
            || $payment->status !== PaymentStatus::Paid || $payment->manual_alternative_at !== null
            || $review->refund_requested_at !== null || $review->refund_provider_reference !== null
            || $order->telegram_receipt_sent_at !== null || $order->telegram_credential_message_id !== null) {
            return null;
        }

        $proof = $this->evidence->prove($order, $payment, lock: $lock);
        if ($proof === null || $proof['currency'] !== $review->currency || $proof['amount'] !== $review->amount
            || OrderRefund::query()->where('order_id', $order->id)->exists()
            || ManualFulfillmentReview::query()->where('order_id', $order->id)->whereKeyNot($review->id)
                ->where('state', '!=', ManualFulfillmentReview::STATE_REJECTED)->exists()
            || InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Sale->value)->exists()
            || $order->orderItems()->whereHas('stockItems')->exists()
            || SupplierFulfillment::query()->where('order_id', $order->id)->where(fn ($query) => $query
                ->where('state', '!=', 'cancelled')->orWhereHas('purchases')->orWhereHas('manualHandoffs'))->exists()
            || OrderNotificationEvent::query()->where('order_id', $order->id)
                ->where('event_type', GuestOrderNotificationEvent::CredentialsReady->value)->exists()
            || TelegramOutboundEffect::query()->where('source_type', Order::class)->where('source_id', (string) $order->id)
                ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)->exists()) {
            return null;
        }

        return $proof;
    }

    private function ineligible(): InvalidOrderTransition
    {
        return new InvalidOrderTransition('Pembayaran tidak dapat dialihkan. Periksa bukti waktu bayar, pengiriman, dan refund pada invoice ini.');
    }
}
