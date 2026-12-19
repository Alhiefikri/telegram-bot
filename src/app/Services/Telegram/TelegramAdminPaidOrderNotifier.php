<?php

namespace App\Services\Telegram;

use App\Enums\PaymentStatus;
use App\Exceptions\TelegramOutboundPreSendException;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SupplierFulfillment;
use App\Models\SupplierPurchase;
use App\Services\PaymentReceiptReport;
use App\Support\DogfoodTiming;
use App\Support\StockDisplay;
use Illuminate\Database\Eloquent\Collection;

class TelegramAdminPaidOrderNotifier
{
    public function __construct(
        private readonly TelegramBotClient $bot,
        private readonly TelegramAdminAccess $adminAccess,
        private readonly PaymentReceiptReport $receiptReport,
        private readonly TelegramUiIcons $uiIcons,
        private readonly TelegramProductNameRenderer $productNames,
        private readonly TelegramLocalFulfillmentLink $fulfillmentLink,
    ) {}

    /**
     * Ledger-backed compatibility entry point for direct callers.
     */
    public function send(Order $order): void
    {
        $effects = app(TelegramOutboundEffectService::class);
        $effect = $effects->recordAdminOrderPaidNotification($order);

        if ($effect !== null) {
            app(AdminOrderNotificationDeliveryPipeline::class)->deliver($effect);
        }
    }

    /**
     * Send a paid notification for a claimed Telegram Outbound Effect.
     * Claiming and finalization remain owned by TelegramOutboundEffectLedgerProtocol.
     *
     * @return array<string, mixed>
     */
    public function sendEffect(Order $order, string $chatId, bool $reviewNotice = false, ?array $outcome = null, ?string $reviewId = null, bool $fixedReview = false, ?int $replaceMessageId = null, bool $compact = false): array
    {
        if (blank(config('services.telegram.token'))
            || preg_match('/^[1-9][0-9]*$/', $chatId) !== 1) {
            throw new TelegramOutboundPreSendException('Paid admin Telegram notification is not configured.');
        }

        $claimed = $order->fresh(['customer', 'orderItems', 'payments']) ?? $order;
        if ($compact) {
            $payment = $this->relevantPayment($claimed);
            $message = implode("\n", [
                $this->uiIcons->renderTextIcon('message.notification').' Pembayaran diterima',
                'Invoice: '.$claimed->invoice_number,
                'Pembeli: '.$this->buyerLabel($claimed),
                'Sumber: '.$this->sourceLabel($claimed),
                'Metode: '.$this->paymentLabel($payment),
                'Produk:',
                ...$this->itemLines($claimed),
                ...($claimed->api_order_claim_id === null && $claimed->customer?->telegram_id
                    ? $this->compactSupplierOrderLines($claimed) : []),
            ]);

            return $this->sendNotice($claimed, $chatId, $message, ['inline_keyboard' => [[$this->invoiceButton($claimed)]]], null);
        }

        $fulfillments = SupplierFulfillment::query()->with(['currentPurchase', 'purchases.supplier', 'manualHandoffs'])
            ->where('order_id', $claimed->getKey())->orderBy('id')->get();
        $review = $this->fulfillmentLink->reviewFor($claimed, includeManualUnlimited: true);
        $fulfillmentUrl = $review === null ? null : $this->fulfillmentLink->url($review);
        $missingAccounts = 0;
        if ($fulfillmentUrl !== null) {
            $claimed->orderItems->loadCount(['stockItems as local_allocated' => fn ($query) => $query
                ->whereNull('supplier_purchase_id')->whereNull('retired_at')]);
            $missingAccounts = $claimed->orderItems->sum(fn ($item): int => max(0, $item->localQuantity() - $item->local_allocated));
        }
        $monitor = $fixedReview && $reviewId === null ? null : ManualFulfillmentReview::query()->where('order_id', $claimed->id)
            ->when($reviewId !== null, fn ($query) => $query->whereKey($reviewId), fn ($query) => $query->open()
                ->whereIn('reason', ManualFulfillmentReview::REASONS_COVERED_BY_PAID_NOTICE)
                ->whereHas('payment', fn ($payment) => $payment->where('status', PaymentStatus::Paid)->whereNull('manual_alternative_at')))
            ->oldest('id')->first();
        $monitorUrl = $monitor === null ? null : $this->fulfillmentLink->reviewUrl($monitor);

        return $this->sendNotice(
            $claimed, $chatId, $this->paidMessage($claimed, $reviewNotice, $outcome, $fulfillments, $missingAccounts),
            $this->dashboardReplyMarkup($claimed, $fulfillments, $fulfillmentUrl, $monitorUrl), $replaceMessageId,
        );
    }

    private function sendNotice(Order $order, string $chatId, string $message, array $markup, ?int $replaceMessageId): array
    {
        return DogfoodTiming::time('dogfood.telegram.checkout_step', [
            'step' => 'admin_paid_order_notification',
            'payment_mode' => $this->paymentMode($order),
            'order_correlation_id' => DogfoodTiming::correlation($order->id),
            'customer_correlation_id' => DogfoodTiming::correlation($order->customer?->telegram_id ?: $order->customer_id),
        ], fn () => $this->bot->editMessageTextOrSend($chatId, $this->truncateMessage($message), $markup, $replaceMessageId));
    }

    private function paidMessage(Order $order, bool $reviewNotice, ?array $outcome, Collection $fulfillments, int $missingAccounts): string
    {
        $payment = $this->relevantPayment($order);
        if ($outcome === null && $reviewNotice && app(AdminPaidOrderOutcome::class)->applies($order)) {
            $outcome = app(AdminPaidOrderOutcome::class)->read($order);
        }

        $canFillAccounts = $missingAccounts > 0;
        $resellerNeedsAccounts = $order->api_order_claim_id !== null && $canFillAccounts;
        $lines = [
            $this->uiIcons->renderLegacyIcons(match (true) {
                $resellerNeedsAccounts => '🔔 Pesanan reseller perlu diisi',
                $reviewNotice => $order->api_order_claim_id !== null ? '🔔 Review fulfillment API' : '🔔 Review fulfillment',
                $outcome !== null => $outcome['resolved'] ? '🔔 Hasil order' : '🔔 Order perlu ditinjau',
                default => '🔔 Pembayaran diterima',
            }),
            '━━━━━━━━━━━━━━',
            'Invoice: '.$order->invoice_number,
            'Pembeli: '.$this->buyerLabel($order),
            'Sumber: '.$this->sourceLabel($order),
            'Status pembayaran: '.($order->api_order_claim_id !== null ? $order->payment_status->value : 'Paid'),
            ...($canFillAccounts
                ? ['Fulfillment: masih perlu '.$missingAccounts.' akun dari Owner.']
                : ($outcome['lines'] ?? $this->fulfillmentStatusLines($order, $fulfillments))),
            ...$this->supplierOrderLines($fulfillments),
            ...($order->api_order_claim_id !== null || $reviewNotice ? [
                'Status order: '.$order->order_status->value,
                'Review operator: '.(ManualFulfillmentReview::query()->where('order_id', $order->id)->open()->exists() ? 'diperlukan' : 'tidak ada review terbuka'),
            ] : []),
            'Metode: '.$this->paymentLabel($payment),
            'Earning: '.$this->earningLabel($payment, $order),
            '',
            'Produk:',
            ...$this->itemLines($order),
            '',
            $this->uiIcons->renderLegacyIcons('📦 Sisa Stok:'),
            ...$this->stockLines($order),
            '',
            'Paid at: '.$this->timeLabel($payment?->paid_at ?? $order->updated_at),
            '',
            match (true) {
                $resellerNeedsAccounts => 'Tekan Isi akun pesanan untuk mengisi akun atau kode di invoice ini. Setelah siap, reseller dapat mengambilnya lewat API. Jangan kirim data akun lewat chat.',
                $canFillAccounts => 'Tekan Isi akun pesanan untuk melengkapi akun invoice ini. Jangan kirim data akun lewat chat.',
                default => $outcome['action'] ?? 'Buka detail invoice untuk memeriksa pesanan ini.',
            },
        ];

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private function fulfillmentStatusLines(Order $order, Collection $fulfillments): array
    {
        if ($fulfillments->isEmpty()) {
            if ($order->api_order_claim_id !== null) {
                return ['Pengiriman pelanggan: '.(app(SalesProofEligibility::class)->rejectionReason($order) === null
                    ? 'Fulfillment API selesai · hasil tersedia melalui API'
                    : 'Belum selesai; periksa dashboard'), 'Pembelian supplier: tidak digunakan'];
            }
            $status = $order->order_status?->value ?? (string) $order->order_status;
            $deliveryState = $status === 'completed'
                ? ($order->telegram_receipt_sent_at !== null ? 'Receipt Telegram tercatat terkirim' : 'Fulfillment selesai · receipt Telegram belum terkonfirmasi; periksa Manual Delivery Review')
                : $this->deliveryLabel($status);

            return ['Pengiriman pelanggan: '.$deliveryState, 'Pembelian supplier: tidak digunakan'];
        }

        $items = $order->orderItems->keyBy('id');
        $delivery = [];
        $purchases = [];
        foreach ($fulfillments as $fulfillment) {
            $item = $items->get($fulfillment->order_item_id);
            $productName = trim((string) ($item?->product_name ?: 'Produk'));
            $deliveryState = $this->deliveryLabel($fulfillment->state);
            if ($fulfillment->state === 'delivered' && $fulfillment->manualHandoffs->isNotEmpty()) {
                $deliveryState = 'Selesai · handoff luar bot dicatat';
            } elseif ($fulfillment->state === 'delivered') {
                $deliveryState = $order->api_order_claim_id !== null
                    ? 'Fulfillment API selesai · hasil tersedia melalui API'
                    : ($order->telegram_receipt_sent_at !== null
                    ? 'Receipt Telegram tercatat terkirim'
                        : 'Supplier fulfillment selesai · receipt Telegram belum terkonfirmasi; periksa Manual Delivery Review');
            }
            $delivery[] = $productName.': '.$deliveryState;

            foreach ($fulfillment->purchases as $purchase) {
                $purchases[] = $purchase->supplier->name.' · '.$this->purchaseLabel($purchase->state);
            }
        }

        return [
            'Pengiriman pelanggan: '.implode('; ', array_slice($delivery, 0, 3)),
            'Supplier: '.($purchases === [] ? 'belum ada pembelian' : implode('; ', array_slice($purchases, 0, 3))),
        ];
    }

    /** @return list<string> */
    private function compactSupplierOrderLines(Order $order): array
    {
        return SupplierPurchase::query()
            ->whereHas('fulfillment', fn ($query) => $query->where('order_id', $order->id))
            ->whereIn('state', ['delivered', 'settled'])
            // A manual account replacement can also have a delivered purchase row.
            ->where(fn ($query) => $query->whereNotNull('committed_at')
                ->orWhereNotNull('dispatched_at')->orWhereNotNull('supplier_order_id'))
            ->with('supplier:id,name')
            ->orderBy('id')
            ->get(['supplier_id', 'supplier_order_id'])
            ->map(function (SupplierPurchase $purchase): string {
                $clean = fn (string $value): string => trim(str_replace(["\r", "\n", '<', '>'], [' ', ' ', '‹', '›'], $value));
                $supplier = $clean((string) $purchase->supplier->name);
                $orderId = $clean((string) $purchase->supplier_order_id);

                return 'Supplier: '.$supplier.($orderId === '' ? '' : ' · Order ID: '.$orderId);
            })
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function supplierOrderLines(Collection $fulfillments): array
    {
        $lines = [];
        foreach ($fulfillments as $fulfillment) {
            foreach ($fulfillment->purchases as $purchase) {
                if (blank($purchase->supplier_order_id) && $purchase->dispatched_at === null) {
                    continue;
                }
                $details = [];
                if (filled($purchase->supplier_order_id)) {
                    $details[] = 'kode order: '.$purchase->supplier_order_id;
                }
                if ($purchase->dispatched_at !== null) {
                    $details[] = 'dikirim ke supplier: '.$this->timeLabel($purchase->dispatched_at);
                }
                $lines[] = 'Supplier '.$purchase->supplier->name.': '.implode(' · ', $details);
            }
        }

        return $lines;
    }

    private function purchaseLabel(string $state): string
    {
        return match ($state) {
            'delivered', 'settled' => 'pembelian berhasil',
            'rejected' => 'pembelian ditolak',
            'cancelled' => 'dibatalkan',
            'ambiguous', 'review' => 'belum dapat dipastikan; periksa dashboard, jangan beli ulang',
            default => 'sedang diproses',
        };
    }

    private function deliveryLabel(string $state): string
    {
        return match ($state) {
            'completed', 'delivered' => 'Selesai',
            'review' => 'Perlu review operator',
            'cancelled' => 'Dibatalkan',
            'processing', 'pending', 'purchasing', 'reserved', 'awaiting_delivery' => 'Sedang diproses',
            default => 'Belum dipastikan',
        };
    }

    private function earningLabel(?Payment $payment, Order $order): string
    {
        $amount = $payment?->amount ?? $order->total_amount;
        $net = $payment === null ? (int) $amount : $this->receiptReport->netAmount($payment);
        $feeReducesEarning = $payment !== null
            && (int) ($payment->provider_fee ?? 0) > 0
            && $net < (int) $amount;

        if ($payment?->currency === 'USDT') {
            $label = $this->usdtLabel($net);

            return $feeReducesEarning ? $label.' (setelah fee)' : $label;
        }

        if ($feeReducesEarning) {
            return $this->rupiah($net).' (setelah fee)';
        }

        return $this->rupiah($net);
    }

    private function stockLines(Order $order): array
    {
        $items = $order->orderItems->values();
        $lines = [];

        // Load all products with trashed to prevent N+1 and get the actual stock
        $productIds = $items->pluck('product_id')->unique()->filter();
        $products = Product::withTrashed()->whereIn('id', $productIds)->get()->keyBy('id');

        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            $productName = $this->productNames->render(
                (string) $item->product_name,
                $item->product_icon,
                $item->product_custom_emoji_id,
            );
            if (! $product) {
                $lines[] = '- '.$productName.': (Produk dihapus)';

                continue;
            }

            $lines[] = '- '.$productName.': '.StockDisplay::label($product->availableStock());
        }

        if ($lines === []) {
            $lines[] = '- Produk digital: ∞';
        }

        return $lines;
    }

    private function itemLines(Order $order): array
    {
        $items = $order->orderItems->values();
        $lines = $items
            ->take(6)
            ->map(fn ($item): string => '- '.$this->productNames->render(
                (string) $item->product_name,
                $item->product_icon,
                $item->product_custom_emoji_id,
            ).' x '.$item->quantity)
            ->all();

        $remaining = $items->count() - count($lines);
        if ($remaining > 0) {
            $lines[] = '+ '.$remaining.' produk lainnya';
        }

        return $lines === [] ? ['- Produk digital x 1'] : $lines;
    }

    private function relevantPayment(Order $order): ?Payment
    {
        return $order->payments->first(fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid)
            ?? $order->payments->first();
    }

    private function buyerLabel(Order $order): string
    {
        $customer = $order->customer;
        $name = trim((string) ($customer?->username ?: $customer?->first_name ?: 'Pembeli'));
        if ($customer?->username) {
            $name = '@'.ltrim($name, '@');
        }

        if ($customer?->telegram_id) {
            return $name.' ('.$customer->telegram_id.')';
        }

        return $name;
    }

    private function sourceLabel(Order $order): string
    {
        if ($order->api_order_claim_id !== null) {
            return 'Customer API';
        }

        return $order->customer?->telegram_id ? 'Telegram Bot' : 'Web Shop';
    }

    private function paymentLabel(?Payment $payment): string
    {
        $label = trim((string) ($payment?->payment_method_label ?: $payment?->method ?: $payment?->provider ?: 'Pembayaran'));

        return match ($label) {
            'QR_MANUAL' => 'QR Manual',
            'api_qris', 'hosted' => 'QRIS',
            'BINANCE_PAY_ID', 'BINANCE_PAY', 'binance_pay' => 'Binance Pay',
            'USDT_BEP20' => 'USDT BEP20 (BSC)',
            default => $label,
        };
    }

    private function paymentMode(Order $order): string
    {
        return strtolower((string) ($this->relevantPayment($order)?->provider ?: 'unknown'));
    }

    private function rupiah(int $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }

    private function usdtLabel(int $microAmount): string
    {
        $whole = intdiv($microAmount, 1_000_000);
        $fraction = $microAmount % 1_000_000;

        if ($fraction === 0) {
            return $whole.' USDT';
        }

        $fractionLabel = rtrim(str_pad((string) $fraction, 6, '0', STR_PAD_LEFT), '0');

        return $whole.'.'.$fractionLabel.' USDT';
    }

    private function timeLabel($date): string
    {
        return $date->copy()->timezone((string) config('app.timezone'))->format('d M Y, H:i');
    }

    private function dashboardReplyMarkup(Order $order, Collection $fulfillments, ?string $fulfillmentUrl, ?string $monitorUrl): array
    {
        $rows = $fulfillmentUrl === null ? [] : [[[
            ...$this->uiIcons->apply('message.credentials', 'Isi akun pesanan', preserveFallbackOnRejection: true),
            'url' => $fulfillmentUrl, 'style' => 'primary',
        ]]];
        if ($order->payment_status === PaymentStatus::Paid) {
            foreach ($fulfillments->where('state', 'review') as $fulfillment) {
                if ($order->orderItems->firstWhere('id', $fulfillment->order_item_id)?->manual_unlimited
                    || $fulfillment->manual_takeover_at !== null || $fulfillment->manualHandoffs->isNotEmpty()
                    || ($fulfillment->purchases->isEmpty() && ($fulfillment->current_purchase_id !== null || $fulfillment->reserved_catalog_item_id === null))
                    || ! $fulfillment->purchases->every(fn ($purchase) => $purchase->state === 'rejected'
                        && $purchase->committed_at === null && $purchase->supplier_order_id === null
                        && $purchase->actual_cost_micros === null && $purchase->claim_token === null
                        && ! $purchase->lease_expires_at?->isFuture())) {
                    continue;
                }
                $rows[] = [[
                    'text' => 'Cek, beli & kirim · '.mb_strimwidth((string) ($order->orderItems->firstWhere('id', $fulfillment->order_item_id)?->product_name ?: 'Produk'), 0, 35, '…'),
                    'callback_data' => 'admin:supplier-retry:'.$fulfillment->getKey(),
                    'style' => 'primary',
                ]];
            }
        }
        if ($monitorUrl !== null) {
            $rows[] = [[
                ...$this->uiIcons->apply('message.search', 'Monitor pembelian', preserveFallbackOnRejection: true),
                'url' => $monitorUrl, 'style' => 'primary',
            ]];
        } elseif ($fulfillments->contains(fn (SupplierFulfillment $fulfillment): bool => $fulfillment->state !== 'delivered'
            || $fulfillment->purchases->contains(fn ($purchase): bool => in_array($purchase->state, ['review', 'ambiguous'], true)))) {
            $rows[] = [['text' => 'Tangani invoice', 'url' => route('admin.suppliers.purchases', ['invoice' => $order->invoice_number]), 'style' => 'primary']];
        }
        $rows[] = [$this->invoiceButton($order)];

        return ['inline_keyboard' => $rows];
    }

    private function invoiceButton(Order $order): array
    {
        return [
            ...$this->uiIcons->apply('message.receipt', 'Buka detail invoice', preserveFallbackOnRejection: true),
            'url' => route('admin.orders.show', $order), 'style' => 'primary',
        ];
    }

    private function truncateMessage(string $message): string
    {
        return mb_strlen($message) <= 3900
            ? $message
            : mb_substr($message, 0, 3890).'...';
    }
}
