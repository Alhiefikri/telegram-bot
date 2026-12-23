<?php

namespace Tests\Feature\Telegram;

use App\Models\Customer;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\StoreChannelSetting;
use App\Services\CartService;
use App\Services\Telegram\TelegramIntentSession;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\TelegramBotTestSupport;

final class CheckoutLogMembershipTest extends TelegramBotTestSupport
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_nonmember_can_retry_the_same_checkout_after_joining_without_creating_duplicate_orders(bool $direct): void
    {
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/getChatMember' => Http::sequence()
                ->push(['ok' => false], 503)
                ->push(['ok' => true, 'result' => ['status' => 'restricted', 'is_member' => false]])
                ->push(['ok' => true, 'result' => ['status' => 'restricted', 'is_member' => true]]),
        ]);
        StoreChannelSetting::current()->forceFill([
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now(),
            'log_group_link' => 'https://t.me/+buyer_group',
            'require_log_group_join' => true,
        ])->save();
        ManualPaymentSetting::create(['payment_mode' => 'manual', 'is_active' => true]);
        $buyer = Customer::factory()->create(['telegram_id' => 12345, 'locale' => 'id']);
        $product = Product::factory()->create(['stock' => 2, 'reserved_stock' => 0, 'is_active' => true]);
        $carts = app(CartService::class);
        $cart = $carts->activeCartFor($buyer);
        $action = $this->detailPaymentAction($buyer, $product);
        if ($direct) {
            $this->postTelegramWebhook($this->callbackUpdate(100, 'browse', 'product:'.$product->id))->assertOk();
            $revision = app(TelegramIntentSession::class)->get($buyer)['interactionToken'];
            $action = 'detail:pay:qris:'.$product->id.':'.$revision;
        } else {
            $carts->addItem($cart, $product, 1);
        }
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/getChatMember'));

        $this->postTelegramWebhook($this->callbackUpdate(101, 'unavailable', $action, messageId: 123457))->assertOk();
        Http::assertSent(fn (Request $request) => str_contains((string) ($request['text'] ?? ''), 'Bot belum bisa memeriksa keanggotaan') && ! isset($request['reply_markup']));
        $this->postTelegramWebhook($this->callbackUpdate(102, 'before-join', $action, messageId: 123457))->assertOk();
        Http::assertSent(fn (Request $request) => str_contains((string) ($request['text'] ?? ''), 'Gabung ke LhieStore Log')
            && ($request['reply_markup']['inline_keyboard'][0][0]['url'] ?? null) === 'https://t.me/+buyer_group');
        $this->assertDatabaseEmpty('orders');
        $this->assertSame($direct ? 0 : 1, (int) $cart->cartItems()->sum('quantity'));
        $this->assertSame(0, (int) $product->fresh()->reserved_stock);

        $this->postTelegramWebhook($this->callbackUpdate(103, 'after-join', $action, messageId: 123457))->assertOk();
        $order = Order::query()->sole();
        $this->assertSame(1, (int) $order->orderItems()->sole()->quantity);
        $this->postTelegramWebhook($this->callbackUpdate(104, 'repeat-payment', $action, messageId: 123457))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(105, 'existing-order', 'order:'.$order->invoice_number))->assertOk();
        $this->assertDatabaseCount('orders', 1);
        $checks = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/getChatMember'));
        $this->assertCount(3, $checks);
        foreach ($checks as [$request]) {
            $this->assertSame('-100555', $request['chat_id']);
            $this->assertSame(12345, $request['user_id']);
        }
    }

    public function test_switch_off_allows_a_new_order_without_asking_telegram_for_membership(): void
    {
        $this->fakeTelegramHttp();
        StoreChannelSetting::current()->forceFill([
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now(),
            'log_group_link' => 'https://t.me/+buyer_group',
        ])->save();
        ManualPaymentSetting::create(['payment_mode' => 'manual', 'is_active' => true]);
        $buyer = Customer::factory()->create(['telegram_id' => 12345]);
        $carts = app(CartService::class);
        $product = Product::factory()->create(['stock' => 2, 'reserved_stock' => 0]);
        $carts->addItem($carts->activeCartFor($buyer), $product, 1);

        $this->postTelegramWebhook($this->callbackUpdate(101, 'gate-off', $this->detailPaymentAction($buyer, $product)))->assertOk();

        $this->assertDatabaseCount('orders', 1);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/getChatMember'));
    }
}
