<?php

namespace Tests\Feature\Telegram;

use App\Console\Commands\RecoverTelegramOutboundEffects;
use App\Enums\BalanceAlertState;
use App\Enums\TelegramOutboundEffectType;
use App\Jobs\SendBalanceOperationsAlert;
use App\Models\BalanceOperationsAlertEpisode;
use App\Models\TelegramOutboundEffect;
use App\Services\Operations\BalanceOperationsAlertService;
use App\Services\Telegram\TelegramOutboundRecoveryFailureTracker;
use App\Services\Telegram\TelegramOutboundRecoveryProcessRunner;
use App\Services\Telegram\TelegramOutboundRecoveryStageRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TelegramOutboundRecoveryWorkerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_recovery_child_that_exceeds_its_deadline_is_terminated(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);
        $startedAt = hrtime(true);

        $exitCode = app(TelegramOutboundRecoveryProcessRunner::class)
            ->run($process, maxSeconds: 1, commandName: 'test-recovery');

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        $this->assertSame(124, $exitCode);
        $this->assertFalse($process->isRunning());
        $this->assertLessThan(5, $elapsedSeconds);
    }

    public function test_a_hard_killed_stage_persists_fairness_for_a_fresh_process(): void
    {
        $workspace = sys_get_temp_dir().'/outbound-recovery-cursor-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($workspace);
        $script = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$container = new Illuminate\Container\Container;
Illuminate\Support\Facades\Facade::setFacadeApplication($container);
$container->instance('cache', new Illuminate\Cache\Repository(
    new Illuminate\Cache\FileStore(new Illuminate\Filesystem\Filesystem, $argv[2].'/cache'),
));
$container->instance('log', new Psr\Log\NullLogger);
$mode = $argv[3];
$time = 0.0;
$runner = new App\Services\Telegram\TelegramOutboundRecoveryStageRunner(function () use (&$time): float {
    return $time;
});
$results = $runner->run([
    'slow' => function () use ($mode, &$time, $argv): string {
        $time += 2;
        if ($mode === 'crash') {
            $socket = stream_socket_server('unix://'.$argv[2].'/stage.sock', $errorCode, $errorMessage);
            if ($socket === false) {
                throw new RuntimeException($errorMessage, $errorCode);
            }
            fwrite(STDOUT, "stage-entered\n");
            fflush(STDOUT);
            stream_socket_accept($socket, -1);
            throw new RuntimeException('The blocked stage must be killed, not released.');
        }

        return 'unexpected-retry';
    },
    'next' => function () use (&$time): string {
        $time += 2;

        return 'recovered';
    },
], $mode === 'crash' ? 3 : 1);
echo json_encode(['results' => $results, 'failures' => $runner->failures(), 'complete' => $runner->completedHealthyPass()], JSON_THROW_ON_ERROR);
PHP;
        $seed = new Process([PHP_BINARY, '-r', $script, base_path(), $workspace, 'seed'], base_path(), timeout: 10);
        $crashed = new Process([PHP_BINARY, '-r', $script, base_path(), $workspace, 'crash'], base_path(), timeout: 10);
        $resumed = new Process([PHP_BINARY, '-r', $script, base_path(), $workspace, 'resume'], base_path(), timeout: 10);

        try {
            $seed->mustRun();
            $output = '';
            $crashed->start();
            $enteredStage = $crashed->waitUntil(function (string $type, string $data) use (&$output): bool {
                if ($type === Process::OUT) {
                    $output .= $data;
                }

                return str_contains($output, "stage-entered\n");
            });
            $this->assertTrue($enteredStage, $crashed->getErrorOutput());
            $crashed->signal(9);
            $crashed->wait();
            $this->assertTrue($crashed->hasBeenSignaled());
            $this->assertSame(9, $crashed->getTermSignal());

            $resumed->mustRun();

            $this->assertSame([
                'results' => ['next' => 'recovered'],
                'failures' => [],
                'complete' => false,
            ], json_decode($resumed->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            foreach ([$crashed, $resumed] as $process) {
                if ($process->isRunning()) {
                    $process->stop(0, 9);
                }
            }
            File::deleteDirectory($workspace);
        }
    }

    public function test_one_shot_worker_runs_a_real_bounded_child_and_updates_heartbeat(): void
    {
        $databasePath = tempnam(sys_get_temp_dir(), 'outbound-recovery-worker-');
        if ($databasePath === false) {
            $this->fail('Unable to create isolated worker database.');
        }

        $heartbeatPath = storage_path('framework/telegram-outbound-recovery-heartbeat');
        $runningPath = storage_path('framework/telegram-outbound-recovery-running');
        $failuresPath = storage_path('framework/telegram-outbound-recovery-failures');
        @unlink($heartbeatPath);
        @unlink($runningPath);
        @unlink($failuresPath);

        $previousDatabaseEnvironment = [];
        foreach (['DB_CONNECTION', 'DB_DATABASE'] as $name) {
            $previousDatabaseEnvironment[$name] = [
                'process' => getenv($name),
                'server_exists' => array_key_exists($name, $_SERVER),
                'server' => $_SERVER[$name] ?? null,
                'env_exists' => array_key_exists($name, $_ENV),
                'env' => $_ENV[$name] ?? null,
            ];
        }

        try {
            putenv('DB_CONNECTION=sqlite');
            putenv('DB_DATABASE='.$databasePath);
            $_SERVER['DB_CONNECTION'] = $_ENV['DB_CONNECTION'] = 'sqlite';
            $_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = $databasePath;

            $migration = new Process([PHP_BINARY, base_path('artisan'), 'migrate', '--force'], base_path());
            $migration->setTimeout(90);
            $migration->mustRun();

            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])
                ->assertSuccessful();

            $this->assertFileExists($heartbeatPath);
            $this->assertFileDoesNotExist($runningPath);
            $this->assertSame(0, app(TelegramOutboundRecoveryFailureTracker::class)->failures());
        } finally {
            foreach ($previousDatabaseEnvironment as $name => $previous) {
                $previous['process'] === false
                    ? putenv($name)
                    : putenv($name.'='.$previous['process']);
                if ($previous['server_exists']) {
                    $_SERVER[$name] = $previous['server'];
                } else {
                    unset($_SERVER[$name]);
                }
                if ($previous['env_exists']) {
                    $_ENV[$name] = $previous['env'];
                } else {
                    unset($_ENV[$name]);
                }
            }
            @unlink($heartbeatPath);
            @unlink($runningPath);
            @unlink($failuresPath);
            @unlink($databasePath);
            @unlink($databasePath.'-journal');
        }
    }

    public function test_recovery_bounds_each_facet_and_rotates_the_page(): void
    {
        Queue::fake();

        foreach (range(1, 8) as $index) {
            TelegramOutboundEffect::factory()->create([
                'effect_key' => 'runtime-recovery-page:'.$index,
                'effect_group_key' => 'runtime-recovery-page:'.$index,
                'effect_type' => TelegramOutboundEffectType::BalanceOperationsAlert->value,
                'source_id' => (string) $index,
                'target_type' => 'admin',
                'queue' => 'notifications',
                'telegram_chat_id' => '900100200',
            ]);
        }

        $this->artisan('telegram:recover-outbound', ['--max-items' => 3, '--max-seconds' => 5])
            ->assertSuccessful();

        Queue::assertPushedTimes(SendBalanceOperationsAlert::class, 3);
        $firstPageIds = [];
        Queue::assertPushed(
            SendBalanceOperationsAlert::class,
            function (SendBalanceOperationsAlert $job) use (&$firstPageIds): bool {
                $firstPageIds[] = $job->effectId;

                return true;
            },
        );
        $this->assertCount(3, array_unique($firstPageIds));

        $this->artisan('telegram:recover-outbound', ['--max-items' => 3, '--max-seconds' => 5])
            ->assertSuccessful();

        Queue::assertPushedTimes(SendBalanceOperationsAlert::class, 6);
        $allIds = [];
        Queue::assertPushed(
            SendBalanceOperationsAlert::class,
            function (SendBalanceOperationsAlert $job) use (&$allIds): bool {
                $allIds[] = $job->effectId;

                return true;
            },
        );

        $this->assertCount(6, array_unique($allIds));
        $this->assertCount(3, array_diff($allIds, $firstPageIds));
    }

    public function test_failed_partial_failed_does_not_resolve_and_partial_heartbeat_stays_live(): void
    {
        $this->withIsolatedWorkerState(function (TelegramOutboundRecoveryFailureTracker $tracker): void {
            $this->freezeTime();
            $tracker->recordFailure();
            $this->mock(TelegramOutboundRecoveryProcessRunner::class)->shouldReceive('run')
                ->times(3)->andReturn(1, RecoverTelegramOutboundEffects::PARTIAL_SUCCESS, 1);

            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertFailed();
            $this->assertFileDoesNotExist(storage_path('framework/telegram-outbound-recovery-heartbeat'));
            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertSuccessful();
            $this->assertSame(now()->toIso8601String(), File::get(storage_path('framework/telegram-outbound-recovery-heartbeat')));
            $this->assertSame(2, $tracker->failures());
            $this->assertSame(BalanceAlertState::Open, BalanceOperationsAlertEpisode::query()->sole()->state);
            $this->assertSame(0, $this->resolvedAlertEffects());
            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertFailed();
            $this->assertSame(3, $tracker->failures());
            $this->assertSame(0, $this->resolvedAlertEffects());
        });
    }

    public function test_partial_progress_can_finish_two_healthy_coverage_passes_before_resolving(): void
    {
        $this->withIsolatedWorkerState(function (TelegramOutboundRecoveryFailureTracker $tracker): void {
            $tracker->recordFailure();
            $tracker->recordFailure();
            $this->openRuntimeEpisode();
            $this->mock(TelegramOutboundRecoveryProcessRunner::class)->shouldReceive('run')->times(4)
                ->andReturn(RecoverTelegramOutboundEffects::PARTIAL_SUCCESS, 0, RecoverTelegramOutboundEffects::PARTIAL_SUCCESS, 0);

            for ($step = 0; $step < 4; $step++) {
                $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertSuccessful();
                $this->assertSame($step === 3 ? 0 : 2, $tracker->failures());
                $this->assertSame(
                    $step === 3 ? BalanceAlertState::Resolved : BalanceAlertState::Open,
                    BalanceOperationsAlertEpisode::query()->sole()->state,
                );
                $this->assertSame($step === 3 ? 1 : 0, $this->resolvedAlertEffects());
            }
        });
    }

    public function test_interruption_discards_previous_stability_before_a_successful_child(): void
    {
        $this->withIsolatedWorkerState(function (TelegramOutboundRecoveryFailureTracker $tracker): void {
            $tracker->recordFailure();
            $tracker->recordFailure();
            $tracker->recordSuccess(completeCoverage: true);
            $this->openRuntimeEpisode();
            File::put(storage_path('framework/telegram-outbound-recovery-running'), 'interrupted');
            $this->mock(TelegramOutboundRecoveryProcessRunner::class)->shouldReceive('run')->once()->andReturn(0);

            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertSuccessful();
            $this->assertSame(3, $tracker->failures());
            $this->assertFileExists(storage_path('framework/telegram-outbound-recovery-heartbeat'));
            $this->assertFileDoesNotExist(storage_path('framework/telegram-outbound-recovery-running'));
            $this->assertSame(BalanceAlertState::Open, BalanceOperationsAlertEpisode::query()->sole()->state);
            $this->assertSame(0, $this->resolvedAlertEffects());
        });
    }

    public function test_no_progress_invalidates_stability_without_updating_heartbeat(): void
    {
        $this->withIsolatedWorkerState(function (TelegramOutboundRecoveryFailureTracker $tracker): void {
            $tracker->recordFailure();
            $tracker->recordFailure();
            $tracker->recordSuccess(completeCoverage: true);
            $this->openRuntimeEpisode();
            $this->mock(TelegramOutboundRecoveryProcessRunner::class)->shouldReceive('run')->twice()
                ->andReturn(RecoverTelegramOutboundEffects::NO_PROGRESS, 0);

            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertFailed();
            $this->assertFileDoesNotExist(storage_path('framework/telegram-outbound-recovery-heartbeat'));
            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertSuccessful();
            $this->assertSame(3, $tracker->failures());
            $this->assertSame(0, $this->resolvedAlertEffects());
        });
    }

    public function test_alert_resolution_failure_preserves_unresolved_failures_and_progress_heartbeat(): void
    {
        $this->withIsolatedWorkerState(function (TelegramOutboundRecoveryFailureTracker $tracker): void {
            $tracker->recordFailure();
            $tracker->recordFailure();
            $tracker->recordSuccess(completeCoverage: true);
            $this->openRuntimeEpisode();
            $this->mock(TelegramOutboundRecoveryProcessRunner::class)->shouldReceive('run')->once()->andReturn(0);
            DB::partialMock()->shouldReceive('transaction')->once()
                ->andThrow(new RuntimeException('alert persistence unavailable'));

            try {
                $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->run();
                $this->fail('Alert persistence failure must not be reported as recovery.');
            } catch (RuntimeException $exception) {
                $this->assertSame('alert persistence unavailable', $exception->getMessage());
            }
            $this->assertSame(2, $tracker->failures());
            $this->assertFileExists(storage_path('framework/telegram-outbound-recovery-heartbeat'));
            $this->assertFileExists(storage_path('framework/telegram-outbound-recovery-running'));
        });
    }

    public function test_timeout_discards_previously_accumulated_stage_coverage(): void
    {
        $this->withIsolatedWorkerState(function (TelegramOutboundRecoveryFailureTracker $tracker): void {
            $tracker->recordFailure();
            $time = 0.0;
            $stages = new TelegramOutboundRecoveryStageRunner(function () use (&$time): float {
                return $time;
            });
            $operations = [
                'receipts' => function () use (&$time): void {
                    $time += 2;
                },
                'stock' => function () use (&$time): void {
                    $time += 2;
                },
            ];
            $stages->run($operations, 1);
            $this->mock(TelegramOutboundRecoveryProcessRunner::class)->shouldReceive('run')->once()->andReturn(124);

            $this->artisan('telegram:recover-outbound-worker', ['--once' => true])->assertFailed();
            $this->assertFileDoesNotExist(storage_path('framework/telegram-outbound-recovery-heartbeat'));
            $stages->run($operations, 1);
            $this->assertFalse($stages->completedHealthyPass());
            $this->assertSame(2, $tracker->failures());
        });
    }

    private function openRuntimeEpisode(): void
    {
        app(BalanceOperationsAlertService::class)->reconcileSchedulerRuntime('outbound-recovery', false, 'recovery_timeout');
    }

    private function resolvedAlertEffects(): int
    {
        return TelegramOutboundEffect::query()
            ->where('effect_type', TelegramOutboundEffectType::BalanceOperationsAlert->value)
            ->where('outcome_metadata->alert_state', 'resolved')
            ->count();
    }

    private function withIsolatedWorkerState(callable $test): void
    {
        Queue::fake();
        config()->set('services.telegram.admin_telegram_chat_id', '900100200');
        $paths = array_map(
            fn (string $name): string => storage_path('framework/telegram-outbound-recovery-'.$name),
            ['heartbeat', 'running', 'failures'],
        );
        $previous = [];
        foreach ($paths as $path) {
            $previous[$path] = is_file($path) ? File::get($path) : null;
            File::delete($path);
        }
        $tracker = new TelegramOutboundRecoveryFailureTracker;
        $this->app->instance(TelegramOutboundRecoveryFailureTracker::class, $tracker);

        try {
            $test($tracker);
        } finally {
            foreach ($previous as $path => $contents) {
                $contents === null ? File::delete($path) : File::put($path, $contents);
            }
        }
    }
}
