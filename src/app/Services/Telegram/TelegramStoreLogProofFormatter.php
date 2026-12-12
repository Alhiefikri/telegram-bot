<?php

namespace App\Services\Telegram;

use App\Enums\CustomerUsdtFundingRail;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentReceiptReport;
use App\Support\Money;

final readonly class TelegramStoreLogProofFormatter
{
    public function __construct(
        private TelegramUiIcons $icons,
        private TelegramProductNameRenderer $productNames,
        private PaymentReceiptReport $receiptReport,
    ) {}

    public function order(Order $order): string
    {
        $items = $order->orderItems;
        $lines = [
            $this->icon('message.cart').' Order confirmed',
            TelegramStoreLogLayout::DIVIDER,
            '',
            $this->icon('message.details').' <b>Products</b>',
        ];
        foreach ($items->take(8) as $item) {
            $lines[] = $this->productNames->render(
                e(mb_strimwidth((string) $item->product_name, 0, 64, '…', 'UTF-8')),
                $item->product_icon,
                $item->product_custom_emoji_id,
                CustomEmojiCapability::SCOPE_GROUP,
            ).' × '.$item->quantity;
        }
        if ($items->count() > 8) {
            $lines[] = '+ '.($items->count() - 8).' more products';
        }
        $payment = $this->receiptReport->canonicalFromPayments($order->payments->filter(
            fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid && $payment->paid_at !== null,
        ))->first();
        $paid = $payment === null ? null : match ($this->receiptReport->currency($payment)) {
            'IDR' => Money::rupiah($payment->provider_total_payment ?? $order->total_amount),
            'USDT' => Money::usdt($payment->amount),
            'XTR' => Money::xtr((int) $payment->amount),
            default => null,
        };
        $via = $order->api_order_claim_id !== null ? 'API' : $this->orderMethod($payment);
        $lines[] = '';
        $lines[] = $this->field('message.quantity', 'Qty', (string) $items->sum('quantity'));
        if ($paid !== null) {
            $lines[] = $this->field('message.cash', 'Paid', $paid);
        }
        $lines[] = $this->field('message.users', 'Customer', $this->mask($order->customer?->telegram_id));
        if ($via !== null) {
            $lines[] = $this->field('message.payment_card', 'Via', $via);
        }
        $lines[] = '';
        $lines[] = 'View the product to check its current price and stock.';

        return implode("\n", $lines);
    }

    public function wallet(int $amount, bool $usdt, ?int $telegramId, ?string $method): string
    {
        $label = $usdt ? match (CustomerUsdtFundingRail::tryFrom((string) $method)) {
            CustomerUsdtFundingRail::BinancePay => 'Binance Pay',
            CustomerUsdtFundingRail::BscUsdt, CustomerUsdtFundingRail::BscShared => 'USDT BEP20',
            null => null,
        } : $this->orderMethodLabel($method);

        return implode("\n", [
            $this->icon('message.success').' Wallet funded',
            TelegramStoreLogLayout::DIVIDER,
            '',
            $this->field('message.cash', 'Credited', $usdt ? Money::usdt($amount) : Money::rupiah($amount)),
            $this->field('message.users', 'Customer', $this->mask($telegramId)),
            ...($label === null ? [] : [$this->field('message.payment_card', 'Method', $label)]),
            '',
            'Open the store bot to top up your wallet.',
        ]);
    }

    private function orderMethod(?Payment $payment): ?string
    {
        return $this->orderMethodLabel($payment?->method)
            ?? $this->orderMethodLabel($payment?->provider_payment_method);
    }

    private function orderMethodLabel(?string $method): ?string
    {
        return match (strtoupper(trim((string) $method))) {
            'API_QRIS', 'QR_MANUAL', 'QRIS' => 'QRIS',
            'BINANCE_PAY_ID' => 'Binance Pay',
            'USDT_BEP20' => 'USDT BEP20',
            'STORE_BALANCE' => 'Store Balance',
            'USDT_BALANCE' => 'USDT Balance',
            'TELEGRAM_STARS' => 'Telegram Stars',
            default => null,
        };
    }

    private function mask(?int $telegramId): string
    {
        $id = (string) $telegramId;

        // A fixed mask hides length and never exposes digits from short IDs.
        return $telegramId !== null && $telegramId >= 10_000_000 ? substr($id, 0, 2).'******'.substr($id, -2) : 'Hidden';
    }

    private function field(string $icon, string $label, string $value): string
    {
        return $this->icon($icon).' <b>'.$label.':</b> '.$value;
    }

    private function icon(string $key): string
    {
        return $this->icons->renderTextIcon($key, CustomEmojiCapability::SCOPE_GROUP);
    }
}
