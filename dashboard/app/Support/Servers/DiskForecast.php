<?php

declare(strict_types=1);

namespace App\Support\Servers;

use App\Data\Servers\DiskForecastData;

/**
 * Whether a disk will be full soon at its recent growth (D169).
 *
 * The last 48 hours are cut into eight 6-hour steps and the rate is the
 * median step, not the difference between start and end:
 *
 * - one import, restore or build moves one step and leaves the median near
 *   zero, so it never warns;
 * - one cleanup doesn't hide steady growth either;
 * - a database that grows all day moves most steps. When it only grows in
 *   the daytime the lower middle step counts, which says "later" rather
 *   than "sooner".
 *
 * It stays quiet without a day of history (a new server fills up while it
 * is set up), under half full, under 1 GB a day, when the newest step
 * didn't grow, and when more than a week is left: a warning people can't
 * act on yet teaches them to ignore the next one. A warning that is on
 * stays until ten days are left, so it doesn't flicker around the week.
 */
final class DiskForecast
{
    public const int STEP_HOURS = 6;

    public const int STEPS = 8;

    /** A day of steps. */
    private const int MIN_STEPS = 4;

    public const float MIN_USED = 0.5;

    private const int MIN_PER_DAY_MB = 1024;

    public const float WARN_DAYS = 7;

    private const float KEEP_DAYS = 10;

    /**
     * @param  array<int, array{used: int, total: int}>  $points  disk usage n steps ago (0: now); missing ones are skipped
     * @param  bool  $warned  the warning is on already
     */
    public static function from(array $points, bool $warned = false): ?DiskForecastData
    {
        $now = $points[0] ?? null;

        if ($now === null || $now['total'] <= 0 || $now['used'] / $now['total'] < self::MIN_USED) {
            return null;
        }

        $steps = [];

        for ($i = 0; $i < self::STEPS; $i++) {
            // A resized disk starts over: growth before it was on another disk.
            if (isset($points[$i + 1]) && abs($points[$i + 1]['total'] - $now['total']) > $now['total'] * 0.01) {
                break;
            }

            if (isset($points[$i], $points[$i + 1])) {
                $steps[$i] = $points[$i]['used'] - $points[$i + 1]['used'];
            }
        }

        if (count($steps) < self::MIN_STEPS || (! $warned && ($steps[0] ?? 0) <= 0)) {
            return null;
        }

        sort($steps);
        $perDay = $steps[intdiv(count($steps) - 1, 2)] * intdiv(24, self::STEP_HOURS);
        $free = max(0, $now['total'] - $now['used']);

        if ($perDay < self::MIN_PER_DAY_MB || $free / $perDay > ($warned ? self::KEEP_DAYS : self::WARN_DAYS)) {
            return null;
        }

        return new DiskForecastData($perDay, $free, round($free / $perDay, 1));
    }
}
