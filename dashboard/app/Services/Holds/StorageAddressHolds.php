<?php

declare(strict_types=1);

namespace App\Services\Holds;

use App\Data\Holds\Hold;
use App\Enums\HoldKind;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageKind;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use App\Services\Volumes\MountedVolumes;

/**
 * Services held while the network storage with their data gets another
 * address (D170): one share can't be mounted with two addresses at a time.
 */
final class StorageAddressHolds implements HoldSource
{
    public static function active(): array
    {
        $changes = StorageAddressChange::query()->where('status', StorageAddressChangeStatus::Stopping->value)->with('storage')->orderBy('id')->get();

        return array_values($changes
            ->map(static fn (StorageAddressChange $change): Hold => new Hold(HoldKind::StorageAddress, self::heldBy($change->storage_id), "{$change->storage->name} is getting another address", 'the change'))
            ->all());
    }

    /**
     * Services whose data launchroom mounts from the storage, and those that
     * mount their volumes (D73).
     *
     * @return list<int>
     */
    public static function heldBy(int $storageId): array
    {
        $volumes = Volume::query()
            ->where('storage_id', $storageId)
            ->whereIn('server_id', StorageServer::query()->select('server_id')->where('storage_id', $storageId)->where('kind', StorageKind::Nfs->value))
            ->get(['id', 'service_instance_id']);
        $ids = array_values(array_unique([
            ...$volumes->map(static fn (Volume $volume): int => $volume->service_instance_id)->all(),
            ...MountedVolumes::borrowersOf(array_values($volumes->map(static fn (Volume $volume): int => $volume->id)->all())),
        ]));
        sort($ids);

        return $ids;
    }
}
