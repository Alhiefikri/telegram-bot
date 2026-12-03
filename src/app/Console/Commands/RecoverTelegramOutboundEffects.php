<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\TelegramOutboundEffectType;
use App\Jobs\DeleteBuyerBinanceCheckoutInstruction;
use App\Jobs\DeleteBuyerCheckoutMessages;
use App\Jobs\SendProductPriceChangeNotifications;
use App\Jobs\SendTelegramReceipt;
use App\Models\Order;
use App\Models\ProductPriceChangeEvent;
use App\Models\ProductPriceChangeNotificationRecipient;
use App\Models\SalesProofPost;
use App\Models\StoreChannelSetting;
use App\Services\Telegram\AdminOrderNotificationDeliveryPipeline;
use App\Services\Telegram\CheckoutInstructionDeliveryPipeline;
use App\Services\Telegram\ProductPriceChangeNotificationService;
use App\Services\Telegram\SalesProofDeliveryPipeline;
use App\Services\Telegram\StockNotificationDeliveryPipeline;
use App\Services\Telegram\TelegramBroadcastService;
use App\Services\Telegram\TelegramOutboundEffectDispatcher;
use App\Services\Telegram\TelegramOutboundEffectLedgerProtocol;
use App\Services\Telegram\TelegramOutboundEffectRecovery;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\Telegram\TelegramOutboundRecoveryPage;
use App\Services\Telegram\TelegramOutboundRecoveryStageRunner;
use App\Support\PaymentProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecoverTelegramOutboundEffects extends Command
{
    public const PARTIAL_SUCCESS = 2;

    public const NO_PROGRESS = 3;

    /**
     * Observed production stock-recovery scans peaked at 4.35s. A 5s guard
     * cancelled them during ordinary database contention, so keep a wider
     * margin while the 40s process deadline still bounds the whole sweep.
     */
    private const STATEMENT_TIMEOUT_MILLISECONDS = 10_000;

    protected $signature = 'telegram:recover-outbound {--chunk=100} {--queue=notifications} {--max-items=25} {--max-seconds=40}';

    protected $description = 'Run one bounded recovery page for Telegram outbound effects.';

    public function handle(TelegramOutboundRecoveryStageRunner $stages): int
    {
        $stages->beginInvocation();
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);
        $maxItems = filter_var($this->option('max-items'), FILTER_VALIDATE_INT);
        $maxSeconds = filter_var($this->option('max-seconds'), FILTER_VALIDATE_INT);

        if ($chunk === false || $chunk < 1 || $chunk > 1000
            || $maxItems === false || $maxItems < 1 || $maxItems > 100
            || $maxSeconds === false || $maxSeconds < 1 || $maxSeconds > 50) {
            $this->error('telegram:recover-outbound limits are invalid (chunk 1-1000, max-items 1-100, max-seconds 1-50).');

            return self::FAILURE;
        }

        if (! function_exists('pcntl_alarm') || ! function_exists('pcntl_async_signals') || ! defined('SIGALRM')) {
            $this->error('telegram:recover-outbound requires pcntl for its hard execution deadline.');

            return self::FAILURE;
        }

        $previousAsyncSignals = pcntl_async_signals();
        $previousAlarmHandler = pcntl_signal_get_handler(SIGALRM);
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($maxSeconds): void {
            fwrite(STDERR, "telegram:recover-outbound exceeded {$maxSeconds}s execution deadline.\n");
            exit(124);
        });
        pcntl_alarm($maxSeconds);
        $startedAt = hrtime(true);

        try {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET statement_timeout = '.self::STATEMENT_TIMEOUT_MILLISECONDS);
            }

            $pageLimit = min($chunk, $maxItems);
            $pages = app(TelegramOutboundRecoveryPage::class);
            $cutoff = now()->subSeconds(max(60, (int) config('services.telegram.claim_lease_seconds', 600)));
            $dispatched = 0;
            $outboundEffects = app(TelegramOutboundEffectService::class);
            $ledger = app(TelegramOutboundEffectLedgerProtocol::class);
            $dispatcher = app(TelegramOutboundEffectDispatcher::class);
            $recovery = app(TelegramOutboundEffectRecovery::class);

            $operations = [
                'recover_expired_leases' => fn (): int => $recovery->recoverExpiredLeases(now(), $pageLimit),
            ];

            foreach ([
                'reconcile_completed_receipt_projections' => fn () => $recovery->reconcileCompletedReceiptProjections($pageLimit),
                'reconcile_missing_receipt_action_panels' => fn () => $recovery->reconcileMissingReceiptActionPanels($pageLimit),
                'reconcile_sent_manual_payment_proof_projections' => fn () => $recovery->reconcileSentManualPaymentProofProjections($pageLimit),
                'reconcile_sent_sales_proof_projections' => fn () => $recovery->reconcileSentSalesProofProjections($pageLimit),
                'reconcile_sent_admin_broadcast_projections' => fn () => $recovery->reconcileSentAdminBroadcastProjections($pageLimit),
                'reconcile_sent_checkout_instruction_projections' => fn () => $recovery->reconcileSentCheckoutInstructionProjections($pageLimit),
                'reconcile_sent_admin_order_projections' => fn () => $recovery->reconcileSentAdminOrderProjections($pageLimit),
            ] as $stage => $operation) {
                $operations[$stage] = $operation;
            }

            $operations['dispatch_ready_effects'] = function () use ($ledger, $pages, $pageLimit, $dispatcher, &$dispatched): void {
                $dispatchTypes = [
                    TelegramOutboundEffectType::BalanceAdjustmentNotice->value,
                    TelegramOutboundEffectType::SupplierManualTakeoverNotice->value,
                    TelegramOutboundEffectType::BalanceOperationsAlert->value,
                    TelegramOutboundEffectType::OwnerCompensationNotification->value,
                    TelegramOutboundEffectType::UsdtRefundReceipt->value,
                    TelegramOutboundEffectType::TelegramStarsInvoice->value,
                    TelegramOutboundEffectService::TYPE_MANUAL_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_KLIKQRIS_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_SAKURUPIAH_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_WIJAYAPAY_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_PAKASIR_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_BINANCE_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_BSC_CHECKOUT,
                    TelegramOutboundEffectService::TYPE_BALANCE_TOP_UP,
                    TelegramOutboundEffectService::TYPE_BALANCE_TOP_UP_RECEIPT,
                    TelegramOutboundEffectService::TYPE_BALANCE_TOP_UP_PAYMENT_PROOF,
                    TelegramOutboundEffectService::TYPE_BALANCE_TOP_UP_OWNER_ALERT,
                    TelegramOutboundEffectService::TYPE_BALANCE_TOP_UP_CHANNEL_PROOF,
                    TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS,
                    TelegramOutboundEffectService::TYPE_RECEIPT_TXT_DOWNLOAD,
                    TelegramOutboundEffectService::TYPE_RECEIPT_ORDER_ACTIONS,
                    TelegramOutboundEffectService::TYPE_ADMIN_PENDING,
                    TelegramOutboundEffectService::TYPE_ADMIN_PAID,
                    TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED,
                    TelegramOutboundEffectType::AdminOrderReviewNotification->value,
                    TelegramOutboundEffectService::TYPE_MANUAL_PAYMENT_PROOF,
                    TelegramOutboundEffectService::TYPE_SALES_PROOF,
                    TelegramOutboundEffectService::TYPE_PRICE_CHANGE_NOTIFICATION,
                    TelegramOutboundEffectService::TYPE_PRICE_CHANGE_STORE_CHANNEL,
                ];
                $at = now();
                $dispatchFamilies = array_map(
                    fn (string $effectType) => $ledger->readyToDispatchQuery($at, $effectType),
                    $dispatchTypes,
                );
                $pages->loadUnion('dispatchable_effects', $dispatchFamilies, $pageLimit)
                    ->each(function ($effect) use (&$dispatched, $dispatcher): void {
                        $dispatcher->dispatch(
                            $effect,
                            now()->toISOString(),
                            enqueueStage: SendTelegramReceipt::ENQUEUE_RECOVERY,
                            enqueueReason: SendTelegramReceipt::REASON_RECOVERY_SWEEP,
                        );
                        $dispatched++;
                    });
            };

            $operations['recover_missing_store_balance_top_up_effects'] = fn (): int => $recovery->recoverMissingStoreBalanceTopUpEffects($pageLimit);
            $operations['recover_missing_api_sales_proofs'] = fn (): int => app(SalesProofDeliveryPipeline::class)->recoverMissingApiProofs($pageLimit);
            $operations['recover_admin_order_reviews'] = fn (): int => app(AdminOrderNotificationDeliveryPipeline::class)->recoverMissingReviews($pageLimit);
            $operations['recover_admin_paid_outcome_updates'] = fn (): int => app(AdminOrderNotificationDeliveryPipeline::class)->recoverPaidOutcomeUpdates($pageLimit);
            $operations['recover_local_review_cleanup'] = fn (): int => app(AdminOrderNotificationDeliveryPipeline::class)->recoverLocalReviewCleanup($pageLimit);

            $operations['recover_sales_proof_posts'] = function () use ($pages, $pageLimit, $outboundEffects, $dispatcher, &$dispatched): void {
                $salesProofPosts = SalesProofPost::query()
                    ->whereIn('status', [
                        SalesProofPost::STATUS_PENDING,
                        SalesProofPost::STATUS_FAILED,
                        SalesProofPost::STATUS_SENDING,
                        SalesProofPost::STATUS_UNKNOWN,
                        SalesProofPost::STATUS_MANUAL_REVIEW,
                    ])
                    ->where('attempts', '<', TelegramOutboundEffectService::SALES_PROOF_MAX_ATTEMPTS)
                    ->whereNotExists(function ($effects): void {
                        $effects
                            ->selectRaw('1')
                            ->from('telegram_outbound_effects as sales_proof_effects')
                            ->where('sales_proof_effects.source_type', Order::class)
                            ->where('sales_proof_effects.effect_type', TelegramOutboundEffectService::TYPE_SALES_PROOF)
                            ->whereRaw('sales_proof_effects.source_id = CAST(sales_proof_posts.order_id AS TEXT)');
                    })
                    ->with('order');
                $pages->load('sales_proof_posts', $salesProofPosts, $pageLimit)
                    ->each(function ($post) use (&$dispatched, $outboundEffects, $dispatcher): void {
                        if ($post->order === null) {
                            return;
                        }

                        $effect = $outboundEffects->materializeSalesProofPostEffect($post->order);
                        if ($effect !== null
                            && in_array($effect->state, [
                                TelegramOutboundEffectState::Pending,
                                TelegramOutboundEffectState::Failed,
                            ], true)
                            && ($effect->next_attempt_at === null || $effect->next_attempt_at->lte(now()))) {
                            $dispatcher->dispatch($effect, now()->toISOString());
                            $dispatched++;
                        }
                    });
            };

            $operations['reconcile_stock_notifications'] = fn (): int => app(StockNotificationDeliveryPipeline::class)->reconcile($pageLimit);

            // Source discovery is ledger-only: committed lifecycle rows without
            // an effect are materialized here, while every delivery attempt still
            // goes through the shared claim/finalization protocol. The SQL guards
            // mirror the per-order conditions below so a steady-state table is not
            // rescanned row by row on every sweep.
            $operations['recover_order_lifecycle_effects'] = function () use ($pages, $pageLimit, $outboundEffects, $dispatcher, &$dispatched): void {
                $orderDiscoveryQuery = Order::query()
                    ->with(['customer', 'payments'])
                    ->where(fn ($query) => $query
                        ->where('payment_status', 'paid')
                        ->orWhereDoesntHave('payments', fn ($payments) => $payments->where('provider', PaymentProvider::TELEGRAM_STARS)))
                    ->where(function ($orders): void {
                        $orders
                            ->where(function ($checkout): void {
                                $checkout
                                    ->where('order_status', 'pending_payment')
                                    ->where('payment_status', 'pending')
                                    ->where(function ($expiry): void {
                                        $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now());
                                    })
                                    ->whereNotExists(function ($effects): void {
                                        $effects
                                            ->selectRaw('1')
                                            ->from('telegram_outbound_effects as checkout_discovery_effects')
                                            ->where('checkout_discovery_effects.source_type', Order::class)
                                            ->whereIn('checkout_discovery_effects.effect_type', TelegramOutboundEffectService::CHECKOUT_EFFECT_TYPES)
                                            ->whereRaw('checkout_discovery_effects.source_id = CAST(orders.id AS TEXT)');
                                    });
                            })
                            ->orWhere(function ($paid): void {
                                $paid
                                    ->whereIn('order_status', ['processing', 'completed'])
                                    ->where('payment_status', 'paid')
                                    ->whereNotExists(function ($effects): void {
                                        $effects
                                            ->selectRaw('1')
                                            ->from('telegram_outbound_effects as receipt_discovery_effects')
                                            ->where('receipt_discovery_effects.source_type', Order::class)
                                            ->where('receipt_discovery_effects.effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)
                                            ->whereRaw('receipt_discovery_effects.source_id = CAST(orders.id AS TEXT)');
                                    });
                            })
                            ->orWhere(function ($expired): void {
                                $expired
                                    ->where('order_status', 'expired')
                                    ->where('payment_status', 'expired')
                                    ->whereNotExists(function ($effects): void {
                                        $effects
                                            ->selectRaw('1')
                                            ->from('telegram_outbound_effects as expired_admin_discovery_effects')
                                            ->where('expired_admin_discovery_effects.source_type', Order::class)
                                            ->where('expired_admin_discovery_effects.effect_type', TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED)
                                            ->whereRaw('expired_admin_discovery_effects.source_id = CAST(orders.id AS TEXT)');
                                    });
                            })
                            ->orWhere(function ($manual): void {
                                $manual->where('order_status', 'completed')->where('payment_status', 'paid')
                                    ->whereHas('orderItems.stockItems', fn ($stock) => $stock->where('is_order_only', true))
                                    ->whereNotExists(function ($effects): void {
                                        $effects->selectRaw('1')->from('telegram_outbound_effects as manual_receipts')
                                            ->where('manual_receipts.source_type', Order::class)
                                            ->where('manual_receipts.effect_type', TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS)
                                            ->whereRaw('manual_receipts.source_id = CAST(orders.id AS TEXT)')
                                            ->where('manual_receipts.effect_group_key', 'like', '%:manual-local%');
                                    });
                            })
                            ->orWhere(function ($pendingAdmin): void {
                                $pendingAdmin
                                    ->where('order_status', 'pending_payment')
                                    ->where('payment_status', 'pending')
                                    ->where(function ($expiry): void {
                                        $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now());
                                    })
                                    ->whereNotExists(function ($effects): void {
                                        $effects
                                            ->selectRaw('1')
                                            ->from('telegram_outbound_effects as pending_admin_discovery_effects')
                                            ->where('pending_admin_discovery_effects.source_type', Order::class)
                                            ->where('pending_admin_discovery_effects.effect_type', TelegramOutboundEffectService::TYPE_ADMIN_PENDING)
                                            ->whereRaw('pending_admin_discovery_effects.source_id = CAST(orders.id AS TEXT)');
                                    });
                            })
                            ->orWhere(function ($paidAdmin): void {
                                $paidAdmin
                                    ->whereIn('order_status', ['processing', 'completed'])
                                    ->where('payment_status', 'paid')
                                    ->whereNotExists(function ($effects): void {
                                        $effects
                                            ->selectRaw('1')
                                            ->from('telegram_outbound_effects as paid_admin_discovery_effects')
                                            ->where('paid_admin_discovery_effects.source_type', Order::class)
                                            ->where('paid_admin_discovery_effects.effect_type', TelegramOutboundEffectService::TYPE_ADMIN_PAID)
                                            ->whereRaw('paid_admin_discovery_effects.source_id = CAST(orders.id AS TEXT)');
                                    });
                            });
                    })
                    ->orderBy('id');
                $pages->load('order_discovery', $orderDiscoveryQuery, $pageLimit)
                    ->each(function ($order) use (&$dispatched, $outboundEffects, $dispatcher): void {
                        $payment = $order->payments->first(
                            fn ($candidate): bool => TelegramOutboundEffectService::typeForPayment($candidate) !== null,
                        );
                        if ($payment !== null
                            && $order->order_status->value === 'pending_payment'
                            && $order->payment_status->value === 'pending') {
                            $checkoutType = TelegramOutboundEffectService::typeForPayment($payment);
                            if ($checkoutType !== null && $outboundEffects->forOrder($order->id, $checkoutType) === null) {
                                $effect = $outboundEffects->recordCheckoutInstructions($order, $payment, $order->customer);
                                if ($effect !== null) {
                                    $dispatcher->dispatch($effect, now()->toISOString());
                                    $dispatched++;
                                }
                            }
                        }

                        if (in_array($order->order_status->value, ['processing', 'completed'], true)
                            && $order->payment_status->value === 'paid') {
                            $stage = 'receipt_materialization';

                            try {
                                if (TelegramOutboundEffectService::hasOrderOnlyReceipt($order)
                                    || $outboundEffects->forOrder($order->id, TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS) === null) {
                                    $effect = $outboundEffects->recordReceipt($order, $order->customer);
                                    if ($effect !== null) {
                                        $stage = 'receipt_dispatch';
                                        $dispatcher->dispatch(
                                            $effect,
                                            now()->toISOString(),
                                            enqueueStage: SendTelegramReceipt::ENQUEUE_RECOVERY,
                                            enqueueReason: SendTelegramReceipt::REASON_RECOVERY_SWEEP,
                                        );
                                        $dispatched++;
                                        Log::info('telegram.receipt_recovery_materialized', [
                                            'order_id' => (string) $order->getKey(),
                                            'stage' => $stage,
                                            'status' => 'dispatched',
                                            'effect_id' => (string) $effect->getKey(),
                                        ]);
                                    }
                                }
                            } catch (Throwable $exception) {
                                Log::warning('telegram.receipt_recovery_failed', [
                                    'order_id' => (string) $order->getKey(),
                                    'stage' => $stage,
                                    'status' => 'failed',
                                    'error_code' => $stage === 'receipt_dispatch'
                                        ? 'receipt_dispatch_failed'
                                        : 'receipt_materialization_failed',
                                    'exception' => $exception::class,
                                ]);
                            }
                        }

                        $adminType = match (true) {
                            $order->order_status->value === 'pending_payment' && $order->payment_status->value === 'pending' => TelegramOutboundEffectService::TYPE_ADMIN_PENDING,
                            in_array($order->order_status->value, ['processing', 'completed'], true) && $order->payment_status->value === 'paid' => TelegramOutboundEffectService::TYPE_ADMIN_PAID,
                            $order->order_status->value === 'expired' && $order->payment_status->value === 'expired' => TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED,
                            default => null,
                        };
                        if ($adminType !== null && $outboundEffects->forOrder($order->id, $adminType) === null) {
                            $effect = match ($adminType) {
                                TelegramOutboundEffectService::TYPE_ADMIN_PENDING => $outboundEffects->recordAdminOrderPendingNotification($order),
                                TelegramOutboundEffectService::TYPE_ADMIN_PAID => $outboundEffects->recordAdminOrderPaidNotification($order),
                                TelegramOutboundEffectService::TYPE_ADMIN_EXPIRED => $outboundEffects->recordAdminOrderExpiredNotification($order),
                                default => null,
                            };
                            if ($effect !== null) {
                                $dispatcher->dispatch($effect, now()->toISOString());
                                $dispatched++;
                            }
                        }
                    });
            };

            // Cleanup eligibility must mirror the cleaner's own guards. When the
            // scan keeps selecting orders the cleaner skips, every sweep
            // rediscovers them and dispatches deletion jobs that can never do
            // anything.
            $operations['cleanup_eligible_orders'] = function () use ($pages, $pageLimit, $cutoff, &$dispatched): void {
                $cleanupOrders = Order::query()
                    ->whereIn('order_status', ['completed', 'cancelled'])
                    ->where(function ($query) use ($cutoff): void {
                        // The Binance-manual instruction cleaner deletes its tracked
                        // message without requiring the completed receipt marker.
                        $query->where(function ($binance) use ($cutoff): void {
                            $binance
                                ->whereNotNull('manual_checkout_customer_notification_chat_id')
                                ->whereNotNull('manual_checkout_customer_notification_message_id')
                                ->whereNull('manual_checkout_customer_notification_deleted_at')
                                ->where(function ($claim) use ($cutoff): void {
                                    $claim->whereNull('manual_checkout_customer_notification_deletion_started_at')
                                        ->orWhere('manual_checkout_customer_notification_deletion_started_at', '<=', $cutoff);
                                })
                                ->whereHas('payments', fn ($payments) => $payments
                                    ->where('provider', PaymentProvider::MANUAL)
                                    ->whereIn('method', ['BINANCE_PAY_ID', 'USDT_BEP20']));
                        })->orWhere(function ($tracked) use ($cutoff): void {
                            $tracked
                                ->where(function ($receipt): void {
                                    $receipt->where('order_status', 'cancelled')
                                        ->orWhereNotNull('telegram_receipt_sent_at');
                                })
                                ->where(function ($messages) use ($cutoff): void {
                                    $messages->where(function ($checkout) use ($cutoff): void {
                                        $checkout
                                            ->whereNotNull('manual_checkout_customer_notification_chat_id')
                                            ->whereNotNull('manual_checkout_customer_notification_message_id')
                                            ->whereNull('manual_checkout_customer_notification_deleted_at')
                                            ->where(function ($claim) use ($cutoff): void {
                                                $claim->whereNull('manual_checkout_customer_notification_deletion_started_at')
                                                    ->orWhere('manual_checkout_customer_notification_deletion_started_at', '<=', $cutoff);
                                            });
                                    })->orWhere(function ($detail) use ($cutoff): void {
                                        $detail
                                            ->whereNotNull('buyer_order_detail_message_chat_id')
                                            ->whereNotNull('buyer_order_detail_message_id')
                                            ->whereNull('buyer_order_detail_message_deleted_at')
                                            ->where(function ($claim) use ($cutoff): void {
                                                $claim->whereNull('buyer_order_detail_message_deletion_started_at')
                                                    ->orWhere('buyer_order_detail_message_deletion_started_at', '<=', $cutoff);
                                            });
                                    })->orWhereExists(function ($effects) use ($cutoff): void {
                                        $effects->selectRaw('1')
                                            ->from('telegram_outbound_effects')
                                            ->where('source_type', Order::class)
                                            ->whereRaw('source_id = CAST(orders.id AS TEXT)')
                                            ->whereIn('effect_type', CheckoutInstructionDeliveryPipeline::EFFECT_TYPES)
                                            ->where('state', TelegramOutboundEffectState::Sent->value)
                                            ->whereNotNull('telegram_chat_id')
                                            ->whereNotNull('telegram_message_id')
                                            ->whereNull('telegram_message_deleted_at')
                                            ->where(function ($claim) use ($cutoff): void {
                                                $claim->whereNull('telegram_message_deletion_started_at')
                                                    ->orWhere('telegram_message_deletion_started_at', '<=', $cutoff);
                                            });
                                    });
                                });
                        });
                    })
                    ->select(['id', 'order_status', 'telegram_receipt_sent_at'])
                    ->orderBy('id');
                $pages->load('order_cleanup', $cleanupOrders, $pageLimit)
                    ->each(function ($order) use (&$dispatched): void {
                        $job = $order->order_status === OrderStatus::Completed
                            && $order->telegram_receipt_sent_at === null
                            && $order->payments()->where('provider', PaymentProvider::MANUAL)->whereIn('method', ['BINANCE_PAY_ID', 'USDT_BEP20'])->exists()
                            ? DeleteBuyerBinanceCheckoutInstruction::dispatch($order->id, now()->toISOString())
                            : DeleteBuyerCheckoutMessages::dispatch($order->id, now()->toISOString());
                        $job
                            ->onQueue((string) $this->option('queue'));
                        $dispatched++;
                    });
            };

            $operations['recover_price_change_notifications'] = function () use ($pages, $pageLimit, &$dispatched): void {
                $storeChannelTargetConfigured = StoreChannelSetting::query()
                    ->where('singleton_key', StoreChannelSetting::SINGLETON_KEY)
                    ->where(function ($setting): void {
                        $setting->whereNotNull('telegram_chat_id')->where('telegram_chat_id', '<>', '')
                            ->orWhere(fn ($username) => $username->whereNotNull('channel_username')->where('channel_username', '<>', ''));
                    })
                    ->exists();

                $priceChangeEvents = ProductPriceChangeEvent::query()
                    ->where(function ($query) use ($storeChannelTargetConfigured): void {
                        $query
                            ->whereNull('recipients_materialized_at')
                            ->orWhereHas('recipients', function ($recipients): void {
                                $recipients
                                    ->whereNull('sent_at')
                                    ->where('attempts', '<', TelegramOutboundEffectService::PRICE_CHANGE_MAX_ATTEMPTS)
                                    ->whereNotExists(function ($effects): void {
                                        $effects
                                            ->selectRaw('1')
                                            ->from('telegram_outbound_effects as price_recipient_effects')
                                            ->where('price_recipient_effects.source_type', ProductPriceChangeNotificationRecipient::class)
                                            ->where('price_recipient_effects.effect_type', TelegramOutboundEffectService::TYPE_PRICE_CHANGE_NOTIFICATION)
                                            ->whereRaw('price_recipient_effects.source_id = CAST(product_price_change_notification_recipients.id AS TEXT)');
                                    });
                            })
                            ->when($storeChannelTargetConfigured, function ($query): void {
                                $query->orWhere(function ($storeChannel): void {
                                    $storeChannel
                                        ->whereNull('store_channel_sent_at')
                                        ->where('store_channel_attempts', '<', TelegramOutboundEffectService::PRICE_CHANGE_STORE_CHANNEL_MAX_ATTEMPTS)
                                        ->whereNotExists(function ($effects): void {
                                            $effects
                                                ->selectRaw('1')
                                                ->from('telegram_outbound_effects as price_channel_effects')
                                                ->where('price_channel_effects.source_type', ProductPriceChangeEvent::class)
                                                ->where('price_channel_effects.effect_type', TelegramOutboundEffectService::TYPE_PRICE_CHANGE_STORE_CHANNEL)
                                                ->whereRaw('price_channel_effects.source_id = CAST(product_price_change_events.id AS TEXT)');
                                        });
                                });
                            });
                    })
                    ->orderBy('id');
                $pages->load('price_change_events', $priceChangeEvents, $pageLimit)
                    ->each(function ($event) use (&$dispatched): void {
                        app(ProductPriceChangeNotificationService::class)->recoverMissingRecipientEffects($event);
                        SendProductPriceChangeNotifications::dispatch($event->id, now()->toISOString())
                            ->onQueue('telegram-broadcast');
                        $dispatched++;
                    });
            };

            $operations['recover_admin_broadcasts'] = function () use ($pages, $pageLimit, &$dispatched): void {
                $broadcastService = app(TelegramBroadcastService::class);
                $recoverableBroadcasts = $broadcastService->recoverableBroadcastsQuery(now());
                $pages->load('broadcasts', $recoverableBroadcasts, $pageLimit)
                    ->each(function ($broadcast) use (&$dispatched, $broadcastService): void {
                        $broadcastService->dispatchAdminBroadcastForRecovery($broadcast);
                        $dispatched++;
                    });
            };

            // Leave one statement-timeout window plus shutdown margin before
            // SIGALRM. Individual stuck stages still retain the hard deadline.
            $reserveSeconds = min(self::STATEMENT_TIMEOUT_MILLISECONDS / 1000 + 2, $maxSeconds / 2);
            $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
            $results = $stages->run($operations, max(0, $maxSeconds - $reserveSeconds - $elapsedSeconds));
            $staleLeases = (int) ($results['recover_expired_leases'] ?? 0);
            foreach ([
                'recover_missing_store_balance_top_up_effects',
                'recover_missing_api_sales_proofs',
                'recover_admin_order_reviews',
                'recover_admin_paid_outcome_updates',
                'reconcile_stock_notifications',
            ] as $stage) {
                $dispatched += (int) ($results[$stage] ?? 0);
            }

            if ($stages->failed()) {
                $this->error('telegram:recover-outbound completed with stage failures: '.implode(', ', array_keys($stages->failures())));

                if ($staleLeases > 0) {
                    $this->info("telegram:recover-outbound stale_unknown={$staleLeases}");
                }

                return self::FAILURE;
            }

            $completeCoverage = $stages->completedHealthyPass();
            $status = $completeCoverage
                ? 'completed cleanly'
                : ($results !== [] ? 'made bounded progress; healthy coverage incomplete' : 'deferred without progress; healthy coverage incomplete');
            $this->info("telegram:recover-outbound {$status}: dispatched={$dispatched}");

            if ($staleLeases > 0) {
                $this->info("telegram:recover-outbound stale_unknown={$staleLeases}");
            }

            return $completeCoverage
                ? self::SUCCESS
                : ($results !== [] ? self::PARTIAL_SUCCESS : self::NO_PROGRESS);
        } catch (Throwable $exception) {
            $stages->invalidateHealthEvidence();

            throw $exception;
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previousAlarmHandler);
            pcntl_async_signals($previousAsyncSignals);
        }
    }
}
