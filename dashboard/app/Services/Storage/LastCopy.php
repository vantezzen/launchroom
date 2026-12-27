<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StorageState;
use App\Models\Storage\Storage;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Support\Storage\StorageWords;

/** Whether an old copy may be all that is left of a service's data (D170). */
final class LastCopy
{
    /**
     * Why the place the service uses now can't be read, or null when it can.
     * Its server's built-in disk always can.
     */
    public static function unreadable(VolumeCopy $copy): ?string
    {
        $copy->loadMissing(['volume.storage.servers', 'volume.server', 'server']);
        $volume = $copy->volume;
        $storage = $volume?->storage;

        if (! $volume instanceof Volume || ! $storage instanceof Storage) {
            return null;
        }

        $seen = $storage->seenBy($volume->server_id ?? $copy->server_id);

        if ($seen?->isReady() === true) {
            return null;
        }

        $server = $volume->server->name ?? $copy->server->name;

        return StorageWords::state($seen->state ?? StorageState::Missing, $storage->name, $server, $storage->isNetwork());
    }
}
