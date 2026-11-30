<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProductionReleaseHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);
        URL::forceScheme(null);

        parent::tearDown();
    }

    public function test_force_https_is_configurable_and_safe_by_default_for_tests(): void
    {
        $this->assertFalse((bool) config('app.force_https'));

        config([
            'app.force_https' => true,
            'app.env' => 'production',
            'app.key' => 'base64:test-key',
            'app.url' => 'https://example.test',
            'services.wijayapay.callback_url' => 'https://example.test/api/webhook/wijayapay',
            'services.wijayapay.return_url' => 'https://example.test/shop/orders',
            'services.wijayapay.callback_allowed_hosts' => ['example.test'],
            'services.telegram.token' => 'telegram-token',
            'services.telegram.webhook_secret' => 'telegram-secret',
            'services.pakasir.slug' => 'warung-ai',
            'services.pakasir.api_key' => 'pakasir-key',
            'services.pakasir.base_url' => 'https://app.pakasir.test',
        ]);
        app()->detectEnvironment(fn () => 'production');
        app()->instance('request', Request::create('http://store.example/admin/login'));

        (new AppServiceProvider(app()))->boot();

        $this->assertStringStartsWith('https://', URL::to('/up'));
    }

    public function test_production_public_requests_generate_urls_from_app_url_not_request_host(): void
    {
        config([
            'app.force_https' => true,
            'app.env' => 'production',
            'app.key' => 'base64:test-key',
            'app.url' => 'https://lhiestore.example',
            'services.wijayapay.callback_url' => 'https://lhiestore.example/api/webhook/wijayapay',
            'services.wijayapay.return_url' => 'https://lhiestore.example/shop/orders',
            'services.wijayapay.callback_allowed_hosts' => ['lhiestore.example'],
            'services.telegram.token' => 'telegram-token',
            'services.telegram.webhook_secret' => 'telegram-secret',
            'services.pakasir.slug' => 'warung-ai',
            'services.pakasir.api_key' => 'pakasir-key',
            'services.pakasir.base_url' => 'https://app.pakasir.test',
        ]);
        app()->detectEnvironment(fn () => 'production');
        app()->instance('request', Request::create('http://43.134.177.28/shop'));

        (new AppServiceProvider(app()))->boot();

        $this->assertSame('https://lhiestore.example', URL::to('/'));
        $this->assertSame('https://lhiestore.example/shop', route('storefront.shop.index'));
    }

    public function test_force_https_does_not_break_loopback_http_compose_requests(): void
    {
        config([
            'app.force_https' => true,
            'app.env' => 'production',
            'app.key' => 'base64:test-key',
            'app.url' => 'https://example.test',
            'services.wijayapay.callback_url' => 'https://example.test/api/webhook/wijayapay',
            'services.wijayapay.return_url' => 'https://example.test/shop/orders',
            'services.wijayapay.callback_allowed_hosts' => ['example.test'],
            'services.telegram.token' => 'telegram-token',
            'services.telegram.webhook_secret' => 'telegram-secret',
            'services.pakasir.slug' => 'warung-ai',
            'services.pakasir.api_key' => 'pakasir-key',
            'services.pakasir.base_url' => 'https://app.pakasir.test',
        ]);
        app()->detectEnvironment(fn () => 'production');
        app()->instance('request', Request::create('http://localhost:8080/admin/login'));

        (new AppServiceProvider(app()))->boot();

        $this->assertStringStartsWith('http://localhost:8080/', URL::to('/build/assets/app.js'));
    }

    public function test_production_compose_forwards_optional_wijayapay_credentials_to_shared_app_environment(): void
    {
        $compose = file_get_contents(base_path('../docker-compose.yml'));
        $sharedEnvironment = explode("\nservices:", $compose, 2)[0];

        foreach (['WIJAYAPAY_CODE_MERCHANT', 'WIJAYAPAY_API_KEY'] as $credential) {
            $this->assertStringContainsString(
                '  '.$credential.': ${'.$credential.':-}',
                $sharedEnvironment,
            );
        }
    }

    public function test_logging_defaults_to_daily_rotation_and_env_example_exposes_only_optional_mail_backup_inputs(): void
    {
        $logging = file_get_contents(config_path('logging.php'));
        $this->assertStringContainsString("env('LOG_STACK', 'daily')", $logging);
        $this->assertStringContainsString("'permission' => 0664", $logging);

        $compose = file_get_contents(base_path('../docker-compose.yml'));
        foreach ([
            'LOG_CHANNEL: stack',
            'LOG_STACK: daily',
            'LOG_LEVEL: info',
            'LOG_DAILY_DAYS: 14',
            'LOG_DEPRECATIONS_CHANNEL: null',
        ] as $default) {
            $this->assertStringContainsString($default, $compose);
        }

        $env = file_get_contents(base_path('../.env.example'));
        $this->assertStringContainsString('MAIL_MAILER=smtp', $env);
        $this->assertStringContainsString('GPG_RECIPIENT=', $env);
        $this->assertStringContainsString('GPG_PASSPHRASE=', $env);
        $this->assertSame(90, config('services.data_retention_days'));
        $this->assertStringNotContainsString('LOG_STACK=', $env);
        $this->assertStringNotContainsString('LOG_DAILY_DAYS=', $env);
        $this->assertStringNotContainsString('DATA_RETENTION_DAYS=', $env);
        $this->assertStringNotContainsString('DOGFOOD_TIMING_LOG_CHANNEL=', $env);
    }

    public function test_dogfood_timing_uses_container_logs_and_repairs_storage_ownership_in_docker(): void
    {
        $compose = file_get_contents(base_path('../docker-compose.benchmark.yml'));
        $productionCompose = file_get_contents(base_path('../docker-compose.yml'));
        $entrypoint = file_get_contents(base_path('../docker-entrypoint.sh'));
        $perfScript = file_get_contents(base_path('scripts/perf-dogfood.php'));
        $productionBenchmark = file_get_contents(base_path('../scripts/benchmark-production.mjs'));
        $services = file_get_contents(config_path('services.php'));

        $this->assertStringContainsString('DOGFOOD_TIMING_LOG_CHANNEL: ${DOGFOOD_TIMING_LOG_CHANNEL:-stderr}', $compose);
        $this->assertStringContainsString('APP_ALLOW_DOGFOOD_RUNTIME: "true"', $compose);
        $this->assertStringContainsString('APP_AUTO_MIGRATE: "true"', $compose);
        $this->assertStringNotContainsString('DOGFOOD_TIMING_LOG_CHANNEL:', $productionCompose);
        $this->assertStringContainsString('install -d -o laravel -g laravel -m 0775 storage/logs', $entrypoint);
        $this->assertStringContainsString('chown -R laravel:laravel storage/logs', $entrypoint);
        $this->assertStringContainsString('chown -R laravel:laravel storage/framework/cache storage/framework/sessions storage/framework/views', $entrypoint);
        $this->assertStringContainsString('chmod -R ug+rwX storage/logs', $entrypoint);
        $this->assertStringContainsString('chmod 2775 storage/logs', $entrypoint);
        $this->assertStringContainsString('artisan storefront:optimize-images', $entrypoint);
        $this->assertStringContainsString("config()->set('logging.default', 'stderr')", $perfScript);
        $this->assertStringContainsString("Log::setDefaultDriver('stderr')", $perfScript);
        $this->assertStringContainsString("config()->set('services.dogfood_timing.log_channel', 'stderr')", $perfScript);
        $this->assertStringContainsString('$fakeTelegramOutbound = (bool) config', $perfScript);
        $this->assertStringContainsString('new FakeTelegramBotClient', $perfScript);
        $this->assertStringContainsString("'run_mode' => [", $perfScript);
        $this->assertStringContainsString("'blocked_scenarios' => \$blockedScenarios", $perfScript);
        $this->assertStringContainsString("'final_queue_state' => [", $perfScript);
        $this->assertStringNotContainsString('pakasir:reconcile', $perfScript);
        $this->assertStringNotContainsString('pakasir:reconcile', $productionBenchmark);
        $this->assertStringContainsString("'exec', '-u', 'root', '-T', service", $productionBenchmark);
        $this->assertStringContainsString("'exec', '-u', 'laravel', '-T', 'app'", $productionBenchmark);
        $this->assertStringContainsString("'log_channel' => env('DOGFOOD_TIMING_LOG_CHANNEL')", $services);
    }

    public function test_nginx_routes_storefront_homepage_through_php_to_avoid_stale_assets(): void
    {
        $nginx = file_get_contents(base_path('../nginx/default.conf'));
        $entrypoint = file_get_contents(base_path('../docker-entrypoint.sh'));

        $this->assertStringContainsString('resolver 127.0.0.11 valid=10s ipv6=off;', $nginx);
        $this->assertStringContainsString('gzip on;', $nginx);
        $this->assertStringContainsString('gzip_types', $nginx);
        $this->assertStringContainsString('set $php_upstream app:9000;', $nginx);
        $this->assertStringContainsString('location = /', $nginx);
        $this->assertStringContainsString('fastcgi_pass $php_upstream;', $nginx);
        $this->assertStringNotContainsString('fastcgi_pass app:9000;', $nginx);
        $this->assertStringContainsString('fastcgi_param REQUEST_URI /;', $nginx);
        $this->assertStringNotContainsString('try_files /storefront/index.html /index.php?$query_string;', $nginx);
        $this->assertStringContainsString('rm -f public/storefront/index.html', $entrypoint);
    }

    public function test_failed_job_monitor_alerts_when_threshold_exceeded(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) str()->uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Synthetic phase 8 failure',
            'failed_at' => now(),
        ]);

        $this->artisan('ops:check-failed-jobs --max=0')
            ->expectsOutputToContain('ALERT failed_jobs count 1 exceeds max 0')
            ->assertFailed();
    }

    public function test_queue_depth_monitor_alerts_when_threshold_exceeded(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            'queue' => 'telegram-outbound',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);

        $this->artisan('ops:check-queue-depth --max=0 --max-oldest-age=0 --queue=telegram-outbound')
            ->expectsOutputToContain('ALERT queue depth 1 (oldest age')
            ->assertFailed();
    }

    public function test_queue_depth_monitor_allows_fresh_live_traffic_but_rejects_stuck_work(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);

        $this->artisan('ops:check-queue-depth --max=50 --max-oldest-age=120')
            ->expectsOutputToContain('OK queue depth 1')
            ->assertSuccessful();

        DB::table('jobs')->update([
            'created_at' => now()->subMinutes(3)->timestamp,
            'available_at' => now()->subMinutes(3)->timestamp,
        ]);

        $this->artisan('ops:check-queue-depth --max=50 --max-oldest-age=120')
            ->expectsOutputToContain('exceeds thresholds max 50, max oldest age 120s')
            ->assertFailed();
    }

    public function test_queue_depth_monitor_ignores_retry_backoff_and_in_flight_jobs(): void
    {
        config(['queue.default' => 'database']);
        $stuckTimestamp = now()->subMinutes(10)->timestamp;

        DB::table('jobs')->insert([
            [
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 1,
                'reserved_at' => null,
                'available_at' => now()->addMinutes(5)->timestamp,
                'created_at' => $stuckTimestamp,
            ],
            [
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 1,
                'reserved_at' => now()->timestamp,
                'available_at' => $stuckTimestamp,
                'created_at' => $stuckTimestamp,
            ],
        ]);

        $this->artisan('ops:check-queue-depth --max=50 --max-oldest-age=120')
            ->expectsOutputToContain('OK queue depth 0 (oldest age 0s)')
            ->assertSuccessful();
    }

    public function test_queue_depth_total_mode_counts_delayed_and_reserved_database_jobs(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            [
                'queue' => 'telegram-outbound',
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => now()->addMinutes(5)->timestamp,
                'created_at' => now()->timestamp,
            ],
            [
                'queue' => 'telegram-outbound',
                'payload' => '{}',
                'attempts' => 1,
                'reserved_at' => now()->timestamp,
                'available_at' => now()->addMinutes(5)->timestamp,
                'created_at' => now()->timestamp,
            ],
        ]);

        $this->artisan('ops:check-queue-depth --include-reserved-and-delayed --max=0 --queue=telegram-outbound')
            ->expectsOutputToContain('ALERT queue depth 2')
            ->assertFailed();
    }

    public function test_redis_cutover_guard_rejects_a_reserved_or_delayed_database_job(): void
    {
        DB::table('jobs')->insert([
            'queue' => 'telegram-outbound',
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => now()->timestamp,
            'available_at' => now()->addDay()->timestamp,
            'created_at' => now()->timestamp,
        ]);

        $this->artisan('ops:assert-database-queue-empty')
            ->expectsOutputToContain('1 database queue job remains')
            ->assertFailed();

        DB::table('jobs')->delete();

        $this->artisan('ops:assert-database-queue-empty')
            ->expectsOutputToContain('Database queue is empty')
            ->assertSuccessful();
    }

    public function test_telegram_webhook_check_is_secret_safe_and_fails_on_pending_updates(): void
    {
        config()->set('app.url', 'https://store.example.com');
        config()->set('services.telegram.token', 'bot-token');
        config()->set('services.telegram.webhook_secret', 'webhook-secret');
        config()->set('services.telegram.api_base_url', 'https://api.telegram.org');

        Http::fake([
            'https://api.telegram.org/botbot-token/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => [
                    'url' => 'https://store.example.com/api/webhook/telegram',
                    'pending_update_count' => 1,
                    'allowed_updates' => ['message', 'callback_query'],
                ],
            ]),
        ]);

        $this->artisan('ops:check-telegram-webhook --max-pending=0')
            ->expectsOutputToContain('Telegram webhook telegram_ok=true')
            ->expectsOutputToContain('Telegram webhook webhook_matches_expected_target=true')
            ->expectsOutputToContain('Telegram webhook pending_update_count_samples=1')
            ->doesntExpectOutputToContain('bot-token')
            ->doesntExpectOutputToContain('webhook-secret')
            ->doesntExpectOutputToContain('https://store.example.com/api/webhook/telegram')
            ->assertFailed();
    }

    public function test_telegram_webhook_check_ignores_only_errors_since_candidate_cutover(): void
    {
        config()->set('app.url', 'https://store.example.com');
        config()->set('services.telegram.token', 'bot-token');
        config()->set('services.telegram.webhook_secret', 'webhook-secret');
        config()->set('services.telegram.api_base_url', 'https://api.telegram.org');

        $cutoverStartedAt = time();
        $baseResponse = [
            'ok' => true,
            'result' => [
                'url' => 'https://store.example.com/api/webhook/telegram',
                'pending_update_count' => 0,
                'last_error_message' => 'temporary gateway error',
            ],
        ];
        Http::fakeSequence('https://api.telegram.org/botbot-token/getWebhookInfo')
            ->push(array_replace_recursive($baseResponse, ['result' => ['last_error_date' => $cutoverStartedAt]]))
            ->push(array_replace_recursive($baseResponse, ['result' => ['last_error_date' => $cutoverStartedAt - 1]]));

        $this->artisan('ops:check-telegram-webhook', [
            '--max-pending' => 0,
            '--tolerate-errors-since' => $cutoverStartedAt,
        ])->assertSuccessful();

        $this->artisan('ops:check-telegram-webhook', [
            '--max-pending' => 0,
            '--tolerate-errors-since' => $cutoverStartedAt,
        ])->assertFailed();
    }

    public function test_production_release_reconciliation_recognizes_terminal_journal_states(): void
    {
        $script = base_path('../scripts/test-deploy-production-release.sh');
        $process = new Process(['bash', $script], base_path('..'));
        $process->setTimeout(120);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();
        $this->assertSame(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('PASS: reconcile-rollback-succeeded', $output);
        $this->assertStringContainsString('PASS: reconcile-rollback-failed', $output);
        $this->assertStringContainsString('PASS: reconcile-migration-failed', $output);
        $this->assertStringContainsString('PASS: reconcile-backfill-failed', $output);
    }

    public function test_telegram_webhook_observation_accepts_a_transient_pending_update_that_drains(): void
    {
        $result = $this->observeTelegramWebhook(['pending' => [1, 0]]);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame([1, 0], $result['samples']);
        $this->assertEqualsWithDelta(1.02, $result['elapsed'], 0.000002);
    }

    public function test_telegram_webhook_observation_counts_request_time_and_caps_the_final_wait(): void
    {
        foreach ([
            ['pending' => [1, 0], 'latency' => 1.2, 'samples' => [1], 'elapsed' => 1.2, 'exit' => 1],
            ['pending' => [1, 0], 'latency' => 1, 'samples' => [1], 'elapsed' => 1, 'exit' => 1],
            ['pending' => [1, 0], 'interval' => 5, 'samples' => [1, 0], 'elapsed' => 1.02, 'exit' => 0],
            ['pending' => [1, 1, 0], 'window' => 2, 'samples' => [1, 1, 0], 'elapsed' => 2.02, 'exit' => 0],
            ['pending' => [1], 'window' => 0, 'samples' => [1], 'elapsed' => 0.02, 'exit' => 1],
            ['pending' => [0], 'window' => 0, 'samples' => [0], 'elapsed' => 0.02, 'exit' => 0],
        ] as $fixture) {
            $result = $this->observeTelegramWebhook($fixture);
            $this->assertSame($fixture['exit'], $result['exit'], $result['output']);
            $this->assertSame($fixture['samples'], $result['samples']);
            $this->assertEqualsWithDelta($fixture['elapsed'], $result['elapsed'], 0.000002);
        }
    }

    public function test_telegram_webhook_observation_remains_fail_closed(): void
    {
        foreach ([
            ['pending' => [1]],
            ['pending' => [null]],
            ['pending' => [0], 'ok' => false],
            ['pending' => [0], 'target' => 'https://other.example/api/webhook/telegram'],
            ['pending' => [1, 0], 'failure_at' => 1],
            ['pending' => [0], 'app_url' => 'http://store.example.com'],
            ['pending' => [0], 'window' => -1],
            ['pending' => [0], 'interval' => 0],
            ['pending' => [0], 'interval' => -1],
            ['pending' => [0], 'window' => 'invalid'],
            ['pending' => [0], 'interval' => '1.5'],
        ] as $fixture) {
            $result = $this->observeTelegramWebhook($fixture);
            $this->assertSame(1, $result['exit'], json_encode($fixture).$result['output']);
            $this->assertStringNotContainsString('fixture-token', $result['output']);
            $this->assertStringNotContainsString('fixture-secret', $result['output']);
            $this->assertStringNotContainsString('https://store.example.com', $result['output']);
        }
    }

    private function observeTelegramWebhook(array $fixture): array
    {
        $process = new Process([
            PHP_BINARY,
            base_path('tests/Fixtures/telegram-webhook-observation.php'),
            json_encode($fixture, JSON_THROW_ON_ERROR),
        ], base_path(), [
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
        ]);
        $process->setTimeout(15);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_release_health_summary_is_machine_readable_and_secret_free(): void
    {
        $this->artisan('ops:release-health-summary')
            ->expectsOutputToContain('"candidate_release": null')
            ->assertSuccessful();
    }

    public function test_release_health_summary_separates_operational_and_unrecognized_queue_backlog(): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);
        DB::table('jobs')->insert([
            'queue' => 'legacy-queue',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->subDays(3)->timestamp,
        ]);

        $buffer = new BufferedOutput;
        $exitCode = $this->app->make(Kernel::class)->call('ops:release-health-summary', [], $buffer);
        $output = $buffer->fetch();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('"operational":', $output, $output);
        $this->assertStringContainsString('"unrecognized":', $output, $output);
        $this->assertStringContainsString('"depth": 1', $output, $output);
    }

    public function test_failed_job_release_gate_uses_id_watermark_instead_of_failure_timestamp(): void
    {
        $historicalUuid = (string) Str::uuid();
        $historicalId = DB::table('failed_jobs')->insertGetId([
            'uuid' => $historicalUuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\HistoricalJob'], JSON_THROW_ON_ERROR),
            'exception' => 'historical',
            'failed_at' => now(),
        ]);

        $this->artisan('ops:check-failed-jobs --snapshot')
            ->expectsOutput(json_encode(['max_id' => $historicalId], JSON_THROW_ON_ERROR))
            ->assertSuccessful();

        $baseline = json_encode(['max_id' => $historicalId], JSON_THROW_ON_ERROR);
        $this->artisan('ops:check-failed-jobs', ['--max' => 0, '--baseline' => $baseline])
            ->expectsOutputToContain('OK failed_jobs count 0')
            ->assertSuccessful();

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\CandidateJob'], JSON_THROW_ON_ERROR),
            'exception' => 'candidate',
            'failed_at' => now(),
        ]);

        $this->artisan('ops:check-failed-jobs', ['--max' => 0, '--baseline' => $baseline])
            ->expectsOutputToContain('ALERT failed_jobs count 1 exceeds max 0 for failures created after the pre-release baseline')
            ->assertFailed();

        $releaseScript = file_get_contents(base_path('../scripts/deploy-production-release.sh'));
        $this->assertStringContainsString('ops:check-failed-jobs --snapshot', $releaseScript);
        $this->assertStringContainsString('ops:check-failed-jobs --max=0 --baseline-stdin', $releaseScript);
        $this->assertStringNotContainsString('ops:check-failed-jobs --max=0 --since=', $releaseScript);
    }

    public function test_telegram_webhook_check_redacts_transport_failure_messages(): void
    {
        config()->set('app.url', 'https://store.example.com');
        config()->set('services.telegram.token', 'SECRET-issue-107');
        config()->set('services.telegram.webhook_secret', 'webhook-secret-issue-107');
        config()->set('services.telegram.api_base_url', 'https://api.telegram.org');

        Http::fake([
            'https://api.telegram.org/botSECRET-issue-107/getWebhookInfo' => Http::failedConnection(
                'cURL error 6: Could not resolve host while requesting https://api.telegram.org/botSECRET-issue-107/getWebhookInfo'
            ),
        ]);

        $this->artisan('ops:check-telegram-webhook --max-pending=0')
            ->expectsOutput('Telegram webhook: request failed')
            ->doesntExpectOutputToContain('SECRET-issue-107')
            ->doesntExpectOutputToContain('https://api.telegram.org/botSECRET-issue-107/getWebhookInfo')
            ->doesntExpectOutputToContain('/botSECRET-issue-107/')
            ->assertFailed();
    }

    public function test_restore_drill_script_is_safe_and_supports_required_formats(): void
    {
        $script = base_path('../scripts/restore-db.sh');

        $this->assertFileExists($script);

        $contents = file_get_contents($script);
        $this->assertStringContainsString('--dry-run', $contents);
        $this->assertStringContainsString('RESTORE_CONFIRM', $contents);
        $this->assertStringContainsString('*.sql.gz', $contents);
        $this->assertStringContainsString('*.sql.gz.gpg', $contents);
    }

    public function test_production_smoke_script_checks_up_endpoint_for_configurable_base_url(): void
    {
        $script = base_path('../scripts/smoke-production.sh');

        $this->assertFileExists($script);
        $contents = file_get_contents($script);

        $this->assertStringContainsString('BASE_URL', $contents);
        $this->assertStringContainsString('/up', $contents);
        $this->assertStringContainsString('--write-out', $contents);
        $this->assertStringContainsString('SMOKE_HEALTH_MARKER', $contents);
        $this->assertStringContainsString('EXPECTED_APP_URL', $contents);
        $this->assertStringContainsString('EXPECTED_RELEASE_SHA', $contents);
        $this->assertStringContainsString('TELEGRAM_MINI_APP_URL', $contents);
        $this->assertStringContainsString('$BASE_URL/admin', $contents);
        $this->assertStringContainsString('--location', $contents);
        $this->assertStringContainsString('scheduler php artisan ops:health --scheduler-heartbeat', $contents);
        $this->assertStringContainsString('exec -u root -T app php artisan ops:health', $contents);
        $this->assertStringContainsString('exec -u root -T scheduler php artisan ops:health', $contents);
        $this->assertStringContainsString('SCHEDULER_HEALTH_TIMEOUT', $contents);
        $this->assertStringContainsString('SMOKE_PUBLIC_ONLY', $contents);
    }

    public function test_external_smoke_failure_triggers_locked_rollback_and_explicit_failure(): void
    {
        $workflow = file_get_contents(base_path('../.github/workflows/deploy-production.yml'));
        $this->assertStringContainsString('id: external-smoke', $workflow);
        $this->assertStringContainsString("SMOKE_PUBLIC_ONLY: 'true'", $workflow);
        $this->assertStringContainsString('Roll back after external smoke failure', $workflow);
        $this->assertStringContainsString("if: steps.remote-reconcile.outcome == 'success' && steps.external-smoke.outcome == 'failure'", $workflow);
        $this->assertStringContainsString('RELEASE_OPERATION=reconcile', $workflow);
        $this->assertStringContainsString('continue-on-error: true', $workflow);
        $this->assertStringContainsString('Capture rollback release identity', $workflow);
        $this->assertStringContainsString('Re-run external public smoke after rollback', $workflow);
        $this->assertStringContainsString('ROLLBACK_SMOKE_OUTCOME', $workflow);
        $this->assertStringContainsString('RELEASE_OPERATION=rollback FAILURE_REASON=external-smoke-failed', $workflow);
        $this->assertStringContainsString('Fail release after external smoke rollback', $workflow);
        $this->assertStringContainsString('exit 20', $workflow);
        $this->assertStringContainsString('exit 21', $workflow);
    }

    public function test_restore_drill_script_dry_run_accepts_sql_gz_without_mutation(): void
    {
        $workspace = $this->makeShellWorkspace('restore');
        $script = base_path('../scripts/restore-db.sh');

        try {
            $backups = [
                $workspace.'/backup.sql' => 'select 1;',
                $workspace.'/backup.sql.gz' => gzencode('select 1;'),
                $workspace.'/backup.sql.gz.gpg' => 'encrypted backup placeholder',
            ];

            foreach ($backups as $backup => $contents) {
                file_put_contents($backup, $contents);

                $result = $this->runShellScript(['bash', $script, '--dry-run', $backup], [
                    'COMPOSE' => $workspace.'/compose-must-not-run',
                ]);

                $this->assertSame(0, $result['exitCode'], $result['stderr']);
                $this->assertStringContainsString('Restore target:', $result['stdout']);
                $this->assertStringContainsString('Dry run only; no restore executed.', $result['stdout']);
                $this->assertFileExists($backup);
            }
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_smoke_production_script_fails_closed_without_base_url(): void
    {
        $result = $this->runShellScript(['bash', base_path('../scripts/smoke-production.sh')]);

        $this->assertSame(2, $result['exitCode'], $result['stderr']);
        $this->assertStringContainsString('BASE_URL or APP_URL is required.', $result['stderr']);
        $this->assertStringNotContainsString('Smoke check passed', $result['stdout']);
    }

    public function test_smoke_production_script_fails_closed_on_bad_local_base_url(): void
    {
        $result = $this->runShellScript(['bash', base_path('../scripts/smoke-production.sh')], [
            'BASE_URL' => 'http://127.0.0.1:65536',
            'SMOKE_TIMEOUT' => '1',
        ]);

        $this->assertNotSame(0, $result['exitCode']);
        $this->assertStringNotContainsString('Smoke check passed', $result['stdout']);
    }

    public function test_smoke_production_script_fails_closed_on_bad_mini_app_dashboard_url(): void
    {
        $workspace = $this->makeShellWorkspace('smoke-mini-app');
        $fakeCurl = $workspace.'/curl';

        try {
            $this->writeExecutable($fakeCurl, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
output=''
headers=''
url=''
while [ "$#" -gt 0 ]; do
    case "$1" in
        --output)
            output="${2:-}"
            shift 2 || shift
            ;;
        --dump-header)
            headers="${2:-}"
            shift 2 || shift
            ;;
        http://*|https://*)
            url="$1"
            shift
            ;;
        *)
            shift
            ;;
    esac
done
printf '%s\n' "$url" >> "$FAKE_CURL_LOG"
case "$url" in
    */up)
        body='Application up'
        meta='200'
        ;;
    */release-sha.txt)
        body='2222222222222222222222222222222222222222'
        meta='200'
        ;;
    */api/v1/*)
        body='{"error":{"code":"unauthenticated","message":"A valid API key is required."}}'
        meta='401'
        [ -z "$headers" ] || printf 'HTTP/2 401\r\ncache-control: no-store, private\r\nreferrer-policy: no-referrer\r\nx-request-id: 1\r\nwww-authenticate: Bearer\r\n' > "$headers"
        ;;
    */telegram-mini-app)
        exit 22
        ;;
    *)
        body='LHIE STORE'
        meta='200|https://store.example/admin/login'
        ;;
esac
[ -z "$output" ] || printf '%s' "$body" > "$output"
printf '%s' "$meta"
SH);

            $curlLog = $workspace.'/curl.log';
            $result = $this->runShellScript(['bash', base_path('../scripts/smoke-production.sh')], [
                'BASE_URL' => 'https://store.example',
                'EXPECTED_APP_URL' => 'https://store.example',
                'EXPECTED_RELEASE_SHA' => '2222222222222222222222222222222222222222',
                'FAKE_CURL_LOG' => $curlLog,
                'PATH' => $workspace.':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'SMOKE_PUBLIC_ONLY' => 'true',
                'TELEGRAM_MINI_APP_URL' => 'https://store.example/telegram-mini-app',
            ]);

            $this->assertNotSame(0, $result['exitCode']);
            $this->assertStringContainsString('Smoke health check passed: https://store.example/up', $result['stdout']);
            $this->assertStringContainsString('Release identity check passed', $result['stdout']);
            $this->assertStringNotContainsString('Admin smoke check passed', $result['stdout']);
            $this->assertStringContainsString(
                "https://store.example/up\nhttps://store.example/release-sha.txt\nhttps://store.example/api/v1/__release_availability_probe__\nhttps://store.example/telegram-mini-app\n",
                file_get_contents($curlLog),
            );
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_public_only_smoke_skips_runner_local_compose_checks(): void
    {
        $workspace = $this->makeShellWorkspace('smoke-public-only');

        try {
            $this->writeExecutable($workspace.'/curl', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
output=''
headers=''
url=''
while [ "$#" -gt 0 ]; do
    case "$1" in
        --output)
            output="${2:-}"
            shift 2 || shift
            ;;
        --dump-header)
            headers="${2:-}"
            shift 2 || shift
            ;;
        http://*|https://*)
            url="$1"
            shift
            ;;
        *)
            shift
            ;;
    esac
done
case "$url" in
    */up)
        body='Application up'
        meta='200'
        ;;
    */release-sha.txt)
        body='2222222222222222222222222222222222222222'
        meta='200'
        ;;
    */api/v1/*)
        body='{"error":{"code":"unauthenticated","message":"A valid API key is required."}}'
        meta='401'
        [ -z "$headers" ] || printf 'HTTP/2 401\r\ncache-control: no-store, private\r\nreferrer-policy: no-referrer\r\nx-request-id: 1\r\nwww-authenticate: Bearer\r\n' > "$headers"
        ;;
    *)
        body='LHIE STORE'
        meta='200|https://store.example/admin/login'
        ;;
esac
[ -z "$output" ] || printf '%s' "$body" > "$output"
printf '%s' "$meta"
SH);
            $this->writeExecutable($workspace.'/docker', <<<'SH'
#!/usr/bin/env bash
echo 'docker must not run during public-only smoke' >&2
exit 99
SH);

            $result = $this->runShellScript(['bash', base_path('../scripts/smoke-production.sh')], [
                'BASE_URL' => 'https://store.example',
                'EXPECTED_APP_URL' => 'https://store.example',
                'EXPECTED_RELEASE_SHA' => '2222222222222222222222222222222222222222',
                'COMPOSE_PROJECT_NAME' => 'telegram-bot-prod',
                'PATH' => $workspace.':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'SMOKE_PUBLIC_ONLY' => 'true',
            ]);

            $this->assertSame(0, $result['exitCode'], $result['stderr']);
            $this->assertStringNotContainsString('docker must not run', $result['stderr']);
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_smoke_production_script_accepts_the_customer_api_maintenance_contract(): void
    {
        $result = $this->runCustomerApiProbeSmoke(
            'smoke-customer-api-maintenance',
            '503',
            '{"error":{"code":"api_maintenance","message":"The Customer API is temporarily disabled for maintenance."}}',
            "HTTP/2 503\r\ncache-control: no-store, private\r\nreferrer-policy: no-referrer\r\nx-request-id: 1\r\nretry-after: 60\r\n",
        );

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertStringContainsString('Customer API refusal contract check passed (HTTP 503)', $result['stdout']);
    }

    public function test_smoke_production_script_accepts_the_customer_api_key_rejection_contract(): void
    {
        $result = $this->runCustomerApiProbeSmoke(
            'smoke-customer-api-rejection',
            '401',
            '{"error":{"code":"unauthenticated","message":"A valid API key is required."}}',
            "HTTP/2 401\r\ncache-control: no-store, private\r\nreferrer-policy: no-referrer\r\nx-request-id: 1\r\nwww-authenticate: Bearer\r\n",
        );

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertStringContainsString('Customer API refusal contract check passed (HTTP 401)', $result['stdout']);
    }

    public function test_smoke_production_script_rejects_an_unexpected_customer_api_status(): void
    {
        $result = $this->runCustomerApiProbeSmoke(
            'smoke-customer-api-unexpected',
            '200',
            '{"error":{"code":"unauthenticated","message":"A valid API key is required."}}',
            "HTTP/2 200\r\ncache-control: no-store, private\r\nreferrer-policy: no-referrer\r\nx-request-id: 1\r\n",
        );

        $this->assertNotSame(0, $result['exitCode']);
        $this->assertStringContainsString('Customer API availability probe returned HTTP 200', $result['stderr']);
    }

    public function test_smoke_production_script_rejects_a_key_rejection_without_the_bearer_challenge(): void
    {
        $result = $this->runCustomerApiProbeSmoke(
            'smoke-customer-api-missing-challenge',
            '401',
            '{"error":{"code":"unauthenticated","message":"A valid API key is required."}}',
            "HTTP/2 401\r\ncache-control: no-store, private\r\nreferrer-policy: no-referrer\r\nx-request-id: 1\r\n",
        );

        $this->assertNotSame(0, $result['exitCode']);
        $this->assertStringContainsString('missing WWW-Authenticate: Bearer', $result['stderr']);
    }

    /**
     * Runs the public smoke against a stubbed curl that serves a healthy release
     * plus one Customer API refusal response.
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runCustomerApiProbeSmoke(string $workspacePrefix, string $status, string $body, string $headers): array
    {
        $workspace = $this->makeShellWorkspace($workspacePrefix);

        try {
            $this->writeExecutable($workspace.'/curl', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
output=''
headers=''
url=''
while [ "$#" -gt 0 ]; do
    case "$1" in
        --output)
            output="${2:-}"
            shift 2 || shift
            ;;
        --dump-header)
            headers="${2:-}"
            shift 2 || shift
            ;;
        http://*|https://*)
            url="$1"
            shift
            ;;
        *)
            shift
            ;;
    esac
done
case "$url" in
    */up)
        body='Application up'
        meta='200'
        ;;
    */release-sha.txt)
        body='2222222222222222222222222222222222222222'
        meta='200'
        ;;
    */api/v1/*)
        body="$STUB_API_BODY"
        meta="$STUB_API_STATUS"
        [ -z "$headers" ] || printf '%s' "$STUB_API_HEADERS" > "$headers"
        ;;
    *)
        body='LHIE STORE'
        meta='200|https://store.example/admin/login'
        ;;
esac
[ -z "$output" ] || printf '%s' "$body" > "$output"
printf '%s' "$meta"
SH);

            return $this->runShellScript(['bash', base_path('../scripts/smoke-production.sh')], [
                'BASE_URL' => 'https://store.example',
                'EXPECTED_APP_URL' => 'https://store.example',
                'EXPECTED_RELEASE_SHA' => '2222222222222222222222222222222222222222',
                'PATH' => $workspace.':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'SMOKE_PUBLIC_ONLY' => 'true',
                'STUB_API_STATUS' => $status,
                'STUB_API_BODY' => $body,
                'STUB_API_HEADERS' => $headers,
            ]);
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_backup_script_fails_closed_without_encryption(): void
    {
        $workspace = $this->makeShellWorkspace('backup-missing-encryption');
        $backupDir = $workspace.'/backups';
        $fakeCompose = $workspace.'/fake-compose';

        try {
            mkdir($backupDir, 0700);
            $this->writeExecutable($fakeCompose, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf 'compose must not run\n' >&2
exit 99
SH);

            $result = $this->runShellScript(['bash', base_path('../scripts/backup-db.sh')], [
                'BACKUP_DIR' => $backupDir,
                'COMPOSE' => $fakeCompose,
            ]);

            $this->assertSame(2, $result['exitCode'], $result['stderr']);
            $this->assertStringContainsString('Backup encryption is required', $result['stderr']);
            $this->assertStringNotContainsString('compose must not run', $result['stderr']);
            $this->assertSame([], glob($backupDir.'/*') ?: []);
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_backup_script_writes_encrypted_gzip_with_fake_compose_and_gpg(): void
    {
        $workspace = $this->makeShellWorkspace('backup');
        $backupDir = $workspace.'/backups';
        $fakeCompose = $workspace.'/docker-compose';
        $fakeGpg = $workspace.'/gpg';
        $argsFile = $workspace.'/compose-args';

        try {
            mkdir($backupDir, 0700);
            $safeConfig = $workspace.'/safe-compose-config.sh';
            $this->writeExecutable($safeConfig, <<<'SH'
#!/usr/bin/env bash
exit 0
SH);

            $this->writeExecutable($fakeCompose, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" > "$FAKE_COMPOSE_ARGS_FILE"
printf '%s\n' 'create table shell_smoke(id int);'
SH);
            $this->writeExecutable($fakeGpg, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
mode=encrypt
out=''
input_file=''
while [ "$#" -gt 0 ]; do
  case "$1" in
    --list-packets)
      exit 0
      ;;
    --decrypt)
      mode=decrypt
      ;;
    --output)
      shift
      out="$1"
      ;;
    -*)
      ;;
    *)
      input_file="$1"
      ;;
  esac
  shift || true
done
if [ "$mode" = decrypt ]; then
  cat "$input_file"
else
  cat > "$out"
fi
SH);

            $result = $this->runShellScript(['bash', base_path('../scripts/backup-db.sh')], [
                'BACKUP_DIR' => $backupDir,
                'COMPOSE' => $fakeCompose,
                'COMPOSE_CONFIG_SCRIPT' => $safeConfig,
                'DB_SERVICE' => 'safe-db',
                'FAKE_COMPOSE_ARGS_FILE' => $argsFile,
                'GPG_RECIPIENT' => 'backup@example.test',
                'PATH' => $workspace.':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'POSTGRES_DB' => 'shell_smoke',
                'POSTGRES_PASSWORD' => 'local-password',
                'POSTGRES_USER' => 'shell_user',
            ]);

            $this->assertSame(0, $result['exitCode'], $result['stderr']);
            $this->assertStringContainsString('Backup written to ', $result['stdout']);

            $backups = glob($backupDir.'/shell_smoke_*.sql.gz.gpg') ?: [];
            $this->assertCount(1, $backups);
            $this->assertSame("create table shell_smoke(id int);\n", gzdecode((string) file_get_contents($backups[0])));
            $this->assertSame('600', substr(sprintf('%o', fileperms($backups[0]) & 0777), -3));
            $this->assertSame(
                'exec -T -e PGPASSWORD=local-password safe-db pg_dump -U shell_user -d shell_smoke --no-owner --no-privileges',
                trim((string) file_get_contents($argsFile))
            );
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_admin_asset_smoke_script_builds_and_checks_vite_manifest(): void
    {
        $script = base_path('../scripts/smoke-admin-assets.sh');

        $this->assertFileExists($script);

        $contents = file_get_contents($script);
        $this->assertStringContainsString('npm --prefix "$APP_DIR" run build', $contents);
        $this->assertStringContainsString('public/build/manifest.json', $contents);
        $this->assertStringContainsString('resources/css/app.css', $contents);
        $this->assertStringContainsString('resources/js/app.js', $contents);
        $this->assertStringNotContainsString('resources/css/filament/admin/theme.css', $contents);
    }

    public function test_ci_asset_smoke_uses_no_production_credentials(): void
    {
        $workflow = base_path('../.github/workflows/ci.yml');

        $this->assertFileExists($workflow);

        $contents = file_get_contents($workflow);
        $this->assertStringContainsString('name: Build and verify admin assets', $contents);
        $this->assertStringContainsString('./scripts/smoke-admin-assets.sh', $contents);
        $this->assertStringContainsString('npm ci', $contents);
        $this->assertStringNotContainsString('TELEGRAM_BOT_TOKEN', $contents);
    }

    public function test_production_image_builds_gd_with_freetype_jpeg_and_webp(): void
    {
        $dockerfile = file_get_contents(base_path('../Dockerfile'));
        $compose = file_get_contents(base_path('../docker-compose.yml'));
        $releaseScript = file_get_contents(base_path('../scripts/deploy-production-release.sh'));

        $this->assertStringContainsString('libfreetype6-dev', $dockerfile);
        $this->assertStringContainsString('libjpeg62-turbo-dev', $dockerfile);
        $this->assertStringContainsString('libwebp-dev', $dockerfile);
        $this->assertStringContainsString('docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp', $dockerfile);
        $this->assertStringContainsString('--image-pipeline', $compose);
        $this->assertStringContainsString('--image-pipeline', $releaseScript);
    }

    public function test_ci_has_authoritative_postgresql_migration_integration_and_concurrency_release_gate(): void
    {
        $workflow = file_get_contents(base_path('../.github/workflows/ci.yml'));
        $postgresConfig = file_get_contents(base_path('phpunit.postgres.xml'));
        $concurrencyGate = file_get_contents(base_path('../scripts/concurrency-deploy-gate.sh'));

        $this->assertStringContainsString('name: Tests (${{ matrix.lane }})', $workflow);
        $this->assertStringContainsString('lane: [application, browser, postgres-release, postgres-concurrency]', $workflow);
        $this->assertStringContainsString('fail-fast: false', $workflow);
        $this->assertStringContainsString('image: postgres:16-alpine', $workflow);
        $this->assertStringContainsString('--health-cmd "pg_isready -U telegram_bot_ci -d telegram_bot_ci_test"', $workflow);
        $this->assertStringContainsString('DB_CONNECTION: pgsql', $workflow);
        $this->assertStringContainsString('POSTGRES_PASSWORD: ci-only-not-production', $workflow);
        $this->assertStringContainsString('php artisan migrate:fresh --force --ansi', $workflow);
        $this->assertStringContainsString('--configuration=phpunit.postgres.xml', $workflow);
        $this->assertStringContainsString('--group=postgres-release', $workflow);
        $this->assertStringContainsString('--exclude-group=concurrency', $workflow);
        $this->assertStringContainsString('--fail-on-skipped', $workflow);
        $this->assertStringContainsString('RUN_CONCURRENCY_TESTS: \'1\'', $workflow);
        $this->assertStringContainsString('./scripts/concurrency-deploy-gate.sh', $workflow);
        $this->assertStringContainsString('name: ${{ matrix.lane }}-gate-${{ github.run_attempt }}', $workflow);
        $this->assertStringContainsString('if: always()', $workflow);

        foreach ([
            'tests/Feature/Telegram/WebhookIngressTest.php',
            'tests/Feature/ProductInventoryRaceTest.php',
            'tests/Feature/StorefrontProductCheckoutTest.php',
            'tests/Feature/Telegram/CartCheckoutTest.php',
            'tests/Feature/Telegram/PaymentProofAdminCallbackTest.php',
            'tests/Feature/AdminOrderPaymentOperationsTest.php',
            'tests/Feature/StoreBalancePostgresConcurrencyTest.php',
        ] as $criticalTest) {
            $this->assertStringContainsString($criticalTest, $postgresConfig);
        }

        $this->assertStringContainsString('--fail-on-skipped', $concurrencyGate);
        $this->assertStringContainsString('trap cleanup EXIT', $concurrencyGate);
        $this->assertStringContainsString('junit-gate-report.php', $concurrencyGate);
    }

    public function test_postgresql_release_manifest_covers_every_tagged_feature_file(): void
    {
        $configPath = base_path('phpunit.postgres.xml');
        $config = file_get_contents($configPath);
        $this->assertIsString($config);

        preg_match_all('/<file>([^<]+)<\/file>/', $config, $matches);
        $listed = array_fill_keys($matches[1] ?? [], true);
        $missing = [];
        $featureRoot = base_path('tests/Feature');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($featureRoot));
        $postgresReleaseAttribute = sprintf("Group('%s')", 'postgres-release');

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            if (! is_string($contents) || ! str_contains($contents, $postgresReleaseAttribute)) {
                continue;
            }

            $relative = str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                substr($file->getPathname(), strlen(base_path()) + 1),
            );
            if (! isset($listed[$relative])) {
                $missing[] = $relative;
            }
        }

        sort($missing);
        $this->assertSame([], $missing, 'Every postgres-release feature file must be listed in phpunit.postgres.xml.');

        foreach (array_keys($listed) as $relative) {
            $this->assertFileExists(base_path($relative), "PostgreSQL release manifest references missing file [{$relative}].");
        }
    }

    public function test_failed_job_recovery_workflow_is_targeted_locked_and_verifies_the_queue(): void
    {
        $workflow = base_path('../.github/workflows/recover-failed-jobs.yml');

        $this->assertFileExists($workflow);

        $contents = file_get_contents($workflow);
        $this->assertStringContainsString('workflow_dispatch:', $contents);
        $this->assertStringContainsString('RECOVER_TELEGRAM_UPDATES', $contents);
        $this->assertStringContainsString('COMPOSE_PROJECT_NAME: telegram-bot-prod', $contents);
        $this->assertStringContainsString('group: production-mutation', $contents);
        $this->assertStringContainsString('exec 9>"$PRODUCTION_PATH/.production-mutation.lock"', $contents);
        $this->assertStringContainsString('flock -n 9', $contents);
        $this->assertStringContainsString('php artisan telegram:recover-failed-updates --dry-run', $contents);
        $this->assertStringContainsString('php artisan telegram:recover-failed-updates --prune-unrecoverable', $contents);
        $this->assertStringContainsString('php artisan ops:check-failed-jobs --max=0', $contents);
        $this->assertStringContainsString('php artisan ops:check-queue-depth --max=0', $contents);
        $this->assertStringContainsString('exec -u laravel -T app php artisan', $contents);
        $this->assertStringContainsString('-o BatchMode=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=6', $contents);
        $this->assertStringNotContainsString('queue:retry all', $contents);
        $this->assertStringNotContainsString('queue:failed', $contents);
        $this->assertStringNotContainsString('queue:flush', $contents);

        $deployWorkflow = file_get_contents(base_path('../.github/workflows/deploy-production.yml'));
        preg_match('/^concurrency:\s+group: ([^\s]+)/m', $deployWorkflow, $deployConcurrency);
        preg_match('/^concurrency:\s+group: ([^\s]+)/m', $contents, $recoveryConcurrency);
        $this->assertSame('production-mutation', $deployConcurrency[1] ?? null);
        $this->assertSame($deployConcurrency[1] ?? null, $recoveryConcurrency[1] ?? null);
    }

    public function test_docker_compose_has_vps_resource_caps_and_log_rotation(): void
    {
        $compose = file_get_contents(base_path('../docker-compose.yml'));

        foreach (['app:', 'web:', 'scheduler:', 'db:'] as $service) {
            $this->assertStringContainsString($service, $compose);
        }

        $this->assertStringContainsString('cpus:', $compose);
        $this->assertStringContainsString('mem_limit:', $compose);
        $this->assertStringContainsString('max-size: "10m"', $compose);
    }

    public function test_docker_compose_forwards_explicit_non_production_runtime_opt_in(): void
    {
        $compose = file_get_contents(base_path('../docker-compose.yml'));

        $this->assertStringContainsString(
            'APP_ALLOW_NON_PRODUCTION_DOCKER: ${APP_ALLOW_NON_PRODUCTION_DOCKER:-false}',
            $compose,
        );
    }

    public function test_docker_compose_forwards_binance_credentials_without_transport_knobs(): void
    {
        $compose = file_get_contents(base_path('../docker-compose.yml'));
        $envExample = file_get_contents(base_path('../.env.example'));

        foreach ([
            'BINANCE_API_KEY',
            'BINANCE_API_SECRET',
            'BINANCE_PAY_ID',
            'BINANCE_PAY_UID',
        ] as $name) {
            $this->assertStringContainsString($name.': ${'.$name, $compose);
            $this->assertStringContainsString($name.'=', $envExample);
        }

        foreach ([
            'BINANCE_API_BASE_URL',
            'BINANCE_HISTORY_CACHE_SECONDS',
            'BINANCE_HISTORY_LOCK_SECONDS',
            'BINANCE_VERIFY_CLOCK_SKEW_SECONDS',
        ] as $name) {
            $this->assertStringNotContainsString($name, $compose);
            $this->assertStringNotContainsString($name.'=', $envExample);
        }
    }

    public function test_docker_image_builds_assets_during_image_build(): void
    {
        $dockerfile = file_get_contents(base_path('../Dockerfile'));

        $this->assertStringContainsString(' AS assets', $dockerfile);
        $this->assertStringContainsString('npm ci', $dockerfile);
        $this->assertStringContainsString('npm run build', $dockerfile);
        $this->assertStringContainsString('COPY --from=assets /app/public/build ./public/build', $dockerfile);
    }

    public function test_docker_startup_does_not_own_production_migrations(): void
    {
        $dockerfile = file_get_contents(base_path('../Dockerfile'));
        $entrypoint = file_get_contents(base_path('../docker-entrypoint.sh'));
        $compose = file_get_contents(base_path('../docker-compose.yml'));
        $envExample = file_get_contents(base_path('../.env.example'));

        $this->assertStringContainsString('ENTRYPOINT ["/usr/local/bin/docker-entrypoint-laravel"]', $dockerfile);
        $this->assertStringNotContainsString('php artisan optimize', $dockerfile);
        $this->assertStringContainsString('artisan migrate --force', $entrypoint);
        $this->assertStringContainsString('artisan credentials:backfill-identity-registry --chunk=100', $entrypoint);
        $this->assertStringContainsString('artisan optimize', $entrypoint);
        $this->assertStringContainsString('exec "$@"', $entrypoint);
        $this->assertLessThan(
            strpos($entrypoint, 'artisan optimize'),
            strpos($entrypoint, 'artisan migrate --force')
        );
        $this->assertLessThan(
            strpos($entrypoint, 'exec "$@"'),
            strpos($entrypoint, 'artisan optimize')
        );
        $this->assertStringContainsString('APP_AUTO_MIGRATE: "false"', $compose);
        $this->assertStringContainsString('CREDENTIAL_IDENTITY_FINGERPRINT_KEY: ${CREDENTIAL_IDENTITY_FINGERPRINT_KEY:-}', $compose);
        $this->assertStringNotContainsString('CREDENTIAL_IDENTITY_FINGERPRINT_KEY is required', $compose);
        $this->assertStringContainsString('APP_OPTIMIZE: "true"', $compose);
        $this->assertStringNotContainsString('APP_AUTO_MIGRATE=', $envExample);
        $this->assertStringNotContainsString('APP_OPTIMIZE=', $envExample);
    }

    public function test_ops_health_checks_scheduler_heartbeat(): void
    {
        $heartbeat = storage_path('framework/scheduler-heartbeat');

        @unlink($heartbeat);

        $this->artisan('ops:health', ['--scheduler-heartbeat' => 180])
            ->expectsOutputToContain('Scheduler heartbeat: missing')
            ->assertFailed();

        file_put_contents($heartbeat, now()->toISOString());
        touch($heartbeat, time());

        $this->artisan('ops:health', ['--scheduler-heartbeat' => 180])
            ->expectsOutputToContain('Scheduler heartbeat: ok')
            ->assertSuccessful();

        touch($heartbeat, time() - 181);

        $this->artisan('ops:health', ['--scheduler-heartbeat' => 180])
            ->expectsOutputToContain('Scheduler heartbeat: stale')
            ->assertFailed();

        $recoveryHeartbeat = storage_path('framework/telegram-outbound-recovery-heartbeat');
        @unlink($recoveryHeartbeat);

        $this->artisan('ops:health', ['--outbound-recovery-heartbeat' => 180])
            ->expectsOutputToContain('Outbound recovery heartbeat: missing')
            ->assertFailed();

        file_put_contents($recoveryHeartbeat, now()->toISOString());
        touch($recoveryHeartbeat, time());

        $this->artisan('ops:health', ['--outbound-recovery-heartbeat' => 180])
            ->expectsOutputToContain('Outbound recovery heartbeat: ok')
            ->assertSuccessful();

        touch($recoveryHeartbeat, time() - 181);

        $this->artisan('ops:health', ['--outbound-recovery-heartbeat' => 180])
            ->expectsOutputToContain('Outbound recovery heartbeat: stale')
            ->assertFailed();

        @unlink($recoveryHeartbeat);

        @unlink($heartbeat);
    }

    private function makeShellWorkspace(string $prefix): string
    {
        $directory = sys_get_temp_dir().'/telegram-bot-'.$prefix.'-'.bin2hex(random_bytes(8));

        if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            $this->fail('Unable to create shell test workspace.');
        }

        return $directory;
    }

    private function writeExecutable(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        chmod($path, 0700);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runShellScript(array $command, array $environment = []): array
    {
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptorSpec, $pipes, base_path('..'), array_merge([
            'APP_URL' => '',
            'BASE_URL' => '',
            'COMPOSE_PROJECT_NAME' => '',
            'HOME' => sys_get_temp_dir(),
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'SMOKE_COMPOSE_PROJECT' => '',
        ], $environment));

        if (! is_resource($process)) {
            $this->fail('Unable to start shell script process.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exitCode' => proc_close($process),
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
        ];
    }
}
