<?php

declare(strict_types=1);

namespace App\Services\Holds;

use App\Data\Holds\Hold;
use App\Enums\HoldKind;
use App\Enums\Storage\StorageMoveStatus;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Volume;
use App\Services\Volumes\MountedVolumes;

/**
 * Services held while their data's last changes are copied to another
 * storage (D170, docs/14 §19): the service itself and those that mount its
 * volumes (D73). Apps that use a database keep running and see it stop.
 */
final class StorageMoveHolds implements HoldSource
{
    public static function active(): array
    {
        $moves = StorageMove::query()
            ->whereIn('status', array_values(array_filter(StorageMoveStatus::cases(), static fn (StorageMoveStatus $status): bool => $status->holds())))
            ->with('serviceInstance.service')
            ->orderBy('id')
            ->get();

        return array_values($moves
            ->map(static fn (StorageMove $move): Hold => new Hold(HoldKind::StorageMove, self::heldBy($move), "the data of {$move->serviceInstance->service->name} is moving to another storage", 'the move'))
            ->all());
    }

    /**
     * @return list<int>
     */
    public static function heldBy(StorageMove $move): array
    {
        $volumes = StorageMoveVolume::query()->where('storage_move_id', $move->id)->pluck('volume_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->values()->all();
        $ids = array_values(array_unique([$move->service_instance_id, ...MountedVolumes::borrowersOf($volumes)]));
        sort($ids);

        return $ids;
    }

    /**
     * Volumes of a service that is moving on $serverId: they stay declared
     * while it is held, because the copy only reads a declared one.
     *
     * @return list<Volume>
     */
    public static function declaredVolumes(int $serverId): array
    {
        $moves = StorageMove::query()->where('server_id', $serverId)->whereIn('status', StorageMoveStatus::open())->pluck('id');

        if ($moves->isEmpty()) {
            return [];
        }

        return array_values(Volume::query()
            ->whereIn('id', StorageMoveVolume::query()->whereIn('storage_move_id', $moves)->select('volume_id'))
            ->where('server_id', $serverId)
            ->with('storage')
            ->orderBy('id')
            ->get()
            ->all());
    }
}
