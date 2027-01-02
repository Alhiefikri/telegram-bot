<?php

namespace App\Services\Telegram\Callbacks;

use App\Enums\OrderDeliveryFormat;
use App\Enums\TelegramOutboundEffectState;
use App\Models\Order;
use App\Models\TelegramOutboundEffect;
use App\Services\Telegram\StoreBalanceTopUpOutbound;
use App\Services\Telegram\TelegramBotClient;
use App\Services\Telegram\TelegramCallbackContext;
use App\Services\Telegram\TelegramCallbackHandler;
use App\Services\Telegram\TelegramCallbackStage;
use App\Services\Telegram\TelegramCatalogQuerySession;
use App\Services\Telegram\TelegramIntentSession;
use App\Services\Telegram\TelegramLinkPackageDelivery;
use App\Services\Telegram\TelegramLocale;
use App\Services\Telegram\TelegramMenuIntents;
use App\Services\Telegram\TelegramNavigationPresenter;
use App\Services\Telegram\TelegramNavigationSurface;
use App\Services\Telegram\TelegramOrderIntents;
use App\Services\Telegram\TelegramOutboundEffectService;

/**
 * Presents every routine customer menu screen on the canonical message. The
 * handler only selects a surface; every screen keeps its owning service.
 */
class TelegramHomeCallbackHandler implements TelegramCallbackHandler
{
    private const ACTIONS = [
        'menu:home',
        'menu:back',
        'menu:orders',
        'menu:support',
        'menu:language',
        'balance',
    ];

    private const ORDER_HISTORY_CURSOR_PATTERN = '/\Aorders:(older|newer):([0-9]{14}):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/D';

    private const MONTH_CURSOR_PATTERN = '/\Aom:[0-9]{4}(0[1-9]|1[0-2]):[on]:[0-9]{14}:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';

    private const PACKAGE_NAVIGATION_PATTERN = '/\A'.TelegramLinkPackageDelivery::NAVIGATION_PREFIX.'(home|support|tv):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/D';

    public function __construct(
        private TelegramBotClient $bot,
        private TelegramMenuIntents $menu,
        private TelegramOrderIntents $orders,
        private TelegramLocale $locale,
        private TelegramIntentSession $session,
        private TelegramCatalogQuerySession $catalogQueries,
        private TelegramNavigationPresenter $navigation,
        private StoreBalanceTopUpOutbound $topUpOutbound,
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
        return in_array($context->data, self::ACTIONS, true)
            || preg_match(self::PACKAGE_NAVIGATION_PATTERN, $context->data) === 1
            || preg_match(self::ORDER_HISTORY_CURSOR_PATTERN, $context->data) === 1
            || preg_match(self::MONTH_CURSOR_PATTERN, $context->data) === 1;
    }

    public function handle(TelegramCallbackContext $context): bool
    {
        if (! $this->supports($context)) {
            return false;
        }

        if (preg_match(self::PACKAGE_NAVIGATION_PATTERN, $context->data, $package) === 1) {
            $order = $this->ownedPackageOrder($context, $package[2]);
            if ($order !== null) {
                $this->presentPackageNavigation($context, $package[1] === 'tv' ? 'tv' : 'menu:'.$package[1], $order);
            } else {
                $this->answerStale($context);
            }

            return true;
        }

        $root = $this->navigation->matchRoot($context->customer, $context);
        if ($root === null && in_array($context->data, ['menu:home', 'menu:support'], true)
            && $this->ownedPackageOrder($context, $this->sentPackageReceiptOrderId($context)) !== null) {
            $this->presentPackageNavigation($context, $context->data);

            return true;
        }

        if ($root === null
            && in_array($context->data, ['balance', 'menu:home', 'menu:support'], true)
            && $context->messageId !== null
            && $this->topUpOutbound->hasSentReceiptFor(
                $context->customer,
                $context->chatId,
                $context->messageId,
            )) {
            $this->session->forgetWithLock($context->customer);
            $this->catalogQueries->forget($context->customer);
            $outcome = $this->navigation->presentOnCurrentRoot(
                $context->customer,
                $context->chatId,
                $this->surfaceFor($context, $context->data),
            );
            if ($outcome !== null) {
                $this->bot->answerCallbackQuery($context->callbackQueryId, $this->navigation->feedback($context->customer, $outcome));

                return true;
            }
        }

        if ($root === null) {
            $this->answerStale($context);

            return true;
        }

        $this->session->forgetWithLock($context->customer);
        $this->catalogQueries->forget($context->customer);

        $outcome = $this->navigation->presentOnRoot($root, $context->chatId, $this->surfaceFor($context, $context->data));

        $this->bot->answerCallbackQuery($context->callbackQueryId, $this->navigation->feedback($context->customer, $outcome));

        return true;
    }

    private function sentPackageReceiptOrderId(TelegramCallbackContext $context): ?string
    {
        if ($context->messageId === null || $context->chatId !== (string) $context->customer->telegram_id) {
            return null;
        }

        // Older package receipts used ordinary menu callbacks. Trust only an
        // acknowledged receipt in this chat, never another stale menu message.
        $effect = TelegramOutboundEffect::query()
            ->where('source_type', Order::class)
            ->where('effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)
            ->where('state', TelegramOutboundEffectState::Sent)
            ->where('telegram_chat_id', $context->chatId)
            ->where('telegram_message_id', (string) $context->messageId)
            ->first(['source_id', 'outcome_metadata']);

        return ($effect?->outcome_metadata['link_package_pending'] ?? null) === false ? $effect->source_id : null;
    }

    private function ownedPackageOrder(TelegramCallbackContext $context, ?string $orderId): ?Order
    {
        if ($orderId === null || $context->messageId === null || ! $context->isPrivate()
            || $context->chatId !== (string) $context->customer->telegram_id) {
            return null;
        }

        return $context->customer->orders()->whereKey($orderId)->whereNull('api_order_claim_id')
            ->whereHas('orderItems', fn ($items) => $items->where('delivery_format', OrderDeliveryFormat::LinkPackage))
            ->first(['id', 'invoice_number']);
    }

    private function presentPackageNavigation(TelegramCallbackContext $context, string $action, ?Order $order = null): void
    {
        $this->session->forgetWithLock($context->customer);
        $this->catalogQueries->forget($context->customer);
        $feedback = $action === 'tv'
            ? $this->locale->translate($context->customer, 'link_package.tv_feedback')
            : null;
        $this->bot->answerCallbackQuery($context->callbackQueryId, $feedback);
        $surface = $action === 'tv' && $order !== null
            ? $this->menu->tvActivationSupportSurface($context->customer, (string) $order->invoice_number)
            : $this->surfaceFor($context, $action);
        $this->navigation->presentOrEstablish($context->customer, $context->chatId, $surface, belowMessageId: $context->messageId);
    }

    private function answerStale(TelegramCallbackContext $context): void
    {
        $this->bot->answerCallbackQuery($context->callbackQueryId, $this->locale->translate($context->customer, 'callback.navigation_stale'));
    }

    private function surfaceFor(TelegramCallbackContext $context, string $action): TelegramNavigationSurface
    {
        if (preg_match(self::MONTH_CURSOR_PATTERN, $action) === 1) {
            return $this->orders->orderHistorySurface($context->customer, $action, $this->orders->monthFromCallback($action));
        }
        if (preg_match(self::ORDER_HISTORY_CURSOR_PATTERN, $action) === 1) {
            return $this->orders->orderHistorySurface($context->customer, $action);
        }

        return match ($action) {
            'menu:orders' => $this->orders->orderHistorySurface($context->customer),
            'menu:support' => $this->menu->supportSurface($context->customer),
            'menu:language' => $this->menu->languageSurface($context->customer),
            'balance' => $this->menu->balanceSurface($context->customer),
            default => $this->menu->homeSurface($context->customer, $context->chatId),
        };
    }
}
