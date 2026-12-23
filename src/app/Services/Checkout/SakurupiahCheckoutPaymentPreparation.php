<?php

namespace App\Services\Checkout;

use App\Enums\CartOrigin;
use App\Exceptions\CheckoutPaymentAmountOutsideLimits;
use App\Exceptions\CheckoutPaymentUnavailable;
use App\Services\Checkout\PaymentPlan\SakurupiahCheckoutPaymentSnapshot;
use App\Services\Sakurupiah\SakurupiahChannelPolicy;
use App\Services\Sakurupiah\SakurupiahCreateInvoice;
use App\Services\Sakurupiah\SakurupiahProviderReadiness;
use App\Services\Sakurupiah\SakurupiahProviderReadinessReport;
use App\Support\PaymentProvider;

final readonly class SakurupiahCheckoutPaymentPreparation implements CheckoutPaymentPreparation
{
    public const METHOD = SakurupiahCreateInvoice::PAYMENT_METHOD_QRIS;

    public const PAYMENT_CURRENCY = 'IDR';

    public const IDENTITY = PaymentProvider::SAKURUPIAH.'|'.self::METHOD;

    public function __construct(
        private SakurupiahProviderReadiness $readiness,
    ) {}

    public function preflight(CheckoutPaymentPreflightContext $context): CheckoutPaymentPreflight
    {
        return CheckoutPaymentPreflight::withState(
            $context,
            $this->readiness->observe(channelOverride: SakurupiahChannelPolicy::selected($context->currentSetting)),
        );
    }

    public function prepare(CheckoutPaymentPreparationContext $context): CheckoutPaymentPlan
    {
        $context->preflight->assertMatches(new CheckoutPaymentPreflightContext(
            currentSetting: $context->lockedSetting,
            requestedProvider: PaymentProvider::SAKURUPIAH,
            requestedMethod: self::METHOD,
        ));

        $report = $context->preflight->stateAs(SakurupiahProviderReadinessReport::class);
        $this->readiness->assertCheckoutSnapshot($report, $context->lockedSetting);

        $code = SakurupiahChannelPolicy::selected($context->lockedSetting);
        $channel = $report->qrisChannel();
        [$minimum, $maximum] = $channel === null
            ? SakurupiahChannelPolicy::documentedLimits($code)
            : [$channel->minimumAmount(), $channel->maximumAmount()];

        $amount = $context->pricing->idrTotal();
        if ($amount < $minimum || $amount > $maximum) {
            throw new CheckoutPaymentAmountOutsideLimits($minimum, $maximum);
        }

        if ($context->cart->origin === CartOrigin::TelegramDirect) {
            $phone = trim((string) $context->lockedCustomer?->phone_number);
            if ($phone === '') {
                $phone = trim((string) $context->lockedSetting?->whatsappSupportNumber());
            }
            if ($phone === '' || strlen($phone) > SakurupiahCreateInvoice::MAX_PHONE_LENGTH) {
                throw new CheckoutPaymentUnavailable('Sakurupiah requires a valid checkout contact number.', reason: 'customer_contact_missing');
            }
        }

        $expiresAt = now()->addMinutes(15);
        $snapshot = new SakurupiahCheckoutPaymentSnapshot(
            provider: PaymentProvider::SAKURUPIAH,
            method: self::METHOD,
            paymentCurrency: self::PAYMENT_CURRENCY,
            amount: $amount,
            expiresAt: $expiresAt,
            channel: $code,
        );

        return new CheckoutPaymentPlan(
            orderCurrency: 'IDR',
            orderExpiresAt: $expiresAt,
            provider: PaymentProvider::SAKURUPIAH,
            method: self::METHOD,
            paymentCurrency: self::PAYMENT_CURRENCY,
            amount: $amount,
            paymentExpiresAt: $expiresAt,
            railSnapshot: $snapshot,
            postCreationBehavior: CheckoutPostCreationBehavior::SakurupiahInstructions,
        );
    }
}
