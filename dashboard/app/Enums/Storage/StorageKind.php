<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * How Docker reaches a storage (NodeState.storages[].kind, D170).
 */
enum StorageKind: string
{
    /** A local filesystem, mounted by its UUID. */
    case Disk = 'disk';
    /** A filesystem the server mounted itself: a network share, or a disk whose UUID can't be read. */
    case Mount = 'mount';
    /** A network share Docker mounts for launchroom (feature networkStorage). */
    case Nfs = 'nfs';
}
