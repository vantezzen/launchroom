<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Servers\DeviceData;
use App\Data\Storage\ServiceDataPlaceData;
use App\Data\Storage\ServiceStoragePlanData;
use App\Data\Storage\StoragePlaceData;
use App\Enums\Permission;
use App\Enums\Storage\StorageType;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Models\Volume;
use App\Queries\Backups\LiveVolumeSizes;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StorageMovePlan;
use App\Services\Storage\StorageMoveTime;
use App\Services\Storage\StoragePlanner;
use App\Services\Volumes\MountedVolumes;

/** What the "Move to another storage" dialog shows (D170). Callers authorize. */
final readonly class ServiceStoragePlan
{
    public function __construct(
        private StorageMovePlan $plan,
        private StoragePlanner $planner,
        private StorageMoveTime $time,
    ) {}

    /**
     * @param  list<string>|null  $only  the volumes to move; null is all of them
     */
    public function for(ServiceInstance $instance, User $user, ?array $only = null): ServiceStoragePlanData
    {
        $instance->loadMissing(['service', 'environment.project', 'volumes.storage']);
        $server = $this->plan->server($instance);
        $all = array_values($instance->volumes->filter(static fn (Volume $volume): bool => $volume->isPlaced())->all());
        $volumes = array_values(array_filter($all, static fn (Volume $volume): bool => $only === null || in_array($volume->public_id, $only, true)));
        $sizes = LiveVolumeSizes::of($all);
        $bytes = array_sum(array_map(static fn (Volume $volume): int => $sizes[$volume->public_id] ?? $volume->size_bytes ?? 0, $volumes));
        $copy = $server instanceof Server ? $this->time->copySeconds($server, $bytes) : null;

        return new ServiceStoragePlanData(
            instanceId: $instance->public_id,
            service: $instance->service->name,
            kind: $instance->service->kind,
            server: $server?->name,
            device: $server instanceof Server ? DeviceData::fromServer($server) : null,
            data: array_map(static fn (Volume $volume): ServiceDataPlaceData => new ServiceDataPlaceData(
                $volume->public_id,
                $volume->mount_path,
                $sizes[$volume->public_id] ?? $volume->size_bytes,
                $volume->storage->public_id ?? StoragePlaceData::OWN,
                $volume->storage->name ?? "{$server?->name}’s built-in disk",
                self::type($volume->storage),
            ), $all),
            targets: $server instanceof Server && $volumes !== [] ? $this->planner->targets($this->plan->request($instance, $server, $volumes)) : [],
            blocked: $this->plan->busy($instance)?->message,
            copySeconds: $copy,
            downtimeSeconds: StorageMoveTime::expected($copy),
            longestDowntimeSeconds: StorageMoveTime::longest($instance->service->kind, $copy),
            asksAfterSeconds: StorageMoveTime::asksAfter(StorageMoveTime::expected($copy)),
            heldServices: $this->held($instance, $volumes),
            canAddStorage: $server instanceof Server && DeclaredStorages::supported($server) && $user->hasTeamPermission($server->team_id, Permission::ManageServers),
        );
    }

    public static function type(?Storage $storage): StorageType
    {
        return match (true) {
            ! $storage instanceof Storage => StorageType::Own,
            $storage->isNetwork() => StorageType::Network,
            default => StorageType::Disk,
        };
    }

    /**
     * @param  list<Volume>  $volumes
     * @return list<string>
     */
    private function held(ServiceInstance $instance, array $volumes): array
    {
        $ids = MountedVolumes::borrowersOf(array_map(static fn (Volume $volume): int => $volume->id, $volumes));

        return array_values(ServiceInstance::query()->whereKey($ids)->whereKeyNot($instance->id)->with('service')->orderBy('id')->get()
            ->map(static fn (ServiceInstance $held): string => $held->service->name)->all());
    }
}
