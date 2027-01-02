<?php

namespace Tests\Feature;

use App\Enums\CredentialFormat;
use App\Enums\OrderDeliveryFormat;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Enums\UserRole;
use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidCheckout;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\SupplierFulfillment;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\Admin\AdminProductWorkspaceData;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\CartService;
use App\Services\Catalog\CatalogBrowse;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\Credentials\CredentialDeliveryEligibility;
use App\Services\Credentials\CredentialDeliveryPresentation;
use App\Services\CustomerApi\CustomerApiCatalog;
use App\Services\CustomerApi\CustomerApiCredentials;
use App\Services\CustomerApi\CustomerApiFailure;
use App\Services\CustomerApi\CustomerApiOrderCheckout;
use App\Services\CustomerApi\CustomerApiOrderRequest;
use App\Services\CustomerApi\CustomerApiOrders;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\Telegram\AdminOrderNotificationDeliveryPipeline;
use App\Services\Telegram\ReceiptDeliveryPipeline;
use App\Services\Telegram\SalesProofEligibility;
use App\Services\Telegram\SalesProofPostFormatter;
use App\Services\Telegram\TelegramAdminPaidOrderNotifier;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use App\Services\UsdtBalance\VerifiedUsdtFunding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\LinkPackageInvoice;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class LocalCredentialFulfillmentReviewTest extends NonTransactionalDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'app.url' => 'https://shop.example.com',
            'services.telegram.token' => 'fixture-token',
            'services.telegram.admin_telegram_chat_id' => '999123',
        ]);
    }

    public static function channels(): array
    {
        return [['api', 'IDR'], ['bot', 'IDR'], ['api', 'USDT'], ['bot', 'USDT']];
    }

    public static function packageQuantities(): array
    {
        return [[1, false], [2, true]];
    }

    #[DataProvider('packageQuantities')]
    public function test_owner_previews_and_confirms_each_link_unit_once(int $quantity, bool $mixed): void
    {
        $order = LinkPackageInvoice::make($quantity, $mixed);
        $item = $order->orderItems->first(fn (OrderItem $item) => $item->isLinkPackage());
        $review = $order->manualFulfillmentReviews()->sole();
        $route = route('admin.manual-fulfillment-reviews.link-packages', $review);
        $items = LinkPackageInvoice::inputs($order);
        if ($quantity === 2) {
            $items[$item->id]['units'][2]['paste'] = "TV:\r\n".LinkPackageInvoice::ORIGIN."/tv/fixture-link-2\r\nHP\r\n".LinkPackageInvoice::ORIGIN.'/hp/fixture-link-2';
        }
        $presentation = app(CredentialDeliveryPresentation::class);
        $this->assertSame(OrderStatus::Processing, $order->order_status);
        $this->assertSame(PaymentStatus::Paid, $review->payment->status);
        $this->assertSame([], $presentation->linkPackagesForCustomer($order->customer, $order));
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->postJson($route, ['operation' => 'preview', 'items' => $items])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $page = $this->get(route('admin.manual-fulfillment-reviews.show', $review))->assertOk();
        $this->assertSame($quantity, substr_count($page->getContent(), '][paste]"'));
        $page->assertDontSee('fixture-link');

        if ($quantity === 2) {
            $invalid = $items;
            $invalid[$item->id]['units'][2]['paste'] = 'HP: https://unapproved.example.test/fixture-link';
            $invalidPreview = $this->postJson($route, ['operation' => 'preview', 'items' => $invalid])
                ->assertUnprocessable()
                ->assertJsonValidationErrors("items.$item->id.units.2")->assertDontSee('fixture-link');
            $this->assertSame(['HP', 'TV'], $invalidPreview->json('units')["items.$item->id.units.1"]);
            unset($invalid[$item->id]['units'][2]);
            $this->postJson($route, ['operation' => 'preview', 'items' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors("items.$item->id.units.2");
            $invalid[$item->id]['units'][2] = $items[$item->id]['units'][1];
            $this->postJson($route, ['operation' => 'preview', 'items' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors("items.$item->id.units.2");
            $invalid[$item->id]['units'][2]['paste'] = '1. Mobile (HP/Tablet): '
                .LinkPackageInvoice::ORIGIN.'/activate?session_token=fixture-secret';
            $sessionPreview = $this->postJson($route, ['operation' => 'preview', 'items' => $invalid])
                ->assertUnprocessable()
                ->assertJsonValidationErrors("items.$item->id.units.2")
                ->assertDontSee('fixture-secret');
            $this->assertSame(['Baris 1: Tautan pengalihan atau parameter sesi tidak didukung.'], $sessionPreview->json('errors')["items.$item->id.units.2"]);
            $this->assertDatabaseCount('product_stock_items', 0);
        }
        $preview = $this->postJson($route, ['operation' => 'preview', 'items' => $items])
            ->assertOk()->assertDontSee('fixture-link');
        $this->assertStringContainsString('no-store', $preview->headers->get('Cache-Control'));
        $this->assertSame(['HP', 'TV'], $preview->json('units')["items.$item->id.units.1"]);
        $this->assertDatabaseCount('product_stock_items', 0);
        $this->assertSame([], $presentation->linkPackagesForCustomer($order->customer, $order));

        // Editing the Product after checkout does not alter the invoice.
        $item->product->forceFill(['delivery_format' => OrderDeliveryFormat::Account->value, 'link_package_origins' => null])->save();
        $confirmation = ['operation' => 'confirm', 'items' => $items, 'confirmation' => $preview->json('confirmation')];
        if ($quantity === 2) {
            $changed = $confirmation;
            $changed['items'][$item->id]['units'][2]['paste'] = 'TV: https://unapproved.example.test/fixture-link';
            $this->postJson($route, $changed)->assertConflict();
            $this->assertDatabaseCount('product_stock_items', 0);
        }
        $this->postJson($route, $confirmation)->assertOk()->assertDontSee('fixture-link');
        $this->postJson($route, $confirmation)->assertConflict();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $review->payment->fresh()->status);
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $review->fresh()->state);
        $this->assertSame($quantity + (int) $mixed, ProductStockItem::query()->count());
        $this->assertSame($quantity, $item->stockItems()->where('credential_format', CredentialFormat::LinkPackage)->where('is_order_only', true)->count());
        $this->assertStringNotContainsString('fixture-link', $item->stockItems()->first()->getRawOriginal('credential_payload'));
        $this->assertSame([], $presentation->linkPackagesForCustomer(Customer::factory()->create(), $order));
        $units = $presentation->linkPackagesForCustomer($order->customer, $order);
        $this->assertCount($quantity, $units);
        $this->assertSame([
            ['device' => 'mobile', 'label' => 'HP', 'url' => LinkPackageInvoice::ORIGIN.'/hp/fixture-link-1'],
            ['device' => 'tv', 'label' => 'TV', 'url' => LinkPackageInvoice::ORIGIN.'/tv/fixture-link-1'],
        ], $units[0]->toArray()['links']);
        $this->assertSame('Buka di aplikasi.', $units[0]->package->note);
        $this->assertSame((int) $mixed, $presentation->forCustomer($order->customer, $order->fresh())->accountCount());
        $proof = app(SalesProofPostFormatter::class)->formatLegacy($order->fresh());
        $this->assertStringContainsString('Quantity:', $proof);
        $this->assertStringNotContainsString('fixture-link', $proof);
        $effects = TelegramOutboundEffect::query()->where('source_id', $order->id)->get();
        $receipt = $effects->where('effect_group_key', TelegramOutboundEffectService::manualReceiptGroupKey($order->id));
        $this->assertCount($quantity + (int) $mixed, $receipt);
        $this->assertSame([$quantity + (int) $mixed], $receipt->pluck('outcome_metadata.receipt_chunk_count')->unique()->values()->all());
        foreach ([$effects, AuditLog::all(), session()->all()] as $output) {
            $this->assertStringNotContainsString('fixture-link', json_encode($output));
        }
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 749]])]);
        app(TelegramAdminPaidOrderNotifier::class)->sendEffect($order->fresh(), '999123', reviewNotice: true);
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('fixture-link', json_encode(Http::recorded()->sole()[0]->data()));
    }

    public function test_confirmation_is_bound_to_owner_invoice_payload_and_current_paid_review(): void
    {
        $order = LinkPackageInvoice::make();
        $review = $order->manualFulfillmentReviews()->sole();
        $other = LinkPackageInvoice::make()->manualFulfillmentReviews()->sole();
        $items = LinkPackageInvoice::inputs($order);
        $route = route('admin.manual-fulfillment-reviews.link-packages', $review);
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $this->actingAs($owner);
        $preview = fn () => $this->postJson($route, ['operation' => 'preview', 'items' => $items])->assertOk()->json('confirmation');
        $confirm = ['operation' => 'confirm', 'items' => $items, 'confirmation' => $preview()];
        $this->postJson(route('admin.manual-fulfillment-reviews.link-packages', $other), $confirm)->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))->postJson($route, $confirm)->assertConflict();
        $this->actingAs($owner);
        $changed = $confirm;
        $changed['items'][array_key_first($items)]['units'][1]['note'] = 'Instruksi baru.';
        $this->postJson($route, $changed)->assertConflict();
        $review->update(['provider_reference' => 'changed-reference']);
        $this->postJson($route, $confirm)->assertConflict();
        $confirm['confirmation'] = $preview();
        $item = $order->orderItems()->sole();
        $item->update(['link_package_origins' => ['https://other.example.test']]);
        $this->postJson($route, $confirm)->assertConflict();
        $item->update(['link_package_origins' => [LinkPackageInvoice::ORIGIN]]);
        $confirm['confirmation'] = $preview();
        $review->payment->update(['status' => PaymentStatus::Pending]);
        $this->postJson($route, $confirm)->assertConflict();
        $review->payment->update(['status' => PaymentStatus::Paid]);
        $confirm['confirmation'] = $preview();
        app(ManualFulfillmentResolutionService::class)->resolve($review, $owner, 'refund', 'Fixture refund', 'refund-ref', 'success');
        $this->postJson($route, $confirm)->assertConflict();
        $this->assertSame(PaymentStatus::Refunded, $order->fresh()->payment_status);
        $this->assertDatabaseCount('product_stock_items', 0);
        $this->assertStringNotContainsString('fixture-link', json_encode(session()->all()));
    }

    public function test_link_package_confirmation_rolls_back_units_and_receipt_obligations_on_late_write_failure(): void
    {
        $order = LinkPackageInvoice::make(2, mixed: true);
        $review = $order->manualFulfillmentReviews()->sole();
        $route = route('admin.manual-fulfillment-reviews.link-packages', $review);
        $items = LinkPackageInvoice::inputs($order);
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $preview = $this->postJson($route, ['operation' => 'preview', 'items' => $items])->assertOk();
        $confirmation = ['operation' => 'confirm', 'items' => $items, 'confirmation' => $preview->json('confirmation')];
        $receipts = TelegramOutboundEffect::query()->where('effect_group_key', TelegramOutboundEffectService::manualReceiptGroupKey($order->id));

        $failAuditWrite = true;
        AuditLog::creating(static function (AuditLog $audit) use (&$failAuditWrite): void {
            if ($failAuditWrite && $audit->action === 'manual_fulfillment_review.local_credentials_provided') {
                $failAuditWrite = false;
                throw new RuntimeException('Fixture write failure');
            }
        });

        $this->postJson($route, $confirmation)->assertServerError()->assertDontSee('fixture-link')->assertDontSee('Fixture write failure');
        $this->assertDatabaseCount('product_stock_items', 0);
        $this->assertSame(0, $receipts->count());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $review->payment->fresh()->status);
        $this->assertSame(ManualFulfillmentReview::STATE_PENDING, $review->fresh()->state);

        $this->postJson($route, $confirmation)->assertOk();
        $this->assertDatabaseCount('product_stock_items', 3);
        $this->assertSame(3, $receipts->count());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
    }

    public function test_owner_can_fulfill_link_package_from_full_supplier_credential_dump(): void
    {
        $order = LinkPackageInvoice::make();
        $item = $order->orderItems()->sole();
        $item->update(['link_package_origins' => ['https://www.netflix.com']]);
        $review = $order->manualFulfillmentReviews()->sole();
        $route = route('admin.manual-fulfillment-reviews.link-packages', $review);
        $token = 'Bgi%2FxOvcAxLCAUKcZTuANVjPr7UxQUr7fixture';
        $mobile = 'https://www.netflix.com/unsupported?nftoken='.$token;
        $desktop = 'https://www.netflix.com/browse?nftoken='.$token;
        $tv = 'https://www.netflix.com/tv2?nftoken='.$token;

        $paste = "=================================================\n"
            ." KREDENSIAL PEMBELIAN RESMI\n"
            ."=================================================\n"
            ."Order Ref    : RNT-FIXTURE123456\n"
            ."Paket        : PREMIUM\n"
            ."Region       : RW [RW]\n"
            ."Tanggal      : 30/12/2026, 09.35.30 WIB\n\n"
            ."- Name: ,…\n"
            ."- Email: fixture-buyer@example.test\n"
            ."- Phone: 01234-567890\n"
            ."- Card: **** 0000\n\n"
            ."3 TAUTAN LOGIN INSTAN (1-KLIK LANGSUNG NONTON):\n"
            ."1. Mobile (HP/Tablet): $mobile\n"
            ."2. Desktop (PC/Laptop): $desktop\n"
            ."3. Smart TV (Pairing): $tv\n\n"
            ."FORMAT COOKIE NETSCAPE (SIAP IMPOR KE COOKIE-EDITOR):\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-cookie-secret\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tSecureNetflixId\tv%3D3%26mac%3Dfixture-secure-secret\n";

        $items = [
            $item->id => [
                'units' => [
                    1 => ['paste' => $paste, 'note' => ''],
                ],
            ],
        ];

        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $preview = $this->postJson($route, ['operation' => 'preview', 'items' => $items])
            ->assertOk()
            ->assertDontSee('fixture-buyer@example.test')
            ->assertDontSee('fixture-cookie-secret')
            ->assertDontSee($token);
        $this->assertSame(['HP', 'PC / Laptop', 'Pairing TV', 'Cookie Netscape'], $preview->json('units')["items.$item->id.units.1"]);

        $this->postJson($route, [
            'operation' => 'confirm',
            'items' => $items,
            'confirmation' => $preview->json('confirmation'),
        ])->assertOk();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $review->fresh()->state);
        $units = app(CredentialDeliveryPresentation::class)->linkPackagesForCustomer($order->customer, $order);
        $this->assertCount(1, $units);
        $this->assertSame(['mobile' => $mobile, 'desktop' => $desktop, 'tv' => $tv], $units[0]->package->links);
        $this->assertTrue($units[0]->package->tvPairing);
        $this->assertSame(
            ".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-cookie-secret\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tSecureNetflixId\tv%3D3%26mac%3Dfixture-secure-secret",
            $units[0]->package->cookies,
        );
        $stored = json_encode($item->stockItems()->sole()->credential_payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('fixture-buyer@example.test', $stored);
        $this->assertStringNotContainsString('fixture-cookie-secret', $item->stockItems()->sole()->getRawOriginal('credential_payload'));
    }

    public function test_admin_can_configure_package_but_existing_selections_and_direct_sku_cannot_be_sold(): void
    {
        [$oldOrder, , $principal, $product] = $this->purchase('api', manualStock: true);
        $carts = app(CartService::class);
        $cart = $carts->activeCartFor(Customer::factory()->create());
        $carts->addItem($cart, $product, 1);
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $settings = [
            'workspace_section' => 'detail',
            'workspace_version' => app(AdminProductWorkspaceData::class)->version($product->fresh(), 'detail'),
            'delivery_format' => OrderDeliveryFormat::LinkPackage->value,
            'link_package_origins_input' => LinkPackageInvoice::ORIGIN,
        ];
        $url = route('admin.products.update', $product);
        $this->patchJson($url, array_replace($settings, ['link_package_origins_input' => LinkPackageInvoice::ORIGIN.'/invite']))
            ->assertUnprocessable()->assertJsonValidationErrors('link_package_origins_input');
        $this->patchJson($url, $settings)->assertOk()->assertJsonPath('workspace.product.delivery_format', 'link_package');
        $this->assertSame([LinkPackageInvoice::ORIGIN], $product->fresh()->link_package_origins);
        $this->assertFalse($oldOrder->orderItems()->sole()->isLinkPackage());
        $this->get(route('storefront.products.show', $product))->assertNotFound();
        $this->assertFalse(Product::query()->publicVisible()->whereKey($product->id)->exists());
        $this->assertSame([], app(CatalogBrowse::class)->allPublicEntries());
        $this->assertSame([], app(CustomerApiCatalog::class)->page($principal, ['after' => 0, 'limit' => 10, 'quantity' => 1])['data']);
        $request = Request::create('/api/v1/orders', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'blocked-link-fixture', 'HTTP_X_DELIVERY_CAPABILITIES' => 'link_package',
        ], json_encode(['product_id' => (string) $product->id, 'quantity' => 1, 'preference' => 'idr_only', 'expected_totals' => ['IDR' => '5000']]));
        try {
            app(CustomerApiOrderCheckout::class)->place($principal, CustomerApiOrderRequest::fromRequest($request));
            $this->fail('Reseller checkout accepted the closed SKU.');
        } catch (CustomerApiFailure $failure) {
            $this->assertSame('not_found', $failure->machineCode);
        }
        $this->expectException(InvalidCheckout::class);
        app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
    }

    public function test_admin_creation_keeps_a_link_package_unlisted_with_numeric_stock(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $this->post(route('admin.products.store'), [
            'name' => 'Paket Link fixture',
            'description' => 'Voucher yang dapat dialihkan.',
            'price_amount' => 5000,
            'manual_stock' => true,
            'manual_stock_quantity' => 2,
            'delivery_format' => OrderDeliveryFormat::LinkPackage->value,
            'link_package_origins_input' => LinkPackageInvoice::ORIGIN,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $this->assertTrue($product->isLinkPackage());
        $this->assertFalse($product->is_active);
        $this->assertSame(2, $product->stock);
        $this->assertSame([LinkPackageInvoice::ORIGIN], $product->link_package_origins);
    }

    public function test_finite_manual_stock_uses_ordinary_reseller_catalog_and_delivery(): void
    {
        [$order, $replay, $principal, $product] = $this->purchase('api', manualStock: true);
        $this->assertSame($order->id, $replay()->id);
        $this->assertSame(2, $product->fresh()->stock);
        $this->assertSame(0, $product->fresh()->reserved_stock);
        $catalog = app(CustomerApiCatalog::class)->detail($principal, $product->id, 3, null)['data'];
        $this->assertSame(['available' => 2, 'is_available' => true, 'quantity_available' => false], $catalog['stock']);
        $this->assertArrayNotHasKey('manual_support', $catalog);
        $orders = app(CustomerApiOrders::class);
        $this->assertArrayNotHasKey('manual_support', $orders->detail($principal, $order->id)['data']);
        $this->assertSame('not_ready', $orders->delivery($principal, $order->id)['data']['state']);
        $this->assertFalse(SupplierFulfillment::where('order_id', $order->id)->exists());
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_STOCK, $review->reason);

        $item = $order->orderItems()->sole();
        app(ManualFulfillmentResolutionService::class)->provideLocalCredentials(
            $review, User::factory()->create(['role' => UserRole::Owner]), [$item->id => ['manual-account-fixture']],
        );

        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertTrue($item->stockItems()->sole()->is_order_only);
        $this->assertCount(1, $orders->delivery($principal, $order->id)['data']['units']);
        $this->assertSame(2, $product->fresh()->availableStock());
    }

    public function test_refunding_paid_manual_stock_credits_balance_once_without_reopening_delivery(): void
    {
        [$order, , $principal, $product] = $this->purchase('api', manualStock: true);
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $service = app(ManualFulfillmentResolutionService::class);

        $service->resolve($review, $owner, 'refund', 'Supplier no longer has this item');
        $service->resolve($review, $owner, 'refund', 'Retry');

        $this->assertSame(ManualFulfillmentReview::STATE_REFUNDED, $review->fresh()->state);
        $this->assertSame(PaymentStatus::Refunded, $order->fresh()->payment_status);
        $this->assertSame(20_000, app(StoreBalanceLedger::class)->snapshot($order->customer)->balance());
        $this->assertSame(2, $product->fresh()->availableStock());
        $this->assertFalse($order->orderItems()->sole()->stockItems()->exists());
        $this->assertSame([], app(CustomerApiOrders::class)->delivery($principal, $order->id)['data']['units']);
    }

    public function test_finite_manual_stock_reserves_releases_and_rechecks_late_payments(): void
    {
        $product = Product::factory()->create(['stock' => 3, 'reserved_stock' => 0, 'manual_stock' => true,
            'supplier_available_stock' => 10, 'supplier_available_until' => now()->addHour()]);
        $customer = Customer::factory()->create();
        $carts = app(CartService::class);
        $cart = $carts->activeCartFor($customer);
        $carts->addItem($cart, $product, 3);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        $this->assertSame(3, $product->fresh()->reserved_stock);
        $this->assertSame(0, $product->fresh()->availableStock());
        $this->assertFalse(Product::availableForPurchase()->whereKey($product->id)->exists());
        $this->assertFalse(ManualFulfillmentReview::where('order_id', $order->id)->exists());
        $otherCart = $carts->activeCartFor(Customer::factory()->create());
        try {
            $carts->addItem($otherCart, $product->fresh(), 1);
            $this->fail('A second buyer must not be able to buy reserved manual stock.');
        } catch (InsufficientStock) {
            $this->assertSame(3, $product->fresh()->reserved_stock);
        }

        $lifecycle = app(OrderLifecycle::class);
        $lifecycle->applyPendingCancellation($order);
        $this->assertSame(3, $product->fresh()->availableStock());
        $lifecycle->applyPaymentPaid($order->payments()->sole());
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $this->assertSame(ManualFulfillmentReview::REASON_LATE_PAYMENT, $review->reason);
        $this->assertSame(3, $product->fresh()->availableStock());

        $service = app(ManualFulfillmentResolutionService::class);
        $review = $service->resolve($review, User::factory()->create(['role' => UserRole::Owner]), 'fulfill', 'Approve late payment');
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_STOCK, $review->reason);
        $this->assertSame(0, $product->fresh()->availableStock());
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
    }

    public function test_expired_manual_stock_cannot_be_sold_to_a_late_payment_if_reserved_again(): void
    {
        $product = Product::factory()->create(['manual_stock' => true, 'stock' => 1, 'reserved_stock' => 0]);
        $carts = app(CartService::class);
        $place = function () use ($carts, $product): Order {
            $cart = $carts->activeCartFor(Customer::factory()->create());
            $carts->addItem($cart, $product->fresh(), 1);

            return app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        };
        $expired = $place();
        $this->travel(1)->hours();
        $lifecycle = app(OrderLifecycle::class);
        $this->assertTrue($lifecycle->applyPendingExpiry($expired)->newlyApplied);
        $this->assertFalse($lifecycle->applyPendingExpiry($expired->fresh())->newlyApplied);
        $this->assertSame(1, $product->fresh()->availableStock());
        $place();
        $lifecycle->applyPaymentPaid($expired->payments()->sole());
        $review = ManualFulfillmentReview::where('order_id', $expired->id)->sole();

        try {
            app(ManualFulfillmentResolutionService::class)->resolve(
                $review, User::factory()->create(['role' => UserRole::Owner]), 'fulfill', 'Approve late payment',
            );
            $this->fail('Approval must not consume another buyer’s reservation.');
        } catch (InsufficientStock) {
            $this->assertSame(1, $product->fresh()->stock);
            $this->assertSame(1, $product->fresh()->reserved_stock);
            $this->assertSame(ManualFulfillmentReview::REASON_LATE_PAYMENT, $review->fresh()->reason);
            $this->assertSame(OrderStatus::Expired, $expired->fresh()->order_status);
        }
    }

    public function test_finite_manual_stock_holds_ready_cart_items_until_all_credentials_are_saved(): void
    {
        $customer = Customer::factory()->create();
        $ready = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0]);
        ProductStockItem::create(['product_id' => $ready->id, 'secret' => 'ready-fixture']);
        $manual = Product::factory()->create(['manual_stock' => true, 'stock' => 2, 'reserved_stock' => 0]);
        $carts = app(CartService::class);
        $cart = $carts->activeCartFor($customer);
        $carts->addItem($cart, $ready, 1);
        $carts->addItem($cart, $manual, 2);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        $result = app(OrderLifecycle::class)->applyManualCompletion($order);
        $this->assertFalse($result->receiptEligible);
        $this->assertFalse($result->salesProofEligible);
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $item = $order->orderItems()->where('product_id', $manual->id)->sole();
        $outbound = app(TelegramOutboundEffectService::class);
        $eligibility = app(CredentialDeliveryEligibility::class);
        $this->assertNull($outbound->recordReceipt($order->fresh()));
        $this->assertSame('fulfillment_processing', $eligibility->rejectionReason($order->fresh()));
        $this->assertSame('Order fulfillment is processing.', app(SalesProofEligibility::class)->rejectionReason($order->fresh()));

        $route = route('admin.manual-fulfillment-reviews.credentials', $review);
        $this->actingAs($owner)->post($route, ['items' => [$item->id => [
            'format' => 'legacy', 'credentials' => 'only-one-fixture',
        ]]])->assertSessionHasErrors('credentials');
        $this->assertFalse($item->stockItems()->exists());
        $this->assertSame(ManualFulfillmentReview::STATE_PENDING, $review->fresh()->state);

        $this->post($route, ['items' => [$item->id => [
            'format' => 'legacy', 'credentials' => "first-fixture\nsecond-fixture",
        ]]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(2, $item->stockItems()->where('is_order_only', true)->count());
        $this->assertTrue($eligibility->allows($order->fresh()));
        $this->assertNull(app(SalesProofEligibility::class)->rejectionReason($order->fresh()));
        $receipt = $outbound->recordReceipt($order->fresh());
        $this->assertNotNull($receipt);
        $this->assertSame(3, $receipt->outcome_metadata['account_count']);
        $this->assertTrue(TelegramOutboundEffect::where('effect_group_key', $receipt->effect_group_key)
            ->get()->contains(fn (TelegramOutboundEffect $effect): bool => $effect->outcome_metadata['contains_credentials'] ?? false));
    }

    public function test_rejected_manual_stock_review_does_not_release_other_items(): void
    {
        $customer = Customer::factory()->create();
        $ready = Product::factory()->create(['stock' => 1, 'reserved_stock' => 0]);
        ProductStockItem::create(['product_id' => $ready->id, 'secret' => 'ready-fixture']);
        $manual = Product::factory()->create(['manual_stock' => true, 'stock' => 1, 'reserved_stock' => 0]);
        $carts = app(CartService::class);
        $cart = $carts->activeCartFor($customer);
        $carts->addItem($cart, $ready, 1);
        $carts->addItem($cart, $manual, 1);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        app(ManualFulfillmentResolutionService::class)->resolve(
            $review, User::factory()->create(['role' => UserRole::Owner]), 'reject', 'Manual delivery rejected',
        );

        $this->assertSame(ManualFulfillmentReview::STATE_REJECTED, $review->fresh()->state);
        $this->assertFalse(app(CredentialDeliveryEligibility::class)->allows($order->fresh()));
        $this->assertNull(app(TelegramOutboundEffectService::class)->recordReceipt($order->fresh()));
    }

    #[DataProvider('channels')]
    public function test_paid_legacy_checkout_records_one_review_and_delivers_one_owner_notice_across_replays(string $channel, string $currency): void
    {
        [$order, $replay, $principal, $product] = $this->purchase($channel, currency: $currency);
        $this->assertSame($order->id, $replay()->id);
        app(OrderLifecycle::class)->applyPaymentPaid($order->payments()->sole());
        app(OrderLifecycle::class)->applyPaymentPaid($order->payments()->sole());

        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $this->assertSame('local_credentials_missing', $review->reason);
        $this->assertSame('pending', $review->state);
        $this->assertSame($order->payments()->sole()->id, $review->payment_id);
        $this->assertSame($currency === 'IDR' ? 5000 : 2_000_000, $review->amount);
        $this->assertSame($currency, $review->currency);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(4, $product->fresh()->stock);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame($currency === 'IDR' ? 15_000 : 20_000, app(StoreBalanceLedger::class)->snapshot($order->customer)->balance());
        $this->assertSame($currency === 'USDT' ? 3_000_000 : 5_000_000, app(CustomerUsdtBalanceLedger::class)->snapshot($order->customer)->balanceMicro());

        if ($principal !== null) {
            $summary = app(CustomerApiOrders::class)->detail($principal, $order->id)['data'];
            $this->assertSame(['state' => 'review', 'ordered_units' => 1, 'allocated_units' => 0,
                'released_units' => 0, 'processing' => false, 'review_required' => true], $summary['fulfillment']);
            $delivery = app(CustomerApiOrders::class)->delivery($principal, $order->id)['data'];
            $this->assertSame('not_ready', $delivery['state']);
            $this->assertSame([], $delivery['units']);
        }

        $this->assertSame(1, TelegramOutboundEffect::where('source_type', ManualFulfillmentReview::class)->where('source_id', $review->id)->count());
        $this->assertOwnerNoticeOnce($review);
    }

    #[DataProvider('channels')]
    public function test_successful_credential_allocation_does_not_create_a_manual_review(string $channel, string $currency): void
    {
        [$order, $replay] = $this->purchase($channel, managed: true, currency: $currency);
        $replay();
        app(OrderLifecycle::class)->applyPaymentPaid($order->payments()->sole());
        $this->assertSame(1, ProductStockItem::whereIn('order_item_id', $order->orderItems()->select('id'))->count());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertDatabaseCount('manual_fulfillment_reviews', 0);
        $this->assertSame(0, TelegramOutboundEffect::where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)->count());
    }

    public function test_fully_allocated_local_stock_order_appears_completed_in_order_history(): void
    {
        [$order] = $this->purchase('bot', managed: true);

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(1, ProductStockItem::whereIn('order_item_id', $order->orderItems()->select('id'))->count());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $customer = $order->customer;
        $customer->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($customer, 'customer')->get(route('customer.orders.index'))
            ->assertOk()->assertSee($order->invoice_number)->assertSee('Selesai');
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->get(route('admin.dashboard', ['tab' => 'penjualan', 'sales_filter' => 'completed']))
            ->assertOk()->assertSee($order->invoice_number)->assertSee('data-order-filter-groups="all completed"', false);
    }

    public function test_owner_fulfills_numeric_stock_once_and_the_product_remains_purchasable(): void
    {
        [$order, , $principal, $product] = $this->purchase('api');
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $item = $order->orderItems()->sole();
        $secret = 'manual@example.com | fixture-password';
        $route = route('admin.manual-fulfillment-reviews.credentials', $review);
        $payload = ['items' => [$item->id => ['format' => 'legacy', 'credentials' => $secret]]];

        $outbound = app(TelegramOutboundEffectService::class);
        $oldReceipt = $outbound->recordReceipt($order->fresh());
        $this->assertNotNull($oldReceipt);
        $this->assertFalse($oldReceipt->outcome_metadata['contains_credentials']);
        $order->update(['telegram_receipt_sent_at' => now()]);

        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->post($route, $payload)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $this->post($route, ['items' => [$item->id + 1 => $payload['items'][$item->id]]])->assertSessionHasErrors('credentials');
        $this->assertDatabaseCount('product_stock_items', 0);
        $this->assertStringNotContainsString($secret, json_encode(session()->all()));
        $this->post($route, $payload)->assertSessionHasNoErrors();
        $this->post($route, $payload)->assertSessionHasNoErrors();

        $stock = $item->stockItems()->sole();
        $this->assertTrue($stock->is_order_only);
        $this->assertSame($secret, $stock->secret);
        $this->assertStringNotContainsString('fixture-password', $stock->getRawOriginal('secret'));
        $this->assertSame(4, $product->fresh()->availableStock());
        $this->assertSame(4, Product::withAvailability()->findOrFail($product->id)->availableStock());
        $this->assertTrue(Product::availableForPurchase()->whereKey($product->id)->exists());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame('fulfilled', $review->fresh()->state);
        $this->assertSame('ready', app(CustomerApiOrders::class)->delivery($principal, $order->id)['data']['state']);

        $this->artisan('telegram:recover-outbound')->assertSuccessful();
        $this->assertTrue(TelegramOutboundEffect::query()
            ->where('source_id', $order->id)
            ->where('effect_group_key', 'like', TelegramOutboundEffectService::manualReceiptGroupKey($order->id).'%')->exists());
        $effect = $outbound->recordReceipt($order->fresh());
        $this->assertNotNull($effect);
        $this->assertNotSame($oldReceipt->id, $effect->id);
        $this->assertStringStartsWith(TelegramOutboundEffectService::manualReceiptGroupKey($order->id), $effect->effect_group_key);
        $this->assertTrue($effect->outcome_metadata['contains_credentials']);
        $this->assertSame((string) $order->customer->telegram_id, $effect->telegram_chat_id);
        $this->assertSame($effect->id, $outbound->recordReceipt($order->fresh())->id);

        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 123]]));
        $pipeline = app(ReceiptDeliveryPipeline::class);
        $pipeline->deliver($oldReceipt);
        Http::assertNothingSent();
        $pipeline->deliver($effect);
        $pipeline->deliver($effect->fresh());
        Http::assertSentCount(1);
        $this->assertSame(TelegramOutboundEffectState::Sent, $effect->fresh()->state);
    }

    public function test_admin_paid_notice_links_directly_to_the_action_for_the_invoice(): void
    {
        config(['app.url' => 'https://shop.example.com']);
        [$order] = $this->purchase('bot');
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 123]]));
        $notifier = app(TelegramAdminPaidOrderNotifier::class);

        $notifier->sendEffect($order, '999123', outcome: ['resolved' => false, 'lines' => [], 'action' => 'Periksa dashboard']);
        $notifier->sendEffect($order, '999123', reviewNotice: true);

        $path = route('admin.manual-fulfillment-reviews.show', $review, absolute: false);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('Pesanan reseller perlu diisi', $request['text']);
            $this->assertSame([
                'text' => '🔐 Isi akun pesanan',
                'url' => 'https://shop.example.com'.$path.'#local-credentials',
                'style' => 'primary',
            ], $request['reply_markup']['inline_keyboard'][0][0]);
        }
        Http::assertSentCount(2);

        $review->update(['state' => ManualFulfillmentReview::STATE_FULFILLED]);
        $notifier->sendEffect($order, '999123', outcome: [
            'resolved' => false,
            'lines' => ['pengiriman belum terkonfirmasi; jangan kirim ulang'],
            'action' => 'Periksa Manual Delivery Review.',
        ]);
        $fallback = Http::recorded()->last()[0];
        $this->assertStringContainsString('jangan kirim ulang', $fallback['text']);
        $this->assertSame(route('admin.orders.show', $order), $fallback['reply_markup']['inline_keyboard'][0][0]['url']);
        $this->assertSame('🧾 Buka detail invoice', $fallback['reply_markup']['inline_keyboard'][0][0]['text']);
    }

    public static function resellerOwnerNoticePaths(): array
    {
        return [
            'paid card' => [false, false],
            'standalone review card' => [true, false],
            'edit unavailable' => [true, true],
            'acknowledgement recovered after fulfillment' => [false, false, true],
        ];
    }

    #[DataProvider('resellerOwnerNoticePaths')]
    public function test_unlimited_reseller_order_updates_the_owner_notice_and_exposes_credentials_only_to_its_api_owner(
        bool $standalone,
        bool $editUnavailable,
        bool $lateAcknowledgement = false,
    ): void {
        config(['app.url' => 'https://shop.example.com']);
        [$order, , $principal] = $this->purchase('api', unlimited: true);
        $review = ManualFulfillmentReview::query()->where('order_id', $order->id)->sole();
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_UNLIMITED, $review->reason);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $orders = app(CustomerApiOrders::class);
        $this->assertFalse($orders->detail($principal, $order->id)['data']['delivery']['available']);
        $this->assertSame('not_ready', $orders->delivery($principal, $order->id)['data']['state']);

        Http::fake(function ($request) use ($editUnavailable) {
            if ($editUnavailable && str_ends_with($request->url(), '/editMessageText')) {
                return Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to edit not found'], 400);
            }

            return Http::response(['ok' => true, 'result' => [
                'message_id' => $editUnavailable && str_contains((string) ($request['text'] ?? ''), 'Hasil order') ? 124 : 123,
            ]]);
        });
        $paid = TelegramOutboundEffect::where('source_id', $order->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)->sole();
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        if ($standalone) {
            $paid->delete();
            $original = TelegramOutboundEffect::where('source_id', $review->id)
                ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)->sole();
        } else {
            $original = $paid;
        }
        $pipeline->deliver($original);
        $notice = Http::recorded()->sole()[0];
        $this->assertStringContainsString('Pesanan reseller perlu diisi', $notice['text']);
        $this->assertStringContainsString('reseller dapat mengambilnya lewat API', $notice['text']);
        $this->assertStringContainsString($order->invoice_number, $notice['text']);
        $this->assertSame([
            'text' => '🔐 Isi akun pesanan',
            'url' => 'https://shop.example.com'.route('admin.manual-fulfillment-reviews.show', $review, absolute: false).'#local-credentials',
            'style' => 'primary',
        ], $notice['reply_markup']['inline_keyboard'][0][0]);

        if ($lateAcknowledgement) {
            $original->update(['state' => TelegramOutboundEffectState::Sending, 'telegram_message_id' => null]);
        }

        $secret = 'fixture-redeem-code';
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->post(route('admin.manual-fulfillment-reviews.credentials', $review), [
                'items' => [$order->orderItems()->sole()->id => ['format' => 'legacy', 'credentials' => $secret]],
            ])->assertSessionHasNoErrors();

        if ($lateAcknowledgement) {
            $original->update(['state' => TelegramOutboundEffectState::Sent, 'telegram_message_id' => '123']);
            $this->artisan('telegram:recover-outbound')->assertSuccessful();
        }

        $result = TelegramOutboundEffect::where('supersedes_effect_id', $original->id)->sole();
        $pipeline->deliver($result);
        $pipeline->deliver($result->fresh());
        $this->assertSame(0, $pipeline->recoverPaidOutcomeUpdates());
        Http::assertSentCount($editUnavailable ? 4 : 2);
        $edit = Http::recorded()[1][0];
        $this->assertStringEndsWith('/editMessageText', $edit->url());
        $this->assertSame('999123', (string) $edit['chat_id']);
        $this->assertSame(123, $edit['message_id']);
        $this->assertStringContainsString('Hasil order', $edit['text']);
        $this->assertStringContainsString('Status order: completed', $edit['text']);
        $this->assertStringContainsString('hasil tersedia melalui API', $edit['text']);
        $this->assertStringContainsString($order->invoice_number, $edit['text']);
        $this->assertStringNotContainsString('Isi akun pesanan', json_encode($edit->data(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($secret, json_encode($edit->data(), JSON_THROW_ON_ERROR));
        if ($editUnavailable) {
            $this->assertStringEndsWith('/sendMessage', Http::recorded()[2][0]->url());
            $this->assertSame($edit['text'], Http::recorded()[2][0]['text']);
            $this->assertStringEndsWith('/deleteMessage', Http::recorded()[3][0]->url());
            $this->assertSame('123', (string) Http::recorded()[3][0]['message_id']);
        }

        $this->assertTrue($orders->detail($principal, $order->id)['data']['delivery']['available']);
        $delivery = $orders->delivery($principal, $order->id)['data'];
        $this->assertSame('ready', $delivery['state']);
        $this->assertSame($secret, collect($delivery['units'])->sole()['text']);
        $this->assertSame($delivery, $orders->delivery($principal, $order->id)['data']);

        $credentials = app(CustomerApiCredentials::class);
        $foreign = $credentials->authenticate('Bearer '.$credentials->generate(Customer::factory()->create())->takeSecret());
        $this->expectException(CustomerApiFailure::class);
        $this->expectExceptionMessage('Resource not found.');
        $orders->delivery($foreign, $order->id);
    }

    public function test_reseller_notice_falls_back_when_the_dashboard_url_is_not_https(): void
    {
        config(['app.url' => 'http://localhost']);
        [$order] = $this->purchase('api', unlimited: true);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 123]]));

        app(TelegramAdminPaidOrderNotifier::class)->sendEffect($order, '999123', reviewNotice: true);

        $notice = Http::recorded()->sole()[0];
        $this->assertStringContainsString('Review fulfillment API', $notice['text']);
        $this->assertStringNotContainsString('Tekan Isi akun pesanan', $notice['text']);
        $this->assertStringNotContainsString('#local-credentials', json_encode($notice['reply_markup'], JSON_THROW_ON_ERROR));
    }

    public function test_bot_order_only_needs_one_admin_notice_and_hides_the_unlimited_stock_number(): void
    {
        [$order, , , $product] = $this->purchase('bot');
        $product->forceFill(['stock' => 2147483647])->save();
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $paid = TelegramOutboundEffect::where('source_id', $order->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)->sole();
        $notice = TelegramOutboundEffect::where('source_id', $review->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)->sole();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 123]]));
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        $pipeline->deliver($notice);
        $pipeline->deliver($paid);
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('2147483647', Http::recorded()->sole()[0]['text']);
        $this->assertStringContainsString('∞', Http::recorded()->sole()[0]['text']);
    }

    public function test_unlimited_review_sends_one_admin_notice_with_both_invoice_links(): void
    {
        config(['app.url' => 'https://lhiestore.web.id']);
        $customer = Customer::factory()->create(['telegram_id' => 765432109]);
        $product = Product::factory()->create(['price_amount' => 5000, 'stock' => 0, 'manual_unlimited' => true]);
        $cart = app(CartService::class)->activeCartFor($customer);
        app(CartService::class)->addItem($cart, $product, 1);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        app(OrderLifecycle::class)->applyManualCompletion($order);
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $this->assertSame(ManualFulfillmentReview::REASON_MANUAL_UNLIMITED, $review->reason);
        $paid = TelegramOutboundEffect::where('source_id', $order->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)->sole();
        $notice = TelegramOutboundEffect::where('source_id', $review->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)->sole();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 123]]));
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        $pipeline->deliver($notice);
        $pipeline->deliver($paid);
        $pipeline->deliver($paid);
        Http::assertSentCount(1);
        $message = Http::recorded()->sole()[0];
        $urls = collect($message['reply_markup']['inline_keyboard'])->collapse()->pluck('url');
        $this->assertContains('https://lhiestore.web.id'.route('admin.manual-fulfillment-reviews.show', $review, absolute: false), $urls);
        $this->assertContains(route('admin.orders.show', $order), $urls);
        $this->assertStringContainsString('∞', $message['text']);
    }

    public function test_confirmed_manual_delivery_replaces_both_legacy_notices_once(): void
    {
        [$order] = $this->purchase('bot');
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $paid = TelegramOutboundEffect::where('source_id', $order->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)->sole();
        $legacy = TelegramOutboundEffect::where('source_id', $review->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)->sole();
        $failCleanupOnce = true;
        Http::fake(function ($request) use (&$failCleanupOnce) {
            if ($failCleanupOnce && str_ends_with($request->url(), '/deleteMessage')) {
                $failCleanupOnce = false;

                return Http::response(['ok' => false], 503);
            }

            return Http::response(['ok' => true, 'result' => [
                'message_id' => str_contains((string) ($request['text'] ?? ''), 'Hasil order')
                    ? 103 : ((string) ($request['chat_id'] ?? '') === '999123' ? 101 : 201),
            ]]);
        });
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        $pipeline->deliver($paid);
        $legacy->update(['state' => TelegramOutboundEffectState::Sent, 'telegram_message_id' => '102', 'sent_at' => now()]);

        $item = $order->orderItems()->sole();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))
            ->post(route('admin.manual-fulfillment-reviews.credentials', $review), [
                'items' => [$item->id => ['format' => 'legacy', 'credentials' => 'fixture@example.com | fixture-password']],
            ])->assertSessionHasNoErrors();
        $this->assertSame(0, $pipeline->recoverPaidOutcomeUpdates());

        $receipt = app(TelegramOutboundEffectService::class)->recordReceipt($order->fresh());
        app(ReceiptDeliveryPipeline::class)->deliver($receipt);
        $result = TelegramOutboundEffect::where('supersedes_effect_id', $paid->id)->sole();
        $before = Http::recorded()->count();
        $pipeline->deliver($result);
        $pipeline->deliver($result->fresh());
        $this->assertSame(1, $pipeline->recoverLocalReviewCleanup(100));
        $this->assertSame(0, $pipeline->recoverLocalReviewCleanup(100));

        $requests = Http::recorded()->slice($before)->values();
        $this->assertCount(4, $requests);
        $this->assertStringContainsString('Hasil order', $requests[0][0]['text']);
        $deleted = $requests->slice(1)->map(function ($record) {
            $this->assertStringEndsWith('/deleteMessage', $record[0]->url());

            return (string) $record[0]['message_id'];
        })->all();
        $this->assertEqualsCanonicalizing(['101', '102'], array_values(array_unique($deleted)));
    }

    public function test_recovery_completes_old_fully_allocated_local_orders_but_not_missing_credentials(): void
    {
        [$completed] = $this->purchase('bot', managed: true);
        $completed->forceFill(['order_status' => OrderStatus::Processing])->save();
        $missing = Order::factory()->create(['order_status' => OrderStatus::Processing, 'payment_status' => PaymentStatus::Paid]);

        $this->artisan('orders:recover-local-completion')->assertSuccessful();
        $this->assertSame(OrderStatus::Completed, $completed->fresh()->order_status);
        $this->assertSame(OrderStatus::Processing, $missing->fresh()->order_status);
        $this->artisan('orders:recover-local-completion')->assertSuccessful();
        $this->assertSame(OrderStatus::Completed, $completed->fresh()->order_status);
    }

    public function test_recovery_does_not_complete_an_order_with_open_manual_review(): void
    {
        [$order] = $this->purchase('bot', managed: true);
        $order->forceFill(['order_status' => OrderStatus::Processing])->save();
        $payment = $order->payments()->sole();
        ManualFulfillmentReview::create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);

        $this->artisan('orders:recover-local-completion')->assertSuccessful();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
    }

    public function test_recovery_cursor_moves_past_ineligible_orders(): void
    {
        [$eligible] = $this->purchase('bot', managed: true);
        $eligible->forceFill(['order_status' => OrderStatus::Processing])->save();
        $blocked = Order::factory()->create([
            'id' => '00000000-0000-4000-8000-000000000001',
            'order_status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
        ]);
        $product = Product::factory()->create();
        $item = OrderItem::factory()->for($blocked, 'order')->for($product, 'product')->create();
        ProductStockItem::create(['product_id' => $product->id, 'order_item_id' => $item->id, 'secret' => 'fixture']);

        $this->artisan('orders:recover-local-completion --limit=1')->assertSuccessful();
        $this->assertSame(OrderStatus::Processing, $eligible->fresh()->order_status);
        $this->artisan('orders:recover-local-completion --limit=1')->assertSuccessful();
        $this->assertSame(OrderStatus::Completed, $eligible->fresh()->order_status);
        $this->assertSame(OrderStatus::Processing, $blocked->fresh()->order_status);
    }

    public function test_late_legacy_payment_preserves_one_late_review_and_one_owner_notice(): void
    {
        $customer = Customer::factory()->create();
        $product = Product::factory()->create(['stock' => 5, 'reserved_stock' => 0]);
        $carts = app(CartService::class);
        $cart = $carts->activeCartFor($customer);
        $carts->addItem($cart, $product, 1);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());
        $lifecycle = app(OrderLifecycle::class);
        $lifecycle->applyPendingCancellation($order);
        $payment = $order->payments()->sole();
        $lifecycle->applyPaymentPaid($payment);
        $lifecycle->applyPaymentPaid($payment->fresh());
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $this->assertSame(ManualFulfillmentReview::REASON_LATE_PAYMENT, $review->reason);
        $this->assertSame('pending', $review->state);
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertSame(0, ProductStockItem::count());
        $this->assertSame(1, TelegramOutboundEffect::where('source_type', ManualFulfillmentReview::class)->where('source_id', $review->id)->count());
        $this->assertOwnerNoticeOnce($review);
    }

    #[DataProvider('channels')]
    public function test_missing_owner_target_does_not_block_payment_and_recovery_materializes_the_notice(string $channel, string $currency): void
    {
        config(['services.telegram.admin_telegram_chat_id' => null]);
        [$order] = $this->purchase($channel, currency: $currency);
        $review = ManualFulfillmentReview::where('order_id', $order->id)->sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(0, TelegramOutboundEffect::where('source_type', ManualFulfillmentReview::class)->count());
        config(['services.telegram.admin_telegram_chat_id' => '999123']);
        $this->assertOwnerNoticeOnce($review);
    }

    private function assertOwnerNoticeOnce(ManualFulfillmentReview $review): void
    {
        $this->artisan('telegram:recover-outbound')->assertSuccessful();
        $notice = TelegramOutboundEffect::where('source_type', ManualFulfillmentReview::class)
            ->where('source_id', $review->id)->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)->sole();
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 123]]));
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        $paid = TelegramOutboundEffect::where('source_id', $review->order_id)->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)->first();
        $pipeline->deliver($notice);
        if ($paid !== null) {
            $pipeline->deliver($paid);
        }
        $pipeline->deliver($notice->fresh());
        $this->artisan('telegram:recover-outbound')->assertSuccessful();
        Http::assertSentCount(1);
        $text = (string) Http::recorded()->sole()[0]['text'];
        if ($review->order->api_order_claim_id !== null) {
            $this->assertStringContainsString('Pesanan reseller perlu diisi', $text);
        } else {
            $this->assertMatchesRegularExpression('/Review fulfillment|Order perlu ditinjau/', $text);
        }
        $this->assertStringContainsString($review->order->invoice_number, $text);
        $this->assertTrue($notice->fresh()->state === TelegramOutboundEffectState::Sent
            || $paid?->fresh()->state === TelegramOutboundEffectState::Sent);
        $this->assertSame(1, TelegramOutboundEffect::where('source_type', ManualFulfillmentReview::class)->where('source_id', $review->id)->count());
    }

    private function purchase(string $channel, bool $managed = false, string $currency = 'IDR', bool $unlimited = false, bool $manualStock = false): array
    {
        $customer = Customer::factory()->create(['telegram_id' => 765432109]);
        $product = Product::factory()->create(['price_amount' => 5000, 'usdt_price_amount' => 2_000_000,
            'stock' => match (true) {
                $unlimited => 0,
                $managed => 1,
                $manualStock => 3,
                default => 5,
            }, 'reserved_stock' => 0, 'manual_unlimited' => $unlimited, 'manual_stock' => $manualStock]);
        if ($managed) {
            ProductStockItem::create(['product_id' => $product->id, 'secret' => 'fixture-credential']);
        }
        app(StoreBalanceLedger::class)->creditTopUp($customer, 20_000, 'fixture-funding', 'fixture-funding');
        app(CustomerUsdtBalanceLedger::class)->creditVerifiedTopUp($customer, new VerifiedUsdtFunding(
            $customer->id, UsdtMicroAmount::fromUnits(5_000_000), 'fixture-usdt-funding', 'fixture-receipt', 'v1',
        ), 'fixture-usdt-funding');
        if ($channel === 'bot') {
            $carts = app(CartService::class);
            $cart = $carts->activeCartFor($customer);
            $carts->addItem($cart, $product, 1);
            $checkout = app(OrderCheckoutService::class);
            $replay = fn () => $checkout->checkout($cart,
                $currency === 'USDT' ? CheckoutPaymentIntents::usdtBalance() : CheckoutPaymentIntents::storeBalance(), 'bot-legacy-fixture');

            return [$replay(), $replay, null, $product];
        }

        $credentials = app(CustomerApiCredentials::class);
        $principal = $credentials->authenticate('Bearer '.$credentials->generate($customer)->takeSecret());
        $http = Request::create('/api/v1/orders', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'product_id' => (string) $product->id, 'quantity' => 1, 'preference' => $currency === 'USDT' ? 'usd_only' : 'idr_only',
            'expected_totals' => $currency === 'USDT' ? ['USD' => '2'] : ['IDR' => '5000'],
        ], JSON_THROW_ON_ERROR));
        $http->headers->set('Idempotency-Key', 'legacy-fixture');
        $request = CustomerApiOrderRequest::fromRequest($http);
        $checkout = app(CustomerApiOrderCheckout::class);
        $replay = fn () => $checkout->place($principal, $request)->order;

        return [$replay(), $replay, $principal, $product];
    }
}
