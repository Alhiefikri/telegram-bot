<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidCheckout;
use App\Jobs\SendAdminOrderPendingNotification;
use App\Models\CheckoutMaintenanceSetting;
use App\Models\Customer;
use App\Models\ManualFulfillmentReview;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderStateMachine;
use App\Storefront\StorefrontCheckoutChallenge;
use App\Storefront\StorefrontInvoiceUrl;
use App\Storefront\StorefrontShopCheckout;
use App\Storefront\StorefrontShopCheckoutInput;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\FakeStorefrontCheckoutChallenge;
use Tests\Support\StorefrontCheckoutScenarios;
use Tests\Support\StorefrontShopAssertions;
use Tests\TestCase;

class StorefrontShopCheckoutTest extends TestCase
{
    use RefreshDatabase;
    use StorefrontCheckoutScenarios;
    use StorefrontShopAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instance(StorefrontCheckoutChallenge::class, new FakeStorefrontCheckoutChallenge);

        config()->set('services.storefront.telegram_reservation_floor', 0);
        config()->set('services.binance.api_key', 'test-only-key');
        config()->set('services.binance.api_secret', 'test-only-secret');
    }

    public function test_guest_and_unlinked_customer_can_checkout_manual_unlimited_products(): void
    {
        Queue::fake();
        $this->manualPaymentModeIsActive();
        $product = $this->availableProduct(['manual_unlimited' => true, 'stock' => 0]);

        $this->postStorefrontShopCheckout($product, 1, 'Guest Buyer')->assertRedirect();
        $guestOrder = Order::query()->with('customer', 'orderItems')->sole();
        $this->assertNull($guestOrder->customer->telegram_id);
        $this->assertTrue($guestOrder->orderItems->sole()->manual_unlimited);

        $customer = Customer::factory()->create(['telegram_id' => null]);
        $this->actingAs($customer, 'customer');
        $this->withSession(['storefront.checkout_client_key' => 'unlinked-manual-customer'])
            ->post(route('storefront.shop.checkout'), [
                'product_id' => $product->id,
                'quantity' => 1,
                'buyer_name' => 'Unlinked Buyer',
                'payment_method' => 'qris',
                'checkout_attempt' => '73000000-0000-4000-8000-000000000002',
                'terms_accepted' => '1',
            ])->assertRedirect();
        $this->assertSame(2, Order::query()->count());
        $this->assertSame(2, Order::query()->whereHas('customer', fn ($query) => $query->whereNull('telegram_id'))->count());
    }

    public function test_guest_manual_unlimited_qris_payment_remains_in_review_with_whatsapp_guidance(): void
    {
        Queue::fake();
        $product = $this->availableProduct(['manual_unlimited' => true, 'stock' => 0]);
        [$response, $order, $payment] = $this->successfulNativeQrisCheckout($product, 1, 'Guest Buyer');
        $this->assertRedirectsToSignedOrderShow($response->headers->get('Location'), $order);
        $this->assertNull($order->customer->telegram_id);

        app(OrderStateMachine::class)->markPaymentPaid($payment);

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_UNLIMITED, ManualFulfillmentReview::where('order_id', $order->id)->sole()->reason);
        $this->assertSame(0, $order->orderItems()->sole()->stockItems()->count());
        $this->get(URL::signedRoute('storefront.shop.orders.show', $order, null, false))
            ->assertOk()
            ->assertSee('Hubungi WhatsApp Support dengan nomor invoice');
    }

    public function test_guest_finite_manual_stock_shows_paid_but_waiting_for_delivery(): void
    {
        Queue::fake();
        $product = $this->availableProduct(['manual_stock' => true, 'stock' => 3, 'reserved_stock' => 0]);
        [$response, $order, $payment] = $this->successfulNativeQrisCheckout($product, 2, 'Guest Buyer');
        $this->assertRedirectsToSignedOrderShow($response->headers->get('Location'), $order);
        $this->assertSame(1, $product->fresh()->availableStock());

        app(OrderStateMachine::class)->markPaymentPaid($payment);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_STOCK, ManualFulfillmentReview::where('order_id', $order->id)->sole()->reason);
        $this->get(URL::signedRoute('storefront.shop.orders.show', $order, null, false))
            ->assertOk()
            ->assertSee('Menunggu pemrosesan admin')
            ->assertDontSee('Hubungi WhatsApp Support dengan nomor invoice');
    }

    public function test_shop_named_route_contracts_are_registered(): void
    {
        $this->assertRouteContract('storefront.shop.index', 'GET', 'shop');
        $this->assertRouteContract('storefront.shop.checkout', 'POST', 'shop/checkout');
        $this->assertRouteContract('storefront.shop.checkout.start', 'GET', 'shop/checkout');
        $this->assertRouteContract('storefront.shop.checkout.product', 'GET', 'shop/checkout/products/{product}');
        $this->assertRouteContract('storefront.products.show', 'GET', 'produk/{product}');
        $this->assertFalse(Route::has('storefront.products.payment'));
        $this->assertFalse(Route::has('storefront.products.checkout-manual'));

        $showRoute = $this->assertRouteContract('storefront.shop.orders.show', 'GET', 'shop/orders/{order}');
        $statusRoute = $this->assertRouteContract('storefront.shop.orders.status', 'POST', 'shop/orders/{order}/status');

        $this->assertContains('storefront.signed', $showRoute->middleware());
        $this->assertContains('storefront.signed', $statusRoute->middleware());
        $this->assertContains('throttle:automatic-payment-status-refresh', $statusRoute->middleware());
        $this->assertNotNull(app(RateLimiter::class)->limiter('pakasir-status-refresh'));

        $orderIdRoute = $this->assertRouteContract('storefront.shop.orders.binance-order-id', 'POST', 'shop/orders/{order}/binance-order-id');
        $this->assertContains('storefront.signed', $orderIdRoute->middleware());
        $this->assertContains('throttle:storefront-binance-order-id', $orderIdRoute->middleware());

        $bscHashRoute = $this->assertRouteContract('storefront.shop.orders.bsc-tx-hash', 'POST', 'shop/orders/{order}/bsc-tx-hash');
        $this->assertContains('storefront.signed', $bscHashRoute->middleware());
        $this->assertContains('throttle:storefront-bsc-tx-hash', $bscHashRoute->middleware());
        $this->assertNotNull(app(RateLimiter::class)->limiter('storefront-bsc-tx-hash'));

        $order = Order::factory()->create();
        $showUrl = URL::signedRoute('storefront.shop.orders.show', $order, null, false);
        $statusUrl = URL::signedRoute('storefront.shop.orders.status', $order, null, false);
        $bscHashUrl = URL::signedRoute('storefront.shop.orders.bsc-tx-hash', $order, null, false);

        $this->assertSame('/shop/orders/'.$order->getKey(), parse_url($showUrl, PHP_URL_PATH));
        $this->assertSame('/shop/orders/'.$order->getKey().'/status', parse_url($statusUrl, PHP_URL_PATH));
        $this->assertSame('/shop/orders/'.$order->getKey().'/bsc-tx-hash', parse_url($bscHashUrl, PHP_URL_PATH));
        $this->assertTrue(URL::hasValidSignature(Request::create($showUrl, 'GET'), false));
        $this->assertTrue(URL::hasValidSignature(Request::create($statusUrl, 'POST'), false));
        $this->assertTrue(URL::hasValidSignature(Request::create($bscHashUrl, 'POST'), false));
    }

    public function test_direct_checkout_url_redirects_to_the_shop_instead_of_returning_method_not_allowed(): void
    {
        $this->get(route('storefront.shop.checkout.start'))
            ->assertRedirect(route('storefront.shop.index'));
    }

    public function test_checkout_requires_exactly_one_review_source(): void
    {
        $product = $this->availableProduct(['stock' => 1]);

        $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'cart_snapshot' => 'snapshot',
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => true, ])
            ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHasErrors(['product_id', 'cart_snapshot']);

        $this->post(route('storefront.shop.checkout'), ['buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => true])
            ->assertRedirect(route('storefront.shop.checkout.start'))
            ->assertSessionHasErrors(['product_id', 'cart_snapshot']);

        $this->post(route('storefront.shop.checkout'), ['cart_snapshot' => 'snapshot',
            'quantity' => 1,
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => true, ])
            ->assertRedirect(route('storefront.shop.checkout.start'))
            ->assertSessionHasErrors('quantity');
    }

    public function test_shop_checkout_rejects_missing_or_false_terms_consent_before_any_side_effect(): void
    {
        $product = $this->availableProduct(['stock' => 1]);
        Http::fake();

        foreach ([null, false] as $termsAccepted) {
            $payload = [
                'product_id' => $product->id,
                'quantity' => 1,
                'buyer_name' => 'buyer_test',
            ];
            if ($termsAccepted !== null) {
                $payload['terms_accepted'] = $termsAccepted;
            }

            $response = $this->from(route('storefront.home'))
                ->post(route('storefront.shop.checkout'), $payload);

            $response
                ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
                ->assertSessionHasErrors('terms_accepted');

            $this->assertNoLocalCheckoutRowsCreated('terms consent rejection');
        }

        Http::assertNothingSent();
    }

    public function test_sakurupiah_checkout_requires_a_whatsapp_phone_before_any_side_effect(): void
    {
        ManualPaymentSetting::create([
            'payment_mode' => 'sakurupiah',
            'is_active' => true,
        ]);
        $product = $this->availableProduct(['stock' => 1]);
        Http::fake();

        foreach (['', 'not-a-phone'] as $phone) {
            $this->post(route('storefront.shop.checkout'), [
                'product_id' => $product->id,
                'quantity' => 1,
                'buyer_name' => 'buyer_test',
                'payment_method' => 'qris',
                'sakurupiah_phone' => $phone,
                'checkout_attempt' => '73000000-0000-4000-8000-000000000001',
                'terms_accepted' => true,
            ])
                ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
                ->assertSessionHasErrors('support_contact_value');
        }

        $this->assertNoLocalCheckoutRowsCreated('missing Sakurupiah customer phone');
        Http::assertNothingSent();
    }

    public function test_signed_in_checkout_uses_the_account_name_instead_of_a_buyer_name_field(): void
    {
        $this->manualPaymentModeIsActive();
        $customer = Customer::factory()->create(['first_name' => 'Rizká', 'email_verified_at' => now()]);
        $product = $this->availableProduct(['stock' => 1, 'image_path' => 'products/checkout.webp']);
        $this->actingAs($customer, 'customer')->withSession(['customer_auth_version' => (int) $customer->auth_version]);

        $this->get(route('storefront.shop.checkout.product', $product))
            ->assertOk()
            ->assertSee('Rizká')
            ->assertSee('/storage/products/checkout.webp')
            ->assertDontSee('name="buyer_name"', false);

        $this->postStorefrontShopCheckout($product, 1, 'Tampered Name')->assertRedirect();

        $this->assertSame('Rizká', Customer::query()->findOrFail(Order::query()->sole()->customer_id)->first_name);
    }

    public function test_checkout_service_rejects_unaccepted_terms_before_any_side_effect(): void
    {
        $product = $this->availableProduct(['stock' => 1]);
        Http::fake();

        try {
            app(StorefrontShopCheckout::class)->start(new StorefrontShopCheckoutInput(
                productId: $product->id,
                quantity: 1,
                buyerName: 'Direct Buyer',
            ));
            $this->fail('Expected checkout without terms consent to be rejected.');
        } catch (InvalidCheckout $exception) {
            $this->assertSame('Setujui Syarat Penggunaan dan Kebijakan Refund untuk melanjutkan checkout.', $exception->getMessage());
        }

        $this->assertNoLocalCheckoutRowsCreated('direct terms consent rejection');
        Http::assertNothingSent();
    }

    public function test_checkout_service_rejects_when_the_current_terms_version_is_not_configured(): void
    {
        $this->manualPaymentModeIsActive();
        config()->set('storefront.policies.terms.version', '');
        $product = $this->availableProduct(['stock' => 1]);
        Http::fake();

        try {
            app(StorefrontShopCheckout::class)->start(new StorefrontShopCheckoutInput(
                productId: $product->id,
                quantity: 1,
                buyerName: 'Unversioned Buyer',
                termsAccepted: true,
            ));
            $this->fail('Expected checkout without a current terms version to be rejected.');
        } catch (InvalidCheckout $exception) {
            $this->assertSame('Checkout terms are not configured.', $exception->getMessage());
        }

        $this->assertNoLocalCheckoutRowsCreated('missing terms version');
        Http::assertNothingSent();
    }

    public function test_web_checkout_snapshots_the_current_terms_version_and_acceptance_time(): void
    {
        $this->manualPaymentModeIsActive();
        config()->set('storefront.policies.terms.version', '2026-08-29-v1');
        $product = $this->availableProduct(['stock' => 1]);
        $before = now()->subSecond();

        $this->postStorefrontShopCheckout($product, 1, 'terms_buyer')->assertRedirect();

        $after = now()->addSecond();
        $order = Order::query()->sole();
        $acceptedAt = $order->terms_accepted_at;

        $this->assertSame('2026-08-29-v1', $order->terms_version);
        $this->assertNotNull($acceptedAt);
        $this->assertTrue($acceptedAt->betweenIncluded($before, $after));

        config()->set('storefront.policies.terms.version', '2026-09-01-v2');
        $order->refresh();

        $this->assertSame('2026-08-29-v1', $order->terms_version);
        $this->assertTrue($order->terms_accepted_at->equalTo($acceptedAt));
    }

    public function test_new_checkout_rejects_retired_pakasir_setting_without_side_effects(): void
    {
        ManualPaymentSetting::create([
            'payment_mode' => 'pakasir',
            'is_active' => true,
        ]);
        $product = $this->availableProduct([
            'price_amount' => 15000,
            'stock' => 1,
        ]);
        Http::fake();

        $this->expectException(InvalidCheckout::class);
        try {
            app(StorefrontShopCheckout::class)->start(new StorefrontShopCheckoutInput(
                productId: $product->id,
                quantity: 1,
                buyerName: 'Retired Provider Buyer',
                termsAccepted: true,
            ));
        } finally {
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(0, Payment::query()->count());
            $this->assertSame(0, Customer::query()->count());
            Http::assertNothingSent();
        }
    }

    public function test_checkout_module_stores_buyer_name_without_treating_it_as_contact_identity(): void
    {
        $cases = [
            'username shaped name is still only a buyer name' => [
                'input' => 'LhieStore_99',
                'expected_first_name' => 'LhieStore_99',
            ],
            'display name with spaces' => [
                'input' => ' Lia Store ',
                'expected_first_name' => 'Lia Store',
            ],
            'display name with dash' => [
                'input' => 'lia-store',
                'expected_first_name' => 'lia-store',
            ],
        ];

        foreach (array_values($cases) as $index => $data) {
            $this->manualPaymentModeIsActive();
            $product = $this->availableProduct([
                'price_amount' => 15000,
                'stock' => 1,
            ]);

            $result = app(StorefrontShopCheckout::class)->start(new StorefrontShopCheckoutInput(
                productId: $product->id,
                quantity: 1,
                buyerName: $data['input'],
                termsAccepted: true,
            ));
            $order = Order::latest('id')->firstOrFail();

            $this->assertRedirectsToSignedOrderShow($result->redirectUrl, $order);
            $this->assertDatabaseHas('customers', [
                'id' => $order->customer_id,
                'telegram_id' => null,
                'username' => null,
                'first_name' => $data['expected_first_name'],
            ]);
        }
    }

    public function test_checkout_module_rejects_products_that_are_not_available_products(): void
    {
        $this->manualPaymentModeIsActive();
        Http::fake();

        $cases = [
            'inactive product' => $this->unavailableProduct([
                'stock' => 1,
                'reserved_stock' => 0,
                'is_active' => false,
            ]),
            'insufficient stock' => $this->unavailableProduct(),
        ];

        foreach ($cases as $case => $product) {
            try {
                app(StorefrontShopCheckout::class)->start(new StorefrontShopCheckoutInput(
                    productId: $product->id,
                    quantity: 1,
                    buyerName: 'Web Buyer',
                    termsAccepted: true,
                ));
                $this->fail('Expected checkout to reject '.$case.'.');
            } catch (InsufficientStock $exception) {
                $this->assertSame('Stok produk tidak cukup atau tidak tersedia.', $exception->getMessage(), $case);
            }

            $this->assertNoLocalCheckoutRowsCreated($case);
        }

        Http::assertNothingSent();
    }

    public function test_checkout_module_preserves_native_qris_readiness_error_before_available_product_validation(): void
    {
        Http::fake();
        $product = $this->unavailableProduct();

        try {
            app(StorefrontShopCheckout::class)->start(new StorefrontShopCheckoutInput(
                productId: $product->id,
                quantity: 1,
                buyerName: 'Web Buyer',
                termsAccepted: true,
            ));
            $this->fail('Expected checkout to reject disabled native QRIS before validating availability.');
        } catch (InvalidCheckout $exception) {
            $this->assertSame('QRIS otomatis belum aktif. Hubungi admin atau coba lagi nanti.', $exception->getMessage());
        }

        $this->assertNoLocalCheckoutRowsCreated('disabled native QRIS');
        Http::assertNothingSent();
    }

    public function test_shop_checkout_maps_missing_product_to_existing_validation_message(): void
    {
        $this->manualPaymentModeIsActive();
        Http::fake();

        $response = $this
            ->from(route('storefront.shop.index'))
            ->post(route('storefront.shop.checkout'), ['product_id' => 999_999,
                'quantity' => 1,
                'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ]);

        $response
            ->assertRedirect(url('/#products'))
            ->assertSessionHas('storefront_checkout_error', 'Produk tidak ditemukan atau sudah tidak tersedia.')
            ->assertInvalid(['product_id' => 'Produk tidak ditemukan atau sudah tidak tersedia.']);
        $this->assertNoLocalCheckoutRowsCreated('missing product');
        Http::assertNothingSent();
    }

    public function test_shop_checkout_failure_from_homepage_redirects_to_selected_product_with_visible_error(): void
    {
        $product = $this->availableProduct([
            'name' => 'Disabled Native QRIS Notice',
            'stock' => 1,
        ]);
        Http::fake();

        $response = $this
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
                'quantity' => 1,
                'buyer_name' => 'Recovered Provider Buyer',
                'email' => 'provider-recovery@example.test',
                'support_contact_channel' => 'telegram',
                'support_contact_value' => '@provider_recovery',
                'payment_method' => 'qris', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_secret' => 'must-not-be-flashed', ]);

        $response
            ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHas('storefront_checkout_error', 'QRIS otomatis belum aktif. Hubungi admin atau coba lagi nanti.')
            ->assertInvalid(['product_id' => 'QRIS otomatis belum aktif. Hubungi admin atau coba lagi nanti.']);
        $response->assertSessionMissing('_old_input.payment_secret');

        $html = $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertDontSee('data-checkout-product=', false)
            ->assertSee('Checkout pembayaran belum aktif. Hubungi admin atau coba lagi nanti.')
            ->getContent();

        $this->assertStringContainsString('value="Recovered Provider Buyer"', $html);
        $this->assertStringContainsString('value="provider-recovery@example.test"', $html);
        $this->assertStringContainsString('value="@provider_recovery"', $html);
        $this->assertStringContainsString('name="terms_accepted" type="checkbox" value="1" required checked', $html);
        $this->assertStringContainsString('id="checkout-submit-disabled-help"', $html);
        $this->assertStringNotContainsString('must-not-be-flashed', $html);

        $this->assertNoLocalCheckoutRowsCreated('disabled native QRIS from homepage');
        Http::assertNothingSent();
    }

    public function test_landing_catalog_renders_page_checkout_and_empty_stock_state(): void
    {
        $this->manualPaymentModeIsActive();
        $ready = $this->availableProduct([
            'name' => 'Claude Pro Ready',
            'description' => 'Akun private siap dari dashboard',
            'price_amount' => 60000,
            'stock' => 1,
        ]);
        $empty = $this->unavailableProduct([
            'name' => 'ChatGPT Habis',
            'price_amount' => 45000,
        ]);

        $response = $this->get(route('storefront.home'));
        $dom = new \DOMDocument;
        $dom->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $soldOutRow = $dom->getElementById('product-'.$empty->id);
        $this->assertNotNull($soldOutRow);

        $response
            ->assertOk()
            ->assertSee('Katalog produk')
            ->assertSee('Beli sekarang')
            ->assertSee(
                'href="'.route('storefront.shop.checkout.product', ['product' => $ready]).'?from=',
                false,
            )
            ->assertDontSee('data-product=', false)
            ->assertDontSee('JSON.parse($el.dataset.product)', false)
            ->assertSee('Claude Pro Ready')
            ->assertSee('Rp60.000')
            ->assertSee('Stok: 1')
            ->assertDontSee('Bayar via QR Manual')
            ->assertDontSee('Beli lewat Telegram');

        $this->assertStringContainsString('ChatGPT Habis', $soldOutRow->textContent);
        $this->assertStringContainsString('Stok kosong', $soldOutRow->textContent);
        $this->assertStringNotContainsString(route('storefront.shop.checkout.product', $empty), $dom->saveHTML($soldOutRow));
        $this->assertSame(0, $soldOutRow->getElementsByTagName('form')->length);
    }

    public function test_page_checkout_keeps_only_the_website_qris_checkout_action(): void
    {
        $this->manualPaymentModeIsActive();
        $product = $this->availableProduct([
            'name' => 'CapCut Pro Web',
            'stock' => 3,
        ]);

        $this->get(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertOk()
            ->assertSee('Ringkasan pesanan')
            ->assertDontSee('checkoutManual()', false)
            ->assertDontSee('Beli lewat Telegram')
            ->assertSee('action="'.route('storefront.shop.checkout').'?from=', false)
            ->assertSee('method="POST"', false)
            ->assertSee('name="payment_method" value="qris"', false)
            ->assertSee('Buat invoice QRIS');
    }

    public function test_page_checkout_renders_accessible_native_payment_controls(): void
    {
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'binance_pay_enabled' => true,
            'is_active' => true,
            'binance_verification_mode' => 'order_id',
            'binance_order_id_compatibility_ready_at' => now(),
        ]);
        config()->set('services.binance.pay_id', '987654321');
        $product = $this->availableProduct([
            'name' => 'Accessible Checkout Product',
            'stock' => 3,
            'usdt_price_amount' => 2_000_000,
        ]);

        $this->get(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertOk()
            ->assertSee('Ringkasan pesanan')
            ->assertSee('type="radio"', false)
            ->assertSee('name="payment_method"', false)
            ->assertSee('Buat invoice Binance Pay')
            ->assertDontSee('data-storefront-checkout-scroll', false)
            ->assertDontSee('data-product=', false);
    }

    public function test_failed_checkout_reopens_direct_review_and_preserves_inline_buyer_error(): void
    {
        $this->manualPaymentModeIsActive();
        $product = $this->availableProduct([
            'name' => 'Retry Checkout Product',
            'stock' => 3,
        ]);

        $response = $this->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
                'quantity' => 2,
                'buyer_name' => 'x',
                'email' => 'validation-recovery@example.test',
                'support_contact_channel' => 'telegram',
                'support_contact_value' => '@validation_recovery', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'qris',
                'payment_secret' => 'must-not-be-flashed', ]);
        $response
            ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHasErrors(['buyer_name' => 'Nama pembeli harus antara 2 dan 40 karakter.']);
        $response->assertSessionMissing('_old_input.payment_secret');

        $html = $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Ringkasan pesanan')
            ->assertSee('Retry Checkout Product')
            ->assertSee('Rp20.000')
            ->assertSee('name="product_id"', false)
            ->assertSee('name="quantity"', false)
            ->assertSee('id="checkout-buyer-name"', false)
            ->assertSee('value="x"', false)
            ->getContent();

        $this->assertStringContainsString('value="validation-recovery@example.test"', $html);
        $this->assertStringContainsString('value="@validation_recovery"', $html);
        $this->assertStringContainsString('name="terms_accepted" type="checkbox" value="1" required checked', $html);
        $this->assertStringNotContainsString('must-not-be-flashed', $html);
    }

    public function test_shop_checkout_creates_binance_pay_order_without_creating_a_qris_transaction(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        config()->set('services.binance.pay_id', '987654321');
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'binance_pay_enabled' => true,
            'is_active' => true,
            'binance_verification_mode' => 'order_id',
            'binance_order_id_compatibility_ready_at' => now(),
        ]);
        $product = $this->availableProduct([
            'name' => 'International Checkout Product',
            'price_amount' => 50000,
            'usdt_price_amount' => 3_000_000,
            'stock' => 2,
        ]);
        Http::fake();

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 2,
            'buyer_name' => 'international_buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'binance_pay', ]);

        $response->assertRedirect();
        $order = Order::with('payments')->sole();
        $payment = $order->payments->sole();
        $this->assertSame('manual', $payment->provider);
        $this->assertSame('BINANCE_PAY_ID', $payment->method);
        $this->assertSame(6_000_000, $payment->amount);
        $this->assertSame('USDT', $payment->currency);
        Http::assertNothingSent();
        Queue::assertPushedOn('telegram-outbound', SendAdminOrderPendingNotification::class, fn (SendAdminOrderPendingNotification $job): bool => $job->orderId === $order->id);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('6 USDT')
            ->assertSee('987654321');
    }

    public function test_binance_auto_verification_checkout_highlights_the_exact_product_amount(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        config()->set('services.binance.pay_id', '987654321');
        config()->set('services.binance.api_key', 'read-only-key');
        config()->set('services.binance.api_secret', 'read-only-secret');
        config()->set('services.binance.verification_mode', 'order_id');
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'binance_pay_enabled' => true,
            'is_active' => true,
            'binance_verification_mode' => 'order_id',
            'binance_order_id_compatibility_ready_at' => now(),
        ]);
        $product = $this->availableProduct([
            'usdt_price_amount' => 3_000_000,
            'stock' => 1,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'automatic_binance_buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'binance_pay', ]);

        $order = Order::with('payments')->sole();
        $payment = $order->payments->sole();
        $this->assertTrue($payment->binance_auto_verification_enabled);
        $this->assertSame(3_000_000, $payment->amount);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Kirim tepat 3 USDT, termasuk semua angka desimal.')
            ->assertSee('Jangan membulatkan atau mengubah nominal.')
            ->assertSee('Order ID atau Transaction ID Binance Pay')
            ->assertDontSee('/payment '.$order->invoice_number);
    }

    public function test_new_website_binance_invoice_uses_order_id_even_when_default_is_amount_unique(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        config()->set('services.binance.pay_id', '987654321');
        config()->set('services.binance.api_key', 'read-only-key');
        config()->set('services.binance.api_secret', 'read-only-secret');
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'binance_pay_enabled' => true,
            'is_active' => true,
            'binance_verification_mode' => 'amount_unique',
        ]);
        $product = $this->availableProduct([
            'usdt_price_amount' => 3_000_000,
            'stock' => 2,
        ]);

        $response = $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'automatic_amount_buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'binance_pay', ]);

        $order = Order::with('payments')->sole();
        $payment = $order->payments->sole();
        $this->assertTrue($payment->binance_auto_verification_enabled);
        $this->assertSame('order_id', $payment->binance_verification_mode);
        $this->assertSame('amount_unique', ManualPaymentSetting::current()->binance_verification_mode);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Order ID atau Transaction ID Binance Pay')
            ->assertDontSee('kirim screenshot pembayaran ke bot Telegram')
            ->assertDontSee('/payment '.$order->invoice_number);

        $this->post(route('storefront.shop.checkout'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'another_binance_buyer',
            'checkout_attempt' => '73000000-0000-4000-8000-000000000002',
            'terms_accepted' => '1',
            'payment_method' => 'binance_pay',
        ])->assertRedirect();

        $this->assertSame([3_000_000, 3_000_000], Payment::query()->where('method', 'BINANCE_PAY_ID')->orderBy('amount')->pluck('amount')->all());
    }

    public function test_shop_checkout_rejects_unrecognized_payment_method_before_creating_rows(): void
    {
        $product = $this->availableProduct(['stock' => 1]);

        $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test',
            'payment_method' => 'manual;DROP TABLE payments', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ])->assertSessionHasErrors('payment_method');

        $this->assertNoLocalCheckoutRowsCreated('invalid payment method');
    }

    public function test_shop_checkout_rechecks_binance_availability_after_the_payment_option_was_rendered(): void
    {
        config()->set('services.binance.pay_id', '987654321');
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'binance_pay_enabled' => true,
            'is_active' => true,
        ]);
        $product = $this->availableProduct(['usdt_price_amount' => 2_000_000, 'stock' => 1]);

        $this->get(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertOk()
            ->assertSee('Buat invoice Binance Pay');
        config()->set('services.binance.api_secret', null);
        $this->get(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertOk()
            ->assertDontSee('Buat invoice Binance Pay');

        $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test',
            'payment_method' => 'binance_pay', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ])->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHas('storefront_checkout_error', 'Binance Pay belum tersedia untuk produk ini.');

        $this->assertNoLocalCheckoutRowsCreated('Binance Pay API credentials missing after render');
    }

    public function test_repeated_binance_checkout_from_the_same_session_reuses_the_existing_order(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        config()->set('services.binance.pay_id', '987654321');
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'binance_pay_enabled' => true,
            'is_active' => true,
        ]);
        $product = $this->availableProduct(['usdt_price_amount' => 2_000_000, 'stock' => 2]);
        $payload = ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'payment_method' => 'binance_pay', ];

        $first = $this->withSession(['storefront.checkout_client_key' => 'same-binance-browser-session'])
            ->post(route('storefront.shop.checkout'), $payload);
        $second = $this->withSession(['storefront.checkout_client_key' => 'same-binance-browser-session'])
            ->post(route('storefront.shop.checkout'), $payload);

        $first->assertRedirect();
        $second->assertRedirect($first->headers->get('Location'));
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $product->fresh()->reserved_stock);
        Queue::assertPushed(SendAdminOrderPendingNotification::class, 1);
    }

    public function test_cancelled_purchase_replay_returns_its_invoice_and_a_new_attempt_can_buy_again(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        $product = $this->availableProduct(['name' => 'Retryable Cancelled Checkout', 'price_amount' => 15000, 'stock' => 3]);
        $this->manualPaymentModeIsActive();
        $payload = ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ];
        $session = ['storefront.checkout_client_key' => 'cancel-retry-session'];

        $first = $this->withSession($session)->post(route('storefront.shop.checkout'), $payload);
        $old = Order::sole();
        $firstOrder = $old->id;
        $this->post(app(StorefrontInvoiceUrl::class)->cancel($old));
        $old->refresh();

        $second = $this->withSession($session)->post(route('storefront.shop.checkout'), $payload);
        $second->assertRedirect(app(StorefrontInvoiceUrl::class)->show($old));
        $this->assertSame(1, Order::count());
        $payload['checkout_attempt'] = '73000000-0000-4000-8000-000000000002';
        $third = $this->withSession($session)->post(route('storefront.shop.checkout'), $payload);
        $new = Order::whereKeyNot($old->id)->sole();

        $first->assertRedirect();
        $third->assertRedirect(app(StorefrontInvoiceUrl::class)->show($new));
        $this->assertSame(2, Order::count());
        $this->assertSame(OrderStatus::Cancelled, $old->fresh()->order_status);
        $this->assertSame(PaymentStatus::Failed, $old->fresh()->payment_status);
        $this->assertNull($old->fresh()->checkout_key);
        $this->assertSame(OrderStatus::PendingPayment, $new->order_status);
        $this->assertSame(PaymentStatus::Pending, $new->payment_status);
        $this->assertNotSame($firstOrder, $new->id);
    }

    public function test_repeated_web_checkout_from_the_same_session_reuses_the_existing_order(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        $product = $this->availableProduct([
            'name' => 'Idempotent Web Checkout',
            'price_amount' => 15000,
            'stock' => 2,
        ]);
        $this->manualPaymentModeIsActive();

        $payload = ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ];
        $first = $this->withSession(['storefront.checkout_client_key' => 'same-browser-session'])
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), $payload);
        $second = $this->withSession(['storefront.checkout_client_key' => 'same-browser-session'])
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), $payload);

        $first->assertRedirect();
        $second->assertRedirect($first->headers->get('Location'));
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $product->fresh()->reserved_stock);
        Queue::assertPushed(SendAdminOrderPendingNotification::class, 1);
    }

    public function test_repeated_web_checkout_reuses_a_completed_order_while_maintenance_is_active(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        $product = $this->availableProduct([
            'name' => 'Completed Idempotent Web Checkout',
            'price_amount' => 15000,
            'stock' => 2,
        ]);
        $this->manualPaymentModeIsActive();

        $payload = ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ];
        $session = ['storefront.checkout_client_key' => 'completed-browser-session'];
        $first = $this->withSession($session)
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), $payload);
        $order = Order::sole();
        $order->forceFill([
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
        ])->save();
        $order->payments()->sole()->update(['status' => PaymentStatus::Paid]);
        CheckoutMaintenanceSetting::query()->firstOrFail()->update([
            'is_active' => true,
            'version' => 1,
            'activated_at' => now(),
        ]);

        $second = $this->withSession($session)
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), $payload);

        $first->assertRedirect();
        $second->assertRedirect($first->headers->get('Location'));
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
        Queue::assertPushed(SendAdminOrderPendingNotification::class, 1);
    }

    public function test_direct_maintenance_recovery_restores_safe_fields_on_the_canonical_checkout_page(): void
    {
        Queue::fake();
        $this->manualPaymentModeIsActive();
        $product = $this->availableProduct([
            'name' => 'Direct Maintenance Recovery',
            'stock' => 2,
            'reserved_stock' => 0,
        ]);
        CheckoutMaintenanceSetting::query()->firstOrFail()->update([
            'is_active' => true,
            'version' => 1,
            'activated_at' => now(),
        ]);

        $response = $this->from(route('storefront.shop.checkout.product', ['product' => $product]))
            ->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
                'quantity' => 1,
                'buyer_name' => 'Recovered Maintenance Buyer',
                'email' => 'maintenance-recovery@example.test',
                'support_contact_channel' => 'telegram',
                'support_contact_value' => '@maintenance_recovery',
                'payment_method' => 'qris', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ])
            ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHas('storefront_checkout_error');

        $html = $this->get($response->headers->get('Location'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('value="Recovered Maintenance Buyer"', $html);
        $this->assertStringContainsString('value="maintenance-recovery@example.test"', $html);
        $this->assertStringContainsString('value="@maintenance_recovery"', $html);
        $this->assertStringContainsString('name="terms_accepted" type="checkbox" value="1" required checked', $html);
        $this->assertStringContainsString('id="checkout-submit-disabled-help"', $html);
    }

    public function test_fresh_web_checkout_succeeds_after_deactivation_with_revalidated_stock(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        $product = $this->availableProduct([
            'name' => 'Reopened Checkout Product',
            'price_amount' => 15000,
            'stock' => 0,
            'reserved_stock' => 0,
        ]);
        $this->manualPaymentModeIsActive();
        CheckoutMaintenanceSetting::query()->firstOrFail()->update([
            'is_active' => true,
            'version' => 1,
            'activated_at' => now(),
        ]);

        $blocked = $this->postStorefrontShopCheckout($product, 1, 'buyer_test');
        $blocked
            ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHas('storefront_checkout_error', 'Checkout sedang dalam maintenance. Kamu tetap bisa melihat produk, stok, dan mengelola keranjang, tetapi belum dapat membuat pesanan baru. Pesanan yang sudah dibuat tetap diproses. Silakan cek status kembali beberapa saat lagi.');
        $this->assertNoLocalCheckoutRowsCreated('active maintenance before reopening');

        $product->forceFill(['stock' => 1, 'reserved_stock' => 0])->save();
        CheckoutMaintenanceSetting::query()->firstOrFail()->update([
            'is_active' => false,
            'public_note' => null,
            'version' => 2,
            'activated_at' => null,
        ]);

        $reopened = $this->postStorefrontShopCheckout($product, 1, 'buyer_test');

        $reopened->assertRedirect();
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $product->fresh()->reserved_stock);
        Queue::assertPushed(SendAdminOrderPendingNotification::class, 1);
    }

    public function test_repeated_checkout_updates_optional_support_contact_without_creating_a_new_order(): void
    {
        Queue::fake([SendAdminOrderPendingNotification::class]);
        $product = $this->availableProduct([
            'name' => 'Support Contact Idempotent Checkout',
            'price_amount' => 15000,
            'stock' => 2,
        ]);
        $this->manualPaymentModeIsActive();

        $session = ['storefront.checkout_client_key' => 'same-browser-support-contact-session'];
        $basePayload = ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'buyer_test', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', ];
        $first = $this->withSession($session)
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), $basePayload + [
                'support_contact_channel' => 'telegram',
                'support_contact_value' => '@buyer_test',
            ]);
        $second = $this->withSession($session)
            ->from(route('storefront.home'))
            ->post(route('storefront.shop.checkout'), $basePayload + [
                'support_contact_channel' => 'whatsapp',
                'support_contact_value' => '+62 812-0000-0000',
            ]);

        $first->assertRedirect();
        $second->assertRedirect($first->headers->get('Location'));
        $order = Order::sole();
        $this->assertSame('whatsapp', $order->support_contact_channel);
        $this->assertSame('+6281200000000', $order->support_contact_value);
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $product->fresh()->reserved_stock);
        Queue::assertPushed(SendAdminOrderPendingNotification::class, 1);
    }

    public function test_shop_checkout_accepts_non_telegram_buyer_name(): void
    {
        $product = $this->availableProduct([
            'name' => 'Claude Team Web',
            'price_amount' => 20000,
            'stock' => 2,
        ]);

        [$response, $order] = $this->successfulNativeQrisCheckout(
            product: $product,
            quantity: 1,
            buyerName: 'Budi Store',
        );

        $this->assertRedirectsToSignedOrderShow($response->headers->get('Location'), $order);
        $this->assertDatabaseHas('customers', [
            'id' => $order->customer_id,
            'telegram_id' => null,
            'username' => null,
            'first_name' => 'Budi Store',
        ]);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
    }

    public function test_guest_checkout_does_not_require_support_contact(): void
    {
        $product = $this->availableProduct([
            'name' => 'Guest Checkout No Contact',
            'price_amount' => 20000,
            'stock' => 2,
        ]);

        [$response, $order] = $this->successfulNativeQrisCheckout(
            product: $product,
            quantity: 1,
            buyerName: 'Guest Buyer',
        );

        $this->assertRedirectsToSignedOrderShow($response->headers->get('Location'), $order);
        $this->assertDatabaseHas('customers', [
            'id' => $order->customer_id,
            'telegram_id' => null,
            'first_name' => 'Guest Buyer',
            'username' => null,
            'email' => null,
        ]);
        $this->assertNull($order->support_contact_channel);
        $this->assertNull($order->support_contact_value);
    }

    public function test_guest_checkout_stores_optional_support_contact_without_making_it_order_ownership(): void
    {
        $product = $this->availableProduct([
            'name' => 'Guest Checkout With Contact',
            'price_amount' => 20000,
            'stock' => 2,
        ]);

        [$response, $order] = $this->successfulNativeQrisCheckout(
            product: $product,
            quantity: 1,
            buyerName: 'Guest Buyer',
            supportContactChannel: 'telegram',
            supportContactValue: ' @support_buyer ',
        );

        $this->assertRedirectsToSignedOrderShow($response->headers->get('Location'), $order);
        $order->refresh();
        $this->assertSame('telegram', $order->support_contact_channel);
        $this->assertSame('@support_buyer', $order->support_contact_value);
        $rawContact = DB::table('orders')->where('id', $order->id)->value('support_contact_value');
        $this->assertIsString($rawContact);
        $this->assertNotSame('@support_buyer', $rawContact);
        $this->assertStringNotContainsString('@support_buyer', $rawContact);
        $this->assertDatabaseHas('customers', [
            'id' => $order->customer_id,
            'telegram_id' => null,
            'first_name' => 'Guest Buyer',
            'username' => null,
            'email' => null,
        ]);
    }

    public function test_checkout_rejects_unapproved_support_contact_channel_before_creating_rows(): void
    {
        $product = $this->availableProduct(['stock' => 1]);

        $this->post(route('storefront.shop.checkout'), ['product_id' => $product->id,
            'quantity' => 1,
            'buyer_name' => 'Guest Buyer', 'checkout_attempt' => '73000000-0000-4000-8000-000000000001', 'terms_accepted' => '1', 'support_contact_channel' => 'instagram',
            'support_contact_value' => '@buyer', ])->assertSessionHasErrors('support_contact_channel');

        $this->assertNoLocalCheckoutRowsCreated('invalid support contact channel');
    }

    public function test_shop_checkout_signed_invoice_survives_proxy_scheme_or_host_mismatch(): void
    {
        $product = $this->availableProduct([
            'name' => 'Proxy Signed QRIS',
            'price_amount' => 30000,
            'stock' => 1,
        ]);

        [$response] = $this->successfulNativeQrisCheckout(
            product: $product,
            quantity: 1,
            buyerName: 'proxy_buyer',
        );

        $location = $response->headers->get('Location');
        $this->assertIsString($location);

        $path = parse_url($location, PHP_URL_PATH);
        $query = parse_url($location, PHP_URL_QUERY);
        $this->assertIsString($path);
        $this->assertIsString($query);

        $this->get('http://proxy-observed.example.test'.$path.'?'.$query)
            ->assertOk()
            ->assertSee('Proxy Signed QRIS');
    }

    public function test_shop_order_page_accepts_legacy_absolute_signed_invoice_links_after_relative_signature_migration(): void
    {
        $product = $this->availableProduct([
            'name' => 'Legacy Absolute QRIS',
            'price_amount' => 30000,
            'stock' => 1,
        ]);

        [, $order] = $this->successfulNativeQrisCheckout(
            product: $product,
            quantity: 1,
            buyerName: 'legacy_buyer',
        );

        $legacyUrl = URL::signedRoute('storefront.shop.orders.show', $order);
        $path = parse_url($legacyUrl, PHP_URL_PATH);
        $query = parse_url($legacyUrl, PHP_URL_QUERY);
        $this->assertIsString($path);
        $this->assertIsString($query);
        $this->assertFalse(URL::hasValidSignature(Request::create('https://proxy-observed.example.test'.$path.'?'.$query, 'GET'), false));

        $this->get('https://proxy-observed.example.test'.$path.'?'.$query)
            ->assertOk()
            ->assertSee('Legacy Absolute QRIS');
    }

    public function test_shop_checkout_fails_closed_when_native_qris_is_not_enabled(): void
    {
        $product = $this->availableProduct([
            'name' => 'No Native QRIS',
            'stock' => 3,
        ]);
        Http::fake();

        $response = $this->postStorefrontShopCheckout($product, 1, 'buyer_test');

        $response
            ->assertRedirect(route('storefront.shop.checkout.product', ['product' => $product]))
            ->assertSessionHas('storefront_checkout_error', 'QRIS otomatis belum aktif. Hubungi admin atau coba lagi nanti.')
            ->assertInvalid(['product_id' => 'QRIS otomatis belum aktif. Hubungi admin atau coba lagi nanti.']);
        $this->assertNoLocalCheckoutRowsCreated('disabled native QRIS');
        $this->assertSame(0, $product->fresh()->reserved_stock);
        Http::assertNothingSent();
    }

    public function test_paid_shop_order_reveals_allocated_account_on_signed_order_page(): void
    {
        Queue::fake();
        $product = $this->availableProductWithCredentials(
            secrets: ['account@example.test|Allocated-account-password'],
            attributes: [
                'name' => 'Allocated Account Product',
                'delivery_note' => 'Ganti password dan MFA setelah login pertama.',
                'usage_guide_title' => 'Panduan penggunaan provider lama',
                'usage_guide_url' => '/provider-lama/cara-pakai',
                'price_amount' => 42000,
                'stock' => 1,
            ],
        );
        [$response, $order, $payment] = $this->successfulNativeQrisCheckout(
            product: $product,
            quantity: 1,
            buyerName: 'paid_buyer',
        );
        $this->assertRedirectsToSignedOrderShow($response->headers->get('Location'), $order);
        $invoiceUrl = URL::signedRoute('storefront.shop.orders.show', $order, null, false);
        $this->get($invoiceUrl)
            ->assertOk()
            ->assertViewHas('isPaid', false)
            ->assertViewHas('accountGroups', [])
            ->assertDontSee('account@example.test', false)
            ->assertDontSee('Allocated-account-password', false)
            ->assertDontSee(base64_encode('account@example.test'), false)
            ->assertDontSee(base64_encode('Allocated-account-password'), false);

        $product->update([
            'delivery_note' => 'Catatan baru yang tidak boleh diterima pembeli lama.',
            'usage_guide_title' => 'Panduan provider baru',
            'usage_guide_url' => '/provider-baru/cara-pakai',
        ]);

        app(OrderStateMachine::class)->markPaymentPaid($payment);

        $paidInvoice = $this->get($invoiceUrl)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertViewHas('isPaid', true)
            ->assertViewHas('canRevealCredentials', true)
            ->assertSeeText('account@example.test')
            ->assertSeeText('Allocated-account-password')
            ->assertDontSee('account@example.test|Allocated-account-password', false)
            ->assertSee('Ganti password dan MFA setelah login pertama.')
            ->assertDontSee('Catatan baru yang tidak boleh diterima pembeli lama.')
            ->assertSee('Panduan penggunaan provider lama')
            ->assertSee(url('/provider-lama/cara-pakai'), false)
            ->assertDontSee('Panduan provider baru')
            ->assertDontSee('/provider-baru/cara-pakai', false);
        $groups = $paidInvoice->viewData('accountGroups');
        $this->assertCount(1, $groups);
        $this->assertSame('Allocated Account Product', $groups[0]['product_name']);
        $this->assertCount(1, $groups[0]['secrets']);
        $this->assertSame('account@example.test', $groups[0]['secrets'][0]['parts']['email']);
        $this->assertSame('Allocated-account-password', $groups[0]['secrets'][0]['parts']['password']);
        $orderItem = $order->orderItems()->sole();
        $this->assertSame('Ganti password dan MFA setelah login pertama.', $orderItem->delivery_note);
        $this->assertTrue($orderItem->delivery_note_snapshotted);
        $this->assertSame('Panduan penggunaan provider lama', $orderItem->usage_guide_title);
        $this->assertSame('/provider-lama/cara-pakai', $orderItem->usage_guide_url);
        $this->assertTrue($orderItem->usage_guide_snapshotted);
        $this->assertSame('account@example.test|Allocated-account-password', $orderItem->stockItems()->sole()->secret);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);

        $this->app['session']->flush();
        $this->actingAs(Customer::factory()->create(), 'customer');
        $this->get($invoiceUrl)
            ->assertOk()
            ->assertViewHas('canRevealCredentials', false)
            ->assertDontSee('account@example.test', false)
            ->assertDontSee('Allocated-account-password', false)
            ->assertDontSee(base64_encode('account@example.test'), false)
            ->assertDontSee(base64_encode('Allocated-account-password'), false)
            ->assertDontSee(url('/provider-lama/cara-pakai'), false);
    }

    private function assertRouteContract(string $name, string $method, string $uri): \Illuminate\Routing\Route
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route, "Route [{$name}] is not registered.");
        $this->assertSame($uri, $route->uri(), "Route [{$name}] changed URI.");
        $this->assertContains($method, $route->methods(), "Route [{$name}] does not support {$method}.");

        return $route;
    }
}
