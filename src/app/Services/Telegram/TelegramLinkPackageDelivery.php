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
    public const NAVIGATION_PREFIX = 'link-nav:';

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

    public function unit(Customer $customer, Order $order, LinkPackageDeliveryUnit $unit): TelegramMessageUnit
    {
        $buttons = [];
        $devices = $unit->package->devices();
        $tvActivation = self::NAVIGATION_PREFIX.'tv:'.$order->id;
        foreach ($devices as $device) {
            $buttons[] = $device === 'tv'
                ? $this->button($customer, 'menu.link_tv', 'link_package.tv_pairing', ['callback_data' => $tvActivation])
                : $this->button($customer, $device === 'mobile' ? 'message.phone' : 'menu.link_desktop', 'link_package.'.$device, ['url' => $unit->package->links[$device]]);
        }
        $buttons[] = $this->downloadButton($customer, $order);
        $rows = [...array_chunk($buttons, 2), $this->navigationRow($customer, $order)];

        $item = $order->orderItems->firstWhere('id', $unit->orderItemId);
        $name = e($unit->productName);
        $lines = [
            $this->locale->translate($customer, 'link_package.ready', ['product' => e($item?->family_name ?: $unit->productName)]),
            $this->locale->translate($customer, 'link_package.plan', ['plan' => $name, 'number' => $unit->number]),
            $this->locale->translate($customer, 'payment.invoice', ['invoice' => e($order->invoice_number)]),
        ];
        if (in_array('tv', $devices, true)) {
            $lines[] = $this->locale->translate($customer, 'link_package.tv_instructions');
        }
        if ($unit->package->note !== null) {
            $lines[] = e($unit->package->note);
        }

        return new TelegramMessageUnit(implode("\n", $lines), replyMarkup: ['inline_keyboard' => $rows], containsCredentials: true, containsPackageLinks: true);
    }

    public function send(Customer $customer, TelegramMessageUnit $unit): array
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

        $rows = [];
        foreach ($unit->replyMarkup()['inline_keyboard'] as $row) {
            $actions = array_values(array_filter($row, fn (array $button): bool => ! isset($button['url'])));
            if ($actions !== []) {
                $rows[] = $actions;
            }
        }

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
        return [$this->button($customer, 'message.receipt', 'link_package.details', ['callback_data' => 'order:'.$order->invoice_number])];
    }

    private function downloadButton(Customer $customer, Order $order): array
    {
        return $this->button($customer, 'message.download', 'link_package.txt', ['callback_data' => TelegramReceiptActionPanel::TXT_CALLBACK_PREFIX.$order->id]);
    }

    private function navigationRow(Customer $customer, Order $order): array
    {
        return [
            $this->button($customer, 'menu.support', 'link_package.support', ['callback_data' => self::NAVIGATION_PREFIX.'support:'.$order->id]),
            $this->button($customer, 'menu.home', 'link_package.home', ['callback_data' => self::NAVIGATION_PREFIX.'home:'.$order->id]),
        ];
    }

    private function button(Customer $customer, string $slotKey, string $key, array $action): array
    {
        return $this->icons->apply($slotKey, $this->locale->translate($customer, $key), preserveFallbackOnRejection: true)
            + $action + ['style' => 'primary'];
    }
}
