<?php

declare(strict_types=1);

namespace App\Support\Storage;

use App\Data\Protocol\V1\ServerTestDisk;
use App\Enums\Storage\StorageSpeedRating;
use App\Support\Servers\ServerTestReference;

/**
 * How fast a storage is for databases (D170), from a speed test of its own
 * (`server_test` with `storage`).
 *
 * Databases read and commit in small pieces, so the rating is the worse of
 * small random reads per second and the p99 latency of a saved write. MB/s
 * is shown next to it and doesn't rate: network storage often moves big
 * files fast and still commits slowly.
 *
 * The limits are the server test's ({@see ServerTestReference}): 8,000
 * reads and 10 ms are what a local SSD does, under 1,500 reads or over
 * 30 ms is what a spinning disk or busy network storage does. They are
 * estimates until they were compared with real servers.
 */
final class StorageSpeed
{
    public static function rate(ServerTestDisk $disk): ?StorageSpeedRating
    {
        $ratings = array_filter([
            $disk->randomReadIops === null ? null : match (true) {
                $disk->randomReadIops >= ServerTestReference::IOPS_LOCAL_SSD => StorageSpeedRating::Fast,
                $disk->randomReadIops >= ServerTestReference::IOPS_SLOW => StorageSpeedRating::Fine,
                default => StorageSpeedRating::Slow,
            },
            $disk->fsyncP99Ms === null ? null : match (true) {
                $disk->fsyncP99Ms <= ServerTestReference::FSYNC_FAST_MS => StorageSpeedRating::Fast,
                $disk->fsyncP99Ms <= ServerTestReference::FSYNC_SLOW_MS => StorageSpeedRating::Fine,
                default => StorageSpeedRating::Slow,
            },
        ]);

        usort($ratings, static fn (StorageSpeedRating $a, StorageSpeedRating $b): int => $a->rank() <=> $b->rank());

        return $ratings[0] ?? null;
    }
}
