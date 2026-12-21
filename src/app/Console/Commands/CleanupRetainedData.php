<?php

namespace App\Console\Commands;

use App\Enums\StoreBalanceFundingIntentStatus;
use App\Models\StoreBalanceFundingIntent;
use App\Models\TelegramUpdate;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CleanupRetainedData extends Command
{
    protected $signature = 'ops:cleanup-retained-data
        {--funding-intents : Target abandoned IDR funding intents instead of Telegram updates}
        {--expired-sql-cache : Target expired entries in the legacy SQL cache table}
        {--failed-jobs : Report old failed jobs; requires --dry-run}
        {--dry-run : Report eligible rows within the budget without deleting any}
        {--chunk=500} {--max-rows=5000} {--max-seconds=30}';

    protected $description = 'Run bounded cleanup or preview for explicitly supported operational data';

    private const FUNDING_INTENT_RETENTION_DAYS = 30;

    private const FAILED_JOB_PREVIEW_DAYS = 90;

    public function handle(): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);
        $maxRows = filter_var($this->option('max-rows'), FILTER_VALIDATE_INT);
        $maxSeconds = filter_var($this->option('max-seconds'), FILTER_VALIDATE_INT);
        $fundingIntents = (bool) $this->option('funding-intents');
        $expiredCache = (bool) $this->option('expired-sql-cache');
        $failedJobs = (bool) $this->option('failed-jobs');
        $dryRun = (bool) $this->option('dry-run');
        if (count(array_filter([$fundingIntents, $expiredCache, $failedJobs])) > 1 || ($failedJobs && ! $dryRun)) {
            $this->error('Select only one retention scope. Failed jobs require --dry-run.');

            return self::FAILURE;
        }
        $retentionDays = match (true) {
            $fundingIntents => self::FUNDING_INTENT_RETENTION_DAYS,
            $expiredCache => 1,
            $failedJobs => self::FAILED_JOB_PREVIEW_DAYS,
            default => filter_var(config('services.data_retention_days', 90), FILTER_VALIDATE_INT),
        };

        if ($chunk === false || $chunk < 1 || $chunk > 1000
            || $maxRows === false || $maxRows < 1 || $maxRows > 100000
            || $maxSeconds === false || $maxSeconds < 1 || $maxSeconds > 300
            || $retentionDays === false || $retentionDays < 1 || $retentionDays > 36500) {
            $this->error('Invalid retention limits (chunk 1-1000, max-rows 1-100000, max-seconds 1-300, retention days 1-36500).');

            return self::FAILURE;
        }

        $deadline = hrtime(true) + $maxSeconds * 1_000_000_000;
        $cutoff = now()->subDays($retentionDays);
        $remainingRows = $maxRows;
        $rows = 0;
        $connection = DB::connection();
        $inheritedTimeouts = $connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0
            ? $connection->selectOne("SELECT current_setting('statement_timeout') AS statement_timeout, current_setting('lock_timeout') AS lock_timeout")
            : null;
        $query = match (true) {
            $expiredCache => $connection->table('cache')
                ->where('expiration', '>', 0)
                ->where('expiration', '<', $cutoff->timestamp),
            $failedJobs => $connection->table('failed_jobs')->where('failed_at', '<', $cutoff),
            $fundingIntents => StoreBalanceFundingIntent::query()
                ->where('expires_at', '<', $cutoff)
                ->where(function (Builder $query) use ($cutoff): void {
                    $query->where(function (Builder $query): void {
                        $query->where('status', StoreBalanceFundingIntentStatus::Pending)
                            ->whereNull('claimed_at');
                    })->orWhere(function (Builder $query) use ($cutoff): void {
                        $query->whereIn('status', [
                            StoreBalanceFundingIntentStatus::Cancelled,
                            StoreBalanceFundingIntentStatus::Expired,
                            StoreBalanceFundingIntentStatus::Superseded,
                        ])->where('claimed_at', '<', $cutoff);
                    });
                })
                ->whereDoesntHave('topUp')->toBase(),
            default => TelegramUpdate::query()
                ->whereNull('stars_event')
                ->where('created_at', '<', $cutoff)
                ->where('processed_at', '<', $cutoff)
                ->whereNull('processing_started_at')
                ->whereNull('next_retry_at')
                ->whereNull('terminal_failed_at')->toBase(),
        };

        // Payment events own provider replay keys, create/cancel observations and
        // manual-review evidence. processed_at proves neither closure nor archival.
        // Audit logs also carry money, credential-access and review evidence.
        // Neither table has a proven closure/archive contract: retain every row.
        $this->info('Retaining all payment_events and audit_logs: lifecycle closure and archived replay/review evidence are unproven.');

        $exit = self::SUCCESS;
        try {
            $this->processInChunks(
                $query, $expiredCache ? 'key' : 'id', $connection, $chunk, $remainingRows, $deadline, $rows, $dryRun, $fundingIntents,
            );
        } catch (QueryException $exception) {
            $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $this->error("Retention cleanup stopped on database error (SQLSTATE {$state}); committed batches remain bounded.");
            $exit = self::FAILURE;
        } finally {
            // A savepoint does not reset SET LOCAL on successful nested batches.
            if ($inheritedTimeouts !== null) {
                $connection->selectOne("SELECT set_config('statement_timeout', ?, true), set_config('lock_timeout', ?, true)", [
                    $inheritedTimeouts->statement_timeout, $inheritedTimeouts->lock_timeout,
                ]);
            }
        }

        if ($remainingRows <= 0) {
            $this->warn('Retention cleanup stopped at the row budget; eligible rows may remain.');
        } elseif ($this->remainingMilliseconds($deadline) < 1) {
            $this->warn('Retention cleanup stopped at the time budget; eligible rows may remain.');
        }

        $summary = match (true) {
            $expiredCache => "cache={$rows}",
            $fundingIntents => "store_balance_funding_intents={$rows}",
            default => "telegram_updates={$rows} payment_events=0 audit_logs=0",
        };
        if ($failedJobs) {
            $this->info("Dry run (no deletions): old failed_jobs={$rows}; all held for retry/review.");
        } else {
            $this->info($dryRun ? "Dry run (no deletions): eligible {$summary}." : "Deleted retained data: {$summary}.");
        }

        return $exit;
    }

    private function processInChunks(
        QueryBuilder $query,
        string $key,
        Connection $connection,
        int $chunk,
        int &$remainingRows,
        int $deadline,
        int &$rows,
        bool $dryRun,
        bool $fundingIntents,
    ): void {
        $afterKey = null;
        while ($remainingRows > 0 && $this->remainingMilliseconds($deadline) > 0) {
            $batch = $connection->transaction(function () use ($query, $key, $connection, $chunk, &$remainingRows, $deadline, &$afterKey, $dryRun, $fundingIntents): ?int {
                if (! $this->limitStatement($connection, $deadline)) {
                    return null;
                }

                $candidates = (clone $query)->orderBy($key)->limit(min($chunk, $remainingRows));
                if ($afterKey !== null) {
                    $candidates->where($key, '>', $afterKey);
                }
                if ($fundingIntents && ! $dryRun) {
                    // Lock the parent against top-up creation, then recheck in a fresh
                    // statement before DELETE: the legacy foreign key cascades.
                    $candidates->lockForUpdate();
                }
                $keys = $candidates->pluck($key);
                if ($keys->isEmpty()) {
                    return null;
                }

                // Charge candidates even if concurrent changes make them ineligible.
                $remainingRows -= $keys->count();
                $afterKey = $keys->last();
                if ($dryRun) {
                    return $keys->count();
                }

                if (! $this->limitStatement($connection, $deadline)) {
                    return null;
                }

                return (clone $query)->whereIn($key, $keys)->delete();
            }, 1);

            if ($batch === null) {
                break;
            }
            $rows += $batch;
        }
    }

    private function limitStatement(Connection $connection, int $deadline): bool
    {
        $remaining = $this->remainingMilliseconds($deadline);
        if ($remaining < 1) {
            return false;
        }

        if ($connection->getDriverName() === 'pgsql') {
            // PostgreSQL interprets zero as unlimited. Floor and recheck the
            // monotonic remainder before every SELECT/DELETE, never round to zero.
            $connection->statement('SET LOCAL statement_timeout = '.min(1000, $remaining));
            $remaining = $this->remainingMilliseconds($deadline);
            if ($remaining < 1) {
                return false;
            }
            $connection->statement('SET LOCAL lock_timeout = '.min(100, $remaining));
        }

        return $this->remainingMilliseconds($deadline) > 0;
    }

    private function remainingMilliseconds(int $deadline): int
    {
        return max(0, intdiv($deadline - hrtime(true), 1_000_000));
    }
}
