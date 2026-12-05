<?php

namespace App\Services\Bsc;

/**
 * Normalizes Customer-supplied BSC proof into one transaction hash. A full
 * BscScan link is accepted as a convenience; it is still only a lookup hint.
 * The transaction is never trusted until the authoritative receipt, transfer
 * log, block window and finality checks pass.
 */
final class BscTransactionInput
{
    public const MAX_LENGTH = 512;

    private const HASH_PATTERN = '/\A(?:0[xX])?([0-9a-fA-F]{64})\z/';

    private const HOSTS = ['bscscan.com', 'www.bscscan.com'];

    public static function normalize(string $input): ?string
    {
        $input = trim($input);
        if ($input === '' || strlen($input) > self::MAX_LENGTH) {
            return null;
        }

        if (preg_match(self::HASH_PATTERN, $input, $matches) === 1) {
            return '0x'.strtolower($matches[1]);
        }

        $candidate = str_contains($input, '://') ? $input : 'https://'.$input;
        $parts = parse_url($candidate);
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['host'] ?? '')), self::HOSTS, true)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        if (preg_match('#\A/tx/(0[xX][0-9a-fA-F]{64})\z#', $path, $matches) !== 1) {
            return null;
        }

        return strtolower($matches[1]);
    }
}
