<?php

namespace Tests\Unit\Services\KlikQris;

use App\Enums\PaymentEventType;
use App\Services\KlikQris\KlikQrisPaymentEventLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\KlikQrisSandboxScenarios;
use Tests\TestCase;

class KlikQrisPaymentEventLoggerTest extends TestCase
{
    use RefreshDatabase;

    private const RECOVERY_FAILURE = 'status_recovery_failed';

    public function test_reading_the_current_alert_does_not_record_a_failed_check(): void
    {
        $payment = KlikQrisSandboxScenarios::klikQrisPayment();
        $logger = app(KlikQrisPaymentEventLogger::class);

        $this->assertNull($logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));
        $this->assertFalse($payment->paymentEvents()->exists());

        $logger->observeOwnerAlert($payment, self::RECOVERY_FAILURE);
        $event = $payment->paymentEvents()->sole();
        $this->travel(1)->minute();

        $expected = ['observations' => 1, 'alreadyAlerted' => false];
        $this->assertSame($expected, $logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));
        $this->assertSame($expected, $logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));
        $this->assertTrue($event->last_received_at->equalTo($event->fresh()->last_received_at));
        $this->assertSame(1, $payment->paymentEvents()->count());
    }

    public function test_legacy_pending_observations_do_not_count_as_failed_status_checks(): void
    {
        $payment = KlikQrisSandboxScenarios::klikQrisPayment();
        $logger = app(KlikQrisPaymentEventLogger::class);
        for ($observation = 0; $observation < 3; $observation++) {
            $logger->observeOwnerAlert($payment, 'recovery_pending');
        }

        $this->assertNull($logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));

        $logger->observeOwnerAlert($payment, self::RECOVERY_FAILURE);

        $this->assertSame(['observations' => 1, 'alreadyAlerted' => false], $logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));
        $this->assertNull($logger->currentOwnerAlertObservation($payment, 'recovery_pending'));
        $this->assertSame([3, 1], $payment->paymentEvents()->where('event_type', PaymentEventType::OwnerAlert->value)->orderBy('id')->pluck('received_count')->all());
    }

    public function test_only_the_current_failed_check_count_can_acknowledge_delivery(): void
    {
        $payment = KlikQrisSandboxScenarios::klikQrisPayment();
        $logger = app(KlikQrisPaymentEventLogger::class);
        $logger->observeOwnerAlert($payment, self::RECOVERY_FAILURE);
        $logger->observeOwnerAlert($payment, self::RECOVERY_FAILURE);

        $this->assertFalse($logger->ownerAlertNeedsDelivery($payment, self::RECOVERY_FAILURE, 1));
        $this->assertFalse($logger->markOwnerAlertDelivered($payment, self::RECOVERY_FAILURE, 1));
        $this->assertTrue($logger->ownerAlertNeedsDelivery($payment, self::RECOVERY_FAILURE, 2));
        $this->assertTrue($logger->markOwnerAlertDelivered($payment, self::RECOVERY_FAILURE, 2));
        $this->assertFalse($logger->markOwnerAlertDelivered($payment, self::RECOVERY_FAILURE, 2));
        $this->assertSame(['observations' => 2, 'alreadyAlerted' => true], $logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));

        $logger->observeOwnerAlert($payment, 'payable');
        $this->assertNull($logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));

        $logger->observeOwnerAlert($payment, self::RECOVERY_FAILURE);
        $this->assertSame(['observations' => 1, 'alreadyAlerted' => false], $logger->currentOwnerAlertObservation($payment, self::RECOVERY_FAILURE));
    }
}
