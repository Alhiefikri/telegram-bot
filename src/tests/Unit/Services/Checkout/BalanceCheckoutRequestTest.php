<?php

namespace Tests\Unit\Services\Checkout;

use App\Enums\BalancePaymentPreference;
use App\Exceptions\CheckoutPriceChanged;
use App\Exceptions\InsufficientCheckoutBalance;
use App\Exceptions\InvalidCheckout;
use App\Exceptions\MissingCheckoutPriceConsent;
use App\Services\Checkout\BalanceCheckoutRequest;
use App\Services\Checkout\CheckoutPricingSnapshot;
use App\Services\Pricing\ProductPriceQuote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BalanceCheckoutRequestTest extends TestCase
{
    #[DataProvider('walletChoices')]
    public function test_selection_requires_a_single_authorized_wallet_that_covers_the_full_total(
        BalancePaymentPreference $preference,
        ?int $expectedIdr,
        ?int $expectedUsdt,
        ?int $idrBalance,
        ?int $usdtBalance,
        string $result,
    ): void {
        $request = new BalanceCheckoutRequest($preference, $expectedIdr, $expectedUsdt);

        if (is_a($result, InvalidCheckout::class, true)) {
            $this->expectException($result);
        }

        $intent = $request->select($preference, $this->pricing(), $idrBalance, $usdtBalance);

        $this->assertSame($result, $intent->provider());
    }

    public static function walletChoices(): array
    {
        return [
            'exact IDR' => [BalancePaymentPreference::IdrOnly, 30_000, null, 30_000, null, 'store_balance'],
            'exact micro-USDT' => [BalancePaymentPreference::UsdOnly, null, 2_000_002, null, 2_000_002, 'usdt_balance'],
            'one rupiah short even with funded USDT' => [BalancePaymentPreference::IdrOnly, 30_000, null, 29_999, 5_000_000, InsufficientCheckoutBalance::class],
            'one micro-USDT short even with funded IDR' => [BalancePaymentPreference::UsdOnly, null, 2_000_002, 50_000, 2_000_001, InsufficientCheckoutBalance::class],
            'authorized USD fallback' => [BalancePaymentPreference::IdrFirst, 30_000, 2_000_002, 29_999, 2_000_002, 'usdt_balance'],
            'authorized IDR fallback' => [BalancePaymentPreference::UsdFirst, 30_000, 2_000_002, 30_000, 2_000_001, 'store_balance'],
            'no split payment' => [BalancePaymentPreference::UsdFirst, 30_000, 2_000_002, 20_000, 1_500_000, InsufficientCheckoutBalance::class],
            'no consent for primary' => [BalancePaymentPreference::IdrFirst, null, 2_000_002, 30_000, 2_000_002, MissingCheckoutPriceConsent::class],
            'no consent for fallback' => [BalancePaymentPreference::IdrFirst, 30_000, null, 29_999, 5_000_000, InsufficientCheckoutBalance::class],
            'stale primary quote' => [BalancePaymentPreference::IdrOnly, 15_000, null, 30_000, null, CheckoutPriceChanged::class],
            'stale fallback quote even when primary is funded' => [BalancePaymentPreference::IdrFirst, 30_000, 2_000_001, 30_000, 2_000_002, CheckoutPriceChanged::class],
            'missing locked wallet' => [BalancePaymentPreference::UsdOnly, null, 2_000_002, null, null, InvalidCheckout::class],
        ];
    }

    private function pricing(): CheckoutPricingSnapshot
    {
        return new CheckoutPricingSnapshot([1 => new ProductPriceQuote(
            productId: 1,
            quantity: 2,
            baseIdrUnitAmount: 15_000,
            effectiveIdrUnitAmount: 15_000,
            baseIdrSubtotal: 30_000,
            idrSubtotal: 30_000,
            baseUsdtUnitAmount: 1_000_001,
            effectiveUsdtUnitAmount: 1_000_001,
            baseUsdtSubtotal: 2_000_002,
            usdtSubtotal: 2_000_002,
            appliedTierMinimum: null,
            appliedUsdtTierMinimum: null,
            resellerIdrUnitAmount: null,
            resellerUsdtUnitAmount: null,
            nextTier: null,
            orderedTiers: [],
        )]);
    }
}
