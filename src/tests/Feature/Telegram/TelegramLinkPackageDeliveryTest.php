<?php

namespace Tests\Feature\Telegram;

use App\Enums\OrderDeliveryFormat;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\UserRole;
use App\Exceptions\InvalidCheckout;
use App\Jobs\SendTelegramReceipt;
use App\Jobs\SendTelegramReceiptTxt;
use App\Models\Customer;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\TelegramOutboundEffect;
use App\Models\TelegramUiIcon;
use App\Models\User;
use App\Services\Admin\AdminProductWorkspaceData;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\Catalog\CatalogBrowse;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use App\Services\Telegram\ReceiptDeliveryPipeline;
use App\Services\Telegram\ReceiptTxtDeliveryPipeline;
use App\Services\Telegram\TelegramOutboundEffectReviewService;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LinkPackageInvoice;
use Tests\Support\TelegramBotTestSupport;

final class TelegramLinkPackageDeliveryTest extends TelegramBotTestSupport
{
    public function test_owner_can_open_a_plan_only_in_the_store_bot_and_stale_selection_is_rechecked(): void
    {
        Queue::fake();
        $family = ProductFamily::factory()->create(['name' => 'Fixture Family']);
        $product = Product::factory()->for($family, 'family')->create([
            'name' => 'Fixture Plan',
            'manual_stock' => true,
            'stock' => 3,
        ]);
        $customer = Customer::factory()->create();
        $browse = app(CatalogBrowse::class);
        $url = route('admin.products.update', $product);
        $fields = fn () => [
            'workspace_section' => 'detail',
            'workspace_version' => app(AdminProductWorkspaceData::class)->version($product->fresh(), 'detail'),
            'delivery_format' => OrderDeliveryFormat::LinkPackage->value,
            'link_package_origins_input' => LinkPackageInvoice::ORIGIN,
        ];
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $this->actingAs($owner)->patchJson($url, $fields())->assertOk();
        $this->assertFalse($product->fresh()->link_package_store_bot_enabled);
        $this->assertSame([], $browse->allPublicEntries(storeBot: true));
        $this->assertCheckoutBlocked($customer, $product, 'before-activation');

        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->patchJson($url, $fields() + ['link_package_store_bot_enabled' => true])->assertForbidden();
        $this->actingAs($owner)->patchJson($url, $fields() + ['link_package_store_bot_enabled' => true])
            ->assertOk()->assertJsonPath('workspace.product.link_package_store_bot_enabled', true);
        $this->get(route('admin.products.workspace', $product))->assertOk()->assertSee('Jual Paket Link ini di Store Bot');
        $this->assertCount(1, $browse->showPublicFamily($family, storeBot: true)->members);
        $this->assertSame([], $browse->allPublicEntries());
        $this->assertFalse(Product::query()->customerApiVisible(true)->whereKey($product->id)->exists());
        $this->get(route('storefront.products.show', $product))->assertNotFound();

        $order = app(OrderCheckoutService::class)->checkoutTelegramDirect(
            $customer, $product->fresh(), 2, 'fixture-store-bot-package', CheckoutPaymentIntents::manualQris(),
        );
        $this->assertTrue($order->orderItems()->sole()->isLinkPackage());
        $this->assertSame(2, $product->fresh()->reserved_stock);

        $this->actingAs($owner)->patchJson($url, $fields() + ['link_package_store_bot_enabled' => false])->assertOk();
        $this->assertCheckoutBlocked($customer, $product, 'stale-selection');
        $this->assertTrue($order->orderItems()->sole()->isLinkPackage());
    }

    public function test_paid_to_ready_receipt_and_owned_detail_render_grouped_actions_and_custom_icons(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $this->fakeTelegramHttp();
        $order = LinkPackageInvoice::make(2, paid: false);
        $order->customer->update(['locale' => 'id']);
        $icon = TelegramUiIcon::query()->buttonSlots()->where('key', 'menu.link_mobile')->sole();
        $icon->update(['custom_emoji_id' => '5960743231031390225']);
        $order = app(OrderLifecycle::class)->applyManualCompletion($order)->order;
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(OrderStatus::Processing, $order->order_status);
        Queue::assertPushed(SendTelegramReceipt::class, fn ($job) => $job->orderId === $order->id);

        $effects = app(TelegramOutboundEffectService::class);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        $pending = $effects->recordReceipt($order);
        $pipeline->deliver($pending, dispatchNext: false);
        $message = $this->messageRequests()->sole(fn (Request $request) => (string) $request['chat_id'] === (string) $order->customer->telegram_id
            && str_contains($request['text'], 'akses sedang disiapkan'));
        $this->assertSame('Pembayaran diterima — akses sedang disiapkan', $message['text']);
        $this->assertSame('order:'.$order->invoice_number, $this->keyboard($message)[0][0]['callback_data']);
        $this->assertNull($order->fresh()->telegram_receipt_sent_at);
        $this->assertNull($effects->recordReceiptTxtDownload($order, 'pending-link-fixture', $order->customer));

        $longUrl = LinkPackageInvoice::ORIGIN.'/hp/'.str_repeat('x', 1300);
        $this->release($order, $longUrl);
        $ready = $this->readyEffects($order);
        $this->assertCount(2, $ready);
        foreach ($ready as $effect) {
            $pipeline->deliver($effect, dispatchNext: false);
        }

        $messages = $this->messageRequests()->filter(fn (Request $request) => str_contains($request['text'], 'Akses '))->values();
        $this->assertCount(2, $messages);
        foreach ($messages as $index => $request) {
            $this->assertStringContainsString('Paket '.($index + 1), $request['text']);
            $this->assertStringContainsString($order->invoice_number, $request['text']);
            $this->assertStringNotContainsString(LinkPackageInvoice::ORIGIN, $request['text']);
            foreach ($this->keyboard($request) as $row) {
                $this->assertCount(1, $row);
                $this->assertSame('primary', $row[0]['style']);
            }
        }
        $first = array_column($this->keyboard($messages[0]), 0);
        $this->assertSame($longUrl, $first[0]['url']);
        $this->assertSame('5960743231031390225', $first[0]['icon_custom_emoji_id']);
        $this->assertSame('💻 Buka di PC / Laptop', $first[1]['text']);
        $this->assertSame('📺 Aktivasi Smart TV', $first[2]['text']);
        $second = array_column($this->keyboard($messages[1]), 0);
        $this->assertSame('📺 Buka di TV', $second[1]['text']);
        $this->assertStringNotContainsString($longUrl, json_encode($this->readyEffects($order), JSON_THROW_ON_ERROR));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendDocument'));

        $buyerChat = (int) $order->customer->telegram_id;
        $this->postTelegramWebhook($this->callbackUpdate(7501, 'fixture-details', 'order:'.$order->invoice_number, chatId: $buyerChat))->assertOk();
        $detail = $this->messageRequests()->last();
        $this->assertSame('txt:request:'.$order->id, $this->keyboard($detail)[2][0]['callback_data']);
        $this->assertSame((string) $buyerChat, (string) $detail['chat_id']);
    }

    public function test_rejected_url_uses_safe_detail_and_on_demand_txt_then_rechecks_revocation(): void
    {
        Queue::fake([SendTelegramReceipt::class, SendTelegramReceiptTxt::class]);
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/sendMessage' => fn (Request $request) => str_contains(json_encode($request->data()), 'fixture-link')
                ? Http::response(['ok' => false, 'description' => 'Bad Request: BUTTON_URL_INVALID'], 400)
                : Http::response(['ok' => true, 'result' => ['message_id' => 7502]]),
            'https://api.telegram.org/*/sendDocument' => Http::response(['ok' => true, 'result' => ['message_id' => 7503]]),
        ]);
        $order = LinkPackageInvoice::make(mixed: true);
        $this->release($order, longLegacyAccount: true);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        foreach ($this->readyEffects($order) as $effect) {
            $pipeline->deliver($effect, dispatchNext: false);
        }
        $automatic = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendDocument'))->sole()[0];
        $this->assertStringContainsString('fixture-account-password', $this->telegramRequestField($automatic, 'document'));
        $this->assertStringNotContainsString('fixture-link', $this->telegramRequestField($automatic, 'document'));
        $fallback = $this->messageRequests()->last();
        $this->assertSame('order:'.$order->invoice_number, $this->keyboard($fallback)[0][0]['callback_data']);
        $this->assertStringNotContainsString('fixture-link', json_encode($fallback->data()));

        $buyerChat = (int) $order->customer->telegram_id;
        $stranger = (int) Customer::factory()->create()->telegram_id;
        $this->postTelegramWebhook($this->callbackUpdate(7511, 'foreign-details', 'order:'.$order->invoice_number, chatId: $stranger))->assertOk();
        $this->assertStringNotContainsString('fixture-link', json_encode($this->messageRequests()->last()->data()));

        $this->postTelegramWebhook($this->callbackUpdate(7512, 'owned-details', 'order:'.$order->invoice_number, chatId: $buyerChat))->assertOk();
        $detailFallback = $this->messageRequests()->last();
        $download = $this->keyboard($detailFallback)[0][0]['callback_data'];
        $this->assertSame('txt:request:'.$order->id, $download);
        $this->assertStringNotContainsString('fixture-link', json_encode($detailFallback->data()));
        $this->postTelegramWebhook($this->callbackUpdate(7513, 'foreign-download', $download, chatId: $stranger))->assertOk();
        $this->assertCount(0, $this->txtEffects($order));
        $this->postTelegramWebhook($this->callbackUpdate(7514, 'owned-download', $download, chatId: $buyerChat))->assertOk();

        $txtPipeline = app(ReceiptTxtDeliveryPipeline::class);
        $txtPipeline->deliver($this->txtEffects($order)->sole());
        $requests = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendDocument'));
        $this->assertCount(2, $requests);
        $contents = $this->telegramRequestField($requests->last()[0], 'document');
        $this->assertStringContainsString('/hp/fixture-link-1', $contents);
        $this->assertStringContainsString('Buka di aplikasi.', $contents);
        $this->assertStringNotContainsString('fixture-account-password', $contents);

        $outbound = app(TelegramOutboundEffectService::class);
        $queued = $outbound->recordReceiptTxtDownload($order, 'recheck-retired-link', $order->customer);
        $review = $order->manualFulfillmentReviews()->sole();
        $review->update(['state' => ManualFulfillmentReview::STATE_REFUND_UNCERTAIN]);
        $this->assertNull($outbound->recordReceiptTxtDownload($order, 'pending-refund-link', $order->customer));
        $this->postTelegramWebhook($this->callbackUpdate(7515, 'review-details', 'order:'.$order->invoice_number, chatId: $buyerChat))->assertOk();
        $this->assertStringNotContainsString('fixture-link', json_encode($this->messageRequests()->last()->data()));
        $review->update(['state' => ManualFulfillmentReview::STATE_FULFILLED]);
        $order->orderItems->first(fn ($item) => $item->isLinkPackage())->stockItems()->update(['retired_at' => now()]);
        $this->assertNull($outbound->recordReceiptTxtDownload($order, 'already-retired-link', $order->customer));
        $txtPipeline->deliver($queued);
        $this->assertNotSame(TelegramOutboundEffectState::Sent, $queued->fresh()->state);
        $this->postTelegramWebhook($this->callbackUpdate(7516, 'retired-details', 'order:'.$order->invoice_number, chatId: $buyerChat))->assertOk();
        $this->assertStringNotContainsString('fixture-link', json_encode($this->messageRequests()->last()->data()));
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendDocument')));
    }

    public function test_ambiguous_receipt_stops_the_next_unit_until_existing_manual_review_resolves_it(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $attempts = 0;
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/sendMessage' => static function (Request $request) use (&$attempts) {
                if (str_contains(json_encode($request->data()), 'fixture-link') && ++$attempts === 1) {
                    return Http::response(['ok' => true, 'result' => []]);
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => 7517]]);
            },
        ]);
        $order = LinkPackageInvoice::make(2);
        $this->release($order);
        [$first, $second] = $this->readyEffects($order)->all();
        $pipeline = app(ReceiptDeliveryPipeline::class);
        $pipeline->deliver($first, dispatchNext: false);
        $pipeline->deliver($second, dispatchNext: false);
        $this->assertSame(TelegramOutboundEffectState::Unknown, $first->fresh()->state);
        $this->assertSame(TelegramOutboundEffectState::Pending, $second->fresh()->state);
        $this->assertSame(1, $attempts);

        $this->assertTrue(app(TelegramOutboundEffectReviewService::class)->markSent($first, '7516'));
        $pipeline->deliver($second, dispatchNext: false);
        $this->assertSame(TelegramOutboundEffectState::Sent, $second->fresh()->state);
        $this->assertSame(2, $attempts);
    }

    private function assertCheckoutBlocked(Customer $customer, Product $product, string $key): void
    {
        try {
            app(OrderCheckoutService::class)->checkoutTelegramDirect($customer, $product, 1, $key, CheckoutPaymentIntents::manualQris());
            $this->fail('The closed SKU was sold.');
        } catch (InvalidCheckout $exception) {
            $this->assertSame('Cart contains unavailable product.', $exception->getMessage());
        }
    }

    private function release(Order $order, ?string $longUrl = null, bool $longLegacyAccount = false): void
    {
        $review = $order->manualFulfillmentReviews()->where('state', ManualFulfillmentReview::STATE_PENDING)->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $items = LinkPackageInvoice::inputs($order);
        if ($longUrl !== null) {
            $item = $order->orderItems->first(fn ($item) => $item->isLinkPackage());
            $items[$item->id]['units'][1]['paste'] = "HP: $longUrl\nPC: ".LinkPackageInvoice::ORIGIN."/pc/fixture-link-1\nPairing TV: ".LinkPackageInvoice::ORIGIN.'/tv/fixture-link-1';
        }
        if ($longLegacyAccount) {
            $item = $order->orderItems->first(fn ($item) => ! $item->isLinkPackage());
            $items[$item->id]['credentials'] .= str_repeat('x', 1300);
        }
        $resolution = app(ManualFulfillmentResolutionService::class);
        $preview = $resolution->submitLinkPackages($review, $owner, $items);
        $resolution->submitLinkPackages($review, $owner, $items, $preview['confirmation']);
    }

    private function readyEffects(Order $order)
    {
        return TelegramOutboundEffect::query()
            ->where('effect_group_key', TelegramOutboundEffectService::manualReceiptGroupKey($order->id))->orderBy('sequence')->get();
    }

    private function txtEffects(Order $order)
    {
        return TelegramOutboundEffect::query()->where('source_id', $order->id)
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_TXT_DOWNLOAD)->get();
    }

    private function messageRequests()
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->map(fn ($pair) => $pair[0]);
    }

    private function keyboard(Request $request): array
    {
        $markup = $request['reply_markup'];

        return (is_string($markup) ? json_decode($markup, true, flags: JSON_THROW_ON_ERROR) : $markup)['inline_keyboard'];
    }
}
