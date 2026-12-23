<?php

namespace Tests\Feature\Telegram;

use App\Enums\CustomerUsdtFundingPauseScope;
use App\Enums\PaymentStatus;
use App\Enums\UsdtBalanceEntryKind;
use App\Jobs\SendTelegramReceipt;
use App\Models\Customer;
use App\Models\CustomerUsdtBalanceEntry;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\StoreBalanceEntry;
use App\Models\User;
use App\Services\CartService;
use App\Services\Operations\BalanceRestoreGateService;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Services\UsdtBalance\VerifiedUsdtFunding;
use App\Services\UsdtFunding\CustomerUsdtFundingPolicyManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TelegramBotTestSupport;

final class UsdtBalanceCheckoutTest extends TelegramBotTestSupport
{
    private int $detailOpenCount = 0;

    /** Index of the first recorded Telegram exchange this assertion looks at. */
    private int $recordedMarker = 0;

    public function test_private_checkout_selector_and_callback_pay_usdt_once_without_external_invoice(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture();
        $callback = $this->openWalletChooser('usd');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(3_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
        $this->postTelegramWebhook($this->callbackUpdate(55502, 'pay', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(55503, 'retry', $callback, [], 555001, 'private', 123457))->assertOk();
        $order = Order::sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('usdt_balance', $order->payments()->sole()->provider);
        $this->assertSame(2_000_001, $order->payments()->sole()->amount);
        $this->assertSame(999_999, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
        $this->assertSame(1, CustomerUsdtBalanceEntry::where('kind', UsdtBalanceEntryKind::PurchaseDebit)->count());
        $this->assertDatabaseCount('payment_bsc_details', 0);
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/sendPhoto'));
    }

    public function test_group_and_cross_actor_callbacks_cannot_spend_the_customer_balance(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture();
        $callback = $this->openWalletChooser('usd');
        $this->postTelegramWebhook($this->callbackUpdate(55504, 'group', $callback, ['id' => 555001], -555, 'group', 123457))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(55505, 'foreign-chat', $callback, ['id' => 555001], 555002, 'private', 123457))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(3_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
    }

    public function test_spending_pause_hides_the_button_and_rejects_an_old_callback_without_debit(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture();
        $callback = $this->openWalletChooser('usd');
        app(CustomerUsdtFundingPolicyManager::class)->pause(CustomerUsdtFundingPauseScope::Spending, 'Incident', User::factory()->create(), null);
        $this->postTelegramWebhook($this->callbackUpdate(55507, 'paused-pay', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(3_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
    }

    public function test_explicit_idr_callback_cannot_bypass_the_shared_spending_pause(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture();
        $ledger = app(StoreBalanceLedger::class);
        $ledger->creditTopUp($customer, 30_000, 'telegram-idr-fixture', 'telegram-idr-fixture');
        $callback = $this->openWalletChooser('idr');
        app(CustomerUsdtFundingPolicyManager::class)->pause(CustomerUsdtFundingPauseScope::Spending, 'Incident', User::factory()->create(), null);

        $this->recordedMarker = Http::recorded()->count();
        $this->openProductDetail($customer, Product::sole());
        $this->assertNotNull($this->lastPayload('detail:pay:qris'));
        $this->assertNull($this->lastPayload('detail:pay:balance'));

        // A stale callback from the pre-pause selector stays fail-closed.
        $this->postTelegramWebhook($this->callbackUpdate(55510, 'paused-idr-pay', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(30_000, $ledger->snapshot($customer)->balance());
        $this->assertSame(3_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
        $this->assertSame(0, StoreBalanceEntry::where('kind', 'purchase_debit')->count());
        $this->assertSame(1, Product::sole()->stock);
        $this->assertSame(0, Product::sole()->reserved_stock);
        $this->assertNull(ProductStockItem::sole()->order_item_id);
    }

    public function test_product_detail_balance_button_is_only_rendered_while_spending_is_available(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture();
        $product = Product::sole();
        app(StoreBalanceLedger::class)->creditTopUp($customer, 30_000, 'telegram-idr-detail', 'telegram-idr-detail');

        $this->openProductDetail($customer, $product);
        $this->assertNotNull($this->lastPayload('detail:pay:balance'));

        app(CustomerUsdtFundingPolicyManager::class)->pause(CustomerUsdtFundingPauseScope::Spending, 'Incident', User::factory()->create(), null);
        $this->recordedMarker = Http::recorded()->count();
        $this->openProductDetail($customer, $product);
        $this->assertNotNull($this->lastPayload('detail:pay:qris'));
        $this->assertNull($this->lastPayload('detail:pay:balance'));
    }

    public function test_open_restore_gate_hides_both_store_balance_rails(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture();
        app(StoreBalanceLedger::class)->creditTopUp($customer, 30_000, 'telegram-restore-idr', 'telegram-restore-idr');
        app(BalanceRestoreGateService::class)->open(now()->subHours(2), now()->subHour(), 'pitr drill', 'operator-a');

        $this->openProductDetail($customer, Product::sole());
        $this->assertNotNull($this->lastPayload('detail:pay:qris'));
        $this->assertNull($this->lastPayload('detail:pay:balance'));
    }

    public function test_direct_usd_purchase_spends_exact_balance_without_touching_idr_and_replays_once(): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture(1_000_000, 1_000_000);
        app(StoreBalanceLedger::class)->creditTopUp($customer, 30_000, 'usd-isolation', 'usd-isolation');
        $product = Product::sole();
        $this->openProductDetail($customer, $product);
        $detail = $this->lastPayload('detail:pay:balance:');
        $button = collect($detail['reply_markup']['inline_keyboard'])->flatten(1)->first(
            fn (array $button): bool => str_starts_with($button['callback_data'] ?? '', 'detail:pay:balance:'));
        $this->postTelegramWebhook($this->callbackUpdate(55601, 'open-wallet', $button['callback_data'], [], 555001, 'private', 55510))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $usd = $this->walletCallback('usd');
        $idr = $this->walletCallback('idr');
        $this->postTelegramWebhook($this->callbackUpdate(55602, 'usd-pay', $usd, [], 555001, 'private', 123457))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(55603, 'idr-replay', $idr, [], 555001, 'private', 123457))->assertOk();
        $this->assertSame(0, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
        $this->assertSame(30_000, app(StoreBalanceLedger::class)->snapshot($customer)->balance());
        $this->assertSame('usdt_balance', Order::sole()->payments()->sole()->provider);
        $this->assertSame(PaymentStatus::Paid, Order::sole()->payment_status);
        $this->assertSame(1, CustomerUsdtBalanceEntry::where('kind', UsdtBalanceEntryKind::PurchaseDebit)->count());
        $this->assertSame(Order::sole()->orderItems()->sole()->id, ProductStockItem::sole()->order_item_id);
    }

    #[DataProvider('unlimitedWalletPurchases')]
    public function test_unlimited_product_without_local_stock_can_be_paid_from_wallet(string $currency): void
    {
        $this->fakeTelegramHttp();
        Queue::fake([SendTelegramReceipt::class]);
        $customer = $this->fixture(balance: 5_000_000, unlimited: true);
        $customer->update(['locale' => 'id']);
        $idrLedger = app(StoreBalanceLedger::class);
        $idrLedger->creditTopUp($customer, 40_000, 'unlimited-idr', 'unlimited-idr');
        $product = Product::sole();
        $cart = app(CartService::class)->currentActiveCartFor($customer);

        $otherProduct = Product::factory()->create(['price_amount' => 1_000, 'usdt_price_amount' => 100_000, 'stock' => 1]);
        app(CartService::class)->addItem($cart, $otherProduct, 1);
        $action = $this->detailPaymentAction($customer, $product, 'balance', 2);
        $this->postTelegramWebhook($this->callbackUpdate(55801, 'open-wallet', $action, [], 555001, 'private', 55510))->assertOk();
        $callback = $this->walletCallback($currency);

        $this->postTelegramWebhook($this->callbackUpdate(55802, 'pay', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(55803, 'replay', $callback, [], 555001, 'private', 123457))->assertOk();

        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request['text'] ?? ''), 'Checkout belum berhasil.'));
        $order = Order::sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame($currency === 'idr' ? 'store_balance' : 'usdt_balance', $order->payments()->sole()->provider);
        $this->assertSame($currency === 'idr' ? 10_000 : 40_000, $idrLedger->snapshot($customer)->balance());
        $this->assertSame($currency === 'usd' ? 999_998 : 5_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
        $this->assertSame($product->id, $order->orderItems()->sole()->product_id);
        $this->assertSame(2, $order->orderItems()->sole()->quantity);
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_UNLIMITED, ManualFulfillmentReview::where('order_id', $order->id)->sole()->reason);
        $this->assertSame($cart->id, app(CartService::class)->currentActiveCartFor($customer)?->id);
        $this->assertSame([$product->id => 1, $otherProduct->id => 1], $cart->cartItems()->orderBy('product_id')->pluck('quantity', 'product_id')->all());
        $this->assertDatabaseCount('carts', 2);
    }

    public static function unlimitedWalletPurchases(): array
    {
        return [
            'IDR' => ['idr'],
            'USDT' => ['usd'],
        ];
    }

    public function test_insufficient_usd_does_not_fall_back_to_funded_idr_wallet(): void
    {
        $this->fakeTelegramHttp();
        $customer = $this->fixture(999_999, 1_000_000);
        app(StoreBalanceLedger::class)->creditTopUp($customer, 30_000, 'no-fallback', 'no-fallback');
        $callback = $this->openWalletChooser('usd');
        $this->postTelegramWebhook($this->callbackUpdate(55610, 'insufficient-usd', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('carts', 1);
        $this->assertSame(999_999, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
        $this->assertSame(30_000, app(StoreBalanceLedger::class)->snapshot($customer)->balance());
        $this->assertNull(ProductStockItem::sole()->order_item_id);
    }

    #[DataProvider('zeroPriceWalletChoices')]
    public function test_zero_price_currencies_are_not_offered_for_balance_checkout(int $idrPrice, int $usdtPrice, ?string $availableCurrency): void
    {
        $this->fakeTelegramHttp();
        $customer = $this->fixture();
        $product = Product::sole();
        $product->update(['price_amount' => $idrPrice, 'usdt_price_amount' => $usdtPrice]);
        $this->openProductDetail($customer, $product);
        $this->assertSame($availableCurrency !== null, $this->lastPayload('detail:pay:balance:') !== null);

        $action = $this->detailPaymentAction($customer, $product, 'balance');
        $this->postTelegramWebhook($this->callbackUpdate(55810, 'open-zero-price-wallet', $action, [], 555001, 'private', 55510))->assertOk();
        foreach (['idr', 'usd'] as $currency) {
            $this->assertSame($currency === $availableCurrency, $this->lastPayload('checkout:wallet:'.$currency.':') !== null);
        }
        if ($availableCurrency !== null) {
            $unavailableCurrency = $availableCurrency === 'idr' ? 'usd' : 'idr';
            $callback = str_replace(':'.$availableCurrency.':', ':'.$unavailableCurrency.':', $this->walletCallback($availableCurrency));
            $this->postTelegramWebhook($this->callbackUpdate(55811, 'pay-zero-price', $callback, [], 555001, 'private', 123457))->assertOk();
            Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
                && ($request['callback_query_id'] ?? null) === 'pay-zero-price'
                && str_contains((string) ($request['text'] ?? ''), 'selection is no longer valid'));
        }
        $this->assertDatabaseEmpty('orders');
        $this->assertDatabaseEmpty('payments');
        if ($availableCurrency !== null) {
            app(StoreBalanceLedger::class)->creditTopUp($customer, 15_000, 'zero-price-idr', 'zero-price-idr');
            $this->postTelegramWebhook($this->callbackUpdate(55812, 'pay-priced-currency', $this->walletCallback($availableCurrency), [], 555001, 'private', 123457))->assertOk();
            $payment = Order::sole()->payments()->sole();
            $this->assertSame($availableCurrency === 'usd' ? 'usdt_balance' : 'store_balance', $payment->provider);
            $this->assertSame($availableCurrency === 'usd' ? $usdtPrice : $idrPrice, $payment->amount);
            $this->assertSame(PaymentStatus::Paid, $payment->status);
        }
    }

    public static function zeroPriceWalletChoices(): array
    {
        return [
            'zero IDR with positive USDT' => [0, 1_000_000, 'usd'],
            'zero USDT with positive IDR' => [15_000, 0, 'idr'],
            'both zero' => [0, 0, null],
        ];
    }

    public function test_changed_price_wrong_message_and_cancelled_choice_cannot_spend(): void
    {
        $this->fakeTelegramHttp();
        $customer = $this->fixture();
        $callback = $this->openWalletChooser('usd');
        $this->postTelegramWebhook($this->callbackUpdate(55620, 'wrong-message', $callback, [], 555001, 'private', 123458))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        Product::sole()->update(['usdt_price_amount' => 2_500_000]);
        $this->postTelegramWebhook($this->callbackUpdate(55621, 'changed-price', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $cancel = $this->walletCallback('cancel');
        $this->postTelegramWebhook($this->callbackUpdate(55622, 'cancel-wallet', $cancel, [], 555001, 'private', 123457))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(55623, 'cancelled-pay', $callback, [], 555001, 'private', 123457))->assertOk();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(3_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($customer)->balanceMicro());
    }

    private function openWalletChooser(string $currency): string
    {
        $action = $this->detailPaymentAction(Customer::sole(), Product::sole(), 'balance');
        $this->postTelegramWebhook($this->callbackUpdate(55700, 'choose-wallet', $action, [], 555001, 'private', 55501))->assertOk();

        return $this->walletCallback($currency);
    }

    private function walletCallback(string $currency): string
    {
        $payload = $this->lastPayload('checkout:wallet:'.$currency.':');
        $this->assertNotNull($payload);

        return collect($payload['reply_markup']['inline_keyboard'])->flatten(1)->first(
            fn (array $button): bool => str_starts_with($button['callback_data'] ?? '', 'checkout:wallet:'.$currency.':'))['callback_data'];
    }

    private function openProductDetail(Customer $customer, Product $product): void
    {
        $this->detailOpenCount++;

        $this->postTelegramWebhook($this->callbackUpdate(
            55530 + $this->detailOpenCount,
            'detail-'.$this->detailOpenCount,
            'product:'.$product->id,
            ['id' => $customer->telegram_id],
            $customer->telegram_id,
            'private',
            55510,
        ))->assertOk();
    }

    /** @return array<string, mixed>|null */
    private function lastPayload(string $callbackData): ?array
    {
        $record = Http::recorded(fn (Request $request): bool => str_contains(json_encode($request->data()), $callbackData))
            ->filter(fn (array $pair, int $index): bool => $index >= $this->recordedMarker)
            ->last();

        return $record === null ? null : $record[0]->data();
    }

    private function fixture(int $balance = 3_000_000, int $price = 2_000_001, bool $unlimited = false): Customer
    {
        $customer = Customer::factory()->create(['telegram_id' => 555001, 'locale' => 'en']);
        $product = Product::factory()->create(['price_amount' => 15_000, 'usdt_price_amount' => $price, 'stock' => $unlimited ? 0 : 1, 'reserved_stock' => 0, 'manual_unlimited' => $unlimited]);
        if (! $unlimited) {
            ProductStockItem::create(['product_id' => $product->id, 'secret' => 'private-checkout-credential']);
        }
        $cart = app(CartService::class)->activeCartFor($customer);
        app(CartService::class)->addItem($cart, $product, 1);
        app(CustomerUsdtBalanceLedger::class)->creditVerifiedTopUp($customer,
            new VerifiedUsdtFunding($customer->id, UsdtMicroAmount::fromUnits($balance), 'telegram-fixture', 'telegram-receipt', 'v1'), 'telegram-fixture-credit');

        return $customer;
    }
}
