<?php

namespace App\Services\KlikQris;

use App\Enums\KlikQrisEnvironment;
use App\Models\Payment;
use App\Models\StoreBalanceTopUp;
use UnexpectedValueException;

final class KlikQrisPulse
{
    public const SANDBOX_PATH = '/api/pulse/sandbox';

    public const LIVE_URL = 'https://klikqris.com/api/pulse';

    public static function usesSandbox(KlikQrisEnvironment $environment): bool
    {
        return $environment === KlikQrisEnvironment::Sandbox
            && rtrim((string) config($environment->configKey('base_url')), '/') === 'https://klikqris.com'.self::SANDBOX_PATH;
    }

    public static function liveConfigured(): bool
    {
        return filled(config('services.klikqris.pulse_live_api_key'))
            && filled(config('services.klikqris.pulse_live_merchant_id'));
    }

    public static function uses(KlikQrisEnvironment $environment, Payment|StoreBalanceTopUp $target): bool
    {
        return self::usesSandbox($environment)
            || ($environment === KlikQrisEnvironment::Production && $target->klikqris_pulse_live === true);
    }

    public static function assertCreateInput(string $orderId, int $amount): void
    {
        if (preg_match('/\A[A-Za-z0-9._-]{15,64}\z/', $orderId) !== 1) {
            throw new KlikQrisCreatePreRequestException('Pulse requires an order ID of 15–64 letters, digits, dots, underscores or hyphens.');
        }

        if ($amount < 1_000 || $amount > 10_000_000) {
            throw new KlikQrisCreatePreRequestException('Pulse requires an amount between IDR 1000 and 10000000.');
        }
    }

    public static function acceptsCallbackUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (strlen($url) > 255 || ! is_array($parts) || isset($parts['port'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        }

        return str_contains($host, '.')
            && preg_match('/\.(?:localhost|local|internal|home\.arpa)\z/', $host) !== 1
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** @param array<mixed> $payload */
    public static function normalizeTransaction(array $payload): array
    {
        $data = $payload['data'] ?? null;
        if (($payload['status'] ?? null) !== true || ! is_array($data)
            || ($data['channel'] ?? null) !== 'qris'
            || ! is_string($data['reference_no'] ?? null)
            || trim($data['reference_no']) === '' || strlen($data['reference_no']) > 255) {
            throw new UnexpectedValueException('Pulse transaction response is invalid.');
        }

        $payload['data']['status'] = match ($data['status'] ?? null) {
            'PENDING' => 'PENDING',
            'PAID' => 'SUCCESS',
            'EXPIRED', 'FAILED' => 'EXPIRED',
            default => throw new UnexpectedValueException('Pulse transaction status is unsupported.'),
        };
        $payload['data']['provider_reference'] = $data['reference_no'];

        return $payload;
    }
}
