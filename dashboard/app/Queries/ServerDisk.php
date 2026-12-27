<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Protocol\V1\CleanupResult;
use App\Data\Servers\CleanupTaskData;
use App\Data\Servers\DiskCauseData;
use App\Data\Servers\DiskVolumeData;
use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\HostHealthData;
use App\Data\Servers\Host\VolumeUsageData;
use App\Data\Servers\ServerDiskData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\ServerStatus;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Queries\Storage\StoragePages;
use App\Support\Links;

/**
 * Props of the server page's Disk section (G18): the latest reported disk
 * usage and breakdown, volume ids resolved to their services (retired ones
 * through their retirement record), and the last "Free space now" of the
 * past day.
 */
final readonly class ServerDisk
{
    /** Below this share of the used space nothing stands out enough to be named. */
    private const float CAUSE_SHARE = 0.2;

    public function __construct(
        private DiskForecasts $forecasts,
        private StoragePages $storages,
    ) {}

    public function for(Server $server, bool $canUpdate): ServerDiskData
    {
        $data = $this->builtIn($server, $canUpdate);
        $data->storages = $this->storages->onServer($server);

        return $data;
    }

    /** The same without the other storages of the server. */
    public function builtIn(Server $server, bool $canUpdate): ServerDiskData
    {
        $health = $server->host_status->health ?? new HostHealthData;
        $fs = $health->dockerDisk ?? $health->dataDisk;
        $breakdown = $health->disk;
        $task = DaemonTask::query()
            ->where('server_id', $server->id)
            ->where('type', DaemonTaskType::Cleanup->value)
            ->where('created_at', '>', now()->subDay())
            ->latest('id')
            ->first();
        $result = $task?->result?->cleanup;
        $unavailable = match (true) {
            ! $canUpdate => null,
            $server->status !== ServerStatus::Online => "Cleans up once {$server->name} is back online.",
            ! $server->supportsDaemonFeature(DaemonFeature::CleanupTask) => 'Update launchroom on this server to clean up on request.',
            default => null,
        };

        return new ServerDiskData(
            totalMb: $fs?->totalMb,
            freeMb: $fs?->freeMb,
            inodesFreePercent: $fs?->inodesFreePercent(),
            imagesMb: $health->docker?->imagesMb,
            imagesReclaimableMb: $health->docker?->imagesReclaimableMb,
            buildCacheMb: $health->buildCacheMb,
            walBacklogMb: $breakdown?->walBacklogMb,
            registryMb: $breakdown?->registryMb,
            volumes: $breakdown instanceof DiskBreakdownData ? $this->volumes($server, $this->onOwnDisk($server, $breakdown->volumes)) : [],
            measuredAt: $breakdown?->measuredAt,
            lastCleanup: $health->cleanup,
            cleanupTask: $task instanceof DaemonTask ? new CleanupTaskData(
                status: $task->status,
                requestedAt: $task->created_at,
                finishedAt: $task->finished_at,
                removedImages: $result instanceof CleanupResult ? $result->removedImages : null,
                removedContainers: $result instanceof CleanupResult ? $result->removedContainers : null,
                reclaimedMb: $result instanceof CleanupResult ? $result->reclaimedMb : null,
                error: $task->error !== null ? mb_substr($task->error, 0, 300) : null,
            ) : null,
            canFreeSpace: $canUpdate && $unavailable === null,
            freeSpaceUnavailable: $unavailable,
            cause: $this->cause($server),
            forecast: $this->forecasts->for([$server->id])[$server->id] ?? null,
        );
    }

    /**
     * What takes the most space, for every place that says a disk is nearly
     * full; null when nothing was measured or nothing stands out.
     */
    public function cause(Server $server): ?DiskCauseData
    {
        $health = $server->host_status->health ?? new HostHealthData;
        $fs = $health->dockerDisk ?? $health->dataDisk;

        if ($fs === null || $fs->totalMb <= $fs->freeMb) {
            return null;
        }

        $disk = Links::builtInDisk($server);
        $own = [
            new DiskCauseData('Images', null, $health->docker->imagesMb ?? 0, $disk, false),
            new DiskCauseData('The build cache', null, $health->buildCacheMb ?? 0, $disk, false),
            new DiskCauseData('Backup data waiting to be sent', null, $health->disk->walBacklogMb ?? 0, $disk, false),
        ];
        usort($own, static fn (DiskCauseData $a, DiskCauseData $b): int => $b->sizeMb <=> $a->sizeMb);
        $volumes = $this->onOwnDisk($server, $health->disk->volumes ?? []);
        usort($volumes, static fn (VolumeUsageData $a, VolumeUsageData $b): int => $b->sizeMb <=> $a->sizeMb);
        $top = $own[0];

        if ($volumes !== [] && $volumes[0]->sizeMb > $top->sizeMb) {
            $volume = $this->volumes($server, [$volumes[0]])[0];
            $top = new DiskCauseData($volume->label, $volume->retired ? 'no longer used' : $volume->detail, $volume->sizeMb, $volume->href ?? $disk, $volume->href !== null && ! $volume->retired);
        }

        return $top->sizeMb >= ($fs->totalMb - $fs->freeMb) * self::CAUSE_SHARE ? $top : null;
    }

    /**
     * Without what is on an extra disk or a network share (D170): those have
     * their own page, their own free space and their own warnings.
     *
     * @param  list<VolumeUsageData>  $volumes
     * @return list<VolumeUsageData>
     */
    private function onOwnDisk(Server $server, array $volumes): array
    {
        if ($volumes === []) {
            return [];
        }

        $ids = array_map(static fn (VolumeUsageData $usage): string => $usage->id, $volumes);
        $elsewhere = [];

        foreach (Volume::query()->onServer($server->id)->whereNotNull('storage_id')->whereIn('public_id', $ids)->get() as $volume) {
            $elsewhere[$volume->dockerName()] = true;
        }

        foreach (VolumeRetirement::query()->where('server_id', $server->id)->whereNotNull('storage_id')->whereIn('volume_public_id', $ids)->pending()->get() as $retirement) {
            $elsewhere[$retirement->docker_name] = true;
        }

        foreach (VolumeCopy::query()->where('server_id', $server->id)->whereNotNull('storage_id')->pending()->get() as $copy) {
            $elsewhere[$copy->docker_name] = true;
        }

        return $elsewhere === [] ? $volumes : array_values(array_filter($volumes, static fn (VolumeUsageData $usage): bool => ! isset($elsewhere[$usage->name ?? Volume::dockerNameOf($usage->id)])));
    }

    /**
     * @param  list<VolumeUsageData>  $volumes
     * @return list<DiskVolumeData>
     */
    private function volumes(Server $server, array $volumes): array
    {
        $ids = array_map(static fn (VolumeUsageData $volume): string => $volume->id, $volumes);
        $live = Volume::query()
            ->whereIn('public_id', $ids)
            ->where('team_id', $server->team_id)
            ->with(['serviceInstance.service', 'serviceInstance.environment.project'])
            ->get()
            ->keyBy('public_id');
        $retired = VolumeRetirement::query()
            ->where('server_id', $server->id)
            ->whereIn('volume_public_id', $ids)
            ->get()
            ->keyBy('volume_public_id');
        $copies = VolumeCopy::query()->where('server_id', $server->id)->pending()->get()->keyBy('docker_name');
        $storage = Links::server($server, 'settings', [], 'storage');
        $disk = Links::builtInDisk($server);
        $out = [];

        foreach ($volumes as $usage) {
            $volume = $live->get($usage->id);
            $retirement = $retired->get($usage->id);
            $copy = $copies->get($usage->name ?? Volume::dockerNameOf($usage->id));

            if ($copy instanceof VolumeCopy) {
                $out[] = new DiskVolumeData($copy->public_id, $copy->label, 'Old copy', null, $usage->sizeMb, true, $disk);
            } elseif ($volume instanceof Volume) {
                $instance = $volume->serviceInstance;
                $out[] = new DiskVolumeData($usage->id, $instance->service->name, $instance->environment->project->name.' / '.$instance->environment->name, $volume->mount_path, $usage->sizeMb, $usage->retired, $usage->retired ? $storage : Links::service($instance));
            } elseif ($retirement instanceof VolumeRetirement) {
                $out[] = new DiskVolumeData($usage->id, $retirement->label, null, $retirement->mount_path, $usage->sizeMb, true, $storage);
            } else {
                $out[] = new DiskVolumeData($usage->id, $usage->id, null, null, $usage->sizeMb, $usage->retired);
            }
        }

        return $out;
    }
}
