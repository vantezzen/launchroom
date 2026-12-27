<?php

declare(strict_types=1);

namespace App\Support\Storage;

/**
 * Room a copy leaves free on a disk (D170): the rule of launchroomd's
 * `dbmaint.reserve()` and of its volume copy, so a move the dashboard
 * accepts isn't refused on the server by another number.
 */
final class StorageReserve
{
    private const int MIN_BYTES = 512 * 1024 * 1024;

    private const int MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** Files take a little more room on another filesystem. */
    private const float OVERHEAD = 1.05;

    public static function bytes(int $totalBytes): int
    {
        return min(self::MAX_BYTES, max(self::MIN_BYTES, intdiv($totalBytes, 100)));
    }

    /** What $bytes of data need, without the reserve. */
    public static function needed(int $bytes): int
    {
        return (int) ceil($bytes * self::OVERHEAD);
    }
}
