<?php

namespace App\Services\MoneyReceipts;

use Carbon\CarbonImmutable;

final class ProviderPaymentTimestamp
{
    public static function parse(mixed $value, ?string $defaultTimezone = null): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match(
            '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})[ T](?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,9})?(Z|[+-](?:[01][0-9]|2[0-3]):?[0-5][0-9])?\z/',
            $value,
            $parts,
        ) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (! isset($parts[4]) && $defaultTimezone === null)) {
            return null;
        }

        $value = preg_replace('/(\.[0-9]{6})[0-9]+/', '$1', $value);

        return CarbonImmutable::parse($value, $defaultTimezone);
    }
}
