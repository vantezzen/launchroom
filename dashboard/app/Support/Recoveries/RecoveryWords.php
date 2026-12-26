<?php

declare(strict_types=1);

namespace App\Support\Recoveries;

use App\Enums\Recoveries\RecoveryKind;

/**
 * The words of recovery stories (D167), one owner for the Handled for you
 * view and the Activity feed. No clock times here: pages show times in the
 * viewer's zone.
 */
final class RecoveryWords
{
    /** launchroom's own services as the watchdog names them (D90). */
    public const array WATCHDOG_SERVICES = [
        'dashboard' => 'The dashboard',
        'horizon' => 'Background jobs',
        'reverb' => 'Live updates',
        'scheduler' => 'The scheduler',
        'zot' => 'The image registry',
    ];

    /** "web stopped responding", "worker crashed (ran out of memory)". */
    public static function title(RecoveryKind $kind, string $service, ?string $cause): string
    {
        return match ($kind) {
            RecoveryKind::Unresponsive => "{$service} stopped responding",
            RecoveryKind::Crashed => $cause === null ? "{$service} crashed" : "{$service} crashed ({$cause})",
        };
    }

    /** "Restarted, back in 8 seconds." */
    public static function outcome(?int $seconds): string
    {
        return $seconds === null ? 'Restarted, running again.' : 'Restarted, back in '.self::duration($seconds).'.';
    }

    /** Activity's detail: "It stopped responding and was back 8 seconds after the restart." */
    public static function activityDetail(RecoveryKind $kind, ?string $cause, ?int $seconds): string
    {
        $back = $seconds === null ? '' : ' '.self::duration($seconds).' after the restart';

        return match ($kind) {
            RecoveryKind::Unresponsive => "It stopped responding and was back{$back}.",
            RecoveryKind::Crashed => 'It crashed'.($cause === null ? '' : " ({$cause})")." and was running again{$back}.",
        };
    }

    public static function rollbackTitle(string $service): string
    {
        return "{$service}’s new version failed after it went live";
    }

    public static function rollbackOutcome(?int $seconds): string
    {
        return $seconds === null ? 'Rolled back to the previous version.' : 'Rolled back, the previous version was live again in '.self::duration($seconds).'.';
    }

    /** "Background jobs stopped responding". */
    public static function watchdogTitle(string $service, string $reason): string
    {
        $name = self::WATCHDOG_SERVICES[$service] ?? $service;

        return match ($reason) {
            'unhealthy' => "{$name} failed its health check",
            'exited' => "{$name} stopped unexpectedly",
            default => "{$name} stopped responding",
        };
    }

    /** "8 seconds", "1 minute", "3 minutes". */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds === 1 ? '1 second' : "{$seconds} seconds";
        }

        $minutes = (int) round($seconds / 60);

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }
}
