<?php

namespace App\Services\Telegram;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\TelegramApiException;
use App\Exceptions\TelegramTransportException;
use App\Models\Customer;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Services\Credentials\LinkPackageDeliveryUnit;
use Illuminate\Http\Client\RequestException;

final class TelegramLinkPackageDelivery
{
    public function __construct(
        private readonly TelegramBotClient $bot,
        private readonly TelegramLocale $locale,
        private readonly TelegramUiIcons $icons,
    ) {}

    public static function awaitingAccess(Order $order): bool
    {
        return $order->api_order_claim_id === null
            && $order->order_status === OrderStatus::Processing
            && $order->payment_status === PaymentStatus::Paid
            && $order->hasLinkPackages()
            && ! $order->hasOpenLatePaymentReview()
            && $order->manualFulfillmentReviews()->open()
                ->whereIn('reason', [ManualFulfillmentReview::REASON_LOCAL_CREDENTIALS_MISSING, ...ManualFulfillmentReview::DEFERRED_CREDENTIAL_REASONS])
                ->where('state', ManualFulfillmentReview::STATE_PENDING)->exists()
            && ! OrderRefund::query()->where('order_id', $order->id)->exists();
    }

    public function pending(Customer $customer, Order $order): TelegramMessageUnit
    {
        return new TelegramMessageUnit(
            $this->locale->translate($customer, 'link_package.pending'),
            replyMarkup: ['inline_keyboard' => [$this->detailsRow($customer, $order)]],
        );
    }

    public function unit(Customer $customer, Order $order, LinkPackageDeliveryUnit $unit, bool $details = false): TelegramMessageUnit
    {
        $rows = [];
        foreach ($unit->package->links as $device => $url) {
            $rows[] = [$this->button($customer, 'link_'.$device, self::deviceKey($device, $unit), ['url' => $url])];
        }
        $rows[] = $details ? $this->downloadRow($customer, $order) : $this->detailsRow($customer, $order);
        $rows[] = [$this->button($customer, 'support', 'link_package.support', ['callback_data' => 'menu:support'])];
        $rows[] = [$this->button($customer, 'home', 'link_package.home', ['callback_data' => 'menu:home'])];

        $item = $order->orderItems->firstWhere('id', $unit->orderItemId);
        $name = e($unit->productName);
        $lines = [
            $this->locale->translate($customer, 'link_package.ready', ['product' => e($item?->family_name ?: $unit->productName)]),
            $this->locale->translate($customer, 'link_package.plan', ['plan' => $name, 'number' => $unit->number]),
            $this->locale->translate($customer, 'payment.invoice', ['invoice' => e($order->invoice_number)]),
        ];
        if ($unit->package->note !== null) {
            $lines[] = e($unit->package->note);
        }

        return new TelegramMessageUnit(implode("\n", $lines), replyMarkup: ['inline_keyboard' => $rows], containsCredentials: true, containsPackageLinks: true);
    }

    public static function deviceKey(string $device, LinkPackageDeliveryUnit $unit): string
    {
        return 'link_package.'.($device === 'tv' && $unit->package->tvPairing ? 'tv_pairing' : $device);
    }

    public function send(Customer $customer, Order $order, TelegramMessageUnit $unit, bool $details = false): array
    {
        $options = $unit->options() + ['protect_content' => true];
        try {
            $response = $this->bot->sendMessage($customer->telegram_id, $unit->text(), $unit->replyMarkup(), $options);
            if (($response['ok'] ?? null) !== false || ($response['error_code'] ?? null) !== 400
                || ! $this->isUrlRejection($response['description'] ?? null)) {
                return $response;
            }
        } catch (RequestException $exception) {
            $rejection = TelegramApiException::fromRequest('sendMessage', $exception);
            if ($rejection->status === null || $rejection->status === 408 || $rejection->status >= 500) {
                throw new TelegramTransportException('sendMessage', $exception);
            }
            if ($rejection->status !== 400 || ! $this->isUrlRejection($rejection->description)) {
                throw $exception;
            }
        }

        $rows = $details ? [$this->downloadRow($customer, $order)] : [$this->detailsRow($customer, $order)];

        return $this->bot->sendMessage($customer->telegram_id, $unit->text()."\n\n".$this->locale->translate($customer, 'link_package.fallback'), [
            'inline_keyboard' => $rows,
        ], $options);
    }

    private function isUrlRejection(mixed $description): bool
    {
        return is_string($description)
            && preg_match('/button_url_invalid|url_invalid|(?:url|uri) (?:is )?(?:invalid|too long)|wrong (?:http )?url|keyboard button url|url host is empty/i', $description) === 1;
    }

    private function detailsRow(Customer $customer, Order $order): array
    {
        return [$this->button($customer, 'link_details', 'link_package.details', ['callback_data' => 'order:'.$order->invoice_number])];
    }

    private function downloadRow(Customer $customer, Order $order): array
    {
        return [$this->button($customer, 'link_txt', 'link_package.txt', ['callback_data' => TelegramReceiptActionPanel::TXT_CALLBACK_PREFIX.$order->id])];
    }

    private function button(Customer $customer, string $slot, string $key, array $action): array
    {
        return $this->icons->apply('menu.'.$slot, $this->locale->translate($customer, $key), preserveFallbackOnRejection: true)
            + $action + ['style' => 'primary'];
    }
}
