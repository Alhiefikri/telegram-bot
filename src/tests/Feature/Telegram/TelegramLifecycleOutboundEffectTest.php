<?php

namespace Tests\Feature\Telegram;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Jobs\DeleteAdminPendingOrderNotification;
use App\Jobs\ForwardManualPaymentProof;
use App\Jobs\PublishSalesProofPost;
use App\Jobs\SendAdminOrderExpiredNotification;
use App\Jobs\SendAdminOrderPaidNotification;
use App\Jobs\SendAdminOrderPendingNotification;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\ProductStockItem;
use App\Models\SalesProofPost;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Models\TelegramUiIcon;
use App\Services\CartService;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderStateMachine;
use App\Services\Telegram\AdminOrderNotificationDeliveryPipeline;
use App\Services\Telegram\ManualPaymentProofDeliveryPipeline;
use App\Services\Telegram\SalesProofDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectDispatcher;
use App\Services\Telegram\TelegramOutboundEffectLedgerProtocol;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TelegramBotTestSupport;

#[Group('concurrency')]
class TelegramLifecycleOutboundEffectTest extends TelegramBotTestSupport
{
    public function test_checkout_records_an_idempotent_pending_admin_effect_on_the_notifications_queue(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);

        $this->assertNotNull($effect);
        $this->assertSame(
            TelegramOutboundEffectService::adminOrderEffectKey($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING),
            $effect->effect_key,
        );
        $this->assertSame(TelegramOutboundEffectState::Pending, $effect->state);
        $this->assertSame('notifications', $effect->queue);
        $this->assertSame('admin', $effect->target_type);
        $this->assertSame('999', $effect->telegram_chat_id);

        app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
        Queue::assertPushedOn(
            'notifications',
            SendAdminOrderPendingNotification::class,
            fn (SendAdminOrderPendingNotification $job): bool => $job->orderId === $order->id
                && $job->effectId === $effect->id,
        );

        $sameEffect = $outboundEffects->recordAdminOrderPendingNotification($order->fresh());
        $this->assertSame($effect->id, $sameEffect?->id);
        $this->assertSame(1, TelegramOutboundEffect::query()
            ->where('effect_key', $effect->effect_key)
            ->count());
    }

    public function test_checkout_rollback_does_not_leave_an_orphan_pending_admin_effect(): void
    {
        $this->configureAdminTarget();

        try {
            DB::transaction(function (): void {
                $this->checkoutOrder();

                throw new \RuntimeException('rollback lifecycle transaction');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback lifecycle transaction', $exception->getMessage());
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, TelegramOutboundEffect::query()->count());
    }

    public function test_paid_lifecycle_records_one_paid_effect_atomically_and_replays_without_a_burst(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $payment = $order->payments()->sole();

        $first = app(OrderStateMachine::class)->applyPaymentPaid($payment);
        $replay = app(OrderStateMachine::class)->applyPaymentPaid($payment->fresh());
        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PAID);

        $this->assertTrue($first->newlyApplied);
        $this->assertFalse($replay->newlyApplied);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(1, InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->count());
        $this->assertSame(1, ProductStockItem::query()->where('order_item_id', $order->orderItems()->sole()->id)->count());
        $this->assertSame(0, ManualFulfillmentReview::query()->where('order_id', $order->id)->count());
        $this->assertNotNull($effect);
        $this->assertSame(TelegramOutboundEffectState::Pending, $effect->state);
        $this->assertSame('notifications', $effect->queue);
        $this->assertSame(1, TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectService::TYPE_ADMIN_PAID)
            ->where('source_type', Order::class)
            ->where('source_id', (string) $order->id)
            ->count());
        Queue::assertPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->orderId === $order->id
                && $job->effectId === $effect->id,
        );
    }

    public function test_numeric_only_paid_stock_records_one_review_and_distinct_paid_and_review_effects(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder(managed: false);
        $payment = $order->payments()->sole();

        $first = app(OrderStateMachine::class)->applyPaymentPaid($payment);
        $replay = app(OrderStateMachine::class)->applyPaymentPaid($payment->fresh());

        $order = $order->fresh();
        $orderItem = $order->orderItems()->sole();

        $this->assertTrue($first->newlyApplied);
        $this->assertFalse($replay->newlyApplied);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(OrderStatus::Processing, $order->order_status);
        $this->assertSame(1, InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->count());
        $this->assertSame(0, ProductStockItem::query()->where('order_item_id', $orderItem->id)->count());
        $this->assertSame(0, TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)
            ->where('source_id', (string) $order->id)
            ->count());

        $review = ManualFulfillmentReview::query()->where('order_id', $order->id)->sole();
        $this->assertSame(ManualFulfillmentReview::REASON_LOCAL_CREDENTIALS_MISSING, $review->reason);
        $this->assertSame(ManualFulfillmentReview::STATE_PENDING, $review->state);
        $this->assertSame($payment->id, $review->payment_id);

        $paidEffect = TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectService::TYPE_ADMIN_PAID)
            ->where('source_type', Order::class)
            ->where('source_id', (string) $order->id)
            ->sole();
        $reviewEffect = TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)
            ->where('source_type', ManualFulfillmentReview::class)
            ->where('source_id', (string) $review->id)
            ->sole();

        $this->assertNotSame($paidEffect->id, $reviewEffect->id);
        $this->assertNotSame($paidEffect->effect_key, $reviewEffect->effect_key);
        $this->assertSame(TelegramOutboundEffectState::Pending, $paidEffect->state);
        $this->assertSame(TelegramOutboundEffectState::Pending, $reviewEffect->state);
        $this->assertSame(1, TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)
            ->count());
        Queue::assertPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $paidEffect->id,
        );
        Queue::assertPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $reviewEffect->id,
        );
    }

    public function test_group_log_mode_keeps_fulfillment_review_private_and_skips_routine_pending_notice(): void
    {
        config(['services.telegram.admin_telegram_chat_id' => '999']);
        Queue::fake();
        $this->fakeTelegramHttp();
        StoreChannelSetting::current()->forceFill([
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now()->subMinute(),
        ])->save();
        $order = $this->checkoutOrder(managed: false);
        $effects = app(TelegramOutboundEffectService::class);
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        $pipeline->deliver($effects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING));
        Http::assertNothingSent();

        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
        $paid = $effects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PAID);
        $pipeline->deliver($paid);
        $pipeline->deliver($paid->fresh());

        Http::assertSentCount(1);
        $request = Http::recorded()->sole()[0];
        $this->assertSame('999', (string) $this->telegramRequestField($request, 'chat_id'));
        $this->assertStringContainsString($order->invoice_number, $request['text']);
        $this->assertSame(TelegramOutboundEffectState::Sent, $paid->fresh()->state);
    }

    #[DataProvider('groupReceiptOutcomes')]
    public function test_group_log_mode_sends_a_private_paid_notice_for_both_receipt_outcomes(bool $acknowledged, string $method, string $label): void
    {
        config(['services.telegram.admin_telegram_chat_id' => '999']);
        Queue::fake();
        $this->fakeTelegramHttp();
        StoreChannelSetting::current()->forceFill([
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now()->subMinute(),
        ])->save();
        $order = $this->checkoutOrder();
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
        $order->payments()->update(['method' => $method]);
        $effects = app(TelegramOutboundEffectService::class);
        $effects->recordReceipt($order->fresh());
        $receipt = TelegramOutboundEffect::query()->where('source_id', (string) $order->id)
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)->orderBy('sequence')->get();
        foreach ($receipt as $step) {
            if ($acknowledged || ($step->outcome_metadata['contains_credentials'] ?? null) === false) {
                $this->finalizeSentEffect($step, '123456');
            } else {
                $claimed = app(TelegramOutboundEffectLedgerProtocol::class)->claim((string) $step->id);
                $this->assertNotNull($claimed);
                app(TelegramOutboundEffectLedgerProtocol::class)->finalizeUnknown(
                    (string) $step->id, $claimed->claim_token, new ConnectionException('Missing Telegram acknowledgement'),
                );
                break;
            }
        }
        $notice = $effects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PAID);
        app(AdminOrderNotificationDeliveryPipeline::class)->deliver($notice);

        $request = Http::recorded()->sole()[0];
        $this->assertSame('999', (string) $request['chat_id']);
        $this->assertStringContainsString($order->invoice_number, $request['text']);
        $this->assertStringContainsString($acknowledged ? 'Pembayaran diterima' : 'belum dapat dipastikan', $request['text']);
        $this->assertStringContainsString('Metode: '.$label, $request['text']);
        if ($acknowledged) {
            $this->assertStringNotContainsString('Supplier:', $request['text']);
        }
        $this->assertSame(TelegramOutboundEffectState::Sent, $notice->fresh()->state);
    }

    public static function groupReceiptOutcomes(): array
    {
        return [
            'QRIS and acknowledged receipt' => [true, 'QRIS', 'QRIS'],
            'Binance and acknowledged receipt' => [true, 'BINANCE_PAY_ID', 'Binance Pay'],
            'BEP20 and acknowledged receipt' => [true, 'USDT_BEP20', 'USDT BEP20 (BSC)'],
            'QRIS and ambiguous receipt' => [false, 'QRIS', 'QRIS'],
        ];
    }

    public function test_recovery_keeps_a_sent_paid_notice_and_suppresses_the_duplicate_review(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder(managed: false);
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());

        $review = ManualFulfillmentReview::query()->where('order_id', $order->id)->sole();
        $paidEffect = TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectService::TYPE_ADMIN_PAID)
            ->where('source_type', Order::class)
            ->where('source_id', (string) $order->id)
            ->sole();
        $reviewEffect = TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderReviewNotification->value)
            ->where('source_type', ManualFulfillmentReview::class)
            ->where('source_id', (string) $review->id)
            ->sole();
        // Simulate a crash after the paid card covering this review was acknowledged,
        // but before the sent ledger entry was projected onto the order.
        $paidEffect->update(['outcome_metadata' => array_merge($paidEffect->outcome_metadata ?? [], [
            'paid_notice_prepared' => true,
            'covered_review_id' => (string) $review->id,
        ])]);
        $paidFinalized = $this->finalizeSentEffect($paidEffect, '907');

        Queue::fake();
        Http::preventStrayRequests();

        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])
            ->assertSuccessful();

        $repairedOrder = $order->fresh();
        $this->assertNotNull($repairedOrder->admin_paid_order_notified_at);
        $this->assertTrue($paidFinalized->sent_at->equalTo($repairedOrder->admin_paid_order_notified_at));
        $this->assertSame(TelegramOutboundEffectState::Sent, $paidEffect->fresh()->state);
        $this->assertSame('907', (string) $paidEffect->fresh()->telegram_message_id);
        $this->assertSame(TelegramOutboundEffectState::Pending, $reviewEffect->fresh()->state);
        $this->assertSame(1, TelegramOutboundEffect::query()
            ->where('source_type', ManualFulfillmentReview::class)
            ->where('source_id', (string) $review->id)
            ->count());

        Queue::assertNotPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $paidEffect->id,
        );
        Queue::assertPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $reviewEffect->id,
        );

        $this->fakeTelegramHttp();
        app(AdminOrderNotificationDeliveryPipeline::class)->deliver($reviewEffect->fresh());
        $this->assertSame(TelegramOutboundEffectState::Failed, $reviewEffect->fresh()->state);
        $this->assertSame('admin_notification_not_eligible', $reviewEffect->fresh()->last_error_code);
        $this->assertNull($reviewEffect->fresh()->telegram_message_id);
        Http::assertNothingSent();

        Queue::fake();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();

        $this->assertNull($reviewEffect->fresh()->sent_at);
        $this->assertSame('907', (string) $paidEffect->fresh()->telegram_message_id);
        Queue::assertNotPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $paidEffect->id,
        );
        Queue::assertNotPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $reviewEffect->id,
        );
        $this->assertSame(1, TelegramOutboundEffect::query()
            ->where('source_type', ManualFulfillmentReview::class)
            ->where('source_id', (string) $review->id)
            ->count());
    }

    public function test_paid_lifecycle_records_one_sales_proof_effect_and_dispatches_it_after_commit(): void
    {
        $this->configureAdminTarget();
        StoreChannelSetting::create([
            'singleton_key' => StoreChannelSetting::SINGLETON_KEY,
            'sales_proof_enabled' => true,
            'telegram_chat_id' => '-100123',
        ])->forceFill(['log_group_chat_id' => '-100555', 'log_group_activated_at' => now()->subMinute()])->save();
        Queue::fake();

        $order = $this->checkoutOrder();
        $payment = $order->payments()->sole();

        app(OrderStateMachine::class)->applyPaymentPaid($payment);
        app(OrderStateMachine::class)->applyPaymentPaid($payment->fresh());

        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_SALES_PROOF);

        $this->assertNotNull($effect);
        $this->assertSame(TelegramOutboundEffectState::Pending, $effect->state);
        $this->assertSame('store_log_group', $effect->target_type);
        $this->assertSame('notifications', $effect->queue);
        $this->assertSame('sendMessage', $effect->telegram_method);
        $this->assertSame(TelegramOutboundEffectService::TEMPLATE_STORE_LOG_SALE, $effect->template_version);
        $this->assertSame('invoice', $effect->outcome_metadata['unit_role'] ?? null);
        $this->assertSame(1, SalesProofPost::query()->where('order_id', $order->id)->count());
        Queue::assertPushed(
            PublishSalesProofPost::class,
            fn (PublishSalesProofPost $job): bool => $job->orderId === $order->id
                && $job->effectId === $effect->id,
        );
    }

    public function test_channel_only_settings_do_not_create_a_sales_proof_effect(): void
    {
        Queue::fake();
        StoreChannelSetting::current()->forceFill([
            'sales_proof_enabled' => true,
            'telegram_chat_id' => '-100123',
        ])->save();
        $order = $this->checkoutOrder();
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());

        $this->assertNull(app(TelegramOutboundEffectService::class)->forOrder($order->id, TelegramOutboundEffectService::TYPE_SALES_PROOF));
        Queue::assertNotPushed(PublishSalesProofPost::class);
    }

    public function test_queued_legacy_sales_proof_is_retired_without_sending(): void
    {
        Queue::fake();
        $this->fakeTelegramHttp();
        StoreChannelSetting::current()->forceFill([
            'sales_proof_enabled' => true,
            'telegram_chat_id' => '-100123',
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now()->subMinute(),
        ])->save();
        $order = $this->checkoutOrder();
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
        $effect = app(TelegramOutboundEffectService::class)->forOrder($order->id, TelegramOutboundEffectService::TYPE_SALES_PROOF);
        $effect->forceFill([
            'template_version' => TelegramOutboundEffectService::TEMPLATE_SALES_PROOF,
            'target_type' => 'store_channel',
            'telegram_chat_id' => '-100123',
            'telegram_method' => 'sendPhoto',
        ])->save();

        app(SalesProofDeliveryPipeline::class)->deliver($effect);

        Http::assertNothingSent();
        $this->assertSame('proof_channel_retired', $effect->fresh()->last_error_code);
        $this->assertNull($effect->fresh()->next_attempt_at);
    }

    public static function salesLogMedia(): array
    {
        return [
            'QRIS with product image' => ['sendPhoto', 'product photo', 'API_QRIS', 'IDR', 'QRIS', 'Rp15.432'],
            'Binance Pay with fallback family image' => ['sendPhoto', 'family photo', 'BINANCE_PAY_ID', 'USDT', 'Binance Pay', '1.5 USDT'],
            'USDT BEP20 without an image' => ['sendMessage', null, 'USDT_BEP20', 'USDT', 'USDT BEP20', '1.5 USDT'],
        ];
    }

    #[DataProvider('salesLogMedia')]
    public function test_group_order_post_masks_customer_and_uses_the_paid_rail(string $method, ?string $expectedPhoto, string $paymentMethod, string $currency, string $via, string $amount): void
    {
        Queue::fake();
        $this->fakeTelegramHttp();
        Storage::fake('public');
        TelegramUiIcon::query()->where('key', 'menu.products')->update(['custom_emoji_id' => '5368324170671202287']);
        StoreChannelSetting::current()->forceFill([
            'sales_proof_enabled' => true,
            'telegram_chat_id' => '-100123',
            'log_group_chat_id' => '-100555',
            'log_group_activated_at' => now()->subMinute(),
        ])->save();
        $order = $this->checkoutOrder(telegramId: 57982655);
        $item = $order->orderItems()->sole();
        $item->forceFill(['product_icon' => '🎬', 'product_custom_emoji_id' => '5368324170671202286'])->save();
        $item->product->forceFill([
            'telegram_image_path' => 'telegram-products/missing-optimized.jpg',
            'image_path' => 'products/group-log-product.jpg',
            'family_id' => ProductFamily::factory()->create(['telegram_image_path' => 'telegram-product-families/group-log-family.jpg'])->id,
        ])->save();
        if ($expectedPhoto !== null) {
            Storage::disk('public')->put('telegram-product-families/group-log-family.jpg', 'family photo');
        }
        if ($expectedPhoto === 'product photo') {
            Storage::disk('public')->put('products/group-log-product.jpg', 'product photo');
        }
        $imageAvailable = $expectedPhoto !== null;
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
        $order->payments()->sole()->forceFill([
            'method' => $paymentMethod,
            'currency' => $currency,
            'amount' => $currency === 'USDT' ? 1_500_000 : 15_000,
            'provider_total_payment' => $currency === 'IDR' ? 15432 : null,
        ])->save();
        $effect = app(TelegramOutboundEffectService::class)->forOrder($order->id, TelegramOutboundEffectService::TYPE_SALES_PROOF);
        app(SalesProofDeliveryPipeline::class)->deliver($effect);

        Http::assertSentCount(1);
        $request = Http::recorded()->sole()[0];
        $this->assertStringEndsWith('/'.$method, $request->url());
        $this->assertSame('-100555', (string) $this->telegramRequestField($request, 'chat_id'));
        $text = $this->telegramRequestField($request, $imageAvailable ? 'caption' : 'text');
        $this->assertStringContainsString($item->product_name, $text);
        $this->assertStringContainsString('× 1', $text);
        $this->assertMatchesRegularExpression('~ Order confirmed\n──────────────\n\n[^\n]+ <b>Products</b>\n~', $text);
        $this->assertStringContainsString('<b>Qty:</b> 1', $text);
        $this->assertStringContainsString('<b>Paid:</b> '.$amount, $text);
        $this->assertStringContainsString('<b>Via:</b> '.$via, $text);
        $this->assertStringContainsString('<b>Customer:</b> 57******55', $text);
        $this->assertStringNotContainsString($order->invoice_number, $text);
        $this->assertStringNotContainsString((string) $order->customer->telegram_id, $text);
        $this->assertStringNotContainsString($order->customer->username, $text);
        $this->assertSame('HTML', $this->telegramRequestField($request, 'parse_mode'));
        $markup = $this->telegramRequestField($request, 'reply_markup');
        $this->assertStringContainsString('<tg-emoji emoji-id="5368324170671202286">🎬</tg-emoji>', $text);
        $this->assertSame('5368324170671202287', (is_string($markup) ? json_decode($markup, true) : $markup)['inline_keyboard'][0][0]['icon_custom_emoji_id']);
        if ($imageAvailable) {
            $this->assertSame($expectedPhoto, $this->telegramRequestField($request, 'photo'));
        }
        $this->assertSame($method, $effect->fresh()->telegram_method);
        $this->assertSame(TelegramOutboundEffectState::Sent, $effect->fresh()->state);
    }

    public function test_paid_lifecycle_rollback_reverts_business_state_and_paid_effect(): void
    {
        $this->configureAdminTarget();
        StoreChannelSetting::create([
            'singleton_key' => StoreChannelSetting::SINGLETON_KEY,
            'sales_proof_enabled' => true,
            'telegram_chat_id' => '-100123',
        ]);
        config()->set('queue.default', 'database');

        $order = $this->checkoutOrder();
        $payment = $order->payments()->sole();

        DB::beginTransaction();
        app(OrderStateMachine::class)->applyPaymentPaid($payment);
        DB::rollBack();

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Sale)->count());
        $this->assertDatabaseMissing('telegram_outbound_effects', [
            'source_id' => $order->id,
            'effect_type' => TelegramOutboundEffectService::TYPE_ADMIN_PAID,
        ]);
        $this->assertDatabaseMissing('telegram_outbound_effects', [
            'source_id' => $order->id,
            'effect_type' => TelegramOutboundEffectService::TYPE_SALES_PROOF,
        ]);
        $this->assertDatabaseMissing('sales_proof_posts', ['order_id' => $order->id]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_failed_sales_proof_effect_projects_failure_when_post_never_entered_sending(): void
    {
        $order = Order::factory()->create();
        $post = SalesProofPost::create([
            'order_id' => $order->id,
            'status' => SalesProofPost::STATUS_PENDING,
            'attempts' => 0,
        ]);
        TelegramOutboundEffect::factory()->create([
            'effect_key' => TelegramOutboundEffectService::salesProofEffectKey($order->id),
            'effect_group_key' => TelegramOutboundEffectService::salesProofEffectKey($order->id),
            'effect_type' => TelegramOutboundEffectService::TYPE_SALES_PROOF,
            'source_type' => Order::class,
            'source_id' => $order->id,
            'state' => TelegramOutboundEffectState::Failed,
            'attempts' => 3,
            'last_error' => 'Telegram delivery failed before completion.',
            'last_error_code' => 'telegram_attempts_exhausted',
        ]);

        app(TelegramOutboundEffectService::class)->materializeSalesProofPostEffect($order);

        $this->assertSame(SalesProofPost::STATUS_FAILED, $post->fresh()->status);
        $this->assertSame(3, $post->fresh()->attempts);
    }

    public function test_expiry_records_one_idempotent_admin_effect_on_the_notifications_queue(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $order->forceFill(['expires_at' => now()->subMinute()])->save();
        $order->payments()->sole()->update(['expired_at' => now()->subMinute()]);
        $first = app(OrderStateMachine::class)->applyPendingExpiry($order);
        $replay = app(OrderStateMachine::class)->applyPendingExpiry($order->fresh());
        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED);

        $this->assertTrue($first->newlyApplied);
        $this->assertFalse($replay->newlyApplied);
        $this->assertSame(OrderStatus::Expired, $order->fresh()->order_status);
        $this->assertSame(PaymentStatus::Expired, $order->fresh()->payment_status);
        $this->assertNotNull($effect);
        $this->assertSame(TelegramOutboundEffectState::Pending, $effect->state);
        $this->assertSame('notifications', $effect->queue);
        Queue::assertPushed(SendAdminOrderExpiredNotification::class, 1);
        Queue::assertPushed(
            SendAdminOrderExpiredNotification::class,
            fn (SendAdminOrderExpiredNotification $job): bool => $job->orderId === $order->id
                && $job->effectId === $effect->id,
        );
    }

    public function test_recovery_dispatches_an_existing_pending_admin_effect(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);
        $this->assertNotNull($effect);

        Queue::fake();

        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])
            ->assertSuccessful();

        Queue::assertPushed(SendAdminOrderPendingNotification::class, 1);
        Queue::assertPushed(
            SendAdminOrderPendingNotification::class,
            fn (SendAdminOrderPendingNotification $job): bool => $job->orderId === $order->id
                && $job->effectId === $effect->id,
        );
    }

    public function test_ineligible_admin_notification_becomes_terminal_and_recovery_does_not_redispatch_it(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);
        $this->assertNotNull($effect);

        $order->forceFill([
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
        ])->save();

        app(AdminOrderNotificationDeliveryPipeline::class)->deliver($effect);

        $failed = $effect->fresh();
        $this->assertSame(TelegramOutboundEffectState::Failed, $failed->state);
        $this->assertSame('admin_notification_not_eligible', $failed->last_error_code);
        $this->assertNull($failed->next_attempt_at);

        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $this->assertTrue($ledger->isTerminalFailure($failed));
        $this->assertFalse(
            $ledger->readyToDispatchQuery(now()->addDay())->whereKey($failed->id)->exists(),
        );

        Queue::fake();

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        Queue::assertNotPushed(SendAdminOrderPendingNotification::class);
    }

    public function test_paid_admin_effect_ambiguous_delivery_stays_unknown_without_a_duplicate_send(): void
    {
        $this->configureAdminTarget();
        Queue::fake();
        $order = $this->checkoutOrder();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $pipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]])]);
        $pipeline->deliver($outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING));
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
        $this->travel(120)->seconds();
        $this->app->call([new DeleteAdminPendingOrderNotification($order->id), 'handle']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage'));
        $effect = $outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PAID);
        $sendCount = 0;

        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*/sendMessage' => function () use (&$sendCount): never {
                $sendCount++;
                throw new ConnectionException('connection closed after Telegram accepted the request');
            },
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $pipeline->deliver($effect);
        $pipeline->deliver($effect->fresh());

        $this->assertSame(TelegramOutboundEffectState::Unknown, $effect->fresh()->state);
        $this->assertSame(1, $sendCount);
        $this->assertNull($order->fresh()->admin_paid_order_notified_at);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage'));
        $this->assertNull($order->fresh()->admin_pending_order_notification_deleted_at);
    }

    #[DataProvider('invalidAdminNotificationTelegramResponses')]
    public function test_invalid_admin_notification_telegram_responses_never_mark_the_effect_sent(
        array $response,
        TelegramOutboundEffectState $expectedState,
    ): void {
        $this->configureAdminTarget();
        Queue::fake();
        $order = $this->checkoutOrder();
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
        $this->travel(120)->seconds();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PAID);
        Http::fake(['https://api.telegram.org/*/sendMessage' => Http::response($response)]);

        try {
            app(AdminOrderNotificationDeliveryPipeline::class)->deliver($effect);
        } catch (\Throwable) {
            // Queue workers retry definite delivery failures through the job.
        }

        $this->assertSame($expectedState, $effect->fresh()->state);
        $this->assertSame(
            $expectedState === TelegramOutboundEffectState::Unknown
                ? 'telegram_transport_ambiguous'
                : 'telegram_response_missing_message_id',
            $effect->fresh()->last_error_code,
        );
        $this->assertNull($effect->fresh()->telegram_message_id);
        $this->assertNull($order->fresh()->admin_paid_order_notified_at);
    }

    public function test_manual_payment_proof_effect_is_attachment_safe_and_idempotent(): void
    {
        $this->configureAdminTarget();
        Queue::fake();
        [$order, $payment] = $this->manualProof();
        $outboundEffects = app(TelegramOutboundEffectService::class);

        $effect = $outboundEffects->recordManualPaymentProof($order, $payment);
        $sameEffect = $outboundEffects->recordManualPaymentProof($order->fresh(), $payment->fresh());

        $this->assertNotNull($effect);
        $this->assertSame($effect->id, $sameEffect?->id);
        $this->assertSame('notifications', $effect->queue);
        $this->assertSame(Payment::class, $effect->source_type);
        $this->assertSame($payment->id, $effect->source_id);
        $this->assertSame('telegram_file_reference', $effect->outcome_metadata['attachment_type']);
        $this->assertTrue($effect->outcome_metadata['attachment_present']);

        app(TelegramOutboundEffectDispatcher::class)->dispatch($effect);
        Queue::assertPushedOn(
            'notifications',
            ForwardManualPaymentProof::class,
            fn (ForwardManualPaymentProof $job): bool => $job->paymentId === $payment->id
                && $job->effectId === $effect->id,
        );

        $summary = $outboundEffects->reviewSummary($effect);
        $encodedSummary = json_encode($summary, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('proof-file-secret', $encodedSummary);
        $this->assertSame('telegram_file_reference', $summary['metadata']['attachment_type']);
    }

    public function test_manual_payment_proof_success_marks_the_effect_and_never_sends_again(): void
    {
        $this->configureAdminTarget();
        $this->fakeTelegramHttp();
        [$order, $payment] = $this->manualProof();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordManualPaymentProof($order, $payment);

        $pipeline = app(ManualPaymentProofDeliveryPipeline::class);
        $pipeline->deliver($effect);
        $pipeline->deliver($effect->fresh());

        $this->assertSame(TelegramOutboundEffectState::Sent, $effect->fresh()->state);
        $this->assertNotNull($payment->fresh()->payment_proof_forwarded_at);
        $this->assertSame('999', $payment->fresh()->payment_proof_admin_chat_id);
        $adminPhotos = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendPhoto')
            && (string) ($request['chat_id'] ?? '') === '999');
        $this->assertCount(1, $adminPhotos);
    }

    public function test_recovery_repairs_a_sent_manual_payment_proof_projection_without_resending_it(): void
    {
        $this->configureAdminTarget();
        Queue::fake();
        [$order, $payment] = $this->manualProof();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordManualPaymentProof($order, $payment);
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $claimed = $ledger->claim((string) $effect->getKey());
        $this->assertNotNull($claimed);
        $finalized = $ledger->finalizeSent(
            (string) $effect->getKey(),
            (string) $claimed->claim_token,
            '901',
        );
        $this->assertNotNull($finalized);
        $this->assertNull($payment->fresh()->payment_proof_forwarded_at);

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $repairedPayment = $payment->fresh();
        $this->assertNotNull($repairedPayment->payment_proof_forwarded_at);
        $this->assertSame('999', $repairedPayment->payment_proof_admin_chat_id);
        Queue::assertNotPushed(ForwardManualPaymentProof::class);

        $forwardedAt = $repairedPayment->payment_proof_forwarded_at;
        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $this->assertTrue($forwardedAt->equalTo($repairedPayment->fresh()->payment_proof_forwarded_at));
        Queue::assertNotPushed(ForwardManualPaymentProof::class);
    }

    public function test_recovery_repairs_a_sent_sales_proof_projection_without_resending_it(): void
    {
        StoreChannelSetting::create([
            'singleton_key' => StoreChannelSetting::SINGLETON_KEY,
            'sales_proof_enabled' => true,
            'telegram_chat_id' => '-100123',
        ])->forceFill(['log_group_chat_id' => '-100555', 'log_group_activated_at' => now()->subMinute()])->save();
        Queue::fake();
        Http::preventStrayRequests();

        $order = $this->checkoutOrder();
        app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());

        $post = $order->fresh()->salesProofPost()->firstOrFail();
        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_SALES_PROOF);
        $this->assertNotNull($effect);

        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $claimed = $ledger->claim((string) $effect->getKey());
        $this->assertNotNull($claimed);
        $finalized = $ledger->finalizeSent(
            (string) $effect->getKey(),
            (string) $claimed->claim_token,
            '901',
        );
        $this->assertNotNull($finalized);
        $this->assertSame(TelegramOutboundEffectState::Sent, $effect->fresh()->state);
        $this->assertSame(SalesProofPost::STATUS_PENDING, $post->fresh()->status);
        $this->assertNull($post->fresh()->telegram_message_id);
        Queue::assertPushed(PublishSalesProofPost::class, 1);

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $repairedPost = $post->fresh();
        $this->assertSame(SalesProofPost::STATUS_SENT, $repairedPost->status);
        $this->assertSame('901', $repairedPost->telegram_message_id);
        $this->assertSame((int) $finalized->attempts, (int) $repairedPost->attempts);
        $this->assertNotNull($repairedPost->sent_at);
        $this->assertTrue($finalized->sent_at->equalTo($repairedPost->sent_at));
        Queue::assertPushed(PublishSalesProofPost::class, 1);

        $sentAt = $repairedPost->sent_at;
        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $this->assertTrue($sentAt->equalTo($post->fresh()->sent_at));
        Queue::assertPushed(PublishSalesProofPost::class, 1);
    }

    public function test_recovery_repairs_sent_admin_order_projections_without_redispatching_them(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $pendingOrder = $this->checkoutOrder();
        $pendingEffect = app(TelegramOutboundEffectService::class)
            ->forOrder($pendingOrder->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);
        $this->assertNotNull($pendingEffect);
        $pendingFinalized = $this->finalizeSentEffect($pendingEffect, '901');

        $paidOrder = $this->checkoutOrder(telegramId: 12346);
        app(OrderStateMachine::class)->applyPaymentPaid($paidOrder->payments()->sole());
        $paidEffect = app(TelegramOutboundEffectService::class)
            ->forOrder($paidOrder->id, TelegramOutboundEffectService::TYPE_ADMIN_PAID);
        $this->assertNotNull($paidEffect);
        $paidFinalized = $this->finalizeSentEffect($paidEffect, '902');

        $expiredOrder = $this->checkoutOrder(telegramId: 12347);
        $expiredOrder->forceFill(['expires_at' => now()->subMinute()])->save();
        $expiredOrder->payments()->sole()->update(['expired_at' => now()->subMinute()]);
        app(OrderStateMachine::class)->applyPendingExpiry($expiredOrder);
        $expiredEffect = app(TelegramOutboundEffectService::class)
            ->forOrder($expiredOrder->id, TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED);
        $this->assertNotNull($expiredEffect);
        $expiredFinalized = $this->finalizeSentEffect($expiredEffect, '903');

        $this->assertNull($pendingOrder->fresh()->admin_pending_order_notified_at);
        $this->assertNull($paidOrder->fresh()->admin_paid_order_notified_at);
        $this->assertNull($expiredOrder->fresh()->admin_expired_order_notified_at);
        $this->assertSame(0, ManualFulfillmentReview::query()
            ->whereIn('order_id', [$pendingOrder->id, $paidOrder->id, $expiredOrder->id])
            ->count());

        Queue::fake();
        Http::preventStrayRequests();

        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])
            ->assertSuccessful();

        $repairedPending = $pendingOrder->fresh();
        $this->assertNotNull($repairedPending->admin_pending_order_notified_at);
        $this->assertTrue($pendingFinalized->sent_at->equalTo($repairedPending->admin_pending_order_notified_at));
        $this->assertSame('999', $repairedPending->admin_pending_order_notification_chat_id);
        $this->assertSame(901, $repairedPending->admin_pending_order_notification_message_id);
        $this->assertNull($repairedPending->admin_pending_order_notification_deleted_at);
        $this->assertNotNull($paidOrder->fresh()->admin_paid_order_notified_at);
        $this->assertTrue($paidFinalized->sent_at->equalTo($paidOrder->fresh()->admin_paid_order_notified_at));
        $this->assertNotNull($expiredOrder->fresh()->admin_expired_order_notified_at);
        $this->assertTrue($expiredFinalized->sent_at->equalTo($expiredOrder->fresh()->admin_expired_order_notified_at));

        Queue::assertNotPushed(
            SendAdminOrderPendingNotification::class,
            fn (SendAdminOrderPendingNotification $job): bool => $job->effectId === $pendingEffect->id,
        );
        Queue::assertNotPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $paidEffect->id,
        );
        Queue::assertNotPushed(
            SendAdminOrderExpiredNotification::class,
            fn (SendAdminOrderExpiredNotification $job): bool => $job->effectId === $expiredEffect->id,
        );

        $pendingNotifiedAt = $repairedPending->admin_pending_order_notified_at;
        Queue::fake();
        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])
            ->assertSuccessful();
        $this->assertTrue($pendingNotifiedAt->equalTo($pendingOrder->fresh()->admin_pending_order_notified_at));
        Queue::assertNotPushed(
            SendAdminOrderPendingNotification::class,
            fn (SendAdminOrderPendingNotification $job): bool => $job->effectId === $pendingEffect->id,
        );
        Queue::assertNotPushed(
            SendAdminOrderPaidNotification::class,
            fn (SendAdminOrderPaidNotification $job): bool => $job->effectId === $paidEffect->id,
        );
        Queue::assertNotPushed(
            SendAdminOrderExpiredNotification::class,
            fn (SendAdminOrderExpiredNotification $job): bool => $job->effectId === $expiredEffect->id,
        );
    }

    public function test_recovery_preserves_recorded_admin_pending_cleanup_projection(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $effect = app(TelegramOutboundEffectService::class)
            ->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);
        $this->assertNotNull($effect);
        $this->finalizeSentEffect($effect, '904');

        $deletedAt = now()->subMinute()->startOfSecond();
        $order->forceFill(['admin_pending_order_notification_deleted_at' => $deletedAt])->save();
        Queue::fake();
        Http::preventStrayRequests();

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $repaired = $order->fresh();
        $this->assertNotNull($repaired->admin_pending_order_notified_at);
        $this->assertSame('999', $repaired->admin_pending_order_notification_chat_id);
        $this->assertSame(904, $repaired->admin_pending_order_notification_message_id);
        $this->assertTrue($deletedAt->equalTo($repaired->admin_pending_order_notification_deleted_at));
        Queue::assertNotPushed(SendAdminOrderPendingNotification::class);
    }

    public function test_recovery_repairs_only_the_latest_sent_admin_order_effect_version(): void
    {
        $this->configureAdminTarget();
        Queue::fake();

        $order = $this->checkoutOrder();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $firstEffect = $outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);
        $this->assertNotNull($firstEffect);
        $this->finalizeSentEffect($firstEffect, '905');

        $secondEffect = TelegramOutboundEffect::factory()->create([
            'effect_key' => $firstEffect->effect_key.':resend:v2',
            'effect_group_key' => $firstEffect->effect_group_key,
            'supersedes_effect_id' => $firstEffect->id,
            'sequence' => 2,
            'effect_type' => TelegramOutboundEffectService::TYPE_ADMIN_PENDING,
            'source_type' => Order::class,
            'source_id' => $order->id,
            'target_type' => 'admin',
            'telegram_chat_id' => '999',
            'queue' => 'notifications',
            'telegram_method' => 'sendMessage',
            'template_version' => TelegramOutboundEffectService::TEMPLATE_ADMIN_ORDER_PENDING,
            'state' => TelegramOutboundEffectState::Pending,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'outcome_metadata' => [
                'delivery_context' => 'explicit_resend',
                'duplicate_risk_acknowledged' => true,
            ],
        ]);
        $secondFinalized = $this->finalizeSentEffect($secondEffect, '906');

        Queue::fake();
        Http::preventStrayRequests();

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $repaired = $order->fresh();
        $this->assertSame(906, $repaired->admin_pending_order_notification_message_id);
        $this->assertTrue($secondFinalized->sent_at->equalTo($repaired->admin_pending_order_notified_at));
        Queue::assertNotPushed(SendAdminOrderPendingNotification::class);
    }

    public function test_recovery_leaves_unknown_and_manual_review_sales_proof_effects_untouched(): void
    {
        Queue::fake();
        $rows = [];

        foreach ([
            'unknown' => [
                'post_status' => SalesProofPost::STATUS_UNKNOWN,
                'effect_state' => TelegramOutboundEffectState::Unknown,
            ],
            'manual_review' => [
                'post_status' => SalesProofPost::STATUS_MANUAL_REVIEW,
                'effect_state' => TelegramOutboundEffectState::ManualReview,
            ],
        ] as $case) {
            $order = Order::factory()->create();
            $post = SalesProofPost::create([
                'order_id' => $order->id,
                'status' => $case['post_status'],
                'attempts' => 2,
                'last_error' => 'requires operator review',
            ]);
            $effect = TelegramOutboundEffect::factory()->create([
                'effect_key' => 'sales-proof-recovery:'.$order->id,
                'effect_group_key' => 'sales-proof-recovery:'.$order->id,
                'effect_type' => TelegramOutboundEffectService::TYPE_SALES_PROOF,
                'source_type' => Order::class,
                'source_id' => (string) $order->id,
                'target_type' => 'store_channel',
                'telegram_chat_id' => '-100123',
                'queue' => 'notifications',
                'telegram_method' => 'sendPhoto',
                'template_version' => TelegramOutboundEffectService::TEMPLATE_SALES_PROOF,
                'state' => $case['effect_state'],
                'attempts' => 2,
                'last_error' => 'requires operator review',
            ]);
            $rows[] = [$post, $effect, $case];
        }

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        foreach ($rows as [$post, $effect, $case]) {
            $this->assertSame($case['post_status'], $post->fresh()->status);
            $this->assertSame($case['effect_state'], $effect->fresh()->state);
        }
        Queue::assertNotPushed(PublishSalesProofPost::class);
    }

    public function test_recovery_repairs_a_late_manual_payment_proof_without_changing_payment_evidence(): void
    {
        $this->configureAdminTarget();
        Queue::fake();
        [$order, $payment] = $this->manualProof();
        $order->forceFill([
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Expired,
        ])->save();
        $payment->forceFill([
            'method' => 'BINANCE_PAY_ID',
            'status' => PaymentStatus::Expired,
        ])->save();

        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordManualPaymentProof($order->fresh(), $payment->fresh());
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $claimed = $ledger->claim((string) $effect->getKey());
        $this->assertNotNull($claimed);
        $finalized = $ledger->finalizeSent(
            (string) $effect->getKey(),
            (string) $claimed->claim_token,
            '902',
        );
        $this->assertNotNull($finalized);

        $this->artisan('telegram:recover-outbound', ['--chunk' => 1])
            ->assertSuccessful();

        $repairedPayment = $payment->fresh();
        $this->assertSame(PaymentStatus::Expired, $repairedPayment->status);
        $this->assertSame(OrderStatus::Expired, $order->fresh()->order_status);
        $this->assertTrue($effect->fresh()->outcome_metadata['late_evidence']);
        $this->assertNotNull($repairedPayment->payment_proof_forwarded_at);
        Queue::assertNotPushed(ForwardManualPaymentProof::class);
    }

    public function test_manual_payment_proof_ambiguous_delivery_becomes_unknown_without_a_duplicate_forward(): void
    {
        $this->configureAdminTarget();
        $sendCount = 0;
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*/sendPhoto' => function () use (&$sendCount): never {
                $sendCount++;
                throw new ConnectionException('connection closed after Telegram accepted the request');
            },
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        [$order, $payment] = $this->manualProof();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordManualPaymentProof($order, $payment);

        $pipeline = app(ManualPaymentProofDeliveryPipeline::class);
        $pipeline->deliver($effect);
        $pipeline->deliver($effect->fresh());

        $freshEffect = $effect->fresh();
        $this->assertSame(TelegramOutboundEffectState::Unknown, $freshEffect->state);
        $this->assertSame('telegram_transport_ambiguous', $freshEffect->last_error_code);
        $this->assertNull($payment->fresh()->payment_proof_forwarded_at);
        $this->assertSame(1, $sendCount);
        $this->assertStringNotContainsString(
            'proof-file-secret',
            json_encode(app(TelegramOutboundEffectService::class)->reviewSummary($freshEffect), JSON_THROW_ON_ERROR),
        );
    }

    #[DataProvider('invalidManualProofTelegramResponses')]
    public function test_invalid_manual_payment_proof_telegram_responses_are_not_marked_sent(
        array $response,
        TelegramOutboundEffectState $expectedState,
    ): void {
        $this->configureAdminTarget();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*/sendPhoto' => Http::response($response)]);
        [$order, $payment] = $this->manualProof();
        $outboundEffects = app(TelegramOutboundEffectService::class);
        $effect = $outboundEffects->recordManualPaymentProof($order, $payment);

        try {
            app(ManualPaymentProofDeliveryPipeline::class)->deliver($effect);
        } catch (\Throwable) {
            // Queue workers retry definite delivery failures through the job.
        }

        $this->assertSame($expectedState, $effect->fresh()->state);
        $this->assertSame(
            $expectedState === TelegramOutboundEffectState::Unknown
                ? 'telegram_transport_ambiguous'
                : 'telegram_delivery_failed',
            $effect->fresh()->last_error_code,
        );
        $this->assertNull($payment->fresh()->payment_proof_forwarded_at);
    }

    /**
     * Issue #270 families must bound definite-failure retries like every other
     * durable family: three delivery attempts, then one terminal failure.
     *
     * Without a family attempt limit the effect stayed claimable, so a
     * permanent Telegram rejection (for example `ok:false` because the bot was
     * blocked) was re-dispatched by `telegram:recover-outbound` forever.
     */
    #[DataProvider('issue270NotificationFamilies')]
    public function test_issue_270_notification_families_become_terminal_after_three_definite_failures(
        string $family,
        string $effectType,
        string $exhaustedCode,
        string $jobClass,
    ): void {
        $this->configureAdminTarget();
        Queue::fake();

        [$effect, $pipeline, $order, $payment] = $this->materializeIssue270Family($family);
        $this->assertSame($effectType, $effect->effect_type);

        $sends = 0;
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*/'.$effect->telegram_method => function () use (&$sends) {
                $sends++;

                return Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user']);
            },
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        for ($round = 0; $round < 6 && (int) $effect->fresh()->attempts < 3; $round++) {
            TelegramOutboundEffect::query()
                ->whereKey($effect->getKey())
                ->update(['next_attempt_at' => now()->subMinute()]);

            try {
                $pipeline->deliver($effect->fresh());
            } catch (\Throwable) {
                // Queue workers retry definite failures through the job.
            }
        }

        $failed = $effect->fresh();
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);

        $this->assertSame(3, (int) $failed->attempts);
        $this->assertSame(3, $sends);
        $this->assertSame(TelegramOutboundEffectState::Failed, $failed->state);
        $this->assertSame($exhaustedCode, $failed->last_error_code);
        $this->assertNull($failed->next_attempt_at);
        $this->assertTrue($ledger->isTerminalFailure($failed));
        $this->assertFalse($ledger->isDispatchable($failed));
        $this->assertSame(
            null,
            $payment !== null
                ? $payment->fresh()->payment_proof_forwarded_at
                : $order?->fresh()->{$this->issue270ProjectionColumn($effectType)},
        );

        // A terminal effect stays terminal: two more due rounds must not send.
        for ($round = 0; $round < 2; $round++) {
            TelegramOutboundEffect::query()
                ->whereKey($effect->getKey())
                ->update(['next_attempt_at' => now()->subMinute()]);

            try {
                $pipeline->deliver($effect->fresh());
            } catch (\Throwable) {
                // Claiming a terminal effect is a no-op, so nothing throws.
            }
        }

        $this->assertSame(3, $sends);
        $this->assertSame(3, (int) $effect->fresh()->attempts);

        Queue::fake();
        TelegramOutboundEffect::query()
            ->whereKey($effect->getKey())
            ->update(['next_attempt_at' => now()->subMinute()]);

        $this->artisan('telegram:recover-outbound', ['--chunk' => 25])->assertSuccessful();

        Queue::assertNotPushed(
            $jobClass,
            fn (object $job): bool => ($job->effectId ?? null) === $effect->id,
        );
        $this->assertSame(3, $sends);
        $this->assertSame(3, (int) $effect->fresh()->attempts);
    }

    private function configureAdminTarget(): void
    {
        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'admin_telegram_chat_id' => '999',
            'is_active' => true,
        ]);
    }

    private function finalizeSentEffect(TelegramOutboundEffect $effect, string $messageId): TelegramOutboundEffect
    {
        $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
        $claimed = $ledger->claim((string) $effect->getKey());
        if ($claimed === null) {
            $this->fail('The outbound effect could not be claimed for the regression setup.');
        }

        $finalized = $ledger->finalizeSent(
            (string) $effect->getKey(),
            (string) $claimed->claim_token,
            $messageId,
        );
        if ($finalized === null) {
            $this->fail('The outbound effect could not be finalized for the regression setup.');
        }

        return $finalized;
    }

    private function checkoutOrder($paymentIntent = null, int $telegramId = 12345, bool $managed = true): Order
    {
        $customer = Customer::factory()->create(['telegram_id' => $telegramId, 'username' => 'buyer'.$telegramId]);
        $product = Product::factory()->create(['stock' => 2, 'reserved_stock' => 0]);
        if ($managed) {
            // Ordinary checkout allocates a real credential unit. Tests about
            // missing-credential review opt out explicitly.
            ProductStockItem::create([
                'product_id' => $product->id,
                'secret' => 'lifecycle-order@example.test|password',
            ]);
        }
        $cart = app(CartService::class)->activeCartFor($customer);
        app(CartService::class)->addItem($cart, $product, 1);

        return app(OrderCheckoutService::class)->checkout(
            $cart,
            $paymentIntent ?? CheckoutPaymentIntents::manualQris(),
        );
    }

    /** @return array{0: Order, 1: Payment} */
    private function manualProof(): array
    {
        $customer = Customer::factory()->create(['telegram_id' => 12345, 'username' => 'buyer', 'locale' => 'id']);
        $order = Order::factory()->for($customer)->create();
        $payment = Payment::factory()->for($order)->create([
            'provider' => 'manual',
            'method' => 'QR_MANUAL',
            'status' => PaymentStatus::Pending,
            'payment_proof_file_id' => 'proof-file-secret',
            'payment_proof_submitted_at' => now(),
        ]);

        return [$order->fresh(['customer', 'orderItems']), $payment->fresh()];
    }

    /**
     * @return array{0: TelegramOutboundEffect, 1: AdminOrderNotificationDeliveryPipeline|ManualPaymentProofDeliveryPipeline, 2: ?Order, 3: ?Payment}
     */
    private function materializeIssue270Family(string $family): array
    {
        if ($family === 'proof') {
            [$order, $payment] = $this->manualProof();

            $effect = app(TelegramOutboundEffectService::class)->recordManualPaymentProof($order, $payment);
            if ($effect === null) {
                $this->fail('The manual payment proof effect could not be materialized.');
            }

            return [$effect, app(ManualPaymentProofDeliveryPipeline::class), null, $payment];
        }

        $order = $this->checkoutOrder();

        if ($family === 'paid') {
            app(OrderStateMachine::class)->applyPaymentPaid($order->payments()->sole());
            $this->travel(120)->seconds();
        } elseif ($family === 'expired') {
            $order->forceFill(['expires_at' => now()->subMinute()])->save();
            $order->payments()->sole()->update(['expired_at' => now()->subMinute()]);
            app(OrderStateMachine::class)->applyPendingExpiry($order->fresh());
        }

        $effectType = match ($family) {
            'pending' => TelegramOutboundEffectService::TYPE_ADMIN_PENDING,
            'paid' => TelegramOutboundEffectService::TYPE_ADMIN_PAID,
            'expired' => TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED,
            default => $this->fail('Unknown issue #270 notification family.'),
        };
        $effect = app(TelegramOutboundEffectService::class)->forOrder($order->id, $effectType);
        if ($effect === null) {
            $this->fail('The admin Order notification effect could not be materialized.');
        }

        return [$effect, app(AdminOrderNotificationDeliveryPipeline::class), $order, null];
    }

    private function issue270ProjectionColumn(string $effectType): string
    {
        return match ($effectType) {
            TelegramOutboundEffectService::TYPE_ADMIN_PENDING => 'admin_pending_order_notified_at',
            TelegramOutboundEffectService::TYPE_ADMIN_PAID => 'admin_paid_order_notified_at',
            TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED => 'admin_expired_order_notified_at',
            default => $this->fail('Unknown issue #270 notification family.'),
        };
    }

    /** @return iterable<string, array{array<string, mixed>, TelegramOutboundEffectState}> */
    public static function invalidAdminNotificationTelegramResponses(): iterable
    {
        yield 'ok false with numeric result' => [['ok' => false, 'result' => ['message_id' => 901]], TelegramOutboundEffectState::Failed];
        yield 'ok false without result' => [['ok' => false], TelegramOutboundEffectState::Failed];
        yield 'accepted without result' => [['ok' => true], TelegramOutboundEffectState::Unknown];
        yield 'accepted with empty result' => [['ok' => true, 'result' => []], TelegramOutboundEffectState::Unknown];
        yield 'zero' => [['ok' => true, 'result' => ['message_id' => 0]], TelegramOutboundEffectState::Unknown];
        yield 'negative' => [['ok' => true, 'result' => ['message_id' => -1]], TelegramOutboundEffectState::Unknown];
        yield 'fractional' => [['ok' => true, 'result' => ['message_id' => 1.5]], TelegramOutboundEffectState::Unknown];
        yield 'empty' => [['ok' => true, 'result' => ['message_id' => '']], TelegramOutboundEffectState::Unknown];
        yield 'non numeric' => [['ok' => true, 'result' => ['message_id' => 'invalid']], TelegramOutboundEffectState::Unknown];
    }

    /** @return iterable<string, array{array<string, mixed>, TelegramOutboundEffectState}> */
    public static function invalidManualProofTelegramResponses(): iterable
    {
        yield 'ok false with numeric result' => [['ok' => false, 'result' => ['message_id' => 901]], TelegramOutboundEffectState::Failed];
        yield 'ok false without result' => [['ok' => false], TelegramOutboundEffectState::Failed];
        yield 'accepted without result' => [['ok' => true], TelegramOutboundEffectState::Unknown];
        yield 'accepted with empty result' => [['ok' => true, 'result' => []], TelegramOutboundEffectState::Unknown];
        yield 'zero' => [['ok' => true, 'result' => ['message_id' => 0]], TelegramOutboundEffectState::Unknown];
        yield 'negative' => [['ok' => true, 'result' => ['message_id' => -1]], TelegramOutboundEffectState::Unknown];
        yield 'fractional' => [['ok' => true, 'result' => ['message_id' => 1.5]], TelegramOutboundEffectState::Unknown];
        yield 'empty' => [['ok' => true, 'result' => ['message_id' => '']], TelegramOutboundEffectState::Unknown];
        yield 'non numeric' => [['ok' => true, 'result' => ['message_id' => 'invalid']], TelegramOutboundEffectState::Unknown];
    }

    /** @return iterable<string, array{string, string, string, class-string}> */
    public static function issue270NotificationFamilies(): iterable
    {
        yield 'pending admin notification' => [
            'pending',
            TelegramOutboundEffectService::TYPE_ADMIN_PENDING,
            'admin_order_pending_notification_attempts_exhausted',
            SendAdminOrderPendingNotification::class,
        ];
        yield 'paid admin notification' => [
            'paid',
            TelegramOutboundEffectService::TYPE_ADMIN_PAID,
            'admin_order_paid_notification_attempts_exhausted',
            SendAdminOrderPaidNotification::class,
        ];
        yield 'expired admin notification' => [
            'expired',
            TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED,
            'admin_order_expired_notification_attempts_exhausted',
            SendAdminOrderExpiredNotification::class,
        ];
        yield 'manual payment proof' => [
            'proof',
            TelegramOutboundEffectService::TYPE_MANUAL_PAYMENT_PROOF,
            'manual_payment_proof_attempts_exhausted',
            ForwardManualPaymentProof::class,
        ];
    }
}
