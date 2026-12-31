<?php

use App\Http\Controllers\Admin\AdminAgentBalanceProposalController;
use App\Http\Controllers\Admin\AdminBalanceAdjustmentController;
use App\Http\Controllers\Admin\AdminBalanceReportController;
use App\Http\Controllers\Admin\AdminBroadcastController;
use App\Http\Controllers\Admin\AdminBscReceiverController;
use App\Http\Controllers\Admin\AdminCategoryCreateController;
use App\Http\Controllers\Admin\AdminCategoryDeleteController;
use App\Http\Controllers\Admin\AdminCategoryUpdateController;
use App\Http\Controllers\Admin\AdminCheckoutMaintenanceController;
use App\Http\Controllers\Admin\AdminCustomerApiAvailabilityController;
use App\Http\Controllers\Admin\AdminCustomerUsdtFundingPauseController;
use App\Http\Controllers\Admin\AdminCustomerUsdtFundingPolicyController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminFakeSalesProofPostController;
use App\Http\Controllers\Admin\AdminLoginController;
use App\Http\Controllers\Admin\AdminManualFulfillmentReviewController;
use App\Http\Controllers\Admin\AdminOrderCancelReleaseController;
use App\Http\Controllers\Admin\AdminOrderCredentialMailResendController;
use App\Http\Controllers\Admin\AdminOrderDetailController;
use App\Http\Controllers\Admin\AdminOrderManualCompleteController;
use App\Http\Controllers\Admin\AdminOrderManualRejectController;
use App\Http\Controllers\Admin\AdminPasswordConfirmationController;
use App\Http\Controllers\Admin\AdminPaymentModeController;
use App\Http\Controllers\Admin\AdminPaymentQrTemplateController;
use App\Http\Controllers\Admin\AdminPaymentReconcileController;
use App\Http\Controllers\Admin\AdminProductAccountStockController;
use App\Http\Controllers\Admin\AdminProductCardsController;
use App\Http\Controllers\Admin\AdminProductCreateController;
use App\Http\Controllers\Admin\AdminProductDeleteController;
use App\Http\Controllers\Admin\AdminProductFamilyCreateController;
use App\Http\Controllers\Admin\AdminProductFamilyDeleteController;
use App\Http\Controllers\Admin\AdminProductFamilyMembershipController;
use App\Http\Controllers\Admin\AdminProductFamilyReorderController;
use App\Http\Controllers\Admin\AdminProductFamilyUpdateController;
use App\Http\Controllers\Admin\AdminProductStockController;
use App\Http\Controllers\Admin\AdminProductStockItemDeleteController;
use App\Http\Controllers\Admin\AdminProductStockItemsBulkDeleteController;
use App\Http\Controllers\Admin\AdminProductStockItemsController;
use App\Http\Controllers\Admin\AdminProductStockItemUpdateController;
use App\Http\Controllers\Admin\AdminProductUpdateController;
use App\Http\Controllers\Admin\AdminProductVisibilityController;
use App\Http\Controllers\Admin\AdminProductWorkspaceController;
use App\Http\Controllers\Admin\AdminSakurupiahChannelController;
use App\Http\Controllers\Admin\AdminSalesProofRetryController;
use App\Http\Controllers\Admin\AdminStarsPricingPolicyController;
use App\Http\Controllers\Admin\AdminStarsRefundController;
use App\Http\Controllers\Admin\AdminStoreBalanceFundingPolicyController;
use App\Http\Controllers\Admin\AdminStoreBalanceTopUpCompensationController;
use App\Http\Controllers\Admin\AdminStoreChannelController;
use App\Http\Controllers\Admin\AdminStoreChannelTestController;
use App\Http\Controllers\Admin\AdminStorefrontBannersController;
use App\Http\Controllers\Admin\AdminStorefrontPlaceholderController;
use App\Http\Controllers\Admin\AdminSupplierController;
use App\Http\Controllers\Admin\AdminSupplierInvoiceRecoveryController;
use App\Http\Controllers\Admin\AdminSupplierMarginController;
use App\Http\Controllers\Admin\AdminSupportSettingsController;
use App\Http\Controllers\Admin\AdminTelegramOutboundEffectController;
use App\Http\Controllers\Admin\AdminTelegramWelcomeBannerController;
use App\Http\Controllers\Admin\AdminUsdtTopUpReviewController;
use App\Http\Controllers\CustomerAccountController;
use App\Http\Controllers\CustomerEmailOtpController;
use App\Http\Controllers\CustomerGoogleAuthenticationController;
use App\Http\Controllers\CustomerIdentityController;
use App\Http\Controllers\CustomerPasswordAuthenticationController;
use App\Http\Controllers\StorefrontApiDocsController;
use App\Http\Controllers\StorefrontController;
use App\Http\Controllers\StorefrontFunnelEventController;
use App\Http\Controllers\StorefrontLegacyProductFamilyRedirectController;
use App\Http\Controllers\StorefrontLlmsController;
use App\Http\Controllers\StorefrontLocaleController;
use App\Http\Controllers\StorefrontLoginGuideController;
use App\Http\Controllers\StorefrontOrderAccessController;
use App\Http\Controllers\StorefrontPolicyController;
use App\Http\Controllers\StorefrontProductController;
use App\Http\Controllers\StorefrontProductFamilyController;
use App\Http\Controllers\StorefrontRobotsController;
use App\Http\Controllers\StorefrontShopBinanceOrderIdController;
use App\Http\Controllers\StorefrontShopBscTxHashController;
use App\Http\Controllers\StorefrontShopCartController;
use App\Http\Controllers\StorefrontShopCheckoutController;
use App\Http\Controllers\StorefrontShopCheckoutReviewController;
use App\Http\Controllers\StorefrontShopController;
use App\Http\Controllers\StorefrontShopCredentialMailResendController;
use App\Http\Controllers\StorefrontShopOrderCancelController;
use App\Http\Controllers\StorefrontShopOrderController;
use App\Http\Controllers\StorefrontShopOrderQrisController;
use App\Http\Controllers\StorefrontShopOrderStatusController;
use App\Http\Controllers\StorefrontSitemapController;
use App\Http\Controllers\StorefrontVerifiedPurchaseActivityController;
use App\Http\Controllers\StorefrontWaitlistController;
use App\Http\Middleware\EnsureCustomerAuthAvailable;
use App\Http\Middleware\ValidateCustomerSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\RedirectController;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/robots.txt', StorefrontRobotsController::class)->name('storefront.robots');
Route::get('/sitemap.xml', StorefrontSitemapController::class)->name('storefront.sitemap');
Route::get('/llms.txt', StorefrontLlmsController::class)->name('storefront.llms');
Route::get('/api-docs', [StorefrontApiDocsController::class, 'index'])->name('storefront.api-docs.index');
Route::get('/api-docs/openapi.json', [StorefrontApiDocsController::class, 'openapi'])->name('storefront.api-docs.openapi');
Route::get('/api-docs/reference.md', [StorefrontApiDocsController::class, 'reference'])->name('storefront.api-docs.reference');
Route::get('/', StorefrontController::class)
    ->middleware('storefront.locale')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('storefront.home');
Route::get('/bahasa/{locale}', [StorefrontLocaleController::class, 'catalog'])
    ->middleware('storefront.locale:private')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('storefront.locale.catalog');
Route::post('/bahasa', [StorefrontLocaleController::class, 'update'])
    ->middleware('storefront.locale:private')->name('storefront.locale.update');
Route::get('/panduan', [StorefrontLoginGuideController::class, 'index'])->middleware('storefront.locale')->name('storefront.guides.index');
Route::get('/gpt/panduan-login-akun', [StorefrontLoginGuideController::class, 'show'])->middleware('storefront.locale:private')->name('storefront.login-guide');
Route::redirect('/panduan-login-akun', '/gpt/panduan-login-akun');
Route::get('/privasi', [StorefrontPolicyController::class, 'privacy'])->middleware('storefront.locale')->name('storefront.policies.privacy');
Route::get('/syarat-ketentuan', [StorefrontPolicyController::class, 'terms'])->middleware('storefront.locale')->name('storefront.policies.terms');
Route::get('/refund', [StorefrontPolicyController::class, 'refund'])->middleware('storefront.locale')->name('storefront.policies.refund');
Route::get('/pilihan/{productFamily:slug}', StorefrontProductFamilyController::class)->middleware('storefront.locale')->name('storefront.product-families.show');
Route::get('/produk-keluarga/{slug}', StorefrontLegacyProductFamilyRedirectController::class)->name('storefront.product-families.legacy');
Route::get('/pemulihan-pesanan', [StorefrontPolicyController::class, 'recovery'])->middleware('storefront.locale')->name('storefront.policies.recovery');
Route::get('/produk/{product}', StorefrontProductController::class)->middleware('storefront.locale')->name('storefront.products.show');
Route::post('/produk/{product}/waitlist', [StorefrontWaitlistController::class, 'store'])
    ->middleware(['storefront.locale:private', 'throttle:storefront-waitlist'])
    ->name('storefront.waitlist.store');
Route::get('/waitlist/confirm/{subscription}', [StorefrontWaitlistController::class, 'confirm'])
    ->middleware('storefront.locale:private')
    ->name('storefront.waitlist.confirm');
Route::get('/waitlist/unsubscribe/{subscription}', [StorefrontWaitlistController::class, 'unsubscribe'])
    ->middleware('storefront.locale:private')
    ->name('storefront.waitlist.unsubscribe');
Route::get('/aktivitas-pembelian-terverifikasi', StorefrontVerifiedPurchaseActivityController::class)
    ->middleware('throttle:storefront-verified-purchase-activity')
    ->name('storefront.verified-purchase-activity');
Route::post('/storefront/events', StorefrontFunnelEventController::class)
    ->middleware('throttle:120,1')
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('storefront.events.store');
Route::middleware('storefront.locale:private')->group(function (): void {
    Route::get('/akses-pesanan', [StorefrontOrderAccessController::class, 'create'])->name('storefront.order-access.create');
    Route::post('/akses-pesanan', [StorefrontOrderAccessController::class, 'store'])->middleware('throttle:storefront-order-access')->name('storefront.order-access.store');
    Route::get('/akses-pesanan/{order}', [StorefrontOrderAccessController::class, 'show'])->name('storefront.order-access.show');
});

Route::prefix('shop')->name('storefront.shop.')->middleware('storefront.locale:private')->group(function (): void {
    Route::get('/', StorefrontShopController::class)->name('index');
    Route::get('cart', [StorefrontShopCartController::class, 'index'])->name('cart');
    Route::post('cart/items', [StorefrontShopCartController::class, 'store'])->name('cart.items.store');
    Route::patch('cart/items/{product}', [StorefrontShopCartController::class, 'update'])->name('cart.items.update');
    Route::delete('cart/items/{product}', [StorefrontShopCartController::class, 'destroy'])->name('cart.items.destroy');
    Route::middleware(ValidateCustomerSession::class)->group(function (): void {
        Route::get('checkout', StorefrontShopCheckoutReviewController::class)->name('checkout.start');
        Route::get('checkout/products/{product}', [StorefrontShopCheckoutReviewController::class, 'product'])->name('checkout.product');
        Route::post('checkout', StorefrontShopCheckoutController::class)->middleware('throttle:storefront-checkout')->name('checkout');
    });
    Route::get('orders/{order}', StorefrontShopOrderController::class)->middleware('storefront.signed')->name('orders.show');
    Route::get('orders/{order}/qris', StorefrontShopOrderQrisController::class)->middleware('storefront.signed')->name('orders.qris');
    Route::post('orders/{order}/binance-order-id', StorefrontShopBinanceOrderIdController::class)->middleware(['storefront.signed', 'throttle:storefront-binance-order-id'])->name('orders.binance-order-id');
    Route::post('orders/{order}/bsc-tx-hash', StorefrontShopBscTxHashController::class)->middleware(['storefront.signed', 'throttle:storefront-bsc-tx-hash'])->name('orders.bsc-tx-hash');
    Route::post('orders/{order}/status', StorefrontShopOrderStatusController::class)->middleware(['storefront.signed', 'throttle:automatic-payment-status-refresh'])->name('orders.status');
    Route::post('orders/{order}/cancel', StorefrontShopOrderCancelController::class)->middleware('storefront.signed')->name('orders.cancel');
    Route::post('orders/{order}/credential-email', StorefrontShopCredentialMailResendController::class)->middleware('throttle:storefront-credential-mail')->name('orders.credential-mail');
});
Route::redirect('/cara-loginoutlook', '/gpt/panduan-login-akun');

Route::prefix('auth/google')->name('customer.google.')->middleware([ValidateCustomerSession::class, EnsureCustomerAuthAvailable::class])->group(function (): void {
    Route::get('redirect', [CustomerGoogleAuthenticationController::class, 'redirect'])->name('redirect');
    Route::get('callback', [CustomerGoogleAuthenticationController::class, 'callback'])->name('callback');
});

Route::prefix('akun')->name('customer.')->middleware([ValidateCustomerSession::class, EnsureCustomerAuthAvailable::class])->group(function (): void {
    Route::get('/', [CustomerAccountController::class, 'landing'])->middleware('storefront.locale:private')->name('account');
    Route::get('identitas', CustomerIdentityController::class)->middleware('storefront.locale:private')->name('identity');
    Route::post('register', [CustomerPasswordAuthenticationController::class, 'register'])->name('register');
    Route::post('login', [CustomerPasswordAuthenticationController::class, 'login'])->name('login');
    Route::post('login-code', [CustomerEmailOtpController::class, 'requestCode'])->name('login-code.request');
    Route::post('login-code/consume', [CustomerEmailOtpController::class, 'consume'])->name('login-code.consume');
    Route::get('verifikasi-email', [CustomerPasswordAuthenticationController::class, 'verification'])->name('verification.show');
    Route::post('verifikasi-email', [CustomerPasswordAuthenticationController::class, 'verify'])->middleware('throttle:customer-login-consume')->name('verification.consume');
    Route::post('password-reset', [CustomerPasswordAuthenticationController::class, 'requestReset'])->name('password-reset.request');
    Route::get('password-reset/confirm', [CustomerPasswordAuthenticationController::class, 'resetForm'])->name('password-reset.show');
    Route::post('password-reset/confirm', [CustomerPasswordAuthenticationController::class, 'reset'])->middleware('throttle:customer-login-consume')->name('password-reset.consume');
    Route::post('login-link', [CustomerAccountController::class, 'requestLink'])->middleware('throttle:customer-login-link')->name('login-link.request');
    Route::get('login-link', [CustomerAccountController::class, 'loginLink'])->name('login-link.show');
    Route::post('login-link/consume', [CustomerAccountController::class, 'consume'])->middleware('throttle:customer-login-consume')->name('login-link.consume');
    Route::post('telegram/login', [CustomerAccountController::class, 'startTelegramLogin'])->name('telegram.login');
    Route::get('telegram/status', [CustomerAccountController::class, 'telegramStatus'])->name('telegram.status');
    Route::post('telegram/consume', [CustomerAccountController::class, 'consumeTelegram'])->name('telegram.consume');
    Route::middleware('auth:customer')->group(function (): void {
        Route::post('logout', [CustomerAccountController::class, 'logout'])->middleware('throttle:customer-logout')->name('logout');
        Route::post('telegram/link', [CustomerAccountController::class, 'startTelegramLink'])->name('telegram.link');
        Route::post('google/link', [CustomerGoogleAuthenticationController::class, 'link'])->name('google.link');
        Route::post('google/unlink', [CustomerGoogleAuthenticationController::class, 'unlink'])->name('google.unlink');
        Route::post('telegram/email', [CustomerPasswordAuthenticationController::class, 'enrollTelegramEmail'])->name('telegram.email');
        Route::get('profil', [CustomerAccountController::class, 'profile'])->middleware('storefront.locale:private')->name('profile.edit');
        Route::patch('profil', [CustomerAccountController::class, 'updateProfile'])->middleware('storefront.locale:private')->name('profile.update');
        Route::get('keamanan', [CustomerPasswordAuthenticationController::class, 'security'])->middleware('storefront.locale:private')->name('security');
        Route::post('keamanan/password', [CustomerPasswordAuthenticationController::class, 'setPassword'])->middleware('throttle:customer-login-consume')->name('password.enroll');
        Route::get('pesanan', [CustomerAccountController::class, 'orders'])->middleware('storefront.locale:private')->name('orders.index');
        Route::get('saldo', [CustomerAccountController::class, 'balance'])->middleware('storefront.locale:private')->name('balance.show');
        Route::post('pesanan/{order}/status', [CustomerAccountController::class, 'status'])->middleware(['storefront.locale:private', 'throttle:automatic-payment-status-refresh'])->name('orders.status');
        Route::get('pesanan/{order}', [CustomerAccountController::class, 'show'])->middleware('storefront.locale:private')->name('orders.show');
        Route::get('klaim-pesanan', [CustomerAccountController::class, 'claimForm'])->middleware('storefront.locale:private')->name('claim.create');
        Route::post('klaim-pesanan', [CustomerAccountController::class, 'claim'])->middleware('throttle:customer-order-claim')->name('claim.store');
    });
});

Route::middleware('admin.no-cache')->group(function (): void {
    // Preserve the legacy redirect's methods when Laravel adds new HTTP verbs.
    Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], '/telegram-mini-app', RedirectController::class)
        ->defaults('destination', '/admin')
        ->defaults('status', 302)
        ->name('telegram-mini-app.dashboard');
    Route::get('/admin/confirm-password', [AdminPasswordConfirmationController::class, 'create'])->name('password.confirm');
    Route::post('/admin/confirm-password', [AdminPasswordConfirmationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('admin.password.confirm.store');

    Route::prefix('admin')->name('admin.')->group(function (): void {
        Route::get('login', [AdminLoginController::class, 'create'])->name('login');
        Route::post('login', [AdminLoginController::class, 'store'])->name('login.store');
        Route::post('logout', [AdminLoginController::class, 'destroy'])->name('logout');

        Route::middleware('admin.access')->group(function (): void {
            Route::get('/', AdminDashboardController::class)->name('dashboard');
            Route::prefix('store-balance/reports')->name('store-balance.reports.')->group(function (): void {
                Route::get('/', [AdminBalanceReportController::class, 'index'])->name('index');
                Route::get('top-ups/{topUp}/proof', [AdminBalanceReportController::class, 'proof'])
                    ->whereNumber('topUp')
                    ->middleware('signed')
                    ->name('proof');
            });
            Route::post('payment-mode', AdminPaymentModeController::class)->name('payment-mode.update');
            Route::post('sakurupiah-channel', AdminSakurupiahChannelController::class)->name('sakurupiah-channel.update');
            Route::post('payment-qr-template', [AdminPaymentQrTemplateController::class, 'update'])
                ->name('payment-qr-template.update');
            Route::post('payment-qr-template/status', [AdminPaymentQrTemplateController::class, 'status'])
                ->name('payment-qr-template.status');
            Route::post('payment-qr-template/remove', [AdminPaymentQrTemplateController::class, 'destroy'])
                ->name('payment-qr-template.destroy');
            // BSC controllers persist validated pending mutations because password redirects cannot replay POST bodies.
            Route::prefix('bsc')->name('bsc.')->middleware('admin.bsc-owner')->group(function (): void {
                Route::post('receivers', [AdminBscReceiverController::class, 'store'])->name('receivers.store');
                Route::post('receivers/{receiver}/challenge', [AdminBscReceiverController::class, 'challenge'])->name('receivers.challenge');
                Route::post('receivers/{receiver}/verify', [AdminBscReceiverController::class, 'verify'])->name('receivers.verify');
                Route::post('receivers/{receiver}/manual-verify', [AdminBscReceiverController::class, 'manualVerify'])->name('receivers.manual-verify');
                Route::post('receivers/{receiver}/activate', [AdminBscReceiverController::class, 'activate'])->name('receivers.activate');
                Route::post('receivers/{receiver}/deactivate', [AdminBscReceiverController::class, 'deactivate'])->name('receivers.deactivate');
            });
            Route::post('checkout-maintenance', AdminCheckoutMaintenanceController::class)->name('checkout-maintenance.update');
            Route::prefix('stars-pricing')->name('stars-pricing.')->controller(AdminStarsPricingPolicyController::class)->group(function (): void {
                Route::get('/', 'show')->name('show');
                Route::post('preview', 'preview')->name('preview');
                Route::post('/', 'update')->name('update');
            });
            Route::prefix('stars-refunds')->name('stars-refunds.')->controller(AdminStarsRefundController::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('{payment}', 'show')->whereUuid('payment')->name('show');
                Route::post('{payment}', 'store')->whereUuid('payment')->middleware('throttle:6,1')->name('store');
            });
            Route::post('customer-api-availability', AdminCustomerApiAvailabilityController::class)
                ->middleware('admin.customer-api-owner')
                ->name('customer-api-availability.update');
            Route::prefix('store-balance/adjustments')->name('store-balance.adjustments.')->middleware('admin.store-balance-owner')->group(function (): void {
                Route::get('/', [AdminBalanceAdjustmentController::class, 'index'])->name('index');
                Route::post('previews', [AdminBalanceAdjustmentController::class, 'preview'])->name('previews.store');
                Route::post('targets', [AdminBalanceAdjustmentController::class, 'target'])->name('targets.store');
                Route::post('previews/{adjustment}/confirm', [AdminBalanceAdjustmentController::class, 'confirm'])->whereUuid('adjustment')->name('previews.confirm');
                Route::post('previews/{adjustment}/cancel', [AdminBalanceAdjustmentController::class, 'cancel'])->whereUuid('adjustment')->name('previews.cancel');
                Route::post('reversals', [AdminBalanceAdjustmentController::class, 'reversal'])->name('reversals.store');
            });
            require __DIR__.'/owner-passkeys.php';
            Route::prefix('store-balance/agent-proposals')->name('store-balance.agent-proposals.')
                ->middleware('admin.store-balance-owner')->controller(AdminAgentBalanceProposalController::class)->group(function (): void {
                    Route::get('/', 'index')->name('index');
                    Route::post('credentials', 'issue')->name('credentials.store');
                    Route::delete('credentials/{credential}', 'revoke')->whereNumber('credential')->name('credentials.revoke');
                    Route::post('{proposal}/preview', 'preview')->whereUuid('proposal')->name('preview');
                });
            Route::prefix('store-balance/usdt-review')->name('store-balance.usdt-review.')->middleware('admin.store-balance-owner')->group(function (): void {
                Route::get('/', [AdminUsdtTopUpReviewController::class, 'index'])->name('index');
                Route::post('previews', [AdminUsdtTopUpReviewController::class, 'preview'])->name('previews.store');
                Route::post('previews/{review}/confirm', [AdminUsdtTopUpReviewController::class, 'confirm'])->whereUuid('review')->name('previews.confirm');
                Route::post('recovery-previews', [AdminUsdtTopUpReviewController::class, 'recoveryPreview'])->name('recovery-previews.store');
                Route::post('recovery-previews/{recovery}/confirm', [AdminUsdtTopUpReviewController::class, 'recoveryConfirm'])->whereUuid('recovery')->name('recovery-previews.confirm');
            });
            Route::post('store-balance/funding-policy', AdminStoreBalanceFundingPolicyController::class)->name('store-balance.funding-policy.update');
            Route::post('store-balance/usdt-policy', AdminCustomerUsdtFundingPolicyController::class)
                ->middleware('admin.store-balance-owner')
                ->name('store-balance.usdt-policy.update');
            Route::post('store-balance/usdt-pauses/{scope}', [AdminCustomerUsdtFundingPauseController::class, 'store'])
                ->middleware('admin.store-balance-owner')
                ->name('store-balance.usdt-pauses.store');
            Route::delete('store-balance/usdt-pauses/{scope}', [AdminCustomerUsdtFundingPauseController::class, 'destroy'])
                ->middleware('admin.store-balance-owner')
                ->name('store-balance.usdt-pauses.destroy');
            Route::post('store-balance/top-ups/{topUp}/compensate', AdminStoreBalanceTopUpCompensationController::class)
                ->middleware('admin.store-balance-owner')
                ->name('store-balance.top-ups.compensate');
            Route::post('support-settings', AdminSupportSettingsController::class)->name('support-settings.update');
            Route::post('storefront-banners', AdminStorefrontBannersController::class)->name('storefront-banners.update');
            Route::post('storefront-placeholder', AdminStorefrontPlaceholderController::class)->name('storefront-placeholder.update');
            Route::post('telegram-welcome-banner', AdminTelegramWelcomeBannerController::class)->name('telegram-welcome-banner.update');
            Route::post('broadcast', AdminBroadcastController::class)->name('broadcast.store');
            Route::prefix('suppliers')->name('suppliers.')->group(function (): void {
                Route::get('margins', [AdminSupplierMarginController::class, 'index'])->name('margins.index');
                Route::post('margins/review', [AdminSupplierMarginController::class, 'review'])->middleware('throttle:20,1')->name('margins.review');
                Route::post('margins/save', [AdminSupplierMarginController::class, 'save'])->middleware('throttle:10,1')->name('margins.save');
                Route::post('currency-rates', [AdminSupplierController::class, 'currencyRates'])->name('currency-rates.update');
                Route::post('/', [AdminSupplierController::class, 'store'])->name('store');
                Route::patch('{supplier}', [AdminSupplierController::class, 'update'])->name('update');
                Route::delete('{supplier}', [AdminSupplierController::class, 'destroy'])->name('destroy');
                Route::post('{supplier}/sync', [AdminSupplierController::class, 'sync'])->middleware('throttle:10,1')->name('sync');
                Route::post('{supplier}/sync/force', [AdminSupplierController::class, 'forceSync'])->middleware('throttle:10,1')->name('sync.force');
                Route::get('{supplier}/catalog', [AdminSupplierController::class, 'catalog'])->name('catalog');
                Route::post('catalog/{catalogItem}/import', [AdminSupplierController::class, 'import'])->name('import');
                Route::post('catalog/{catalogItem}/map', [AdminSupplierController::class, 'map'])->name('map');
                Route::post('catalog/{catalogItem}/move', [AdminSupplierController::class, 'move'])->name('move');
                Route::delete('catalog/{catalogItem}/map', [AdminSupplierController::class, 'detach'])->name('detach');
                Route::get('monitor/purchases', [AdminSupplierController::class, 'purchases'])->name('purchases');
                Route::post('fulfillments/{fulfillment}/operate', [AdminSupplierController::class, 'operate'])->middleware('throttle:10,1')->name('operate');
                Route::post('fulfillments/{fulfillment}/resolve-invoice', AdminSupplierInvoiceRecoveryController::class)->middleware('throttle:10,1')->name('resolve-invoice');
            });
            Route::get('products/{product}/workspace', AdminProductWorkspaceController::class)->name('products.workspace');
            Route::get('products/{product}/workspace/catalog', [AdminProductWorkspaceController::class, 'catalog'])->name('products.workspace.catalog');
            Route::post('products/{product}/supplier-pricing', [AdminSupplierController::class, 'price'])->name('products.supplier-pricing');
            Route::post('products/{product}/supplier-pricing/preview', [AdminSupplierController::class, 'preview'])->name('products.supplier-pricing.preview');
            Route::post('categories', AdminCategoryCreateController::class)->name('categories.store');
            Route::patch('categories/{category}', AdminCategoryUpdateController::class)->name('categories.update');
            Route::delete('categories/{category}', AdminCategoryDeleteController::class)->name('categories.destroy');

            Route::prefix('product-families')->name('product-families.')->group(function (): void {
                Route::post('/', AdminProductFamilyCreateController::class)->name('store');
                Route::patch('order', AdminProductFamilyReorderController::class)->name('reorder');
                Route::patch('{productFamily}', AdminProductFamilyUpdateController::class)->name('update');
                Route::delete('{productFamily}', AdminProductFamilyDeleteController::class)->name('destroy');
            });

            Route::prefix('store-channel')->name('store-channel.')->group(function (): void {
                Route::post('/', AdminStoreChannelController::class)->name('update');
                Route::post('test', AdminStoreChannelTestController::class)->name('test');
                Route::post('fake-sales-proof', AdminFakeSalesProofPostController::class)->name('fake-sales-proof');
            });

            Route::prefix('orders')->name('orders.')->group(function (): void {
                Route::get('{order}', AdminOrderDetailController::class)->name('show');
                Route::post('{order}/complete-manual', AdminOrderManualCompleteController::class)->name('complete-manual');
                Route::post('{order}/reject-manual', AdminOrderManualRejectController::class)->name('reject-manual');
                Route::post('{order}/sales-proof/retry', AdminSalesProofRetryController::class)->name('sales-proof.retry');
                Route::post('{order}/cancel-release', AdminOrderCancelReleaseController::class)->name('cancel-release');
                Route::post('{order}/approve-manual-qris', [AdminOrderManualCompleteController::class, 'approveQris'])->name('approve-manual-qris');
                Route::post('{order}/credential-email', AdminOrderCredentialMailResendController::class)->name('credential-email');
            });

            Route::post('payments/{payment}/reconcile', AdminPaymentReconcileController::class)->name('payments.reconcile');

            Route::prefix('manual-fulfillment-reviews')->name('manual-fulfillment-reviews.')->group(function (): void {
                Route::get('/', [AdminManualFulfillmentReviewController::class, 'index'])->name('index');
                Route::get('{review}', [AdminManualFulfillmentReviewController::class, 'show'])->name('show');
                Route::post('{review}/resolve', [AdminManualFulfillmentReviewController::class, 'resolve'])->name('resolve');
                Route::post('{review}/balance', [AdminManualFulfillmentReviewController::class, 'convertToBalance'])
                    ->middleware('throttle:6,1,late-payment-balance:')->name('balance');
                Route::post('{review}/credentials', [AdminManualFulfillmentReviewController::class, 'provideCredentials'])->name('credentials');
                Route::post('{review}/link-packages', [AdminManualFulfillmentReviewController::class, 'linkPackages'])->name('link-packages');
                Route::post('{review}/retry-supplier', [AdminManualFulfillmentReviewController::class, 'retryUnlimitedSupplier'])->middleware('throttle:10,1')->name('retry-supplier');
                Route::post('{review}/supplier/{fulfillment}', [AdminSupplierInvoiceRecoveryController::class, 'fromReview'])->middleware('throttle:10,1')->name('supplier');
            });

            Route::prefix('telegram-outbound-effects')->name('telegram-outbound-effects.')->group(function (): void {
                Route::get('/', [AdminTelegramOutboundEffectController::class, 'index'])->name('index');
                Route::get('{effect}', [AdminTelegramOutboundEffectController::class, 'show'])->name('show');
                Route::post('{effect}/mark-sent', [AdminTelegramOutboundEffectController::class, 'markSent'])->name('mark-sent');
                Route::post('{effect}/resend', [AdminTelegramOutboundEffectController::class, 'resend'])->name('resend');
            });

            Route::prefix('products')->name('products.')->group(function (): void {
                Route::get('cards', AdminProductCardsController::class)->name('cards');
                Route::patch('{product}/family', AdminProductFamilyMembershipController::class)->name('family.update');
                Route::post('/', AdminProductCreateController::class)->name('store');
                Route::patch('{product}', AdminProductUpdateController::class)->name('update');
                Route::delete('{product}', AdminProductDeleteController::class)->name('destroy');
                Route::patch('{product}/visibility', AdminProductVisibilityController::class)->name('visibility.update');
                Route::get('{product}/stock-items', AdminProductStockItemsController::class)->name('stock-items.index');
                Route::post('{product}/stock', AdminProductStockController::class)->name('stock.store');
                Route::post('{product}/stock/accounts/review', [AdminProductAccountStockController::class, 'review'])->name('stock.accounts.review');
                Route::post('{product}/stock/accounts', AdminProductAccountStockController::class)->name('stock.accounts.store');
                Route::delete('{product}/stock-items', AdminProductStockItemsBulkDeleteController::class)->name('stock-items.bulk-destroy');
                Route::patch('{product}/stock-items/{stockItem}', AdminProductStockItemUpdateController::class)->name('stock-items.update');
                Route::delete('{product}/stock-items/{stockItem}', AdminProductStockItemDeleteController::class)->name('stock-items.destroy');
            });
        });
    });
});
