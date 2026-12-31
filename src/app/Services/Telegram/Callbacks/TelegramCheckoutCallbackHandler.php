<?php

namespace App\Services\Telegram\Callbacks;

use App\Enums\BalancePaymentPreference;
use App\Enums\PaymentStatus;
use App\Exceptions\CheckoutMaintenanceActive;
use App\Exceptions\CheckoutPaymentAmountOutsideLimits;
use App\Exceptions\CheckoutPaymentUnavailable;
use App\Exceptions\CustomerUsdtFundingUnavailable;
use App\Exceptions\InsufficientCheckoutBalance;
use App\Exceptions\InsufficientStock;
use App\Exceptions\InsufficientStoreBalance;
use App\Exceptions\InsufficientUsdtBalance;
use App\Exceptions\InvalidCartState;
use App\Exceptions\InvalidCheckout;
use App\Exceptions\StoreBalanceProjectionMismatchException;
use App\Exceptions\TelegramApiException;
use App\Exceptions\UsdtBalanceFrozenException;
use App\Exceptions\UsdtBalanceProjectionMismatchException;
use App\Jobs\SendAdminOrderPendingNotification;
use App\Jobs\SendBinanceCheckoutInstructions;
use App\Jobs\SendBscCheckoutInstructions;
use App\Jobs\SendKlikQrisCheckoutInstructions;
use App\Jobs\SendManualCheckoutNotifications;
use App\Jobs\SendSakurupiahCheckoutInstructions;
use App\Jobs\SendWijayaPayCheckoutInstructions;
use App\Models\Customer;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Services\Checkout\BalanceCheckoutRequest;
use App\Services\Checkout\CheckoutManualAlternative;
use App\Services\Checkout\CheckoutPaymentIntents;
use App\Services\Checkout\CheckoutPostCreationBehavior;
use App\Services\CheckoutMaintenance\CheckoutMaintenance;
use App\Services\CheckoutMaintenance\CheckoutMaintenanceState;
use App\Services\OrderCheckoutService;
use App\Services\Pricing\ProductPriceQuote;
use App\Services\Pricing\ProductQuantityPricing;
use App\Services\Telegram\TelegramBinanceRailSelectionSession;
use App\Services\Telegram\TelegramBotClient;
use App\Services\Telegram\TelegramCallbackContext;
use App\Services\Telegram\TelegramCallbackHandler;
use App\Services\Telegram\TelegramCallbackStage;
use App\Services\Telegram\TelegramCatalogIntents;
use App\Services\Telegram\TelegramCheckoutIntents;
use App\Services\Telegram\TelegramCheckoutLogMembership;
use App\Services\Telegram\TelegramCheckoutPaymentIntentSelector;
use App\Services\Telegram\TelegramIntentSession;
use App\Services\Telegram\TelegramLocale;
use App\Services\Telegram\TelegramManualPaymentIntents;
use App\Services\Telegram\TelegramOutboundEffectDispatcher;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\Telegram\TelegramOutboundResponseValidator;
use App\Services\Telegram\TelegramPaymentProofIntake;
use App\Services\Telegram\TelegramStarsCheckout;
use App\Services\Telegram\TelegramUiIcons;
use App\Services\UsdtFunding\CustomerUsdtFundingGate;
use App\Support\DogfoodTiming;
use App\Support\PaymentProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TelegramCheckoutCallbackHandler implements TelegramCallbackHandler
{
    public function __construct(
        private TelegramBotClient $bot,
        private OrderCheckoutService $checkout,
        private TelegramCatalogIntents $catalog,
        private TelegramCheckoutIntents $checkoutIntents,
        private TelegramManualPaymentIntents $manualPayments,
        private TelegramCheckoutPaymentIntentSelector $paymentIntentSelector,
        private TelegramIntentSession $session,
        private TelegramBinanceRailSelectionSession $railSession,
        private TelegramLocale $locale,
        private CheckoutMaintenance $maintenance,
        private ProductQuantityPricing $pricing,
        private TelegramOutboundEffectService $outboundEffects,
        private TelegramOutboundEffectDispatcher $dispatcher,
        private TelegramUiIcons $uiIcons,
        private TelegramStarsCheckout $stars,
        private TelegramCheckoutLogMembership $logMembership,
    ) {}

    public function stage(): TelegramCallbackStage
    {
        return TelegramCallbackStage::Customer;
    }

    public function allowsNonPrivateChat(TelegramCallbackContext $context): bool
    {
        return false;
    }

    public function supports(TelegramCallbackContext $context): bool
    {
        return $context->data === 'checkout'
            || preg_match('/\Astars:(open|confirm|back):[a-f0-9]{24}\z/D', $context->data) === 1
            || $context->data === 'checkout:current'
            || $context->data === 'checkout:balance'
            || preg_match('/^checkout:retry:[a-f0-9]{32}$/', $context->data) === 1
            || preg_match('/^checkout:manual:(ask|confirm|back):[a-f0-9]{32}$/', $context->data) === 1
            || preg_match('/^checkout:wallet:(idr|usd|cancel):[a-f0-9]{16}$/', $context->data) === 1
            || $context->data === 'checkout:binance'
            || preg_match('/^checkout:binance:(?:rail:)?(binance_pay_id|usdt_bep20):[a-f0-9]{16}$/', $context->data) === 1
            || preg_match('/^checkout:binance:cancel:[a-f0-9]{16}$/', $context->data) === 1
            || preg_match('/^manual:paid:([0-9a-fA-F-]+)$/', $context->data) === 1
            || preg_match('/^proof:(order|topup):([0-9a-fA-F-]+)$/', $context->data) === 1
            || preg_match('/^detail:pay:(qris|binance|balance):([1-9][0-9]*):[A-Za-z0-9_-]+$/', $context->data) === 1;
    }

    public function handle(TelegramCallbackContext $context): bool
    {
        if (preg_match('/\Astars:(open|confirm|back):([a-f0-9]{24})\z/D', $context->data, $matches) === 1) {
            $this->stars->handle(
                $context, $matches[1], $matches[2],
                fn (int $messageId, int $productId, string $revision): string => $this->detailCheckoutIntentKey($context->customer, $context->chatId, $messageId, $productId, $revision),
                fn (string $key, callable $callback) => $this->withCheckoutIntentLock($context, $key, $callback),
            );

            return true;
        }

        if (preg_match('/^proof:(order|topup):([0-9a-fA-F-]+)$/', $context->data, $matches) === 1) {
            app(TelegramPaymentProofIntake::class)->choose($context, $matches[1], $matches[2]);

            return true;
        }

        if (preg_match('/^checkout:manual:(ask|confirm|back):([a-f0-9]{32})$/', $context->data, $matches) === 1) {
            $state = Cache::get($this->recoveryKey($context->customer, $matches[2]));
            $this->withCheckoutIntentLock($context, $state['checkoutKey'] ?? null,
                fn () => $this->manualRecovery($context, $matches[1], $matches[2], $state));

            return true;
        }
        if (preg_match('/^manual:paid:([0-9a-fA-F-]+)$/', $context->data, $matches) === 1) {
            $this->showManualPaymentProofInstructions($context, $matches[1]);

            return true;
        }
        if (preg_match('/^checkout:retry:([a-f0-9]{32})$/', $context->data, $matches) === 1) {
            try {
                $state = Cache::get($this->recoveryKey($context->customer, $matches[1]));
            } catch (\Throwable) {
                $this->bot->answerCallbackQuery($context->callbackQueryId);
                $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.recovery.cache_unavailable'));

                return true;
            }
            $this->withCheckoutIntentLock($context, $state['checkoutKey'] ?? null,
                fn () => $this->retryCheckout($context, $state));

            return true;
        }

        if (in_array($context->data, ['checkout', 'checkout:current', 'checkout:balance', 'checkout:binance'], true)) {
            $maintenance = $this->maintenance->current();
            if ($maintenance->active) {
                $this->bot->answerCallbackQuery($context->callbackQueryId);
                $this->bot->sendMessage($context->chatId, $this->maintenanceMessage($context->customer, $maintenance), $this->maintenanceKeyboard($context->customer));
            } else {
                $this->sendSelectionStale($context);
            }

            return true;
        }

        if (preg_match('/^checkout:wallet:(idr|usd|cancel):([a-f0-9]{16})$/', $context->data, $matches) === 1) {
            $state = Cache::get($this->balanceSelectorKey($context->customer));
            $this->withCheckoutIntentLock($context, $state['checkoutKey'] ?? null,
                fn () => $this->handleBalanceSelection($context, $matches[1], $matches[2]));

            return true;
        }

        if (preg_match('/^checkout:binance:(?:rail:)?(binance_pay_id|usdt_bep20):([a-f0-9]{16})$/', $context->data, $matches) === 1) {
            $rail = $matches[1];
            $nonce = $matches[2];
            $state = $this->railSession->get($context->customer);
            $checkoutKey = $state === null
                ? null
                : ($state['checkoutKey'] ?? $this->selectorCheckoutKey($context->customer, $state, $rail));
            $this->withCheckoutIntentLock(
                $context,
                $checkoutKey,
                fn () => $this->handleBinanceRailSelection($context, $rail, $nonce, $checkoutKey),
            );

            return true;
        }

        if (preg_match('/^checkout:binance:cancel:([a-f0-9]{16})$/', $context->data, $matches) === 1) {
            $this->cancelBinanceRailSelection($context, $matches[1]);

            return true;
        }

        if (preg_match('/^detail:pay:(qris|binance|balance):([1-9][0-9]*):([A-Za-z0-9_-]+)$/', $context->data, $matches) === 1) {
            $paymentMethod = $matches[1];
            $productId = (int) $matches[2];
            $token = $matches[3];
            $checkoutKey = $this->detailCheckoutIntentKey($context->customer, $context->chatId, $context->messageId, $productId, $token);
            if ($paymentMethod === 'binance') {
                $this->withCheckoutIntentLock(
                    $context,
                    $checkoutKey,
                    fn () => $this->openDetailBinanceSelector($context, $productId, $token, $checkoutKey),
                );
            } elseif ($paymentMethod === 'balance') {
                $this->withCheckoutIntentLock(
                    $context,
                    $checkoutKey,
                    fn () => $this->openBalanceSelector($context, $productId, $token, $checkoutKey),
                );
            } else {
                $this->withCheckoutIntentLock(
                    $context,
                    $checkoutKey,
                    fn () => $this->checkoutProductDetail($context, $paymentMethod, $productId, $token, $checkoutKey),
                );
            }

            return true;
        }

        return false;
    }

    private function balanceSelectorKey(Customer $customer): string
    {
        return 'telegram:balance-selector:'.$customer->getKey();
    }

    private function openBalanceSelector(TelegramCallbackContext $context, int $productId, string $token, string $checkoutKey): void
    {
        if (! $context->isPrivate() || $context->chatId !== (string) $context->customer->telegram_id || ! $context->messageId) {
            $this->sendRailSelectionStale($context);

            return;
        }
        if (! app(CustomerUsdtFundingGate::class)->spendingAvailability()->available || $this->maintenance->current()->active) {
            $this->bot->answerCallbackQuery($context->callbackQueryId, $this->locale->translate($context->customer, 'checkout.usdt_balance.unavailable'));

            return;
        }
        $selection = $this->session->get($context->customer);
        $product = Product::query()->withAvailability()->storeBotVisible()->whereKey($productId)->first();
        $quote = $product === null ? null : $this->safeQuote($product, (int) ($selection['quantity'] ?? 0));
        if ($selection === null || $selection['mode'] !== 'browsing'
            || (int) $selection['productId'] !== $productId
            || ! hash_equals((string) $selection['interactionToken'], $token)
            || $quote === null || $product->availableStock() < $selection['quantity']
            || ($quote->idrSubtotal <= 0 && ($quote->usdtSubtotal ?? 0) <= 0)) {
            $this->sendSelectionStale($context);

            return;
        }
        $state = ['productId' => $productId, 'token' => $token, 'quantity' => $selection['quantity']];
        $idrTotal = $quote->idrSubtotal;
        $usdTotal = $quote->usdtSubtotal;
        if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }
        $state += ['chatId' => $context->chatId, 'checkoutKey' => $checkoutKey,
            'nonce' => bin2hex(random_bytes(8)), 'idrTotal' => $idrTotal, 'usdTotal' => $usdTotal];
        $buttons = [];
        foreach (['idr' => $idrTotal, 'usd' => $usdTotal] as $currency => $total) {
            if ($total === null || $total <= 0) {
                continue;
            }
            $buttons[] = [[
                ...$this->uiIcons->apply('menu.balance', $this->locale->translate($context->customer, 'checkout.wallet.'.$currency, [
                    'amount' => $currency === 'idr' ? number_format($total, 0, ',', '.') : $this->checkoutIntents->formatUsdt($total),
                ])),
                'callback_data' => 'checkout:wallet:'.$currency.':'.$state['nonce'],
                'style' => 'primary',
            ]];
        }
        $buttons[] = [[
            ...$this->uiIcons->apply('menu.back', $this->locale->translate($context->customer, 'checkout.payment.cancel')),
            'callback_data' => 'checkout:wallet:cancel:'.$state['nonce'],
            'style' => 'primary',
        ]];
        $this->bot->answerCallbackQuery($context->callbackQueryId);
        $response = $this->bot->sendMessage($context->chatId,
            $this->locale->translate($context->customer, 'checkout.wallet.choose'), ['inline_keyboard' => $buttons]);
        $messageId = data_get($response, 'result.message_id');
        if (is_numeric($messageId) && (int) $messageId > 0) {
            Cache::put($this->balanceSelectorKey($context->customer), $state + ['messageId' => (int) $messageId], now()->addMinutes(10));
        } else {
            Cache::forget($this->balanceSelectorKey($context->customer));
        }
    }

    private function handleBalanceSelection(TelegramCallbackContext $context, string $currency, string $nonce): void
    {
        $state = Cache::get($this->balanceSelectorKey($context->customer));
        if (! is_array($state) || ! isset($state['productId']) || ! $context->isPrivate()
            || $context->chatId !== (string) $context->customer->telegram_id
            || $state['chatId'] !== $context->chatId
            || $state['messageId'] !== $context->messageId
            || ! hash_equals($state['nonce'], $nonce)) {
            $this->sendRailSelectionStale($context);

            return;
        }
        if ($currency === 'cancel') {
            Cache::forget($this->balanceSelectorKey($context->customer));
            $this->bot->answerCallbackQuery($context->callbackQueryId);
            $selection = $this->session->get($context->customer);
            $product = Product::query()->withAvailability()->storeBotVisible()->find($state['productId']);
            if ($selection !== null && $product !== null && $selection['interactionToken'] === $state['token']) {
                $this->catalog->renderProductDetail($context->customer, $context->chatId, $product, $selection);
            }

            return;
        }
        if ($this->checkoutIntentAlreadyHandled($state['checkoutKey'])) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }
        $rail = $currency === 'usd' ? CheckoutPaymentIntents::RAIL_USDT_BALANCE : CheckoutPaymentIntents::RAIL_STORE_BALANCE;
        $expectedTotal = $currency === 'usd' ? $state['usdTotal'] : $state['idrTotal'];
        if ($expectedTotal === null || $expectedTotal <= 0) {
            $this->sendRailSelectionStale($context);

            return;
        }
        $balanceRequest = new BalanceCheckoutRequest(
            preference: $currency === 'usd' ? BalancePaymentPreference::UsdOnly : BalancePaymentPreference::IdrOnly,
            expectedIdrTotal: $currency === 'idr' ? $expectedTotal : null,
            expectedUsdTotalMicro: $currency === 'usd' ? $expectedTotal : null,
        );
        $selection = $this->session->get($context->customer);
            $product = Product::query()->withAvailability()->storeBotVisible()->find($state['productId']);
        $quote = $product === null ? null : $this->safeQuote($product, (int) ($selection['quantity'] ?? 0));
        if ($quote === null || ($selection['quantity'] ?? null) !== $state['quantity']
            || ($currency === 'usd' ? $quote->usdtSubtotal !== $state['usdTotal'] : $quote->idrSubtotal !== $state['idrTotal'])) {
            $this->sendRailSelectionStale($context);

            return;
        }
        $this->checkoutProductDetail($context, $rail, $state['productId'], $state['token'], $state['checkoutKey'], $balanceRequest);
    }

    private function openDetailBinanceSelector(TelegramCallbackContext $context, int $productId, string $token, string $checkoutKey): void
    {
        if ($context->messageId === null || $context->messageId < 1) {
            $this->sendRailSelectionStale($context);

            return;
        }

        if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }

        $selection = $this->session->get($context->customer);
        $product = Product::query()->withAvailability()->storeBotVisible()->whereKey($productId)->first();
        $quote = $product === null ? null : $this->safeQuote($product, (int) ($selection['quantity'] ?? 0));
        if ($selection === null
            || $selection['mode'] !== 'browsing'
            || (int) $selection['productId'] !== $productId
            || ! hash_equals((string) $selection['interactionToken'], $token)
            || $product === null
            || max(0, $product->availableStock()) < (int) $selection['quantity']
            || $quote === null
            || $quote->usdtSubtotal === null
            || ! $this->checkoutIntents->binanceRailSelectable()) {
            $this->session->forget($context->customer);
            $this->sendRailSelectionStale($context);

            return;
        }

        $state = $this->railSession->start($context->customer, [
            'source' => 'detail',
            'checkoutKey' => $checkoutKey,
            'messageId' => (int) $context->messageId,
            'chatId' => $context->chatId,
            'productId' => $productId,
            'quantity' => (int) $selection['quantity'],
            'interactionToken' => $token,
            'locale' => $this->locale->code($context->customer),
        ]);
        $this->sendRailSelector($context, $state);
    }

    /** @param array<string, mixed> $state */
    private function sendRailSelector(TelegramCallbackContext $context, array $state): void
    {
        $this->bot->answerCallbackQuery($context->callbackQueryId);
        $buttons = [];
        if ($this->checkoutIntents->binancePayEnabled()) {
            $buttons[] = [[
                'text' => $this->locale->translate($context->customer, 'checkout.payment.binance_pay_id'),
                'callback_data' => 'checkout:binance:rail:binance_pay_id:'.$state['nonce'],
            ]];
        }
        if ($this->checkoutIntents->bscRailSelectable()) {
            $buttons[] = [[
                'text' => $this->locale->translate($context->customer, 'checkout.payment.usdt_bep20'),
                'callback_data' => 'checkout:binance:rail:usdt_bep20:'.$state['nonce'],
            ]];
        }
        $buttons[] = [[
            'text' => $this->locale->translate($context->customer, 'checkout.payment.cancel'),
            'callback_data' => 'checkout:binance:cancel:'.$state['nonce'],
        ]];

        $response = $this->bot->sendMessage(
            $context->chatId,
            $this->locale->translate($context->customer, 'checkout.payment.binance_selector'),
            ['inline_keyboard' => $buttons],
        );
        $selectorMessageId = data_get($response, 'result.message_id');
        if (is_numeric($selectorMessageId) && (int) $selectorMessageId > 0) {
            $this->railSession->put($context->customer, [
                ...$state,
                'selectorMessageId' => (int) $selectorMessageId,
            ]);
        } else {
            $this->railSession->forget($context->customer);
        }
    }

    private function handleBinanceRailSelection(TelegramCallbackContext $context, string $rail, string $nonce, ?string $checkoutKey): void
    {
        $state = $this->railSession->get($context->customer);
        if ($state === null || $checkoutKey === null
            || ! hash_equals((string) $state['nonce'], $nonce)
            || (string) ($state['chatId'] ?? $context->chatId) !== $context->chatId
            || ! isset($state['selectorMessageId'])
            || (int) $state['selectorMessageId'] !== (int) $context->messageId
            || ! CheckoutPaymentIntents::isBinancePaymentRail($rail)) {
            $this->sendRailSelectionStale($context);

            return;
        }

        $productId = (int) ($state['productId'] ?? 0);
        $token = (string) ($state['interactionToken'] ?? '');
        $this->checkoutProductDetail($context, $rail, $productId, $token, $checkoutKey);
        if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
            $this->railSession->forget($context->customer);
        }
    }

    private function cancelBinanceRailSelection(TelegramCallbackContext $context, string $nonce): void
    {
        $state = $this->railSession->get($context->customer);
        if ($state === null
            || ! hash_equals((string) $state['nonce'], $nonce)
            || ! isset($state['selectorMessageId'])
            || (int) $state['selectorMessageId'] !== (int) $context->messageId) {
            $this->sendRailSelectionStale($context);

            return;
        }

        $this->railSession->forget($context->customer);
        $this->bot->answerCallbackQuery($context->callbackQueryId);
        $selection = $this->session->get($context->customer);
        $product = Product::query()->withAvailability()->storeBotVisible()->whereKey((int) ($state['productId'] ?? 0))->first();
        if ($selection !== null && $product !== null && $selection['interactionToken'] === $state['interactionToken']) {
            $this->catalog->renderProductDetail($context->customer, $context->chatId, $product, $selection);

            return;
        }

        $this->sendRailSelectionStale($context);
    }

    private function sendRailSelectionStale(TelegramCallbackContext $context): void
    {
        $this->bot->answerCallbackQuery(
            $context->callbackQueryId,
            $this->locale->translate($context->customer, 'checkout.payment.selector_stale'),
        );
    }

    /** @param array<string, mixed> $state */
    private function selectorCheckoutKey(Customer $customer, array $state, string $rail): string
    {
        return hash_hmac('sha256', implode('|', [
            'telegram-binance-rail',
            $customer->getKey(),
            $state['source'],
            $state['messageId'],
            $state['productId'] ?? 'none',
            $state['interactionToken'] ?? 'none',
            $rail,
        ]), (string) config('app.key'));
    }

    private function checkoutProductDetail(TelegramCallbackContext $context, string $rail, int $productId, string $token, string $checkoutKey, ?BalanceCheckoutRequest $balanceRequest = null): void
    {
        if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }
        if ($rail === CheckoutPaymentIntents::RAIL_QRIS) {
            $recovery = Cache::get($this->recoveryKey($context->customer, substr($checkoutKey, 0, 32)));
            if (is_array($recovery)) {
                $this->retryCheckout($context, $recovery, true);

                return;
            }
        }

        $this->session->withLock($context->customer, function () use ($context, $rail, $productId, $token, $checkoutKey, $balanceRequest): void {
            if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
                $this->bot->answerCallbackQuery($context->callbackQueryId);

                return;
            }

            $selection = $this->session->get($context->customer);
            if ($selection === null
                || $selection['mode'] !== 'browsing'
                || (int) $selection['productId'] !== $productId
                || ! hash_equals((string) $selection['interactionToken'], $token)
            ) {
                $this->sendSelectionStale($context);

                return;
            }

            $maintenance = $this->maintenance->current();
            if ($maintenance->active) {
                $this->session->forget($context->customer);
                $this->bot->answerCallbackQuery($context->callbackQueryId);
                $this->bot->sendMessage(
                    $context->chatId,
                    $this->maintenanceMessage($context->customer, $maintenance),
                    $this->maintenanceKeyboard($context->customer),
                );

                return;
            }

            $product = Product::query()->withAvailability()->storeBotVisible()->whereKey($productId)->first();
            $quantity = (int) $selection['quantity'];
            $quote = $product === null ? null : $this->safeQuote($product, $quantity);
            if ($product === null || $product->availableStock() < $quantity || $quote === null) {
                $this->session->forget($context->customer);
                $this->sendSelectionUnavailable($context);

                return;
            }

            if (CheckoutPaymentIntents::isBinancePaymentRail($rail)
                && ($quote->usdtSubtotal === null || ! ($rail === CheckoutPaymentIntents::RAIL_BINANCE_PAY_ID
                    ? $this->checkoutIntents->binancePayEnabled() : $this->checkoutIntents->bscRailSelectable()))) {
                $this->session->forget($context->customer);
                $this->sendRailSelectionStale($context);

                return;
            }

            if (! $this->logMembership->allows($context)) {
                return;
            }

            $this->bot->answerCallbackQuery($context->callbackQueryId);
            $this->checkout($context, $rail, $checkoutKey, $product, $quote, $balanceRequest);
            $recovery = Cache::get($this->recoveryKey($context->customer, substr($checkoutKey, 0, 32)));
            if (! is_array($recovery) || $this->checkoutIntentAlreadyHandled($checkoutKey)) {
                $this->session->forget($context->customer);
            }
        });
    }

    private function checkout(
        TelegramCallbackContext $context,
        string $paymentRail,
        string $checkoutKey,
        Product $product,
        ProductPriceQuote $quote,
        ?BalanceCheckoutRequest $balanceRequest = null,
        bool $manualAlternative = false,
    ): void {
        try {
            $recoveryFingerprint = $paymentRail === CheckoutPaymentIntents::RAIL_QRIS ? $this->recoveryFingerprint($product, $quote) : null;
            $selection = $manualAlternative ? null : $this->paymentIntentSelector->select($paymentRail);
            $paymentIntent = $selection?->paymentIntent ?? CheckoutPaymentIntents::manualQris();
            $this->assertSupportedPostCreationBehavior($paymentIntent->postCreationBehavior());
            $order = DogfoodTiming::time('dogfood.telegram.checkout_step', [
                'step' => 'order_checkout',
                'payment_mode' => $selection?->paymentMode ?? PaymentProvider::MANUAL,
                'customer_correlation_id' => DogfoodTiming::correlation($context->customer->telegram_id),
            ], fn () => $this->checkout->checkoutTelegramDirect($context->customer, $product, $quote->quantity, $checkoutKey, $paymentIntent, $balanceRequest));
        } catch (CheckoutMaintenanceActive $exception) {
            $this->bot->sendMessage(
                $context->chatId,
                $this->maintenanceMessage($context->customer, $exception->state),
                $this->maintenanceKeyboard($context->customer),
            );

            return;
        } catch (InsufficientCheckoutBalance) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer,
                $paymentRail === CheckoutPaymentIntents::RAIL_USDT_BALANCE ? 'checkout.usdt_balance.insufficient' : 'checkout.balance.insufficient'));

            return;
        } catch (InsufficientStoreBalance) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.balance.insufficient'));

            return;
        } catch (InsufficientUsdtBalance) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.usdt_balance.insufficient'));

            return;
        } catch (CustomerUsdtFundingUnavailable) {
            $key = $paymentRail === CheckoutPaymentIntents::RAIL_STORE_BALANCE
                ? 'checkout.balance.recovery'
                : 'checkout.usdt_balance.unavailable';
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, $key));

            return;
        } catch (UsdtBalanceFrozenException|UsdtBalanceProjectionMismatchException) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.usdt_balance.unavailable'));

            return;
        } catch (StoreBalanceProjectionMismatchException) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.balance.recovery'));

            return;
        } catch (CheckoutPaymentAmountOutsideLimits $exception) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.qris_amount_limits', [
                'minimum' => number_format($exception->minimum, 0, ',', '.'),
                'maximum' => number_format($exception->maximum, 0, ',', '.'),
            ]));

            return;
        } catch (CheckoutPaymentUnavailable $exception) {
            $this->sendPaymentUnavailable($context, $exception, $checkoutKey, $paymentRail, $recoveryFingerprint ?? null);

            return;
        } catch (InsufficientStock) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'catalog.selection.unavailable'));

            return;
        } catch (InvalidCheckout|InvalidCartState) {
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'catalog.selection.unavailable'));

            return;
        }

        $payment = $order->payments()->latest('created_at')->firstOrFail();

        $this->dispatchCheckoutInstructions($order, $payment);
        $this->dispatchPendingAdminNotification($order);
    }

    private function recoveryKey(Customer $customer, string $nonce): string
    {
        return 'telegram:checkout-recovery:'.$customer->getKey().':'.$nonce;
    }

    private function recoveryFingerprint(Product $product, ProductPriceQuote $quote): string
    {
        $setting = ManualPaymentSetting::current();

        return hash_hmac('sha256', json_encode([
            'product' => $product->getKey(),
            'quantity' => $quote->quantity,
            'idr' => $quote->idrSubtotal,
            'usdt' => $quote->usdtSubtotal,
            'tier' => $quote->appliedTierMinimum,
            'setting' => $setting === null ? null : [
                $setting->getKey(), $setting->payment_provider_version,
                $setting->payment_mode, $setting->sakurupiah_channel,
            ],
            'configuration' => config('services.sakurupiah'),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function retryCheckout(TelegramCallbackContext $context, mixed $state, bool $originalCallback = false, bool $manualAlternative = false): void
    {
        if (! is_array($state) || ! $context->isPrivate()
            || $context->chatId !== (string) $context->customer->telegram_id
            || $context->chatId !== ($state['chatId'] ?? null)
            || ($originalCallback
                ? $context->messageId !== ($state['messageId'] ?? null) || $context->data !== ($state['data'] ?? null)
                : ! in_array($context->messageId, $manualAlternative ? ($state['manualConfirmationMessageIds'] ?? []) : ($state['retryMessageIds'] ?? []), true))) {
            $this->sendSelectionStale($context);

            return;
        }
        $checkoutKey = $state['checkoutKey'];
        if ($manualAlternative && (! ($state['manualAllowed'] ?? false)
            || ! app(CheckoutManualAlternative::class)->manualAvailable()
            || Order::query()->where('checkout_key', $checkoutKey)->exists())) {
            $this->sendSelectionStale($context);

            return;
        }
        if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }
        $maintenance = $this->maintenance->current();
        if ($maintenance->active) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);
            $this->bot->sendMessage($context->chatId, $this->maintenanceMessage($context->customer, $maintenance), $this->maintenanceKeyboard($context->customer));

            return;
        }
        $original = new TelegramCallbackContext($context->customer, $context->chatId,
            $context->callbackQueryId, $state['data'], $context->chatType, $state['messageId']);
        $selection = $this->session->get($context->customer);
        $detailMatches = preg_match('/^detail:pay:qris:([1-9][0-9]*):([A-Za-z0-9_-]+)$/', $state['data'], $matches) === 1;
        $product = $detailMatches ? Product::query()->withAvailability()->storeBotVisible()->find((int) $matches[1]) : null;
        $quote = $product === null ? null : $this->safeQuote($product, (int) ($selection['quantity'] ?? 0));
        if ($quote === null || $product->availableStock() < $quote->quantity
            || $selection === null || $selection['mode'] !== 'browsing'
            || $selection['productId'] !== (int) $matches[1]
            || ! hash_equals($selection['interactionToken'], $matches[2])
            || ! hash_equals($state['fingerprint'], $this->recoveryFingerprint($product, $quote))) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);
            $this->sendPaymentUnavailable($original, new CheckoutPaymentUnavailable(
                'Checkout recovery snapshot changed.', reason: 'snapshot_changed',
            ), $checkoutKey, $state['rail'], null);

            return;
        }
        if (! $manualAlternative && ($state['retryAt'] ?? 0) > now()->timestamp) {
            $this->bot->answerCallbackQuery($context->callbackQueryId, $this->locale->translate(
                $context->customer, 'checkout.recovery.wait', ['seconds' => $state['retryAt'] - now()->timestamp],
            ));

            return;
        }
        if (! $this->logMembership->allows($context)) {
            return;
        }
        $this->bot->answerCallbackQuery($context->callbackQueryId);
        $this->checkout($original, $state['rail'], $checkoutKey, $product, $quote, manualAlternative: $manualAlternative);
        if ($this->checkoutIntentAlreadyHandled($checkoutKey)) {
            $this->session->forget($context->customer);
        }
    }

    private function manualRecovery(TelegramCallbackContext $context, string $action, string $nonce, mixed $state): void
    {
        if (! is_array($state) || ! ($state['manualAllowed'] ?? false) || ! $context->isPrivate()
            || $context->chatId !== (string) $context->customer->telegram_id || $context->chatId !== ($state['chatId'] ?? null)
            || ! app(CheckoutManualAlternative::class)->manualAvailable()
            || Order::query()->where('checkout_key', $state['checkoutKey'])->exists()) {
            $this->sendSelectionStale($context);

            return;
        }
        if ($action === 'ask') {
            if (! in_array($context->messageId, $state['retryMessageIds'] ?? [], true)) {
                $this->sendSelectionStale($context);

                return;
            }
            if (($state['manualConfirmationMessageIds'] ?? []) !== []) {
                $this->bot->answerCallbackQuery($context->callbackQueryId);

                return;
            }
            $response = $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'payment.manual_alternative.confirmation'), [
                'inline_keyboard' => [
                    [['text' => $this->locale->translate($context->customer, 'payment.manual_alternative.confirm'), 'callback_data' => 'checkout:manual:confirm:'.$nonce]],
                    [['text' => $this->locale->translate($context->customer, 'payment.manual_alternative.back'), 'callback_data' => 'checkout:manual:back:'.$nonce]],
                ],
            ]);
            $id = data_get($response, 'result.message_id');
            if (is_numeric($id) && (int) $id > 0) {
                $state['manualConfirmationMessageIds'] = [(int) $id];
                Cache::put($this->recoveryKey($context->customer, $nonce), $state, now()->addMinutes(15));
            }
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }
        if (! in_array($context->messageId, $state['manualConfirmationMessageIds'] ?? [], true)) {
            $this->sendSelectionStale($context);

            return;
        }
        if ($action === 'back') {
            $this->bot->deleteMessage($context->chatId, $context->messageId);
            $state['manualConfirmationMessageIds'] = [];
            Cache::put($this->recoveryKey($context->customer, $nonce), $state, now()->addMinutes(15));
            $this->bot->answerCallbackQuery($context->callbackQueryId);

            return;
        }
        $this->retryCheckout($context, $state, manualAlternative: true);
        if ($this->checkoutIntentAlreadyHandled($state['checkoutKey'])) {
            $this->bot->editMessageText($context->chatId, $context->messageId, $this->locale->translate($context->customer, 'payment.manual_alternative.switched'));
            Cache::forget($this->recoveryKey($context->customer, $nonce));
        }
    }

    private function sendPaymentUnavailable(TelegramCallbackContext $context, CheckoutPaymentUnavailable $exception, ?string $checkoutKey, string $rail, ?string $fingerprint): void
    {
        $reason = in_array($exception->reason, [
            'rate_limit_cooldown', 'lookup_temporarily_unavailable', 'observation_refresh_busy', 'cache_unavailable',
            'configuration_invalid', 'channel_inactive', 'channel_invalid', 'snapshot_changed', 'customer_contact_missing',
        ], true) ? $exception->reason : 'configuration_invalid';
        $temporary = in_array($reason, [
            'rate_limit_cooldown', 'lookup_temporarily_unavailable', 'observation_refresh_busy', 'cache_unavailable',
        ], true);
        try {
            Log::notice('telegram.checkout.payment_rejected', [
                'reason' => $reason,
                'operation' => 'checkout_preflight',
                'intent_correlation' => $checkoutKey === null ? null : hash_hmac('sha256', $checkoutKey, (string) config('app.key')),
                'channel' => in_array($exception->channel, ['QRIS', 'QRISC', 'QRISMU', 'QRIS2'], true) ? $exception->channel : null,
                'retry_at' => $exception->retryAt,
                'observation_age_seconds' => $exception->observationAgeSeconds,
                'order_created' => false,
            ]);
        } catch (\Throwable) {
            // Diagnostic storage cannot prevent a safe purchase recovery notice.
        }
        $keyboard = [];
        $state = null;
        $key = null;
        if ($reason !== 'cache_unavailable' && $reason !== 'snapshot_changed' && $rail === CheckoutPaymentIntents::RAIL_QRIS && $checkoutKey !== null && $fingerprint !== null
            && $context->isPrivate() && $context->messageId !== null
            && $context->chatId === (string) $context->customer->telegram_id) {
            try {
                $nonce = substr($checkoutKey, 0, 32);
                $key = $this->recoveryKey($context->customer, $nonce);
                $previous = Cache::get($key);
                $state = [
                    'checkoutKey' => $checkoutKey, 'chatId' => $context->chatId,
                    'messageId' => $context->messageId, 'data' => $context->data,
                    'rail' => $rail, 'fingerprint' => $fingerprint, 'retryAt' => $exception->retryAt,
                    'retryMessageIds' => is_array($previous) ? ($previous['retryMessageIds'] ?? []) : [],
                    'manualAllowed' => app(CheckoutManualAlternative::class)->manualAvailable()
                        && ! Order::query()->where('checkout_key', $checkoutKey)->exists(),
                    'manualConfirmationMessageIds' => [],
                ];
                if (! Cache::put($key, $state, now()->addMinutes(15))) {
                    throw new \RuntimeException('Checkout recovery state could not be stored.');
                }
                $keyboard = ['inline_keyboard' => [[[
                    ...$this->uiIcons->apply('message.refresh', $this->locale->translate($context->customer, 'checkout.recovery.retry')),
                    'callback_data' => 'checkout:retry:'.$nonce,
                    'style' => 'primary',
                ]]]];
                if ($state['manualAllowed']) {
                    $keyboard['inline_keyboard'][] = [[
                        'text' => $this->locale->translate($context->customer, 'payment.manual_alternative.button'),
                        'callback_data' => 'checkout:manual:ask:'.$nonce,
                    ]];
                }
            } catch (\Throwable) {
                $state = null;
                $keyboard = [];
                $reason = 'cache_unavailable';
            }
        }
        $message = $this->locale->translate($context->customer, 'checkout.recovery.'.$reason);
        if ($temporary && $exception->retryAt !== null && $exception->retryAt > now()->timestamp) {
            $message .= "\n".$this->locale->translate($context->customer, 'checkout.recovery.wait', [
                'seconds' => $exception->retryAt - now()->timestamp,
            ]);
        }
        $response = $this->bot->sendMessage($context->chatId, $message, $keyboard);
        $messageId = data_get($response, 'result.message_id');
        if ($state !== null && $key !== null && is_numeric($messageId) && (int) $messageId > 0) {
            $state['retryMessageIds'][] = (int) $messageId;
            $state['retryMessageIds'] = array_slice(array_values(array_unique($state['retryMessageIds'])), -8);
            try {
                if (! Cache::put($key, $state, now()->addMinutes(15))) {
                    throw new \RuntimeException('Checkout recovery message could not be bound.');
                }
            } catch (\Throwable) {
                $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.recovery.cache_unavailable'));
            }
        }
    }

    private function safeQuote(Product $product, int $quantity): ?ProductPriceQuote
    {
        if ($quantity < 1) {
            return null;
        }

        try {
            return $this->pricing->quote($product, $quantity);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function dispatchCheckoutInstructions(Order $order, Payment $payment): void
    {
        if (in_array($payment->provider, [PaymentProvider::STORE_BALANCE, PaymentProvider::USDT_BALANCE, PaymentProvider::TELEGRAM_STARS], true)) {
            return;
        }

        $effectType = TelegramOutboundEffectService::typeForPayment($payment);
        $effect = $effectType === null
            ? null
            : $this->outboundEffects->forOrder($order->id, $effectType);

        if ($effect !== null) {
            $this->dispatcher->dispatch($effect);

            return;
        }

        $job = match (true) {
            $payment->provider === PaymentProvider::MANUAL && $payment->method === 'BINANCE_PAY_ID' => SendBinanceCheckoutInstructions::dispatch($order->id, now()->toISOString()),
            $payment->provider === PaymentProvider::MANUAL && $payment->method === 'USDT_BEP20' => SendBscCheckoutInstructions::dispatch($order->id, now()->toISOString()),
            $payment->provider === PaymentProvider::KLIKQRIS => SendKlikQrisCheckoutInstructions::dispatch($order->id, now()->toISOString()),
            $payment->provider === PaymentProvider::SAKURUPIAH => SendSakurupiahCheckoutInstructions::dispatch($order->id, now()->toISOString()),
            $payment->provider === PaymentProvider::WIJAYAPAY => SendWijayaPayCheckoutInstructions::dispatch($order->id, now()->toISOString()),
            default => SendManualCheckoutNotifications::dispatch($order->id, now()->toISOString()),
        };

        $job->onQueue('telegram-outbound')->afterCommit();
    }

    private function dispatchPendingAdminNotification(Order $order): void
    {
        if ($order->payment_status !== PaymentStatus::Pending) {
            return;
        }

        $effect = $this->outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_ADMIN_PENDING);
        if ($effect !== null) {
            $this->dispatcher->dispatch($effect);

            return;
        }

        // Compatibility path for deployments without the new effect target
        // configuration and for orders created before the ledger migration.
        SendAdminOrderPendingNotification::dispatch($order->id, now()->toISOString())
            ->onQueue('telegram-outbound')
            ->afterCommit();
    }

    private function assertSupportedPostCreationBehavior(CheckoutPostCreationBehavior $behavior): void
    {
        match ($behavior) {
            CheckoutPostCreationBehavior::BinancePayInstructions,
            CheckoutPostCreationBehavior::BscInstructions,
            CheckoutPostCreationBehavior::ManualQrisInstructions,
            CheckoutPostCreationBehavior::KlikQrisInstructions,
            CheckoutPostCreationBehavior::SakurupiahInstructions,
            CheckoutPostCreationBehavior::WijayaPayInstructions,
            CheckoutPostCreationBehavior::StoreBalancePaid,
            CheckoutPostCreationBehavior::UsdtBalancePaid => null,
            CheckoutPostCreationBehavior::TelegramStarsPrepared => throw new InvalidCheckout('Telegram Stars requires a confirmed private quote.'),
        };
    }

    private function showManualPaymentProofInstructions(TelegramCallbackContext $context, string $orderId): void
    {
        $order = $this->manualPayments->pendingManualQrisOrderForCustomer($context->customer, $orderId);
        if ($order === null) {
            $this->bot->answerCallbackQuery(
                $context->callbackQueryId,
                $this->locale->translate($context->customer, 'payment.manual.proof_unavailable'),
            );

            return;
        }

        $this->bot->answerCallbackQuery($context->callbackQueryId);
        $caption = $this->checkoutIntents->manualPaymentProofInstructions($order);
        $replyMarkup = [
            'inline_keyboard' => [[[
                'text' => $this->locale->translate($context->customer, 'payment.action.cancel'),
                'callback_data' => 'buyer:cancel-pending:'.$order->id,
            ]]],
        ];

        $messageId = $context->messageId;
        $options = ['parse_mode' => 'HTML'];
        try {
            $response = $messageId !== null && $messageId > 0
                ? $this->bot->editMessageCaption($context->chatId, $messageId, $caption, $replyMarkup, $options)
                : $this->bot->sendMessage($context->chatId, $caption, $replyMarkup, $options);
            $messageId = app(TelegramOutboundResponseValidator::class)->messageIdFromResponse($response, 'Manual payment proof prompt');
        } catch (TelegramApiException $exception) {
            if (! $exception->isMessageNotModified()) {
                if (! $exception->isDefiniteEditFailure()) {
                    throw $exception;
                }

                $response = $this->bot->sendMessage($context->chatId, $caption, $replyMarkup, $options);
                $messageId = app(TelegramOutboundResponseValidator::class)->messageIdFromResponse($response, 'Manual payment proof prompt');
            }
        }

        app(TelegramPaymentProofIntake::class)->bindOrderPrompt($context->customer, $context->chatId, (int) $messageId, $order);
    }

    private function sendSelectionStale(TelegramCallbackContext $context): void
    {
        $this->bot->answerCallbackQuery($context->callbackQueryId, $this->locale->translate($context->customer, 'catalog.selection.stale'));
    }

    private function sendSelectionUnavailable(TelegramCallbackContext $context): void
    {
        $this->bot->answerCallbackQuery($context->callbackQueryId, $this->locale->translate($context->customer, 'catalog.selection.unavailable'));
    }

    private function maintenanceMessage(Customer $customer, CheckoutMaintenanceState $state): string
    {
        return $this->locale->translate($customer, 'checkout.maintenance')
            .$this->locale->checkoutMaintenanceNote($customer, $state->publicNote);
    }

    /** @return array{inline_keyboard: list<list<array{text: string, callback_data: string}>>} */
    private function maintenanceKeyboard(Customer $customer): array
    {
        return ['inline_keyboard' => [[[
            'text' => $this->locale->translate($customer, 'checkout.status_button'),
            'callback_data' => 'checkout-maintenance:status',
        ]]]];
    }

    private function detailCheckoutIntentKey(Customer $customer, string $chatId, ?int $messageId, int $productId, string $token): string
    {
        $payload = implode('|', [
            'telegram-detail-checkout',
            $customer->getKey(),
            $customer->telegram_id,
            $chatId,
            $messageId ?? 'no-message',
            $productId,
            $token,
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function checkoutIntentAlreadyHandled(?string $checkoutKey): bool
    {
        return $checkoutKey !== null
            && Order::query()->where('checkout_key', $checkoutKey)->exists();
    }

    private function withCheckoutIntentLock(TelegramCallbackContext $context, ?string $checkoutKey, callable $callback): void
    {
        if ($checkoutKey === null) {
            $callback();

            return;
        }

        try {
            $lock = Cache::lock('telegram:checkout:'.$checkoutKey, 45);
            $lock->block(5);
        } catch (LockTimeoutException) {
            $this->bot->answerCallbackQuery($context->callbackQueryId, $this->locale->translate($context->customer, 'checkout.processing'));

            return;
        } catch (\Throwable) {
            $this->bot->answerCallbackQuery($context->callbackQueryId);
            $this->bot->sendMessage($context->chatId, $this->locale->translate($context->customer, 'checkout.recovery.cache_unavailable'));

            return;
        }

        try {
            $callback();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Do not turn a committed checkout into a retry after an unlock outage.
            }
        }
    }
}
