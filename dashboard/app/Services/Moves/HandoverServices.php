<?php

declare(strict_types=1);

namespace App\Services\Moves;

use App\Enums\Moves\ServerMoveScope;
use App\Models\Moves\ServerMove;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Volume;
use App\Services\Volumes\MountedVolumes;
use Illuminate\Database\Eloquent\Builder;

/**
 * What changes its server together when data stays in place (D170, docs/14
 * §13.8): the services with data on a disk, or one service, and every service
 * that mounts the same volumes.
 */
final class HandoverServices
{
    /**
     * Owners of the data first, then the services that only mount it.
     *
     * @return list<ServiceInstance>
     */
    public static function onDisk(Storage $storage, int $serverId): array
    {
        return self::with(array_values(Volume::query()->where('storage_id', $storage->id)->where('server_id', $serverId)->orderBy('id')->get()->all()));
    }

    /**
     * @return list<ServiceInstance>
     */
    public static function together(ServiceInstance $instance, int $serverId): array
    {
        return self::with(array_values($instance->volumes()->where('server_id', $serverId)->orderBy('id')->get()->all()));
    }

    /**
     * The volumes $move takes along that its source still has in the records.
     *
     * @return list<Volume>
     */
    public static function volumes(ServerMove $move): array
    {
        return array_values(Volume::query()
            ->where('team_id', $move->team_id)
            ->where('server_id', $move->source_server_id)
            ->when(
                $move->scope === ServerMoveScope::Storage,
                static fn (Builder $query) => $query->where('storage_id', $move->storage_id),
                static fn (Builder $query) => $query->whereNotNull('storage_id')->whereIn('service_instance_id', $move->items()->select('service_instance_id')),
            )
            ->with('storage')
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * Data $serverId gave up for another server and must no longer declare
     * or delete, although the records still name it.
     *
     * @return array{storages: list<string>, volumes: list<string>} public ids
     */
    public static function withheld(int $serverId): array
    {
        $storages = [];
        $volumes = [];

        foreach (ServerMove::query()->releasing($serverId)->with('storage')->orderBy('id')->get() as $move) {
            if ($move->scope === ServerMoveScope::Storage && $move->storage instanceof Storage) {
                $storages[] = $move->storage->public_id;
            }

            foreach (self::volumes($move) as $volume) {
                $volumes[] = $volume->public_id;
            }
        }

        return ['storages' => $storages, 'volumes' => $volumes];
    }

    /**
     * @param  list<Volume>  $volumes
     * @return list<ServiceInstance>
     */
    private static function with(array $volumes): array
    {
        $owners = array_values(array_unique(array_map(static fn (Volume $volume): int => $volume->service_instance_id, $volumes)));
        $ids = array_values(array_unique([...$owners, ...MountedVolumes::borrowersOf(array_map(static fn (Volume $volume): int => $volume->id, $volumes))]));
        $instances = ServiceInstance::query()->whereKey($ids)->whereNull('removed_at')->with(['service', 'activeDeployment', 'volumes.storage', 'environment.project'])->get()->keyBy('id');

        return array_values(array_filter(array_map(static fn (int $id): ?ServiceInstance => $instances->get($id), $ids)));
    }
}
