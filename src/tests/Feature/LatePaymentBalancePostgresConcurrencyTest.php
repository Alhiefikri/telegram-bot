<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Models\ManualFulfillmentReview;
use App\Models\StoreBalanceEntry;
use App\Models\User;
use App\Services\Admin\LatePaymentBalanceConversion;
use App\Services\Admin\ManualFulfillmentResolutionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\BuildsLatePaymentBalanceFixture;
use Tests\Support\PostgresTestDatabase;
use Tests\Support\RunsPostgresRace;
use Tests\TestCase;

#[Group('concurrency')]
#[Group('postgres-release')]
final class LatePaymentBalancePostgresConcurrencyTest extends TestCase
{
    use BuildsLatePaymentBalanceFixture;
    use RunsPostgresRace;

    private bool $ownsDisposableDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || env('RUN_CONCURRENCY_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable PostgreSQL and pcntl.');
        }
        $this->assertSame(0, PostgresTestDatabase::migrateFresh());
        $this->ownsDisposableDatabase = true;
        Queue::fake();
    }

    protected function tearDown(): void
    {
        if ($this->ownsDisposableDatabase) {
            PostgresTestDatabase::migrateFresh();
        }
        parent::tearDown();
    }

    public function test_parallel_replays_post_once_and_external_refund_cannot_also_win(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'race-owner-password']);
        $review = $this->latePayment();
        $credit = fn () => app(LatePaymentBalanceConversion::class)->convert(
            $review->fresh(), $owner->fresh(), 'race-owner-password', 'Customer approved.', null,
        );
        $this->race([$credit, $credit]);
        $this->assertEquals(20_410, StoreBalanceEntry::query()->where('source_id', $review->payment_id)->sole()->amount);
        $this->assertSame(ManualFulfillmentReview::STATE_CREDITED_TO_BALANCE, $review->fresh()->state);

        $competingReview = $this->latePayment();
        [$conversionWon, $refundWon] = $this->race([
            function () use ($competingReview, $owner): bool {
                try {
                    app(LatePaymentBalanceConversion::class)->convert($competingReview->fresh(), $owner->fresh(), 'race-owner-password', 'Customer approved.', null);

                    return true;
                } catch (InvalidOrderTransition) {
                    return false;
                }
            },
            function () use ($competingReview, $owner): bool {
                try {
                    return app(ManualFulfillmentResolutionService::class)->resolve(
                        $competingReview->fresh(), $owner->fresh(), 'refund', 'Confirmed external refund.', 'outgoing-bank-transfer', 'success',
                    )->state === ManualFulfillmentReview::STATE_REFUNDED;
                } catch (InvalidOrderTransition) {
                    return false;
                }
            },
        ]);
        $this->assertNotSame($conversionWon, $refundWon);
        $this->assertSame($conversionWon ? PaymentStatus::Paid : PaymentStatus::Refunded, $competingReview->fresh()->payment->status);
        $this->assertSame($conversionWon ? 1 : 0, StoreBalanceEntry::query()->where('source_id', $competingReview->payment_id)->count());
    }
}
