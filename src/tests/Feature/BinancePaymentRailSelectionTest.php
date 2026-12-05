<?php

namespace Tests\Feature;

use App\Jobs\VerifyBscPayment;
use App\Models\BscPaymentReceiver;
use App\Models\BscPaymentTransferEvidence;
use App\Models\InventoryMovement;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Models\Product;
use App\Services\Bsc\BscRpcClientInterface;
use App\Services\Bsc\BscTransferLogRpcClientInterface;
use App\Services\Checkout\PaymentProviderResolver;
use App\Storefront\StorefrontCheckoutChallenge;
use App\Storefront\StorefrontInvoiceUrl;
use App\Support\PaymentProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BscTransferLogRpcStub;
use Tests\Support\FakeStorefrontCheckoutChallenge;
use Tests\TestCase;

class BinancePaymentRailSelectionTest extends TestCase
{
    use RefreshDatabase;

    private const CONTRACT = '0x55d398326f99059ff775485246999027b3197955';

    protected function setUp(): void
    {
        parent::setUp();
        $this->instance(StorefrontCheckoutChallenge::class, new FakeStorefrontCheckoutChallenge);

        config()->set('services.bsc.rpc_urls', ['https://bsc-rpc.test']);
        config()->set('services.bsc.chain_id', 56);
        config()->set('services.bsc.usdt_contract', self::CONTRACT);
        config()->set('services.bsc.expected_token_decimals', 18);
        config()->set('services.storefront.telegram_reservation_floor', 0);
        config()->set('services.binance.api_key', 'test-only-key');
        config()->set('services.binance.api_secret', 'test-only-secret');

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
            'payment_mode' => PaymentProvider::PAKASIR,
            'is_active' => true,
            'binance_pay_enabled' => true,
            'bsc_payment_enabled' => true,
        ]);
    }

    public function test_explicit_binance_rails_bypass_the_provider_switch_and_legacy_alias_keeps_pay_id(): void
    {
        $setting = ManualPaymentSetting::current();

        $payId = app(PaymentProviderResolver::class)->resolve('binance_pay_id', $setting);
        $legacy = app(PaymentProviderResolver::class)->resolve('binance_pay', $setting);
        $bsc = app(PaymentProviderResolver::class)->resolve('usdt_bep20', $setting);

        $this->assertSame(PaymentProvider::MANUAL, $payId->provider);
        $this->assertSame('BINANCE_PAY_ID', $payId->paymentIntent->method());
        $this->assertSame('BINANCE_PAY_ID', $legacy->paymentIntent->method());
        $this->assertSame(PaymentProvider::MANUAL, $bsc->provider);
        $this->assertSame('USDT_BEP20', $bsc->paymentIntent->method());
        $this->assertSame(PaymentProvider::PAKASIR, $bsc->requestedProvider);
    }

    public function test_storefront_can_create_explicit_bsc_checkout_with_one_snapshot(): void
    {
        Queue::fake();
        config()->set('services.binance.pay_id', '987654321');
        $this->activeReceiver('0x1111111111111111111111111111111111111111');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ]);

        $response->assertRedirect();
        $order = Order::with('payments')->sole();
        $payment = $order->payments->sole();

        $this->assertSame(PaymentProvider::MANUAL, $payment->provider);
        $this->assertSame('USDT_BEP20', $payment->method);
        $this->assertSame(1, PaymentBscDetail::query()->where('payment_id', $payment->id)->count());
        $this->assertSame(1, $payment->bscDetail()->count());

        $this->get((string) $response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Jalur pembayaran')
            ->assertDontSee('Jalur pembayaran Binance')
            ->assertSee('Total produk')
            ->assertSee('Kirim tepat');

        $this->post(route('storefront.shop.checkout'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'another_bsc_buyer',
            'checkout_attempt' => '73000000-0000-4000-8000-000000000002',
            'terms_accepted' => '1',
            'payment_method' => 'usdt_bep20',
        ])->assertRedirect();

        $this->assertSame([2_500_000, 2_500_000], Payment::query()->where('method', 'USDT_BEP20')->orderBy('amount')->pluck('amount')->all());
    }

    public function test_disabled_bsc_rail_has_no_checkout_side_effects(): void
    {
        ManualPaymentSetting::current()->update(['bsc_payment_enabled' => false]);
        $this->activeReceiver('0x2222222222222222222222222222222222222222');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_disabled', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ])->assertRedirect()
            ->assertSessionHas('storefront_checkout_error', 'BSC payment rail is not available for this product.');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, InventoryMovement::count());
        $this->assertSame(0, $product->fresh()->reserved_stock);
    }

    public function test_storefront_checkout_identity_includes_the_final_rail(): void
    {
        Queue::fake();
        config()->set('services.binance.pay_id', '987654321');
        $this->activeReceiver('0x3333333333333333333333333333333333333333');
        $product = Product::factory()->create([
            'stock' => 2,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);
        $session = ['storefront.checkout_client_key' => 'same-rail-selector-session'];

        $this->withSession($session)->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'rail_buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'binance_pay_id', ])->assertRedirect();

        $this->withSession($session)->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'rail_buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ])->assertRedirect();

        $this->assertSame(2, Order::count());
        $this->assertSame(2, Payment::count());
        $this->assertSame(1, Payment::query()->where('method', 'BINANCE_PAY_ID')->count());
        $this->assertSame(1, Payment::query()->where('method', 'USDT_BEP20')->count());
    }

    public function test_bsc_invoice_renders_the_snapshotted_amount_address_and_network_warning(): void
    {
        Queue::fake();
        $receiver = $this->activeReceiver('0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_invoice', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ]);
        $order = Order::with('payments.bscDetail')->sole();
        $payment = $order->payments->sole();

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee($receiver->address_normalized)
            ->assertSee('2.5 USDT')
            ->assertDontSee('2.5 USDT USDT')
            ->assertSee('BNB Smart Chain (BEP20)')
            ->assertSee('ERC20, TRC20, opBNB')
            ->assertSee('Batas pembayaran:')
            ->assertSee('TX hash / TXID BSC')
            ->assertDontSee('Sistem mendeteksi transfer otomatis')
            ->assertSee('Sisa waktu pembayaran');
    }

    public function test_bsc_invoice_uses_the_immutable_confirmation_policy_snapshot(): void
    {
        Queue::fake();
        ManualPaymentSetting::current()->update([
            'bsc_min_confirmations' => 7,
            'bsc_confirmation_grace_minutes' => 5,
        ]);
        $receiver = $this->activeReceiver('0xabababababababababababababababababababab');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_policy_snapshot', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ]);
        $order = Order::with('payments.bscDetail')->sole();
        $payment = $order->payments->sole();
        ManualPaymentSetting::current()->update(['bsc_min_confirmations' => 12]);

        $this->assertSame(7, $payment->bscDetail->required_confirmations);
        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('setelah 7 konfirmasi')
            ->assertDontSee('setelah 12 konfirmasi');
        $this->postJson(app(StorefrontInvoiceUrl::class)->status($order))
            ->assertOk()
            ->assertJsonPath('bsc_required_confirmations', 7);
    }

    public function test_bsc_invoice_keeps_payment_snapshot_after_receiver_rotation_and_only_links_validated_evidence(): void
    {
        Queue::fake();
        $receiver = $this->activeReceiver('0xdddddddddddddddddddddddddddddddddddddddd');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_snapshot', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ]);
        $order = Order::with('payments.bscDetail')->sole();
        $payment = $order->payments->sole();
        $snapshotAddress = (string) $payment->bscDetail->receiver_address;
        $deadline = $payment->expired_at->copy()->timezone((string) config('app.timezone'))->format('d M Y H:i T');

        $receiver->forceFill([
            'address' => '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
            'address_normalized' => '0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
        ])->save();
        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee($snapshotAddress)
            ->assertDontSee('0xeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee')
            ->assertSee('Batas pembayaran: '.$deadline, false)
            ->assertSee('data-payment-deadline=', false)
            ->assertDontSee('Lihat transaksi tervalidasi');

        $hash = '0x'.str_repeat('d', 64);
        BscPaymentTransferEvidence::create([
            'payment_id' => $payment->id,
            'tx_hash' => $hash,
            'token_contract' => self::CONTRACT,
            'receiver_address' => $snapshotAddress,
            'from_address' => '0x'.str_repeat('f', 40),
            'amount_units' => '2500000000000000000',
            'block_number' => 100,
            'block_hash' => '0x'.str_repeat('e', 64),
            'block_timestamp' => now(),
            'receipt_status' => 'success',
            'log_index' => 0,
            'confirmations' => 3,
            'verification_status' => PaymentBscDetail::STATUS_CONFIRMED,
            'first_seen_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('https://bscscan.com/tx/'.$hash, false)
            ->assertSee('Lihat transaksi tervalidasi');

        config()->set('services.bsc.explorer_base_url', 'https://evil.example');
        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertDontSee('https://evil.example/tx/'.$hash, false)
            ->assertDontSee('Lihat transaksi tervalidasi');
    }

    public function test_bsc_invoice_keeps_verification_states_distinct_and_safe(): void
    {
        Queue::fake();
        $this->activeReceiver('0xffffffffffffffffffffffffffffffffffffffff');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_states', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ]);
        $order = Order::with('payments.bscDetail')->sole();
        $detail = $order->payments->sole()->bscDetail;

        foreach ([
            PaymentBscDetail::STATUS_NOT_FOUND => 'Belum ditemukan',
            PaymentBscDetail::STATUS_CONFIRMING => 'Menunggu konfirmasi',
            PaymentBscDetail::STATUS_PROVIDER_ERROR => 'Provider bermasalah',
            PaymentBscDetail::STATUS_MISMATCH => 'Data tidak cocok',
            PaymentBscDetail::STATUS_MANUAL_REVIEW => 'Perlu peninjauan manual',
            PaymentBscDetail::STATUS_CONFIRMED => 'Terkonfirmasi',
        ] as $status => $label) {
            $detail->forceFill(['verification_status' => $status])->save();

            $this->get($response->headers->get('Location'))
                ->assertOk()
                ->assertSee('Status: '.$label, false);
        }
    }

    public function test_bsc_hash_validation_does_not_consume_attempts_and_valid_hash_queues_verification(): void
    {
        Queue::fake();
        $this->activeReceiver('0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);
        $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'bsc_hash', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'usdt_bep20', ]);
        $order = Order::with('payments.bscDetail')->sole();
        $payment = $order->payments->sole();
        $this->assertSame(PaymentBscDetail::VERIFICATION_MODE_TRANSACTION_HASH, $payment->bscDetail->verification_mode);
        $url = app(StorefrontInvoiceUrl::class)->bscTxHash($order);

        $hash = '0xb30b29a98dc6b8ce95d80f3fd146898e49233590912a13b904cdd3ece27aed7c';
        foreach (['not-a-hash', 'https://bscscan.com.example.test/tx/'.$hash] as $invalid) {
            $this->post($url, ['bsc_tx_hash' => $invalid])
                ->assertRedirect(app(StorefrontInvoiceUrl::class)->show($order))
                ->assertSessionHasErrors(['bsc_tx_hash' => 'Masukkan TXID BSC atau link transaksi BscScan yang valid.']);
        }
        $this->assertSame(0, $payment->bscDetail->fresh()->tx_attempts);
        Queue::assertNotPushed(VerifyBscPayment::class);

        $this->post($url, ['bsc_tx_hash' => 'https://bscscan.com/tx/'.$hash])->assertRedirect()->assertSessionHasNoErrors();
        $detail = $payment->bscDetail->fresh();
        $this->assertSame(1, (int) $detail->tx_attempts);
        $this->assertSame(strtolower($hash), $detail->current_tx_hash);
        Queue::assertPushed(VerifyBscPayment::class, fn (VerifyBscPayment $job): bool => $job->paymentId === $payment->id && $job->submissionVersion === 1);

        $this->post($url, ['bsc_tx_hash' => strtoupper($hash)])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, ['bsc_tx_hash' => substr($hash, 2)])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, ['bsc_tx_hash' => 'https://bscscan.com/tx/'.$hash])->assertTooManyRequests();
        $this->assertSame(1, (int) $payment->bscDetail->fresh()->tx_attempts);
        $this->assertSame(1, (int) $payment->bscDetail->fresh()->tx_submission_version);
        Queue::assertPushed(VerifyBscPayment::class, 1);
    }

    public function test_storefront_direct_checkout_page_exposes_two_explicit_binance_rails(): void
    {
        config()->set('services.binance.pay_id', '987654321');
        $this->activeReceiver('0xcccccccccccccccccccccccccccccccccccccccc');
        $product = Product::factory()->create([
            'stock' => 1,
            'reserved_stock' => 0,
            'usdt_price_amount' => 2_500_000,
        ]);

        $this->get(route('storefront.shop.checkout.product', $product))
            ->assertOk()
            ->assertSee('Buat invoice Binance Pay')
            ->assertSee('Buat invoice USDT BSC (BEP20)')
            ->assertSee('value="usdt_bep20"', false)
            ->assertSee('name="product_id" value="'.$product->id.'"', false);
    }

    private function activeReceiver(string $address): BscPaymentReceiver
    {
        return BscPaymentReceiver::factory()->verified()->active()->create([
            'address' => $address,
            'token_contract' => self::CONTRACT,
        ]);
    }
}
