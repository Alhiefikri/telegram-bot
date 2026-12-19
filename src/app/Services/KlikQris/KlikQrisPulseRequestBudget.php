<?php

namespace App\Services\KlikQris;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class KlikQrisPulseRequestBudget
{
    private const KEY = 'klikqris:pulse-live:request-budget';

    // Leave headroom below the provider's 30/minute per egress IP limit.
    private const MAX_REQUESTS = 25;

    public static function reserve(): void
    {
        try {
            Cache::lock(self::KEY.':lock', 5)->block(1, function (): void {
                $now = now()->getTimestamp();
                $recent = array_values(array_filter(
                    Cache::get(self::KEY, []),
                    static fn (int $timestamp): bool => $timestamp > $now - 60,
                ));
                if (count($recent) >= self::MAX_REQUESTS) {
                    throw new KlikQrisStatusUnavailableException;
                }

                $recent[] = $now;
                if (! Cache::put(self::KEY, $recent, 60)) {
                    throw new KlikQrisStatusUnavailableException;
                }
            });
        } catch (LockTimeoutException) {
            throw new KlikQrisStatusUnavailableException;
        }
    }
}
