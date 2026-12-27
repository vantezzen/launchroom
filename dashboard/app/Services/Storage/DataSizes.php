<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\DataSize;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Storage\StorageSizeSource;
use App\Models\Backups\BackupRun;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Queries\Backups\LiveVolumeSizes;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * The size of data that is about to be written somewhere (D170, contract
 * §10), the first that exists: as measured on its server, as it was when it
 * was backed up, else an estimate from the backup's own size.
 */
final readonly class DataSizes
{
    /**
     * @param  list<Volume>  $volumes  of $instance
     * @return array<string, DataSize> by the volume's public id
     */
    public static function live(ServiceInstance $instance, array $volumes): array
    {
        $measured = LiveVolumeSizes::of($volumes);
        $out = [];

        foreach ($volumes as $volume) {
            $bytes = $measured[$volume->public_id] ?? $volume->size_bytes;
            $out[$volume->public_id] = $bytes === null
                ? self::latestBackup($instance, $volume)
                : new DataSize($bytes, StorageSizeSource::Live);
        }

        return $out;
    }

    /** What restoring $volume's newest backup writes. */
    public static function latestBackup(ServiceInstance $instance, Volume $volume): DataSize
    {
        $run = BackupRun::query()
            ->where('service_instance_id', $instance->id)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->where(static fn (Builder $query) => $query->where('volume_id', $volume->id)->orWhereNull('volume_id'))
            ->latest('finished_at')
            ->orderByDesc('id')
            ->first();

        return $run instanceof BackupRun ? self::backup($run) : new DataSize;
    }

    public static function backup(BackupRun $run): DataSize
    {
        return $run->live_bytes === null
            ? self::snapshot($run->subject, $run->size_bytes)
            : new DataSize($run->live_bytes, StorageSizeSource::AtBackup);
    }

    /** From a snapshot's own size: files are as big as that, a dump leaves out indexes and dead rows. */
    public static function snapshot(BackupSubject $subject, ?int $bytes): DataSize
    {
        return match (true) {
            $bytes === null || $bytes <= 0 => new DataSize,
            $subject === BackupSubject::Database => new DataSize($bytes * StoragePlanner::DUMP_FACTOR, StorageSizeSource::Snapshot, $bytes),
            default => new DataSize($bytes, StorageSizeSource::Snapshot, $bytes),
        };
    }
}
