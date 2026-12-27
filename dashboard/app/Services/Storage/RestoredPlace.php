<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\Backups\RestoreRun;
use App\Models\Volume;

/** The volume a restore replaces, and the way back when it fails after the switch to another storage (D170). */
final class RestoredPlace
{
    /** The restore failed: the data from before is current again, what was restored is deleted. */
    public static function undo(RestoreRun $run): void
    {
        $volume = self::volume($run);

        if ($run->switched_at === null || $run->from_name === null || ! $volume instanceof Volume || $volume->server_id === null || $volume->dockerName() === $run->from_name) {
            return;
        }

        [$name, $storage, $server] = [$volume->dockerName(), $volume->storage_id, $volume->server_id];
        VolumePlaces::back($volume, $server, $run->from_storage_id, $run->from_name);
        VolumePlaces::discard($volume, $server, $name, $storage);
    }

    /** The volume the run replaces: a dump's is the database's own. */
    public static function volume(RestoreRun $run): ?Volume
    {
        return Volume::query()
            ->when($run->volume_id !== null, static fn ($query) => $query->whereKey($run->volume_id))
            ->where('service_instance_id', $run->target_service_instance_id)
            ->whereNull('removed_at')
            ->whereNull('pending_at')
            ->with(['server', 'storage.servers'])
            ->orderBy('id')
            ->first();
    }
}
