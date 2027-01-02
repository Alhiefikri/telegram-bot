<?php

namespace Tests\Feature\Telegram;

use App\Enums\OrderDeliveryFormat;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Enums\UserRole;
use App\Exceptions\InvalidCheckout;
use App\Jobs\SendTelegramReceipt;
use App\Jobs\SendTelegramReceiptTxt;
use App\Models\Customer;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\TelegramNavigationRoot;
use App\Models\TelegramOutboundEffect;
use App\Models\TelegramUiIcon;
use App\Models\User;
use App\Services\Admin\AdminProductWorkspaceData;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\Catalog\CatalogBrowse;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\OrderCheckoutService;
use App\Services\OrderLifecycle;
use App\Services\Telegram\AdminOrderNotificationDeliveryPipeline;
use App\Services\Telegram\ReceiptDeliveryPipeline;
use App\Services\Telegram\ReceiptTxtDeliveryPipeline;
use App\Services\Telegram\TelegramLocale;
use App\Services\Telegram\TelegramOutboundEffectReviewService;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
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
            ->assertOk()
            ->assertJsonPath('workspace.product.link_package_store_bot_enabled', true)
            ->assertJsonPath('workspace.product.link_package_api_enabled', true);
        $this->get(route('admin.products.workspace', $product))->assertOk()
            ->assertSee('Aktifkan penjualan Paket Link (Store Bot &amp; API reseller)', false)
            ->assertDontSee('Origin HTTPS penerbit (satu per baris)')
            ->assertDontSee('Jual lewat API reseller (aktifkan setelah rilis Store Bot)');
        $this->assertCount(1, $browse->showPublicFamily($family, storeBot: true)->members);
        $this->assertSame([], $browse->allPublicEntries());
        $this->assertTrue(Product::query()->customerApiVisible(true)->whereKey($product->id)->exists());
        $this->assertFalse(Product::query()->customerApiVisible(false)->whereKey($product->id)->exists());
        $this->get(route('storefront.products.show', $product))->assertNotFound();

        $order = app(OrderCheckoutService::class)->checkoutTelegramDirect(
            $customer, $product->fresh(), 2, 'fixture-store-bot-package', CheckoutPaymentIntents::manualQris(),
        );
        $this->assertTrue($order->orderItems()->sole()->isLinkPackage());
        $this->assertSame(2, $product->fresh()->reserved_stock);

        $this->actingAs($owner)->patchJson($url, $fields() + ['link_package_store_bot_enabled' => false])->assertOk()
            ->assertJsonPath('workspace.product.link_package_store_bot_enabled', false)
            ->assertJsonPath('workspace.product.link_package_api_enabled', false);
        $this->assertFalse(Product::query()->customerApiVisible(true)->whereKey($product->id)->exists());
        $this->assertCheckoutBlocked($customer, $product, 'stale-selection');
        $this->assertTrue($order->orderItems()->sole()->isLinkPackage());

        $paid = app(OrderLifecycle::class)->applyManualCompletion($order)->order;
        $this->assertSame(OrderStatus::Processing, $paid->order_status);
        $this->assertSame(PaymentStatus::Paid, $paid->payment_status);
        $this->release($paid);
        $this->assertSame(OrderStatus::Completed, $paid->fresh()->order_status);
        $this->assertCount(2, $this->readyEffects($paid));
    }

    public function test_paid_to_ready_receipt_and_owned_detail_render_grouped_actions_and_custom_icons(): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $this->fakeTelegramHttp();
        $order = LinkPackageInvoice::make(2, paid: false);
        $order->customer->update(['locale' => 'id']);
        $icon = TelegramUiIcon::query()->where('key', 'message.phone')->sole();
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
            $rows = $this->keyboard($request);
            $buttons = array_merge(...$rows);
            $this->assertSame($index === 0 ? [2, 2, 2] : [2, 1, 2], array_map('count', $rows));
            $this->assertSame(['primary'], array_values(array_unique(array_column($buttons, 'style'))));
            $this->assertContains('txt:request:'.$order->id, array_column($buttons, 'callback_data'));
            $this->assertNotContains('order:'.$order->invoice_number, array_column($buttons, 'callback_data'));
        }
        $first = array_merge(...$this->keyboard($messages[0]));
        $this->assertSame($longUrl, $first[0]['url']);
        $this->assertSame('5960743231031390225', $first[0]['icon_custom_emoji_id']);
        $this->assertSame('💻 Buka di PC / Laptop', $first[1]['text']);
        $this->assertSame('📺 Aktivasi Smart TV', $first[2]['text']);
        $this->assertArrayNotHasKey('url', $first[2]);
        $this->assertSame('link-nav:tv:'.$order->id, $first[2]['callback_data']);
        $this->assertStringContainsString('kirim kode yang tampil di TV', $messages[0]['text']);
        $this->assertStringContainsString('Unduh TXT Lengkap', $first[3]['text']);
        $second = array_merge(...$this->keyboard($messages[1]));
        $this->assertSame('📺 Aktivasi Smart TV', $second[1]['text']);
        $this->assertArrayNotHasKey('url', $second[1]);
        $this->assertNotContains('💻 Buka di PC / Laptop', array_column($second, 'text'));
        $this->assertStringNotContainsString($longUrl, json_encode($this->readyEffects($order), JSON_THROW_ON_ERROR));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendDocument'));

        $buyerChat = (int) $order->customer->telegram_id;
        $this->postTelegramWebhook($this->callbackUpdate(7501, 'fixture-details', 'order:'.$order->invoice_number, chatId: $buyerChat))->assertOk();
        $detail = $this->messageRequests()->last();
        $this->assertSame('txt:request:'.$order->id, $this->keyboard($detail)[1][0]['callback_data']);
        $this->assertSame((string) $buyerChat, (string) $detail['chat_id']);
    }

    public function test_rejected_url_offers_full_txt_directly_and_rechecks_revocation(): void
    {
        Queue::fake([SendTelegramReceipt::class, SendTelegramReceiptTxt::class]);
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/sendMessage' => fn (Request $request) => str_contains(json_encode($request->data()), 'fixture-link')
                ? Http::response(['ok' => false, 'description' => 'Bad Request: BUTTON_URL_INVALID'], 400)
                : Http::response(['ok' => true, 'result' => ['message_id' => 7502]]),
            'https://api.telegram.org/*/sendDocument' => Http::response(['ok' => true, 'result' => ['message_id' => 7503]]),
        ]);
        $order = LinkPackageInvoice::make(2, mixed: true);
        $order->customer->update(['locale' => 'id']);
        $this->release($order, longLegacyAccount: true);
        $pipeline = app(ReceiptDeliveryPipeline::class);
        foreach ($this->readyEffects($order) as $effect) {
            $pipeline->deliver($effect, dispatchNext: false);
        }
        $automatic = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendDocument'))->sole()[0];
        $this->assertStringContainsString('fixture-account-password', $this->telegramRequestField($automatic, 'document'));
        $this->assertStringNotContainsString('fixture-link', $this->telegramRequestField($automatic, 'document'));
        $fallback = $this->messageRequests()->last();
        $download = $this->keyboard($fallback)[1][0]['callback_data'];
        $this->assertSame('txt:request:'.$order->id, $download);
        $this->assertSame([1, 1, 2], array_map('count', $this->keyboard($fallback)));
        $this->assertSame('📺 Aktivasi Smart TV', $this->keyboard($fallback)[0][0]['text']);
        $this->assertSame([], array_column(array_merge(...$this->keyboard($fallback)), 'url'));
        $this->assertStringNotContainsString('fixture-link', json_encode($fallback->data()));

        $buyerChat = (int) $order->customer->telegram_id;
        $stranger = (int) Customer::factory()->create()->telegram_id;
        $this->postTelegramWebhook($this->callbackUpdate(7511, 'foreign-details', 'order:'.$order->invoice_number, chatId: $stranger))->assertOk();
        $this->assertStringNotContainsString('fixture-link', json_encode($this->messageRequests()->last()->data()));

        $this->postTelegramWebhook($this->callbackUpdate(7512, 'owned-details', 'order:'.$order->invoice_number, chatId: $buyerChat))->assertOk();
        $detailFallback = $this->messageRequests()->last();
        $this->assertSame($download, $this->keyboard($detailFallback)[1][0]['callback_data']);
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
        $this->assertStringContainsString('/hp/fixture-link-2', $contents);
        $this->assertStringContainsString('kirim kode yang tampil di TV', $contents);
        $this->assertStringNotContainsString('/tv/fixture-link-', $contents);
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

    public static function navigationSources(): array
    {
        return ['ready receipt' => ['receipt'], 'order details' => ['details'], 'previously sent receipt' => ['legacy'], 'Smart TV activation' => ['tv']];
    }

    #[DataProvider('navigationSources')]
    public function test_package_navigation_establishes_then_uses_the_buyers_menu(string $source): void
    {
        Queue::fake([SendTelegramReceipt::class]);
        $messageId = 7601;
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/sendMessage' => function () use (&$messageId) {
                return Http::response(['ok' => true, 'result' => ['message_id' => $messageId++]]);
            },
            'https://api.telegram.org/*/editMessageText' => fn (Request $request) => Http::response([
                'ok' => true, 'result' => ['message_id' => (int) $request['message_id']],
            ]),
        ]);
        $order = LinkPackageInvoice::make();
        $customer = $order->customer;
        $chatId = (int) $customer->telegram_id;
        $this->release($order);
        if ($source === 'details') {
            $this->postTelegramWebhook($this->callbackUpdate(7600, 'fixture-details', 'order:'.$order->invoice_number, chatId: $chatId))->assertOk();
        } else {
            $effect = $this->readyEffects($order)->sole();
            app(ReceiptDeliveryPipeline::class)->deliver($effect, dispatchNext: false);
            $this->assertSame(TelegramOutboundEffectState::Sent, $effect->fresh()->state);
        }
        $package = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && str_contains(json_encode($request->data()), 'fixture-link'))->sole();
        $packageMessageId = $package[1]->json('result.message_id');
        $keyboard = $this->keyboard($package[0]);
        [$supportButton, $homeButton] = array_slice($keyboard, -1)[0];
        $support = match ($source) {
            'legacy' => 'menu:support',
            'tv' => $keyboard[0][1]['callback_data'],
            default => $supportButton['callback_data'],
        };
        $home = $source === 'legacy' ? 'menu:home' : $homeButton['callback_data'];
        $roots = TelegramNavigationRoot::query()->where('customer_id', $customer->id);
        $this->assertFalse($roots->exists());

        $this->postTelegramWebhook($this->callbackUpdate(7610, 'fixture-support', $support, chatId: $chatId, messageId: $packageMessageId))->assertOk();
        $root = $roots->sole();
        $this->assertSame('support', $root->screen->value);
        $this->assertNotSame($packageMessageId, $root->message_id);
        if ($source === 'tv') {
            $tvAnswer = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
                && $request['callback_query_id'] === 'fixture-support')->last()[0];
            $this->assertTrue($tvAnswer['show_alert']);
            $this->assertSame(app(TelegramLocale::class)->translate($customer, 'link_package.tv_feedback'), $tvAnswer['text']);
            $tvMessage = $this->messageRequests()->last();
            $this->assertStringContainsString($order->invoice_number, $tvMessage['text']);
        }

        $this->postTelegramWebhook($this->callbackUpdate(7611, 'fixture-home', $home, chatId: $chatId, messageId: $packageMessageId))->assertOk();
        $this->assertSame('home', $root->fresh()->screen->value);
        $this->assertSame(1, $roots->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/editMessage')
            && (int) ($request['message_id'] ?? 0) === $packageMessageId);

        $stranger = Customer::factory()->create();
        $this->postTelegramWebhook($this->callbackUpdate(7612, 'fixture-foreign', $support, chatId: (int) $stranger->telegram_id, messageId: $packageMessageId))->assertOk();
        $this->postTelegramWebhook($this->callbackUpdate(7613, 'fixture-stale-menu', 'menu:support', chatId: $chatId, messageId: $messageId + 100))->assertOk();
        foreach (['fixture-foreign' => $stranger, 'fixture-stale-menu' => $customer] as $callbackId => $actor) {
            $answer = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
                && $request['callback_query_id'] === $callbackId)->last()[0];
            $this->assertSame(app(TelegramLocale::class)->translate($actor, 'callback.navigation_stale'), $answer['text']);
        }
        $this->assertFalse(TelegramNavigationRoot::query()->where('customer_id', $stranger->id)->exists());
        $this->assertSame('home', $root->fresh()->screen->value);
    }

    public function test_tv_activation_refreshes_older_menu_below_receipt_and_txt_includes_spaced_links_and_cookies(): void
    {
        Queue::fake([SendTelegramReceipt::class, SendTelegramReceiptTxt::class]);
        $messageId = 7700;
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/sendMessage' => function () use (&$messageId) {
                return Http::response(['ok' => true, 'result' => ['message_id' => $messageId++]]);
            },
            'https://api.telegram.org/*/sendPhoto' => function () use (&$messageId) {
                return Http::response(['ok' => true, 'result' => ['message_id' => $messageId++]]);
            },
            'https://api.telegram.org/*/deleteMessage' => Http::response(['ok' => true, 'result' => true]),
            'https://api.telegram.org/*/sendDocument' => Http::response(['ok' => true, 'result' => ['message_id' => 7799]]),
        ]);

        $order = LinkPackageInvoice::make();
        $order->customer->update(['locale' => 'id']);
        $item = $order->orderItems()->sole();
        $item->update(['link_package_origins' => ['https://www.netflix.com']]);
        $review = $order->manualFulfillmentReviews()->where('state', ManualFulfillmentReview::STATE_PENDING)->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);

        $paste = "3 TAUTAN LOGIN INSTAN:\n"
            ."1. Mobile (HP/Tablet): https://www.netflix.com/unsupported?nftoken=fixture-mob\n"
            ."2. Desktop (PC/Laptop): https://www.netflix.com/browse?nftoken=fixture-pc\n"
            ."3. Smart TV (Pairing): https://www.netflix.com/tv2?nftoken=fixture-tv\n\n"
            ."FORMAT COOKIE NETSCAPE:\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-cookie\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tSecureNetflixId\tv%3D3%26mac%3Dfixture-secure\n";
        $items = [$item->id => ['units' => [1 => ['paste' => $paste, 'note' => '']]]];
        $resolution = app(ManualFulfillmentResolutionService::class);
        $preview = $resolution->submitLinkPackages($review, $owner, $items);
        $resolution->submitLinkPackages($review, $owner, $items, $preview['confirmation']);

        // Establish an older navigation root above the receipt (message_id 7700 < receipt 7701).
        $chatId = (int) $order->customer->telegram_id;
        $this->postTelegramWebhook($this->messageUpdate(7700, '/start', chatId: $chatId))->assertOk();
        $oldRoot = TelegramNavigationRoot::query()->where('customer_id', $order->customer->id)->sole();

        $effect = $this->readyEffects($order)->sole();
        app(ReceiptDeliveryPipeline::class)->deliver($effect, dispatchNext: false);
        $receiptPair = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'Akses '))->sole();
        $receiptMessageId = $receiptPair[1]->json('result.message_id');
        $this->assertGreaterThan($oldRoot->message_id, $receiptMessageId);
        $this->assertStringNotContainsString('fixture-cookie', json_encode($receiptPair[0]->data()));

        // Tapping Aktivasi Smart TV shows alert feedback and sends a fresh guide below the receipt.
        $this->postTelegramWebhook($this->callbackUpdate(7710, 'fixture-tv-click', 'link-nav:tv:'.$order->id, chatId: $chatId, messageId: $receiptMessageId))->assertOk();
        $newRoot = TelegramNavigationRoot::query()->where('customer_id', $order->customer->id)->sole();
        $this->assertGreaterThan($receiptMessageId, $newRoot->message_id);
        $this->assertSame('support', $newRoot->screen->value);
        $tvAnswer = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'fixture-tv-click')->last()[0];
        $this->assertTrue($tvAnswer['show_alert']);
        $this->assertStringContainsString('Smart TV', $tvAnswer['text']);
        $tvRequest = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            || str_ends_with($request->url(), '/sendPhoto'))->last()[0];
        $tvBody = $this->telegramRequestField($tvRequest, 'caption') ?? $this->telegramRequestField($tvRequest, 'text');
        $this->assertSame('HTML', $this->telegramRequestField($tvRequest, 'parse_mode'));
        $this->assertStringContainsString('<b>Aktivasi Smart TV</b>', (string) $tvBody);
        $this->assertStringContainsString('<code>'.$order->invoice_number.'</code>', (string) $tvBody);
        $this->assertStringNotContainsString('&lt;b&gt;', (string) $tvBody);
        $this->assertStringNotContainsString('&lt;code&gt;', (string) $tvBody);

        // Downloading TXT includes blank lines between links and the Netscape cookies section.
        $this->postTelegramWebhook($this->callbackUpdate(7711, 'fixture-txt-click', 'txt:request:'.$order->id, chatId: $chatId, messageId: $receiptMessageId))->assertOk();
        app(ReceiptTxtDeliveryPipeline::class)->deliver($this->txtEffects($order)->sole());
        $document = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendDocument'))->sole()[0];
        $contents = $this->telegramRequestField($document, 'document');
        $this->assertStringContainsString("1. Buka di HP:\nhttps://www.netflix.com/unsupported?nftoken=fixture-mob\n\n2. Buka di PC / Laptop:\nhttps://www.netflix.com/browse?nftoken=fixture-pc\n\n3. Aktivasi Smart TV:\n", $contents);
        $this->assertStringContainsString('FORMAT COOKIE NETSCAPE (SIAP IMPOR KE COOKIE-EDITOR):', $contents);
        $this->assertStringContainsString(".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-cookie", $contents);
        $this->assertStringContainsString(".netflix.com\tTRUE\t/\tFALSE\t0\tSecureNetflixId\tv%3D3%26mac%3Dfixture-secure", $contents);
    }

    public function test_admin_paid_review_card_updates_to_resolved_after_link_package_receipt_is_sent(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '990001']);
        $messageId = 7800;
        $this->fakeTelegramHttp([
            'https://api.telegram.org/*/sendMessage' => function () use (&$messageId) {
                return Http::response(['ok' => true, 'result' => ['message_id' => $messageId++]]);
            },
            'https://api.telegram.org/*/editMessageText' => fn (Request $request) => Http::response([
                'ok' => true, 'result' => ['message_id' => (int) $request['message_id']],
            ]),
        ]);

        $order = LinkPackageInvoice::make(1);
        $adminPipeline = app(AdminOrderNotificationDeliveryPipeline::class);
        $adminEffect = TelegramOutboundEffect::query()
            ->where('source_id', (string) $order->id)
            ->where('effect_type', TelegramOutboundEffectType::AdminOrderPaidNotification->value)
            ->sole();
        $adminPipeline->deliver($adminEffect);
        $adminCardMessageId = (int) $adminEffect->fresh()->telegram_message_id;
        $this->assertGreaterThan(0, $adminCardMessageId);
        $this->assertFalse($adminEffect->fresh()->outcome_metadata['paid_outcome']['resolved']);

        $this->release($order);
        $receipt = $this->readyEffects($order)->sole();
        app(ReceiptDeliveryPipeline::class)->deliver($receipt, dispatchNext: false);

        $updateEffect = TelegramOutboundEffect::query()
            ->where('supersedes_effect_id', $adminEffect->id)
            ->sole();
        $adminPipeline->deliver($updateEffect);

        $edit = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/editMessageText')
            && (int) ($request['message_id'] ?? 0) === $adminCardMessageId)->sole()[0];
        $this->assertStringContainsString('Hasil order', $edit['text']);
        $this->assertStringContainsString('1/1 unit terkirim', $edit['text']);
        $this->assertStringContainsString('Order selesai.', $edit['text']);
        $this->assertStringNotContainsString('Isi akun pesanan', json_encode($edit->data()));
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
            $items[$item->id]['units'][1]['paste'] = "HP: $longUrl\nPC: ".LinkPackageInvoice::ORIGIN."/pc/fixture-link-1\nPairing TV";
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
