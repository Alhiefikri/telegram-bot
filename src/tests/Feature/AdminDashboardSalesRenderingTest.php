<?php

namespace Tests\Feature;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\UserRole;
use App\Jobs\SendTelegramReceipt;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesProofPost;
use App\Models\StoreChannelSetting;
use App\Models\SupplierFulfillment;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\Admin\AdminOrderOperations;
use App\Services\CartService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminDashboardSalesRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_penjualan_tab_renders_compact_order_cards_with_operational_filters(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => UserRole::Owner,
        ]));

        $customer = Customer::factory()->create([
            'first_name' => 'Budi',
            'username' => 'budilanjut',
        ]);
        $completedOrder = Order::factory()->create([
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-DONE',
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'total_amount' => 75000,
            'created_at' => Carbon::parse('2026-06-29 10:15:00'),
        ]);
        OrderItem::factory()->create([
            'order_id' => $completedOrder->id,
            'product_id' => null,
            'product_name' => 'ChatGPT Plus 1 Bulan',
            'quantity' => 1,
            'unit_price' => 75000,
            'subtotal' => 75000,
        ]);
        Payment::factory()->create([
            'order_id' => $completedOrder->id,
            'status' => PaymentStatus::Paid,
            'amount' => 70000,
            'paid_at' => Carbon::parse('2026-06-29 10:20:00'),
        ]);

        $cancelledOrder = Order::factory()->create([
            'invoice_number' => 'INV-ISSUE',
            'order_status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::Failed,
            'total_amount' => 45000,
            'created_at' => Carbon::parse('2026-06-28 09:00:00'),
        ]);
        OrderItem::factory()->create([
            'order_id' => $cancelledOrder->id,
            'product_id' => null,
            'product_name' => 'Canva Pro',
            'subtotal' => 45000,
        ]);

        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee('Order masuk dan diproses')
            ->assertSeeInOrder(['Semua', 'Selesai', 'Masalah', 'Menunggu', 'Diproses'])
            ->assertSee('sales_filter=completed', false)
            ->assertSee('filter-pill-active', false)
            ->assertSee('data-order-filter-groups="all completed"', false)
            ->assertSee('data-order-filter-groups="all issue"', false)
            ->assertSee('grid grid-cols-2 gap-2', false)
            ->assertSee('INV-DONE')
            ->assertSee('ChatGPT Plus 1 Bulan')
            ->assertSee('IDR 75.000')
            ->assertSee('IDR 70.000')
            ->assertSee('Budi (@budilanjut)')
            ->assertSee('29 Jun 2026')
            ->assertSee('Selesai')
            ->assertSee('Masalah')
            ->assertDontSee('Escrow')
            ->assertDontSee('<table', false);
    }

    public function test_penjualan_tab_shows_sales_proof_status_references_errors_and_retry_action(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => UserRole::Owner,
        ]));
        $this->configureSalesLog();

        $sentOrder = Order::factory()->create(['invoice_number' => 'INV-SENT', 'created_at' => now()]);
        OrderItem::factory()->create(['order_id' => $sentOrder->id, 'product_name' => 'Sent Product']);
        SalesProofPost::create(['order_id' => $sentOrder->id, 'status' => SalesProofPost::STATUS_SENT, 'attempts' => 1, 'telegram_message_id' => '777']);

        $failedOrder = Order::factory()->create(['invoice_number' => 'INV-FAILED', 'created_at' => now()->subMinute()]);
        OrderItem::factory()->create(['order_id' => $failedOrder->id, 'product_name' => 'Failed Product']);
        $failedPost = SalesProofPost::create(['order_id' => $failedOrder->id, 'status' => SalesProofPost::STATUS_FAILED, 'attempts' => 3, 'last_error' => 'group cannot post']);
        app(TelegramOutboundEffectService::class)->recordSalesProofPost($failedOrder, $failedPost);

        $pendingOrder = Order::factory()->create(['invoice_number' => 'INV-PENDING', 'created_at' => now()->subMinutes(2)]);
        OrderItem::factory()->create(['order_id' => $pendingOrder->id, 'product_name' => 'Pending Product']);
        SalesProofPost::create(['order_id' => $pendingOrder->id, 'status' => SalesProofPost::STATUS_PENDING]);

        $unknownOrder = Order::factory()->create(['invoice_number' => 'INV-UNKNOWN', 'created_at' => now()->subMinutes(4)]);
        OrderItem::factory()->create(['order_id' => $unknownOrder->id, 'product_name' => 'Unknown Product']);
        $unknownPost = SalesProofPost::create([
            'order_id' => $unknownOrder->id,
            'status' => SalesProofPost::STATUS_UNKNOWN,
            'attempts' => 1,
            'last_error' => 'Telegram delivery outcome is unknown and requires review.',
        ]);
        $unknownEffect = app(TelegramOutboundEffectService::class)->recordSalesProofPost($unknownOrder, $unknownPost);
        $unknownEffect?->forceFill([
            'state' => TelegramOutboundEffectState::Unknown,
            'unknown_at' => now()->subMinute(),
            'last_error_code' => 'telegram_transport_ambiguous',
            'last_error' => 'Telegram delivery outcome is unknown and requires review.',
        ])->save();

        $noPostOrder = Order::factory()->create(['invoice_number' => 'INV-NOPOST', 'created_at' => now()->subMinutes(3)]);
        OrderItem::factory()->create(['order_id' => $noPostOrder->id, 'product_name' => 'No Post Product']);

        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee('Sales Proof Post')
            ->assertSee('Belum ada post')
            ->assertSee('Pending')
            ->assertSee('Sent')
            ->assertSee('Unknown')
            ->assertSee('Open Manual Delivery Review')
            ->assertSee('Telegram message ID: 777')
            ->assertSee('Failed')
            ->assertSee('Error: group cannot post')
            ->assertSee('Retry Sales Proof Post')
            ->assertSee('Detail order')
            ->assertSee(route('admin.orders.sales-proof.retry', $failedOrder), false);

        $this->get(route('admin.orders.show', $failedOrder))
            ->assertOk()
            ->assertSee('Detail Order')
            ->assertSee('INV-FAILED')
            ->assertSee('Sales Proof Post')
            ->assertSee('Failed')
            ->assertSee('Error: group cannot post')
            ->assertSee('Retry Sales Proof Post')
            ->assertSee(route('admin.orders.sales-proof.retry', $failedOrder), false);

        $this->assertNotNull($unknownEffect);
        $this->get(route('admin.orders.show', $unknownOrder))
            ->assertOk()
            ->assertSee('Unknown')
            ->assertSee('Open Manual Delivery Review')
            ->assertSee(route('admin.telegram-outbound-effects.show', $unknownEffect), false);
    }

    public function test_admin_order_detail_shows_generic_qris_for_pakasir_hosted_payment(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $order = Order::factory()->create(['invoice_number' => 'INV-PAKASIR-HOSTED']);
        Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => 'pakasir',
            'method' => 'hosted',
            'status' => PaymentStatus::Pending,
        ]);

        $this->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Detail Order')
            ->assertSee('INV-PAKASIR-HOSTED')
            ->assertSee('QRIS · pending · belum paid')
            ->assertDontSee('Pakasir hosted · pending · belum paid');
    }

    public function test_admin_order_detail_shows_generic_qris_for_pakasir_native_payment(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $order = Order::factory()->create(['invoice_number' => 'INV-PAKASIR-NATIVE']);
        Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => 'pakasir',
            'method' => 'hosted',
            'status' => PaymentStatus::Pending,
            'provider_payment_method' => 'qris',
            'provider_payment_number' => '00020101021226610016ID.CO.QRIS.ADMIN99',
            'provider_payment_number_hash' => hash('sha256', '00020101021226610016ID.CO.QRIS.ADMIN99'),
            'provider_created_at' => now(),
        ]);

        $this->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Detail Order')
            ->assertSee('INV-PAKASIR-NATIVE')
            ->assertSee('QRIS · pending · belum paid')
            ->assertDontSee('Pakasir native QRIS · pending · belum paid')
            ->assertDontSee('Pakasir hosted · pending · belum paid');
    }

    public function test_admin_surfaces_late_paid_released_order_as_manual_support_needed(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $order = Order::factory()->create([
            'invoice_number' => 'INV-LATE-PAID',
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Paid,
            'created_at' => Carbon::parse('2026-07-05 12:00:00'),
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => null,
            'product_name' => 'Late Paid Product',
        ]);
        Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => 'pakasir',
            'method' => 'hosted',
            'status' => PaymentStatus::Paid,
            'paid_at' => Carbon::parse('2026-07-05 12:30:00'),
        ]);

        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee('INV-LATE-PAID')
            ->assertSee('Late paid')
            ->assertSee('Perlu refund/support manual');

        $this->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('INV-LATE-PAID')
            ->assertSee('Late paid')
            ->assertSee('Perlu refund/support manual');
    }

    public function test_penjualan_filter_urls_page_through_older_status_groups(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));

        for ($index = 0; $index < 12; $index++) {
            Order::factory()->create([
                'invoice_number' => 'INV-RECENT-'.$index,
                'order_status' => OrderStatus::Completed,
                'payment_status' => PaymentStatus::Paid,
                'created_at' => now()->subMinutes($index),
            ]);
        }

        $cancelled = Order::factory()->create([
            'invoice_number' => 'INV-OLDER-CANCELLED',
            'order_status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::Failed,
            'created_at' => now()->subDays(2),
        ]);
        OrderItem::factory()->create(['order_id' => $cancelled->id, 'product_name' => 'Cancelled Product']);

        $this->get('/admin?tab=penjualan&sales_filter=issue')
            ->assertOk()
            ->assertSee('INV-OLDER-CANCELLED')
            ->assertSee('Dibatalkan')
            ->assertSee('sales_filter=completed', false)
            ->assertSee('sales_filter=issue', false)
            ->assertDontSee('INV-RECENT-0');

        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee('Halaman 1 dari 2')
            ->assertSee('Berikutnya')
            ->assertSee('sales_page=2', false);
    }

    public function test_admin_order_detail_shows_order_audit_actor_for_cancelled_orders(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Owner]);
        $operator = User::factory()->create(['name' => 'Alice Admin', 'role' => UserRole::Admin]);
        $this->actingAs($viewer);
        $order = Order::factory()->create([
            'invoice_number' => 'INV-AUDIT-CANCEL',
            'order_status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::Failed,
        ]);
        AuditLog::factory()->create([
            'user_id' => $operator->id,
            'action' => 'order.pending_cancelled_released',
            'subject_type' => Order::class,
            'subject_id' => (string) $order->id,
            'old_values' => ['order_status' => 'pending_payment', 'payment_status' => 'pending'],
            'new_values' => ['order_status' => 'cancelled', 'payment_status' => 'failed'],
            'ip_address' => '127.0.0.1',
            'created_at' => Carbon::parse('2026-07-06 09:15:00'),
        ]);

        $this->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Riwayat aksi')
            ->assertSee('Dibatalkan & stok dilepas')
            ->assertSee('Alice Admin')
            ->assertSee('2026-07-06 09:15');
    }

    public function test_sales_proof_manual_retry_uses_publisher_path_without_changing_order_state(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => UserRole::Owner,
        ]));
        config()->set('services.telegram.token', 'test-token');
        $this->configureSalesLog();
        Http::fake(['https://api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 919]])]);

        $customer = Customer::factory()->create(['username' => 'RetryAdmin']);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-RETRY',
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
        ]);
        $product = Product::factory()->create(['name' => 'Retry Product']);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Retry Product', 'quantity' => 1, 'unit_price' => 12000, 'subtotal' => 12000]);
        Payment::factory()->create(['order_id' => $order->id, 'status' => PaymentStatus::Paid, 'paid_at' => now()]);
        InventoryMovement::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'type' => InventoryMovementType::Sale, 'quantity' => -1]);
        SalesProofPost::create(['order_id' => $order->id, 'status' => SalesProofPost::STATUS_FAILED, 'attempts' => 3, 'last_error' => 'temporary failure']);

        $this->post(route('admin.orders.sales-proof.retry', $order))->assertRedirect('/admin?tab=penjualan#sales-proof-'.$order->id);

        $post = $order->salesProofPost()->firstOrFail();
        $this->assertSame(SalesProofPost::STATUS_SENT, $post->status, (string) $post->last_error);
        $this->assertSame(4, $post->attempts);
        $this->assertSame('919', $post->telegram_message_id);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);

        $this->post(route('admin.orders.sales-proof.retry', $order))->assertSessionHas('status', 'Sales Proof Post tidak dalam status gagal. Retry tidak dijalankan.');
        $this->assertSame(1, SalesProofPost::where('status', SalesProofPost::STATUS_SENT)->count());
    }

    public function test_sales_proof_manual_retry_refuses_failed_row_without_sale_proof(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => UserRole::Owner,
        ]));
        $this->configureSalesLog();
        Http::fake(['https://api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 920]])]);

        $customer = Customer::factory()->create(['username' => 'RetryCorrupt']);
        $product = Product::factory()->create(['name' => 'Retry Corrupt Product']);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-RETRY-CORRUPT',
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Retry Corrupt Product', 'quantity' => 1, 'unit_price' => 12000, 'subtotal' => 12000]);
        Payment::factory()->create(['order_id' => $order->id, 'status' => PaymentStatus::Paid]);
        SalesProofPost::create(['order_id' => $order->id, 'status' => SalesProofPost::STATUS_FAILED, 'attempts' => 3, 'last_error' => 'temporary failure']);

        $this->post(route('admin.orders.sales-proof.retry', $order))->assertRedirect('/admin?tab=penjualan#sales-proof-'.$order->id);

        Http::assertNothingSent();
        $post = $order->salesProofPost()->firstOrFail();
        $this->assertSame(SalesProofPost::STATUS_FAILED, $post->status);
        $this->assertSame(4, $post->attempts);
        $this->assertStringContainsString('sale proof', (string) $post->last_error);
        $this->assertNull($post->telegram_message_id);
    }

    public function test_legacy_pending_sales_proof_rows_do_not_render_as_pending_when_feature_is_disabled(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $order = Order::factory()->create(['invoice_number' => 'INV-LEGACY-PENDING', 'created_at' => now()]);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_name' => 'Legacy Pending Product']);
        SalesProofPost::create(['order_id' => $order->id, 'status' => SalesProofPost::STATUS_PENDING]);

        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee('INV-LEGACY-PENDING')
            ->assertSee('Disabled')
            ->assertSee('Error: Sales Proof Post is disabled.')
            ->assertDontSee('>Pending<', false);
    }

    public function test_manual_payment_approval_without_enabled_sales_proof_does_not_leave_dashboard_pending(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $user = User::factory()->create(['role' => UserRole::Owner]);
        $this->actingAs($user);
        $customer = Customer::factory()->create(['telegram_id' => 12345]);
        $product = Product::factory()->create(['stock' => 2, 'reserved_stock' => 0]);
        $cart = app(CartService::class)->activeCartFor($customer);
        app(CartService::class)->addItem($cart, $product, 1);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());

        app(AdminOrderOperations::class)->completeManualOrder($order, $user, '127.0.0.1');

        $this->assertDatabaseMissing('sales_proof_posts', ['order_id' => $order->id]);
        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee($order->invoice_number)
            ->assertSee('Belum ada post')
            ->assertDontSee('>Pending<', false);
    }

    public function test_enabled_sales_proof_without_log_group_marks_dashboard_failed_instead_of_pending(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        StoreChannelSetting::create(['singleton_key' => StoreChannelSetting::SINGLETON_KEY, 'sales_proof_enabled' => true]);
        $user = User::factory()->create(['role' => UserRole::Owner]);
        $this->actingAs($user);
        $customer = Customer::factory()->create(['telegram_id' => 12345]);
        $product = Product::factory()->create(['stock' => 2, 'reserved_stock' => 0]);
        $cart = app(CartService::class)->activeCartFor($customer);
        app(CartService::class)->addItem($cart, $product, 1);
        $order = app(OrderCheckoutService::class)->checkout($cart, CheckoutPaymentIntents::manualQris());

        app(AdminOrderOperations::class)->completeManualOrder($order, $user, '127.0.0.1');

        $post = $order->salesProofPost()->firstOrFail();
        $this->assertSame(SalesProofPost::STATUS_FAILED, $post->status);
        $this->assertStringContainsString('Grup Log belum dikonfigurasi', (string) $post->last_error);
        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee($order->invoice_number)
            ->assertSee('Failed')
            ->assertSee('Error: Grup Log belum dikonfigurasi')
            ->assertDontSee('>Pending<', false);
    }

    private function configureSalesLog(): void
    {
        StoreChannelSetting::current()->forceFill([
            'sales_proof_enabled' => true,
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now()->subMinute(),
        ])->save();
    }

    public function test_penjualan_invoice_search_matches_case_insensitively_and_reports_credential_delivery(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $customer = Customer::factory()->create(['first_name' => 'Budi']);

        $delivered = Order::factory()->for($customer)->create([
            'invoice_number' => 'INV-20261010-01JX8Y2M9AB',
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'total_amount' => 75000,
            'telegram_receipt_sent_at' => Carbon::parse('2026-10-10 21:30:00'),
        ]);
        OrderItem::factory()->for($delivered)->create(['product_name' => 'Netflix Premium', 'subtotal' => 75000]);
        Payment::factory()->for($delivered)->create([
            'status' => PaymentStatus::Paid,
            'amount' => 75000,
            'paid_at' => Carbon::parse('2026-10-10 21:20:00'),
        ]);
        TelegramOutboundEffect::factory()->create([
            'effect_type' => TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS,
            'source_id' => (string) $delivered->id,
            'state' => TelegramOutboundEffectState::Sent,
            'telegram_message_id' => '777001',
        ]);
        AuditLog::create([
            'action' => 'storefront.credentials_opened',
            'subject_type' => Order::class,
            'subject_id' => (string) $delivered->id,
            'new_values' => ['invoice_number' => $delivered->invoice_number],
            'created_at' => Carbon::parse('2026-10-10 21:35:00'),
            'updated_at' => Carbon::parse('2026-10-10 21:35:00'),
        ]);

        $waiting = Order::factory()->create([
            'invoice_number' => 'INV-20261009-01JX7Y1M9AA',
            'order_status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'total_amount' => 25000,
        ]);
        TelegramOutboundEffect::factory()->create([
            'effect_type' => TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS,
            'source_id' => (string) $waiting->id,
            'state' => TelegramOutboundEffectState::ManualReview,
            'manual_review_at' => Carbon::parse('2026-10-09 10:00:00'),
        ]);
        $unpaid = Order::factory()->create([
            'invoice_number' => 'INV-20261008-01JX6Y0M9ZZ',
            'order_status' => OrderStatus::PendingPayment,
            'payment_status' => PaymentStatus::Pending,
            'total_amount' => 15000,
        ]);

        $this->get('/admin?tab=penjualan&invoice=inv-20261010-01jx8y2m9ab')
            ->assertOk()
            ->assertSee('INV-20261010-01JX8Y2M9AB')
            ->assertSee('Terkirim')
            ->assertSee('Telegram: receipt kredensial terkirim 10 Oct 2026 21:30')
            ->assertSee('Dibuka pelanggan di web 10 Oct 2026 21:35')
            ->assertSee('Menampilkan 1 pesanan yang cocok dengan INV-20261010-01JX8Y2M9AB')
            ->assertDontSee('INV-20261009-01JX7Y1M9AA')
            ->assertDontSee('INV-20261008-01JX6Y0M9ZZ');

        $this->get('/admin?tab=penjualan&invoice=01JX7Y1M9AA')
            ->assertOk()
            ->assertSee('INV-20261009-01JX7Y1M9AA')
            ->assertSee('Perlu review pengiriman')
            ->assertSee('Buka Manual Delivery Review')
            ->assertSee(route('admin.telegram-outbound-effects.show', TelegramOutboundEffect::query()
                ->where('source_id', (string) $waiting->id)
                ->firstOrFail()), false)
            ->assertDontSee('INV-20261010-01JX8Y2M9AB');

        $this->get('/admin?tab=penjualan')
            ->assertOk()
            ->assertSee($unpaid->invoice_number)
            ->assertSee('Belum dibayar')
            ->assertSee('Kredensial dikirim setelah pembayaran lunas.')
            ->assertSee('Telegram: hasil pengiriman kredensial belum pasti; putuskan di Manual Delivery Review.');
    }

    public function test_penjualan_reports_supplier_fulfilled_orders_without_a_fake_delivery_verdict(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $order = Order::factory()->create([
            'invoice_number' => 'INV-20261010-SUPPLIER01',
            'order_status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'total_amount' => 35000,
        ]);
        Payment::factory()->for($order)->create([
            'status' => PaymentStatus::Paid,
            'amount' => 35000,
            'paid_at' => Carbon::parse('2026-10-10 20:00:00'),
        ]);
        $item = OrderItem::factory()->for($order)->create(['product_name' => 'Supplier Product', 'subtotal' => 35000]);
        SupplierFulfillment::create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'quantity' => 1,
            'state' => 'delivered',
            'maximum_cost_idr' => 20000,
            'sources_snapshot' => [],
        ]);

        $this->get('/admin?tab=penjualan&invoice=INV-20261010-SUPPLIER01')
            ->assertOk()
            ->assertSee('Lewat supplier')
            ->assertSee('Telegram: receipt kredensial tidak dibuat untuk order yang dikirim supplier atau di luar bot.')
            ->assertDontSee('Belum dikirim');
    }

    public function test_penjualan_invoice_search_ignores_short_and_wildcard_input(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        Order::factory()->create(['invoice_number' => 'INV-20261010-AAAAAA']);
        Order::factory()->create(['invoice_number' => 'INV-20261010-BBBBBB']);

        $this->get('/admin?tab=penjualan&invoice=IN')
            ->assertOk()
            ->assertSee('Minimal 3 karakter. Pencarian diabaikan dan seluruh pesanan ditampilkan.')
            ->assertSee('INV-20261010-AAAAAA')
            ->assertSee('INV-20261010-BBBBBB');

        $this->get('/admin?tab=penjualan&invoice=%25')
            ->assertOk()
            ->assertSee('INV-20261010-AAAAAA')
            ->assertSee('INV-20261010-BBBBBB')
            ->assertSee('Pencarian tidak aktif. Semua pesanan ditampilkan sesuai filter status di bawah.');

        $this->get('/admin?tab=penjualan&invoice=BBBB')
            ->assertOk()
            ->assertSee('INV-20261010-BBBBBB')
            ->assertDontSee('INV-20261010-AAAAAA');
    }

    public function test_penjualan_invoice_search_survives_status_filters_and_pagination(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        foreach (range(1, 12) as $index) {
            Order::factory()->create([
                'invoice_number' => 'INV-20261010-CARIAN'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'order_status' => OrderStatus::Completed,
                'payment_status' => PaymentStatus::Paid,
                'created_at' => Carbon::parse('2026-10-10 10:00:00')->addMinutes($index),
            ]);
        }
        Order::factory()->create(['invoice_number' => 'INV-20261010-LAIN']);

        $this->get('/admin?tab=penjualan&invoice=CARIAN')
            ->assertOk()
            ->assertSee('Halaman 1 dari 2')
            ->assertSee('invoice=CARIAN', false)
            ->assertSee('sales_filter=completed', false)
            ->assertSee('sales_filter=issue', false)
            ->assertSee('sales_page=2', false)
            ->assertDontSee('INV-20261010-LAIN');

        $this->get('/admin?tab=penjualan&invoice=CARIAN&sales_page=2')
            ->assertOk()
            ->assertSee('Halaman 2 dari 2')
            ->assertSee('INV-20261010-CARIAN01');
    }
}
