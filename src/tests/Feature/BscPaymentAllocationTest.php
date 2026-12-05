<?php

namespace Tests\Feature;

use App\Enums\BscReceiverVerificationStatus;
use App\Exceptions\InvalidCheckout;
use App\Models\BscPaymentReceiver;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Models\Product;
use App\Services\Bsc\BscRpcClientInterface;
use App\Services\Bsc\BscTransferLogRpcClientInterface;
use App\Services\Bsc\BscUniquePaymentAmount;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BscTransferLogRpcStub;
use Tests\TestCase;

class BscPaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private const CONTRACT = '0x55d398326f99059ff775485246999027b3197955';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bsc.rpc_urls', ['https://bsc-rpc.test']);
        config()->set('services.bsc.chain_id', 56);
        config()->set('services.bsc.usdt_contract', self::CONTRACT);
        config()->set('services.bsc.expected_token_decimals', 18);

        app()->instance(BscRpcClientInterface::class, new class implements BscRpcClientInterface, BscTransferLogRpcClientInterface
        {
            use BscTransferLogRpcStub;

            public function chainId(): int
            {
                return 56;
            }

            public function contractCode(string $contract): string
            {
                return '0x60016001';
            }

            public function tokenDecimals(string $contract): int
            {
                return 18;
            }

            public function isValidErc1271Signature(string $contract, string $messageHashHex, string $signature): bool
            {
                return true;
            }
        });

        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'is_active' => true,
            'bsc_payment_enabled' => true,
        ]);
    }

    public function test_bsc_checkout_snapshots_receiver_and_unique_integer_amount(): void
    {
        $receiver = $this->activeReceiver('0x1111111111111111111111111111111111111111');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $order = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );

        $payment = $order->payments()->sole();
        $detail = $payment->bscDetail()->firstOrFail();

        $this->assertSame('manual', $payment->provider);
        $this->assertSame('USDT_BEP20', $payment->method);
        $this->assertSame('USDT', $payment->currency);
        $this->assertSame(2_500_000, $payment->amount);
        $this->assertSame('checking', $payment->binance_verification_status);
        $this->assertSame($receiver->id, $detail->receiver_id);
        $this->assertSame($receiver->address_normalized, $detail->receiver_address);
        $this->assertSame(56, $detail->chain_id);
        $this->assertSame(self::CONTRACT, $detail->token_contract);
        $this->assertSame(18, $detail->token_decimals);
        $this->assertSame(2_500_000, $detail->base_amount_micro);
        $this->assertSame(2_500_000, $detail->payable_amount_micro);
        $this->assertSame('2500000000000000000', (string) $detail->expected_token_units);
        $this->assertSame(PaymentBscDetail::STATUS_AWAITING_TRANSFER, $detail->verification_status);
        $this->assertSame(PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE, $detail->verification_mode);

        $orderItem = $order->orderItems->sole();
        $this->assertSame(2_500_000, $orderItem->usdt_unit_price);
        $this->assertSame(2_500_000, $orderItem->usdt_subtotal);

        $receiver->forceFill([
            'label' => 'Renamed receiver',
            'is_active' => false,
        ])->save();

        $detail = $detail->fresh();
        $this->assertSame($receiver->address_normalized, $detail->receiver_address);
        $this->assertSame(self::CONTRACT, $detail->token_contract);
        $this->assertSame(2_500_000, $detail->payable_amount_micro);
    }

    public function test_multiple_pending_bsc_checkouts_receive_distinct_amounts_from_the_same_catalog_price(): void
    {
        $this->activeReceiver('0x2222222222222222222222222222222222222222');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 3_600_000,
        ]);

        $first = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );
        $second = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );

        $payments = Payment::query()->whereIn('order_id', [$first->id, $second->id])->get();

        $this->assertCount(2, $payments);
        $this->assertSame([3_600_000, 3_601_000], $payments->pluck('amount')->sort()->values()->all());
        $this->assertSame(
            [3_600_000, 3_601_000],
            PaymentBscDetail::query()->whereIn('payment_id', $payments->pluck('id'))->pluck('payable_amount_micro')->sort()->values()->all(),
        );
    }

    public function test_order_id_mode_keeps_catalog_price_after_a_recent_payment_and_for_overlapping_checkouts(): void
    {
        $this->activeReceiver('0x2222222222222222222222222222222222222222');
        $product = Product::factory()->create([
            'stock' => 3,
            'reserved_stock' => 0,
            'usdt_price_amount' => 1_700_000,
        ]);
        $checkout = app(OrderCheckoutService::class);
        $intent = CheckoutPaymentIntents::usdtBep20();
        $prior = $checkout->checkout($this->cartForProduct($product), $intent)->payments()->sole();
        app(OrderLifecycle::class)->applyPaymentPaid($prior);

        ManualPaymentSetting::current()->update(['binance_verification_mode' => 'order_id']);

        for ($i = 0; $i < 2; $i++) {
            $payment = $checkout->checkout($this->cartForProduct($product), $intent)->payments()->sole();
            $detail = $payment->bscDetail()->sole();
            $this->assertSame(1_700_000, $payment->amount);
            $this->assertSame(1_700_000, $detail->payable_amount_micro);
            $this->assertSame('1700000000000000000', (string) $detail->expected_token_units);
            $this->assertSame(PaymentBscDetail::VERIFICATION_MODE_TRANSACTION_HASH, $detail->verification_mode);
        }

        $this->assertSame(PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE, $prior->bscDetail()->sole()->verification_mode);
    }

    #[DataProvider('closedOrderTransitions')]
    public function test_a_recent_closed_bsc_order_reserves_its_amount_for_attribution(string $transition): void
    {
        $this->activeReceiver('0x2222222222222222222222222222222222222222');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 1_000_000,
        ]);

        $first = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );
        if ($transition === 'paid') {
            app(OrderLifecycle::class)->applyPaymentPaid($first->payments()->sole());
        } elseif ($transition === 'expired') {
            $first->update(['expires_at' => now()->subMinute()]);
            $first->payments()->sole()->update(['expired_at' => now()->subMinute()]);
            app(OrderLifecycle::class)->applyPendingExpiry($first->fresh());
        } else {
            app(OrderLifecycle::class)->applyPendingCancellation($first);
        }

        $second = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );

        $this->assertSame(1_001_000, $second->payments()->sole()->amount);

        $first->payments()->sole()->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->assertSame(1_000_000, app(BscUniquePaymentAmount::class)->allocate(1_000_000));
    }

    public static function closedOrderTransitions(): array
    {
        return [
            'paid' => ['paid'],
            'expired' => ['expired'],
            'cancelled' => ['cancelled'],
        ];
    }

    public function test_three_active_checkouts_use_readable_milli_usdt_steps(): void
    {
        $this->activeReceiver('0x2222222222222222222222222222222222222222');
        $product = Product::factory()->create([
            'stock' => 3,
            'reserved_stock' => 0,
            'usdt_price_amount' => 3_600_000,
        ]);

        $amounts = [];
        for ($i = 0; $i < 3; $i++) {
            $order = app(OrderCheckoutService::class)->checkout(
                $this->cartForProduct($product),
                CheckoutPaymentIntents::usdtBep20(),
            );
            $amounts[] = $order->payments()->sole()->amount;
        }

        $this->assertSame([3_600_000, 3_601_000, 3_602_000], $amounts);
    }

    public function test_an_old_but_still_pending_bsc_order_keeps_its_amount(): void
    {
        $this->activeReceiver('0x2222222222222222222222222222222222222222');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 3_600_000,
        ]);
        $first = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );
        $first->payments()->sole()->forceFill(['created_at' => now()->subHours(73)])->save();

        $second = app(OrderCheckoutService::class)->checkout(
            $this->cartForProduct($product),
            CheckoutPaymentIntents::usdtBep20(),
        );

        $this->assertSame(3_601_000, $second->payments()->sole()->amount);
    }

    public function test_pending_or_rejected_receiver_can_never_be_assigned(): void
    {
        BscPaymentReceiver::factory()->active()->create([
            'verification_status' => BscReceiverVerificationStatus::PendingVerification,
            'address' => '0x3333333333333333333333333333333333333333',
            'token_contract' => self::CONTRACT,
        ]);
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 1_000_000,
        ]);
        $cart = $this->cartForProduct($product);

        $this->expectException(InvalidCheckout::class);
        app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::usdtBep20());
    }

    public function test_switching_rails_on_an_existing_cart_requires_cancel_and_reorder(): void
    {
        config()->set('services.binance.pay_id', '987654321');
        ManualPaymentSetting::current()->update(['binance_pay_enabled' => true]);
        $this->activeReceiver('0x4444444444444444444444444444444444444444');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 1_000_000,
        ]);
        $cart = $this->cartForProduct($product);

        app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::binancePayId());

        try {
            app(OrderCheckoutService::class)->checkout($cart->fresh(), CheckoutPaymentIntents::usdtBep20());
            $this->fail('Expected changing the rail on an existing checkout to fail.');
        } catch (InvalidCheckout $exception) {
            $this->assertStringContainsString('requires cancelling the existing Order', $exception->getMessage());
        }

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame('BINANCE_PAY_ID', Payment::query()->sole()->method);
    }

    public function test_payment_bsc_detail_factory_materializes_consistent_snapshots(): void
    {
        $detail = PaymentBscDetail::factory()->create();

        $this->assertSame('USDT_BEP20', $detail->payment->method);
        $this->assertSame($detail->receiver->address_normalized, $detail->receiver_address);
        $this->assertSame((string) $detail->payable_amount_micro, (string) $detail->payment->amount);
        $this->assertSame('1000000000000000000', (string) $detail->expected_token_units);
    }

    private function activeReceiver(string $address): BscPaymentReceiver
    {
        return BscPaymentReceiver::factory()
            ->verified()
            ->active()
            ->create([
                'address' => $address,
                'token_contract' => self::CONTRACT,
            ]);
    }

    private function cartForProduct(Product $product): Cart
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        return $cart;
    }
}
