<?php

namespace Tests\Feature\Telegram;

use App\Enums\CustomerUsdtFundingRail;
use App\Enums\UserRole;
use App\Jobs\SendUsdtTopUpReceipt;
use App\Models\Customer;
use App\Models\CustomerUsdtFundingPolicy;
use App\Models\ManualPaymentSetting;
use App\Models\Product;
use App\Models\ProductStockItem;
use App\Models\TelegramNavigationRoot;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\Bsc\BscVerificationRpcClientInterface;
use App\Services\CustomerApi\CustomerApiCredentials;
use App\Services\Telegram\TelegramUsdtFundingActions;
use App\Services\Telegram\UsdtTopUpOutbound;
use App\Services\UsdtFunding\SharedTopUpReceiverRegistry;
use App\Services\UsdtTopUps\UsdtTopUpReview;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BscUsdtRailRpcFixture;
use Tests\Support\TelegramBotTestSupport;

final class UsdtTopUpApiWalletTest extends TelegramBotTestSupport
{
    private const BUYER = 554041;

    private const ORDER_ID = '445011487581044736';

    public function refreshDatabase(): void
    {
        // The worker intentionally refuses provider calls inside a database transaction.
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    #[DataProvider('rails')]
    public function test_paid_before_deadline_recovers_from_delayed_evidence_and_funds_the_api_wallet(CustomerUsdtFundingRail $rail): void
    {
        $this->freezeTime();
        $this->enableCustomerApi();
        $this->fakeApiRateLimiter();
        config([
            'services.telegram.admin_telegram_chat_id' => '998877',
            'services.binance.api_key' => 'fixture-key', 'services.binance.api_secret' => 'fixture-secret',
            'services.binance.pay_id' => '12345678', 'services.binance.pay_uid' => '',
            'services.binance.history_cache_seconds' => 0,
        ]);
        $binanceHistory = [];
        $nextMessageId = 123456;
        $this->fakeTelegramHttp([
            '*sapi/v1/pay/transactions*' => function () use (&$binanceHistory) {
                return Http::response(['code' => '000000', 'success' => true, 'data' => $binanceHistory]);
            },
            'https://api.telegram.org/*/sendMessage' => function () use (&$nextMessageId) {
                return Http::response(['ok' => true, 'result' => ['message_id' => ++$nextMessageId]]);
            },
        ]);
        Queue::fake([SendUsdtTopUpReceipt::class]);
        $rpc = new BscUsdtRailRpcFixture;
        $this->app->instance(BscVerificationRpcClientInterface::class, $rpc);
        $buyer = Customer::factory()->create(['telegram_id' => self::BUYER, 'locale' => 'id']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        ManualPaymentSetting::create([
            'is_active' => true, 'payment_mode' => 'manual', 'binance_pay_enabled' => true,
            'binance_payment_ttl_minutes' => 15, 'bsc_payment_ttl_minutes' => 15, 'bsc_min_confirmations' => 3,
        ]);
        CustomerUsdtFundingPolicy::current()->update(['funding_enabled' => true, 'version' => 1]);
        app(SharedTopUpReceiverRegistry::class)->activate($owner, BscUsdtRailRpcFixture::ADDRESS, 'Shared top-up');

        $credentials = app(CustomerApiCredentials::class);
        $headers = ['Authorization' => 'Bearer '.$credentials->generate($buyer)->takeSecret()];
        $otherHeaders = ['Authorization' => 'Bearer '.$credentials->generate(Customer::factory()->create())->takeSecret()];
        $this->postTelegramWebhook($this->messageUpdate(1001, '/start', [], self::BUYER))->assertOk();
        $root = TelegramNavigationRoot::query()->where('customer_id', $buyer->id)->sole();
        $opened = app(TelegramUsdtFundingActions::class)->openConfirmedIntent(
            (string) self::BUYER, (string) self::BUYER, 'private', $root->message_id, '1', $rail,
        );
        $this->assertSame('confirmed', $opened->outcome);
        $target = $opened->topUp;
        $isBinance = $rail === CustomerUsdtFundingRail::BinancePay;
        $hint = $isBinance ? self::ORDER_ID : 'https://bscscan.com/tx/'.BscUsdtRailRpcFixture::TX;

        $this->travelTo($target->expires_at->copy()->subSecond());
        $rpc->timestamp = now()->getTimestamp();
        $rpc->finalized = 99;
        $callback = ($isBinance ? 'usdt:order:' : 'usdt:hash:').$target->id;
        $this->postTelegramWebhook($this->callbackUpdate(1002, 'proof', $callback, ['id' => self::BUYER], self::BUYER, 'private', $root->message_id))->assertOk();
        $prompt = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))->last();
        $this->assertStringContainsString($isBinance ? 'Salin Order ID' : 'Salin TXID', $prompt[0]['text']);
        $promptId = (int) $prompt[1]->json('result.message_id');
        $this->postTelegramWebhook($this->messageUpdate(1003, $hint, [], self::BUYER))->assertOk();
        $this->assertDatabaseHas('customer_usdt_top_up_inbox', ['top_up_id' => $target->id, 'state' => 'pending']);
        $this->get('/api/v1/balance', $headers)->assertOk()->assertJsonPath('data.wallets.1.amount', '0');
        $deletesPrompt = fn (Request $request): bool => str_ends_with($request->url(), '/deleteMessage')
            && (string) $request['chat_id'] === (string) self::BUYER
            && (int) $request['message_id'] === $promptId;
        Http::assertNotSent($deletesPrompt);

        $binanceHistory = [[
            'orderId' => self::ORDER_ID, 'transactionId' => 'TX-'.self::ORDER_ID,
            'amount' => '1', 'currency' => 'USDT', 'transactionTime' => now()->getTimestampMs(),
            'orderType' => 'C2C', 'receiverInfo' => ['accountId' => '12345678'],
        ]];
        $rpc->finalized = 105;
        $this->travel(61)->seconds();
        $this->artisan('usdt-funding:release-expired')->assertSuccessful();
        $this->artisan('usdt-funding:recover')->assertSuccessful();
        if (! $isBinance) {
            $this->get('/api/v1/balance', $headers)->assertOk()->assertJsonPath('data.wallets.1.amount', '0');
            $this->actingAs($owner, 'web');
            $session = app('session')->driver();
            $session->start();
            request()->setLaravelSession($session);
            $review = app(UsdtTopUpReview::class);
            $preview = $review->requestShared($owner, $target->id, 'Matched withdrawal history to the authenticated customer.');
            $review->confirm($owner, $preview->id, $preview->fingerprint, 1, 'owner-password');
        }
        $receipt = TelegramOutboundEffect::query()->where('source_id', $target->id)->where('target_type', 'customer')->sole();
        (new SendUsdtTopUpReceipt($receipt->id))->handle(app(UsdtTopUpOutbound::class));
        Http::assertSent($deletesPrompt);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && (string) $request['chat_id'] === (string) self::BUYER
            && str_contains((string) $request['text'], 'Saldo setelah'));
        $this->postTelegramWebhook($this->messageUpdate(1004, $hint, [], self::BUYER))->assertOk();
        $this->artisan('usdt-funding:recover')->assertSuccessful();

        $this->get('/api/v1/balance', $headers)->assertOk()
            ->assertJsonPath('data.wallets.0.amount', '0')
            ->assertJsonPath('data.wallets.1.currency', 'USD')
            ->assertJsonPath('data.wallets.1.amount', '1');
        $this->get('/api/v1/balance', $otherHeaders)->assertOk()->assertJsonPath('data.wallets.1.amount', '0');
        $this->assertDatabaseCount('customer_usdt_balance_entries', 1);
        $this->assertSame(1, DB::table('telegram_outbound_effects')->where('source_id', $target->id)->where('target_type', 'admin')->count());

        $product = Product::factory()->create([
            'price_amount' => 10_000, 'usdt_price_amount' => 400_000, 'stock' => 1, 'reserved_stock' => 0,
        ]);
        ProductStockItem::create(['product_id' => $product->id, 'secret' => 'fixture-credential']);
        $this->postJson('/api/v1/orders', [
            'product_id' => (string) $product->id,
            'quantity' => 1,
            'preference' => 'usd_only',
            'expected_totals' => ['USD' => '0.4'],
        ], $headers + ['Idempotency-Key' => 'top-up-funded-order'])->assertCreated();
        $this->get('/api/v1/balance', $headers)->assertOk()->assertJsonPath('data.wallets.1.amount', '0.6');
    }

    public static function rails(): array
    {
        return ['Binance Pay' => [CustomerUsdtFundingRail::BinancePay], 'BEP20' => [CustomerUsdtFundingRail::BscShared]];
    }

    private function fakeApiRateLimiter(): void
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('eval')->andReturn([1, 120, 119, 2000000000, 0]);
        /** @var RedisStore&MockInterface $store */
        $store = Mockery::mock(RedisStore::class)->makePartial();
        $store->shouldReceive('connection')->andReturn($connection);
        $store->shouldReceive('getPrefix')->andReturn('top-up-api:');
        Cache::extend('top-up-api', fn () => new Repository($store));
        config(['cache.stores.top-up-api' => ['driver' => 'top-up-api'], 'cache.limiter' => 'top-up-api']);
    }
}
