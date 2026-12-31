<?php

namespace Tests\Support;

use App\Enums\OrderDeliveryFormat;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\CartService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;

final class LinkPackageInvoice
{
    public const ORIGIN = 'https://activation.example.test';

    public static function make(int $quantity = 1, bool $mixed = false, bool $paid = true): Order
    {
        $customer = Customer::factory()->create();
        $package = Product::factory()->create(['manual_stock' => true, 'stock' => $quantity]);
        $cartService = app(CartService::class);
        $cart = $cartService->activeCartFor($customer);
        $cartService->addItem($cart, $package, $quantity);
        if ($mixed) {
            $account = Product::factory()->create(['manual_stock' => true, 'stock' => 1]);
            $cartService->addItem($cart, $account, 1);
        }
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        // Stage-one sales are closed. Seed the future channel's snapshot on
        // an otherwise real reservation and exercise the normal paid lifecycle.
        $order->orderItems()->where('product_id', $package->id)->sole()->update([
            'delivery_format' => OrderDeliveryFormat::LinkPackage->value,
            'link_package_origins' => [self::ORIGIN],
        ]);
        if ($paid) {
            app(OrderLifecycle::class)->applyManualCompletion($order);
        }

        return $order->fresh();
    }

    public static function inputs(Order $order): array
    {
        $inputs = [];
        foreach ($order->orderItems as $item) {
            if (! $item->isLinkPackage()) {
                $inputs[$item->id] = ['format' => 'legacy', 'credentials' => 'dummy@example.test | fixture-account-password'];

                continue;
            }
            for ($unit = 1; $unit <= $item->quantity; $unit++) {
                $inputs[$item->id]['units'][$unit] = [
                    'paste' => 'TV: '.self::ORIGIN."/tv/fixture-link-$unit\r\nHP: ".self::ORIGIN."/hp/fixture-link-$unit",
                    'note' => 'Buka di aplikasi.',
                ];
            }
        }

        return $inputs;
    }
}
