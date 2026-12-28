<?php

declare(strict_types=1);

namespace App\Support\Logs;

use Carbon\CarbonImmutable;

/**
 * A line's time as a string that sorts by time. Go trims the fraction's
 * trailing zeros ("…:05Z" after "…:05.9Z" as text), and PHP's dates hold
 * microseconds only, so nanoseconds are padded here instead.
 */
final class LogLineTime
{
    public static function sortKey(string $time): ?string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/D', $time, $m) !== 1) {
            return null;
        }

        $seconds = in_array($m[3], ['Z', '+00:00'], true) ? $m[1] : CarbonImmutable::parse($m[1].$m[3])->utc()->format('Y-m-d\TH:i:s');

        return $seconds.'.'.str_pad($m[2], 9, '0');
    }
}
