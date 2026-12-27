<?php

declare(strict_types=1);

namespace App\Queries\Backups;

use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\HostHealthData;
use App\Models\Server;
use App\Models\Volume;

/**
 * The size of volumes as their servers last measured them (the disk
 * breakdown in Report.host.health.disk, every 30 minutes), in bytes. Used
 * where a volume's size is shown: `volumes.size_bytes` is only a fallback.
 */
final class LiveVolumeSizes
{
    private const int MIB = 1024 * 1024;

    /**
     * @param  iterable<Volume>  $volumes
     * @return array<string, int> volume public id => bytes
     */
    public static function of(iterable $volumes): array
    {
        $servers = [];
        $names = [];

        foreach ($volumes as $volume) {
            $names[$volume->public_id] = $volume->dockerName();

            $server = $volume->server_id ?? $volume->taskServer()?->id;

            if ($server !== null) {
                $servers[$server] = true;
            }
        }

        if ($servers === []) {
            return [];
        }

        $out = [];

        foreach (Server::query()->whereIn('id', array_keys($servers))->get(['id', 'host_status']) as $server) {
            $health = $server->host_status->health ?? new HostHealthData;
            $breakdown = $health->disk;

            if (! $breakdown instanceof DiskBreakdownData) {
                continue;
            }

            $out = [...$out, ...self::read($breakdown, $names)];
        }

        return $out;
    }

    /**
     * The same from one server's measurement.
     *
     * @param  iterable<Volume>  $volumes
     * @return array<string, int> volume public id => bytes
     */
    public static function in(DiskBreakdownData $breakdown, iterable $volumes): array
    {
        $names = [];

        foreach ($volumes as $volume) {
            $names[$volume->public_id] = $volume->dockerName();
        }

        return self::read($breakdown, $names);
    }

    /**
     * @param  array<string, string>  $names  volume public id => Docker name
     * @return array<string, int>
     */
    private static function read(DiskBreakdownData $breakdown, array $names): array
    {
        $out = [];

        foreach ($breakdown->volumes as $usage) {
            // An old copy has its volume's id and another name (D170): it never counts as the volume.
            if (! $usage->retired && ($usage->name === null || ($names[$usage->id] ?? null) === $usage->name)) {
                $out[$usage->id] = $usage->sizeMb * self::MIB;
            }
        }

        return $out;
    }
}
