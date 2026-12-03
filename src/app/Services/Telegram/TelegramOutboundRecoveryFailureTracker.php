<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\File;

/**
 * Keeps unresolved failures through bounded progress, until two healthy
 * coverage passes establish stability. This local supervision hint never
 * authorizes or suppresses Telegram delivery.
 */
final class TelegramOutboundRecoveryFailureTracker
{
    public const ALERT_THRESHOLD = 2;

    private const HEALTHY_PASSES_REQUIRED = 2;

    private const PROGRESS_TTL_SECONDS = 180;

    private readonly string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? storage_path('framework/telegram-outbound-recovery-failures');
    }

    public function recordFailure(): int
    {
        $failures = $this->failures() + 1;
        File::replace($this->path, json_encode([
            'failures' => $failures,
            'healthy_passes' => 0,
            'last_progress_at' => null,
        ], JSON_THROW_ON_ERROR));

        return $failures;
    }

    /** Returns readiness to resolve; failure state is retained until recordRecovery(). */
    public function recordSuccess(bool $completeCoverage): bool
    {
        $state = $this->state();
        $lastProgress = $state['last_progress_at'] ?? 0;
        $passes = now()->getTimestamp() - $lastProgress <= self::PROGRESS_TTL_SECONDS
            ? ($state['healthy_passes'] ?? 0)
            : 0;
        if ($completeCoverage) {
            $passes = min(self::HEALTHY_PASSES_REQUIRED, $passes + 1);
        }
        $stable = $passes >= self::HEALTHY_PASSES_REQUIRED;
        File::replace($this->path, json_encode([
            'failures' => $state['failures'],
            'healthy_passes' => $passes,
            'last_progress_at' => now()->getTimestamp(),
        ], JSON_THROW_ON_ERROR));

        return $stable && $completeCoverage;
    }

    public function recordRecovery(): void
    {
        $state = $this->state();
        $state['failures'] = 0;
        File::replace($this->path, json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function failures(): int
    {
        return $this->state()['failures'];
    }

    private function state(): array
    {
        if (! is_file($this->path)) {
            return ['failures' => 0];
        }

        $value = trim((string) File::get($this->path));
        if (ctype_digit($value)) {
            return ['failures' => (int) $value];
        }

        $state = json_decode($value, true);

        return is_array($state) && is_int($state['failures'] ?? null)
            ? $state
            : ['failures' => self::ALERT_THRESHOLD];
    }
}
