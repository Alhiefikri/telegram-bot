<?php

namespace Tests\Unit\Services\Telegram;

use App\Services\Telegram\TelegramOutboundRecoveryFailureTracker;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TelegramOutboundRecoveryFailureTrackerTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/telegram-outbound-recovery-failures-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        File::delete($this->path);

        parent::tearDown();
    }

    public function test_one_transient_failure_does_not_reach_the_alert_threshold(): void
    {
        $tracker = new TelegramOutboundRecoveryFailureTracker($this->path);

        $this->assertSame(0, $tracker->failures());
        $this->assertSame(1, $tracker->recordFailure());
        $this->assertLessThan(TelegramOutboundRecoveryFailureTracker::ALERT_THRESHOLD, $tracker->failures());
    }

    public function test_two_complete_healthy_passes_are_required_to_reset_unresolved_failures(): void
    {
        $tracker = new TelegramOutboundRecoveryFailureTracker($this->path);

        $this->assertSame(1, $tracker->recordFailure());
        $this->assertSame(2, $tracker->recordFailure());
        $this->assertSame(TelegramOutboundRecoveryFailureTracker::ALERT_THRESHOLD, $tracker->failures());

        $this->assertFalse($tracker->recordSuccess(completeCoverage: true));
        $this->assertSame(2, $tracker->failures());
        $this->assertTrue($tracker->recordSuccess(completeCoverage: true));
        $this->assertSame(2, $tracker->failures());
        $tracker->recordRecovery();

        $this->assertSame(0, $tracker->failures());
        $this->assertSame(1, $tracker->recordFailure());
    }

    public function test_partial_progress_preserves_failures_and_does_not_count_as_a_healthy_pass(): void
    {
        $tracker = new TelegramOutboundRecoveryFailureTracker($this->path);
        $tracker->recordFailure();
        $this->assertFalse($tracker->recordSuccess(completeCoverage: false));
        $this->assertSame(2, $tracker->recordFailure());
        $this->assertFalse($tracker->recordSuccess(completeCoverage: true));
        $this->assertFalse($tracker->recordSuccess(completeCoverage: false));
        $this->assertSame(2, $tracker->failures());
        $this->assertTrue($tracker->recordSuccess(completeCoverage: true));
    }

    public function test_failure_invalidates_a_previous_successful_pass_across_tracker_instances(): void
    {
        $tracker = new TelegramOutboundRecoveryFailureTracker($this->path);
        $tracker->recordFailure();
        $tracker->recordFailure();
        $this->assertFalse($tracker->recordSuccess(completeCoverage: true));
        $this->assertSame(3, $tracker->recordFailure());
        $restarted = new TelegramOutboundRecoveryFailureTracker($this->path);
        $this->assertFalse($restarted->recordSuccess(completeCoverage: true));
        $this->assertSame(3, $restarted->failures());
        $this->assertTrue($restarted->recordSuccess(completeCoverage: true));
    }

    public function test_stale_stability_evidence_cannot_resolve_an_episode(): void
    {
        $this->freezeTime();
        $tracker = new TelegramOutboundRecoveryFailureTracker($this->path);
        $tracker->recordFailure();
        $tracker->recordFailure();
        $this->assertFalse($tracker->recordSuccess(completeCoverage: true));
        $this->travel(181)->seconds();
        $this->assertFalse($tracker->recordSuccess(completeCoverage: true));
        $this->assertSame(2, $tracker->failures());
    }

    public function test_partial_progress_keeps_stability_evidence_live_during_a_long_coverage_pass(): void
    {
        $this->freezeTime();
        $tracker = new TelegramOutboundRecoveryFailureTracker($this->path);
        $tracker->recordFailure();
        $tracker->recordFailure();
        $this->assertFalse($tracker->recordSuccess(completeCoverage: true));
        for ($step = 0; $step < 5; $step++) {
            $this->travel(60)->seconds();
            $this->assertFalse($tracker->recordSuccess(completeCoverage: false));
        }
        $this->assertSame(2, $tracker->failures());
        $this->assertTrue($tracker->recordSuccess(completeCoverage: true));
    }
}
