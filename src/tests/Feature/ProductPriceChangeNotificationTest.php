<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\UserRole;
use App\Jobs\SendProductPriceChangeNotifications;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductPriceChangeEvent;
use App\Models\ProductPriceChangeNotificationRecipient;
use App\Models\StoreChannelSetting;
use App\Models\TelegramOutboundEffect;
use App\Models\TelegramUiIcon;
use App\Models\User;
use App\Services\Telegram\ProductPriceChangeNotificationService;
use App\Services\Telegram\TelegramOutboundEffectLedgerProtocol;
use App\Services\Telegram\TelegramUiIcons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ProductPriceChangeNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = '-100555';

    private array $telegramResponse = ['ok' => true, 'result' => ['message_id' => 123]];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.telegram.token', 'bot-token');
        Http::fake(['https://api.telegram.org/*/sendMessage' => fn () => Http::response($this->telegramResponse)]);
        Queue::fake();
    }

    #[DataProvider('priceChanges')]
    public function test_admin_price_change_posts_once_to_the_log_group_without_customer_dms(
        int $newPrice,
        ?string $newUsdt,
        string $title,
        string $changedPrices,
        ?int $oldUsdt = 2_500_000,
    ): void {
        $this->configureGroup();
        Customer::factory()->count(3)->create();
        $tag = TelegramUiIcon::query()->where('key', 'message.price_tag')->sole();
        $tag->update(['custom_emoji_id' => '5368324170671202288']);
        $this->assertTrue(app(TelegramUiIcons::class)->messageCopyIcons()->contains('id', $tag->id));
        $usdtIcon = TelegramUiIcon::query()->where('key', 'message.crypto')->sole();
        $usdtIcon->update(['custom_emoji_id' => '5368324170671202289']);
        $this->assertTrue(app(TelegramUiIcons::class)->messageCopyIcons()->contains('id', $usdtIcon->id));
        $product = $this->availableProduct();
        $product->update(['icon' => '🧩', 'custom_emoji_id' => '5368324170671202286', 'usdt_price_amount' => $oldUsdt]);
        $this->updatePrice($product, $newPrice, $newUsdt)->assertRedirect();

        $event = ProductPriceChangeEvent::query()->sole();
        $product->update(['icon' => '🧾', 'custom_emoji_id' => '5368324170671202287']);
        Queue::assertPushedOn('telegram-broadcast', SendProductPriceChangeNotifications::class);
        $this->runJob($event);
        $this->runJob($event);

        $this->assertDatabaseCount('product_price_change_notification_recipients', 0);
        $effect = $event->outboundEffects()->sole();
        $this->assertSame('store_log_group', $effect->target_type);
        $this->assertSame(TelegramOutboundEffectState::Sent, $effect->state);
        Http::assertSentCount(1);
        $request = Http::recorded()->sole()[0];
        $this->assertSame(self::GROUP, (string) $request['chat_id']);
        $this->assertSame(
            "🏷️ {$title}\n──────────────\n\n🧩 Gemini Pro\n\n{$changedPrices}\n\nExisting orders keep their previous price.",
            $request['text'],
        );
        $icons = array_column($request['entities'] ?? [], 'custom_emoji_id');
        $this->assertContains('5368324170671202286', $icons);
        $this->assertContains('5368324170671202288', $icons);
        $this->assertSame(str_contains($changedPrices, 'USDT:'), in_array('5368324170671202289', $icons, true));
        $button = $request['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame('primary', $button['style']);
        $this->assertStringContainsString('start=product_'.$product->id, $button['url']);
        $this->assertArrayNotHasKey('callback_data', $button);
    }

    public static function priceChanges(): iterable
    {
        yield 'IDR and USDT decrease' => [25000, '2.00', 'Price Drop', "💵 QRIS: Rp30.000 → Rp25.000\n💎 USDT: 2.5 USDT → 2 USDT"];
        yield 'USDT-only decrease' => [30000, '2.00', 'Price Drop', '💎 USDT: 2.5 USDT → 2 USDT'];
        yield 'IDR-only increase' => [35000, '2.50', 'Price Increase', '💵 QRIS: Rp30.000 → Rp35.000'];
        yield 'IDR-only decrease' => [25000, '2.50', 'Price Drop', '💵 QRIS: Rp30.000 → Rp25.000'];
        yield 'both increase' => [35000, '3.00', 'Price Increase', "💵 QRIS: Rp30.000 → Rp35.000\n💎 USDT: 2.5 USDT → 3 USDT"];
        yield 'unequal directions' => [25000, '3.00', 'Price Update', "💵 QRIS: Rp30.000 → Rp25.000\n💎 USDT: 2.5 USDT → 3 USDT"];
        yield 'USDT enabled' => [30000, '2.00', 'Price Update', '💎 USDT: Now available at 2 USDT', null];
        yield 'USDT disabled' => [30000, null, 'Price Update', '💎 USDT: No longer available.'];
    }

    public function test_price_update_without_a_log_group_does_not_fall_back_or_backfill_after_activation(): void
    {
        $this->configureGroup(null);
        Customer::factory()->create(['telegram_id' => '9001']);
        $product = $this->availableProduct();
        $this->updatePrice($product, 25000, '2.00')->assertRedirect();
        $this->assertSame(25000, $product->fresh()->price_amount);
        $this->configureGroup();

        $this->artisan('telegram:recover-outbound')->assertSuccessful();

        $this->assertDatabaseCount('product_price_change_events', 0);
        Queue::assertNotPushed(SendProductPriceChangeNotifications::class);
        Http::assertNothingSent();
    }

    public function test_stale_jobs_cannot_send_dm_or_channel_effects_or_build_a_new_audience(): void
    {
        $this->configureGroup();
        [$event, $recipient] = $this->legacyEvent();
        $dm = $this->legacyEffect($recipient, 'price_change.notification_recipient', 'customer');
        $channel = $this->legacyEffect($event, 'price_change.store_channel', 'store_channel');
        $missing = ProductPriceChangeEvent::create($event->only(['product_id', 'product_name', 'old_price_amount', 'new_price_amount']) + ['event_key' => (string) str()->uuid()]);

        $this->runJob($event);
        $this->runJob($missing);
        $this->artisan('telegram:recover-outbound')->assertSuccessful();

        Queue::assertNotPushed(SendProductPriceChangeNotifications::class);
        Http::assertNothingSent();
        $this->assertDatabaseCount('product_price_change_notification_recipients', 1);
        $this->assertSame(0, $dm->fresh()->attempts);
        $this->assertSame(0, $channel->fresh()->attempts);
        $this->assertDatabaseMissing('telegram_outbound_effects', ['source_type' => ProductPriceChangeEvent::class, 'source_id' => (string) $missing->id]);
    }

    public function test_cutover_retires_legacy_pending_retry_and_review_effects_without_touching_confirmed_or_group_posts(): void
    {
        $this->configureGroup();
        [$event, $recipient] = $this->legacyEvent();
        $old = [
            $this->legacyEffect($recipient, 'price_change.notification_recipient', 'customer'),
            $this->legacyEffect($recipient, 'price_change.notification_recipient', 'customer', TelegramOutboundEffectState::Failed),
            $this->legacyEffect($recipient, 'price_change.notification_recipient', 'customer', TelegramOutboundEffectState::Unknown),
            $this->legacyEffect($event, 'price_change.store_channel', 'store_channel', TelegramOutboundEffectState::ManualReview),
            $this->legacyEffect($event, 'price_change.store_channel', 'store_channel', TelegramOutboundEffectState::Sending),
        ];
        $sent = $this->legacyEffect($recipient, 'price_change.notification_recipient', 'customer', TelegramOutboundEffectState::Sent);
        $product = $this->availableProduct();
        $this->updatePrice($product, 25000, '2.00')->assertRedirect();
        $new = ProductPriceChangeEvent::query()->where('product_id', $product->id)->sole();
        (require database_path('migrations/2026_12_12_000005_retire_legacy_price_notification_targets.php'))->up();

        foreach ($old as $effect) {
            $effect->refresh();
            $this->assertSame(TelegramOutboundEffectState::Failed, $effect->state);
            $this->assertSame('price_change_legacy_target_retired', $effect->last_error_code);
            $this->assertNull($effect->next_attempt_at);
            $this->assertNull($effect->claim_token);
        }
        $this->assertSame(TelegramOutboundEffectState::Sent, $sent->fresh()->state);
        $this->runJob($event);
        $this->runJob($new);
        Http::assertSentCount(1);
        $this->assertSame(self::GROUP, (string) Http::recorded()->sole()[0]['chat_id']);
    }

    #[DataProvider('changedTargets')]
    public function test_queued_group_post_is_not_sent_to_an_old_or_replacement_group(?string $replacement): void
    {
        $this->configureGroup();
        $this->updatePrice($this->availableProduct(), 25000, '2.00')->assertRedirect();
        $event = ProductPriceChangeEvent::query()->sole();
        $this->configureGroup($replacement);
        $this->runJob($event);

        Http::assertNothingSent();
        $effect = $event->outboundEffects()->sole();
        $this->assertSame(TelegramOutboundEffectState::Failed, $effect->state);
        $this->assertSame('price_change_log_group_unavailable', $effect->last_error_code);
        $this->assertNull($effect->next_attempt_at);
    }

    public static function changedTargets(): iterable
    {
        yield 'disabled' => [null];
        yield 'replaced' => ['-100777'];
    }

    public function test_recovery_requeues_a_pending_group_post_but_does_not_resend_an_expired_lease(): void
    {
        $this->configureGroup();
        $this->updatePrice($this->availableProduct(), 25000, '2.00')->assertRedirect();
        $event = ProductPriceChangeEvent::query()->sole();
        $effect = $event->outboundEffects()->sole();
        Queue::fake();
        $this->artisan('telegram:recover-outbound')->assertSuccessful();
        Queue::assertPushed(SendProductPriceChangeNotifications::class, fn ($job) => $job->eventId === $event->id);

        app(TelegramOutboundEffectLedgerProtocol::class)->claim($effect->id);
        $effect->fresh()->forceFill(['lease_until' => now()->subSecond()])->save();
        Queue::fake();
        $this->artisan('telegram:recover-outbound')->assertSuccessful();

        $this->assertSame(TelegramOutboundEffectState::Unknown, $effect->fresh()->state);
        $this->assertSame(1, $event->fresh()->store_channel_attempts);
        Queue::assertNotPushed(SendProductPriceChangeNotifications::class);
        $this->runJob($event);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidTelegramResponses')]
    public function test_group_post_is_not_marked_sent_without_a_valid_ack(array $response, TelegramOutboundEffectState $state): void
    {
        $this->configureGroup();
        $this->telegramResponse = $response;
        $this->updatePrice($this->availableProduct(), 25000, '2.00')->assertRedirect();
        $event = ProductPriceChangeEvent::query()->sole();
        $this->runJob($event);
        $this->runJob($event);

        $effect = $event->outboundEffects()->sole();
        $this->assertSame($state, $effect->state);
        $this->assertNull($event->fresh()->store_channel_sent_at);
        $this->assertNull($effect->telegram_message_id);
        Http::assertSentCount(1);
    }

    public static function invalidTelegramResponses(): iterable
    {
        yield 'rejected' => [['ok' => false, 'result' => ['message_id' => 901]], TelegramOutboundEffectState::Failed];
        yield 'missing result' => [['ok' => true], TelegramOutboundEffectState::Unknown];
        yield 'invalid message id' => [['ok' => true, 'result' => ['message_id' => 0]], TelegramOutboundEffectState::Unknown];
    }

    public function test_existing_order_and_payment_keep_their_price_snapshots(): void
    {
        $this->configureGroup();
        $product = $this->availableProduct();
        $order = Order::factory()->create(['order_status' => OrderStatus::PendingPayment, 'payment_status' => PaymentStatus::Pending, 'total_amount' => 30000]);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'unit_price' => 30000, 'subtotal' => 30000]);
        Payment::factory()->create(['order_id' => $order->id, 'amount' => 2_500_000, 'currency' => 'USDT', 'status' => PaymentStatus::Pending]);
        $this->updatePrice($product, 35000, '3.00')->assertRedirect();
        $event = ProductPriceChangeEvent::query()->sole();
        $this->assertSame(30000, $event->old_price_amount);
        $this->assertSame(35000, $event->new_price_amount);
        $this->assertSame(30000, $order->fresh()->total_amount);
        $this->assertSame(30000, $order->orderItems()->sole()->unit_price);
        $this->assertSame(2_500_000, $order->payments()->sole()->amount);
    }

    public function test_noop_inactive_or_unavailable_product_does_not_announce(): void
    {
        $this->configureGroup();
        $this->updatePrice($this->availableProduct(), 30000, '2.50')->assertRedirect();
        $unavailable = $this->availableProduct();
        $unavailable->forceFill(['stock' => 0])->save();
        $this->updatePrice($unavailable, 25000, '2.00')->assertRedirect();
        $inactive = $this->availableProduct();
        $inactive->update(['is_active' => false]);
        $this->updatePrice($inactive, 25000, '2.00')->assertRedirect();
        $this->assertDatabaseCount('product_price_change_events', 0);
        Queue::assertNotPushed(SendProductPriceChangeNotifications::class);
    }

    public function test_rolled_back_price_update_cannot_leave_an_announcement(): void
    {
        $this->configureGroup();
        $product = $this->availableProduct();
        try {
            DB::transaction(function () use ($product): void {
                $this->updatePrice($product, 25000, '2.00')->assertRedirect();

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('force rollback', $exception->getMessage());
        }

        $this->assertSame(30000, $product->fresh()->price_amount);
        $this->assertDatabaseCount('product_price_change_events', 0);
        $this->assertDatabaseCount('telegram_outbound_effects', 0);
    }

    public function test_uploaded_replacement_image_is_removed_when_product_update_transaction_rolls_back(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('products/old.webp', 'old');
        $product = $this->availableProduct();
        $product->update(['image_path' => 'products/old.webp']);
        $this->mock(ProductPriceChangeNotificationService::class, function ($mock): void {
            $mock->shouldReceive('createEventForCommittedUpdate')->once()->andThrow(new RuntimeException('force rollback after image path update'));
        });

        $this->updatePrice($product, 25000, '2.00', ['image' => UploadedFile::fake()->image('replacement.png', 800, 800)])->assertServerError();

        $this->assertSame('products/old.webp', $product->fresh()->image_path);
        Storage::disk('public')->assertExists('products/old.webp');
        $this->assertCount(1, Storage::disk('public')->files('products'));
    }

    private function configureGroup(?string $chatId = self::GROUP): void
    {
        StoreChannelSetting::query()->firstOrNew(['singleton_key' => StoreChannelSetting::SINGLETON_KEY])->forceFill([
            'telegram_chat_id' => '-100123',
            'log_group_chat_id' => $chatId,
            'log_group_activated_at' => $chatId === null ? null : now()->subMinute(),
        ])->save();
    }

    private function updatePrice(Product $product, int $idr, ?string $usdt, array $extra = [])
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->from('/admin?tab=produk')
            ->patch(route('admin.products.update', $product), $extra + [
                'name' => $product->name, 'price_amount' => (string) $idr, 'usdt_price_amount' => $usdt,
                'description' => $product->description, 'is_active' => $product->is_active ? '1' : '0',
            ]);
    }

    private function availableProduct(): Product
    {
        return Product::factory()->create(['name' => 'Gemini Pro', 'price_amount' => 30000, 'usdt_price_amount' => 2_500_000, 'stock' => 2, 'reserved_stock' => 0, 'is_active' => true]);
    }

    private function runJob(ProductPriceChangeEvent $event): void
    {
        (new SendProductPriceChangeNotifications($event->id))->handle(app(ProductPriceChangeNotificationService::class));
    }

    private function legacyEvent(): array
    {
        $product = $this->availableProduct();
        $event = ProductPriceChangeEvent::create([
            'product_id' => $product->id, 'product_name' => $product->name, 'event_key' => (string) str()->uuid(),
            'old_price_amount' => 30000, 'new_price_amount' => 25000,
        ]);
        $customer = Customer::factory()->create(['telegram_id' => '9001']);
        $recipient = ProductPriceChangeNotificationRecipient::create(['event_id' => $event->id, 'customer_id' => $customer->id, 'telegram_id' => '9001', 'locale' => 'id']);

        return [$event, $recipient];
    }

    private function legacyEffect(ProductPriceChangeEvent|ProductPriceChangeNotificationRecipient $source, string $type, string $target, TelegramOutboundEffectState $state = TelegramOutboundEffectState::Pending): TelegramOutboundEffect
    {
        return TelegramOutboundEffect::query()->create([
            'effect_key' => (string) str()->uuid(), 'effect_type' => $type, 'source_type' => $source::class, 'source_id' => (string) $source->getKey(),
            'target_type' => $target, 'telegram_chat_id' => $target === 'customer' ? '9001' : '-100123',
            'queue' => 'telegram-broadcast', 'telegram_method' => 'sendMessage', 'template_version' => 'legacy-price:v1',
            'state' => $state, 'attempts' => 0,
            'next_attempt_at' => in_array($state, [TelegramOutboundEffectState::Pending, TelegramOutboundEffectState::Failed], true) ? now() : null,
            'claim_token' => $state === TelegramOutboundEffectState::Sending ? (string) str()->uuid() : null,
            'lease_until' => $state === TelegramOutboundEffectState::Sending ? now()->addMinute() : null,
            'sent_at' => $state === TelegramOutboundEffectState::Sent ? now() : null,
        ]);
    }
}
