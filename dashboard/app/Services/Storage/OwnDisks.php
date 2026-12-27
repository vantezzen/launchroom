<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\ServerTestDisk;
use App\Data\Servers\Host\DiskUsageData;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\Storage\StorageSpeedRating;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Support\Servers\DiskForecast;
use App\Support\Storage\StorageSpeed;

/** The disk Docker keeps a server's volumes on, which has no storage of its own (D170). */
final class OwnDisks
{
    private const int MIB = 1024 * 1024;

    public static function usage(Server $server): ?DiskUsageData
    {
        $health = $server->host_status?->health;

        return $health->dockerDisk ?? $health?->dataDisk;
    }

    public static function totalBytes(Server $server): ?int
    {
        $usage = self::usage($server);

        return $usage instanceof DiskUsageData ? $usage->totalMb * self::MIB : null;
    }

    public static function freeBytes(Server $server): ?int
    {
        $usage = self::usage($server);

        return $usage instanceof DiskUsageData ? $usage->freeMb * self::MIB : null;
    }

    /** Below that share of use {@see DiskForecast} never warns, so nobody needs to ask. */
    public static function canFillUp(Server $server): bool
    {
        $total = self::totalBytes($server);
        $free = self::freeBytes($server);

        return $total !== null && $free !== null && $total > 0 && 1 - $free / $total >= DiskForecast::MIN_USED;
    }

    /** From the server's last test (D168), when it had one. */
    public static function test(Server $server): ?ServerTestDisk
    {
        return self::lastTest($server)?->result?->serverTest?->disk;
    }

    public static function lastTest(Server $server): ?DaemonTask
    {
        return DaemonTask::query()
            ->where('server_id', $server->id)
            ->where('type', DaemonTaskType::ServerTest->value)
            ->where('status', DaemonTaskStatus::Succeeded->value)
            ->whereNull('spec->storage')
            ->latest('id')
            ->first();
    }

    public static function speed(Server $server): ?StorageSpeedRating
    {
        $disk = self::test($server);

        return $disk instanceof ServerTestDisk ? StorageSpeed::rate($disk) : null;
    }
}
