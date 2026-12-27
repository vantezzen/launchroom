<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\FoundStorage;
use App\Data\Protocol\V1\StorageMarker;
use App\Enums\Storage\StorageKind;
use App\Models\Storage\Storage;

/**
 * Whether a disk a server found is a certain storage. launchroom's marker
 * says it, but only ext4 can be read without mounting the disk: xfs and
 * btrfs are known by their filesystem's id. The marker is checked on the
 * server in any case, before anything uses the disk (docs/03 §14.2).
 */
final class DiskIdentity
{
    public static function is(Storage $storage, FoundStorage $found): bool
    {
        if ($found->marker instanceof StorageMarker) {
            return $found->marker->storage === $storage->public_id && $found->marker->installation === DeclaredStorages::installation();
        }

        return $storage->kind === StorageKind::Disk && $found->kind === StorageKind::Disk && $found->uuid !== null && $storage->uuid === $found->uuid;
    }
}
