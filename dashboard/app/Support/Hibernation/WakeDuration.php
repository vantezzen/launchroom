<?php

declare(strict_types=1);

namespace App\Support\Hibernation;

/**
 * Hibernation's times in words (docs/24 §12): "0.4 s", "12 s", "2 min";
 * idle times "30 minutes", "1 hour", "24 hours". Pure.
 */
final class WakeDuration
{
    /** "Hibernate after" choices in minutes (docs/24 §2.1), within the protocol's 5 min to 24 h. */
    public const array IDLE_OPTIONS = [5, 15, 30, 60, 180, 720, 1440];

    public static function text(int $ms): string
    {
        if ($ms < 10_000) {
            return rtrim(rtrim(number_format(max(0.1, $ms / 1000), 1, '.', ''), '0'), '.').' s';
        }

        if ($ms < 120_000) {
            return (int) round($ms / 1000).' s';
        }

        return (int) round($ms / 60_000).' min';
    }

    public static function idle(int $minutes): string
    {
        if ($minutes % 60 === 0) {
            $hours = intdiv($minutes, 60);

            return $hours === 1 ? '1 hour' : "{$hours} hours";
        }

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }
}
