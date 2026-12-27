<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\ServiceKind;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMoveVolume;

/**
 * How long a move to another storage copies and stops the service (D170,
 * docs/14 §19.3). The last pass copies every changed file whole, and a
 * database keeps its tables in files of up to 1 GB, so how much it writes
 * decides, not how much changed. Before the copy that isn't known; after a
 * live pass, that pass says it.
 */
final readonly class StorageMoveTime
{
    /** Copying speed when no test says: a busy network disk. */
    private const int DEFAULT_MBPS = 100;

    /** Stopping, comparing and starting again take about this long at least. */
    private const int STOP_START_SECONDS = 20;

    /** Nobody is asked about less than this: a slower stop or start can add as much. */
    private const int ASK_SECONDS = 120;

    /**
     * Asked again from twice the accepted time. The estimate comes from one
     * pass, and passes of the same service differ by up to half without
     * anything being wrong.
     */
    private const int ASK_FACTOR = 2;

    /**
     * The first copy while the service runs. Everything is written and read
     * back (contract §5.2), so both speeds count; null when nothing
     * says how big the data is.
     */
    public function copySeconds(Server $server, int $bytes): ?int
    {
        return $bytes === 0 ? null : max(5, (int) ceil($bytes / 1_000_000 * $this->secondsPerMb($server)));
    }

    /** Down for about this long when it writes little. */
    public static function expected(?int $copySeconds): ?int
    {
        return $copySeconds === null ? null : self::STOP_START_SECONDS + intdiv($copySeconds, 20);
    }

    /** The longest a database can be down: everything is copied again. Null for other services. */
    public static function longest(ServiceKind $kind, ?int $copySeconds): ?int
    {
        return $copySeconds === null || $kind !== ServiceKind::Database ? null : self::STOP_START_SECONDS + $copySeconds;
    }

    /** Above this the move asks before it stops the service. */
    public static function asksAfter(?int $accepted): int
    {
        return max(self::ASK_SECONDS, ($accepted ?? 0) * self::ASK_FACTOR);
    }

    /**
     * From the last live pass of every volume: the final one copies about
     * as much again. A pass's duration has everything in it, reading back
     * what it wrote included.
     *
     * @param  iterable<StorageMoveVolume>  $volumes
     */
    public static function measured(iterable $volumes): int
    {
        $ms = 0;

        foreach ($volumes as $row) {
            $ms += $row->pass_duration_ms ?? 0;
        }

        return self::STOP_START_SECONDS + (int) ceil($ms / 1000);
    }

    /** On the slowest of the server's disks: the estimate is for any target. */
    private function secondsPerMb(Server $server): float
    {
        $disks = [OwnDisks::test($server)];

        foreach (Storage::query()->declaredOn($server)->get() as $storage) {
            $disks[] = $storage->speed?->disk;
        }

        $seconds = [];

        foreach ($disks as $disk) {
            if ($disk?->writeMbps !== null && $disk->writeMbps > 0) {
                $seconds[] = 1 / $disk->writeMbps + 1 / ($disk->readMbps !== null && $disk->readMbps > 0 ? $disk->readMbps : $disk->writeMbps);
            }
        }

        return $seconds === [] ? 2 / self::DEFAULT_MBPS : max($seconds);
    }
}
