<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Why a found disk or mount can't become a storage (Report.storage.found[].blocked, D170).
 */
enum StorageBlock: string
{
    case System = 'system';
    /** Partitions, RAID, LVM or swap. */
    case InUse = 'in_use';
    case Filesystem = 'filesystem';
    case MountPath = 'mount_path';
    case ReadOnly = 'read_only';
    /** A cloud's temporary disk. */
    case Temporary = 'temporary';
    case Unreadable = 'unreadable';
    /** Another disk of the server is a copy of it. */
    case Duplicate = 'duplicate';
}
