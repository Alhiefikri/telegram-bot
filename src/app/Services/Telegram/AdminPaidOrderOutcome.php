<?php

namespace App\Services\Telegram;

use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectType;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\SupplierFulfillment;
use App\Models\TelegramOutboundEffect;

final class AdminPaidOrderOutcome
{
    public const ESCALATION_SECONDS = 120;

    public function applies(Order $order): bool
    {
        return $order->api_order_claim_id === null && filled($order->customer?->telegram_id);
    }

    /** @return array{ready: bool, resolved: bool, intervention: bool, lines: list<string>, action: string} */
    public function read(Order $order): array
    {
        $fulfillments = SupplierFulfillment::query()->with(['purchases.supplier', 'manualHandoffs'])->where('order_id', $order->id)->get()->keyBy('order_item_id');
        $effects = TelegramOutboundEffect::query()->where('source_type', Order::class)->where('source_id', (string) $order->id)
            ->where('effect_type', TelegramOutboundEffectType::ReceiptCredentials->value)->get();
        if (TelegramOutboundEffectService::hasOrderOnlyReceipt($order)) {
            $effects = $effects->filter(fn ($effect) => ($effect->outcome_metadata['account_count'] ?? 0) > 0
                || (($effect->outcome_metadata['link_package_pending'] ?? null) === false
                    && ($effect->outcome_metadata['contains_credentials'] ?? false) === true)
                || str_starts_with((string) $effect->effect_group_key, TelegramOutboundEffectService::manualReceiptGroupKey($order->id)));
        }
        $order->orderItems->loadCount('stockItems');
        $allocationCount = $order->orderItems->sum('stock_items_count');
        $linkPackageAllocationCount = $order->orderItems->filter(fn ($item) => $item->isLinkPackage())->sum('stock_items_count');
        $nonLinkAllocationCount = $allocationCount - $linkPackageAllocationCount;
        $complete = false;
        $deliveryProven = false;
        foreach ($effects->groupBy('effect_group_key') as $key => $group) {
            if (app(TelegramOutboundEffectLedgerProtocol::class)->isReceiptGroupComplete($key)
                && $group->every(fn ($effect) => app(TelegramOutboundEffectPolicy::class)->isReceiptEffectComplete($effect)
                    && ($effect->state->value !== 'sent' || app(TelegramOutboundResponseValidator::class)->isValidMessageId((string) $effect->telegram_message_id)))) {
                $complete = true;
                $metadata = $group->first()->outcome_metadata ?? [];
                $sentCredentialChunks = $group->filter(fn ($effect) => $effect->state->value === 'sent'
                    && ($effect->outcome_metadata['contains_credentials'] ?? null) === true
                    && ($effect->outcome_metadata['link_package_pending'] ?? false) === false)->count();
                if ($allocationCount > 0 && isset($metadata['account_count']) && $sentCredentialChunks > 0) {
                    $accountsMatch = (int) $metadata['account_count'] === $nonLinkAllocationCount;
                    $packagesMatch = $linkPackageAllocationCount === 0
                        || ($group->every(fn ($effect) => ($effect->outcome_metadata['link_package_pending'] ?? null) === false)
                            && $sentCredentialChunks >= $linkPackageAllocationCount);
                    if ($accountsMatch && $packagesMatch) {
                        $deliveryProven = true;
                    }
                }
            }
        }
        $credentialEffects = $effects->filter(fn ($effect) => ($effect->outcome_metadata['contains_credentials'] ?? null) !== false
            && ! ($effect->sequence === 1 && $effect->template_version === TelegramOutboundEffectService::TEMPLATE_RECEIPT_INVOICE));
        $acknowledgedChunks = $credentialEffects->filter(fn ($effect) => $effect->state->value === 'sent'
            && app(TelegramOutboundResponseValidator::class)->isValidMessageId((string) $effect->telegram_message_id))->count();
        $unknown = $credentialEffects->contains(fn ($effect) => in_array($effect->state->value, ['unknown', 'manual_review'], true));
        $failed = $credentialEffects->contains(fn ($effect) => app(TelegramOutboundEffectPolicy::class)->isTerminalFailure($effect));
        $failure = $credentialEffects->first(fn ($effect) => app(TelegramOutboundEffectPolicy::class)->isTerminalFailure($effect));
        $failureReason = match ($failure?->last_error_code) {
            'telegram_http_403' => 'Telegram menolak akses bot ke buyer',
            'telegram_http_400' => 'Telegram menolak permintaan pengiriman',
            default => 'pengiriman berhenti pada kegagalan pasti; periksa bukti effect',
        };
        $review = ManualFulfillmentReview::query()->where('order_id', $order->id)->open()->exists();
        $resolved = $order->orderItems->isNotEmpty();
        $intervention = $review || $unknown || $failed;
        $lines = [];
        foreach ($order->orderItems as $item) {
            $f = $fulfillments->get($item->id);
            $supplierResolved = true;
            $allRejected = $f !== null && $f->state === 'review' && $f->purchases->isNotEmpty()
                && $f->purchases->every(fn ($purchase) => $purchase->state === 'rejected' && $purchase->committed_at === null);
            $intervention = $intervention || $f?->state === 'review';
            $purchases = [];
            foreach ($f?->purchases ?? [] as $purchase) {
                $acquired = $purchase->committed_at !== null && filled($purchase->supplier_order_id)
                    && $purchase->actual_cost_micros !== null && $purchase->observed_quantity !== null;
                $rejected = $purchase->state === 'rejected' && $purchase->committed_at === null;
                $manual = $purchase->state === 'delivered' && $purchase->last_error === 'manual_delivery' && $purchase->dispatched_at === null;
                $supplierResolved = $supplierResolved && (($acquired && ! in_array($purchase->state, ['ambiguous', 'review'], true)) || $rejected || $manual);
                $intervention = $intervention || in_array($purchase->state, ['ambiguous', 'review'], true) || $f->state === 'review';
                $purchases[] = $purchase->supplier->name.' · '.($acquired
                    ? 'pembelian berhasil ('.$purchase->observed_quantity.'/'.$purchase->quantity.' unit)'
                        .(in_array($purchase->state, ['ambiguous', 'review'], true) ? '; perlu diperiksa' : '')
                    : ($manual ? 'akun pengganti diisi manual'
                        : ($rejected ? 'pembelian ditolak; tidak ada debit'
                            : 'hasil pembelian belum dapat dipastikan; jangan beli ulang')));
            }
            if ($f !== null && $purchases === []) {
                $supplierResolved = false;
                $purchases[] = 'belum terkonfirmasi; jangan beli ulang';
            }
            $handoff = (int) ($f?->manualHandoffs->sum('quantity') ?? 0);
            $allocated = (int) $item->stock_items_count;
            $delivered = $deliveryProven ? $allocated : 0;
            $refunded = (int) ($f?->refunded_quantity ?? 0);
            $buyerResolved = ($deliveryProven && $delivered + $refunded === (int) $item->quantity)
                || $handoff + $refunded >= $item->quantity || $failed || ($allRejected && $allocated === 0 && ! $item->manual_unlimited);
            $buyer = $deliveryProven ? $delivered.'/'.$item->quantity.' unit terkirim'
                : ($complete ? 'receipt terkirim; jumlah unit belum terbukti'
                : ($handoff > 0 ? $handoff.'/'.$item->quantity.' unit diserahkan di luar bot'
                : ($unknown ? 'hasil pengiriman Telegram belum dapat dipastikan; jangan kirim ulang'
                : ($failed ? ($acknowledgedChunks > 0 ? 'pengiriman sebagian; jumlah unit belum pasti' : 'akun belum terkirim')
                    .'; '.$failureReason
                : ($allRejected && $allocated === 0 ? '0/'.$item->quantity.' unit terkirim; pembelian ditolak'
                : 'pengiriman belum terkonfirmasi; jangan kirim ulang')))));
            $resolved = $resolved && $supplierResolved && $buyerResolved && (! $unknown || $complete);
            $lines[] = $item->product_name.' x '.$item->quantity.': '.$buyer.($refunded > 0 ? '; '.$refunded.' unit refund tercatat' : '');
            $lines[] = $purchases === [] ? 'Supplier: tidak digunakan (stok lokal)' : 'Supplier: '.implode('; ', $purchases);
        }
        if ($complete && $review) {
            $resolved = false;
        }
        $paidAt = $order->payments->filter(fn ($payment) => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null)->min('paid_at');
        $deadline = $paidAt !== null && $paidAt->copy()->addSeconds(self::ESCALATION_SECONDS)->lte(now());
        if (! $resolved) {
            $lines[] = 'Alasan: '.($paidAt === null ? 'waktu pembayaran belum terkonfirmasi'
                : ($deadline ? 'belum selesai setelah 120 detik' : 'perlu pemeriksaan'));
        }

        return ['ready' => $resolved || $intervention || $deadline || $paidAt === null, 'resolved' => $resolved, 'intervention' => $intervention, 'lines' => $lines,
            'action' => $resolved && $complete ? 'Order selesai. Tidak perlu proses ulang.'
                : 'Periksa dashboard / Manual Delivery Review. Jangan beli ulang, refund, atau kirim ulang sebelum diperiksa.'];
    }
}
