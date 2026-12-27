<?php

declare(strict_types=1);

namespace App\Support\Protocol;

/**
 * What a storage may be (D170), as launchroomd's own checks
 * (daemon/internal/state/storage.go HostMountPath and diskFilesystems).
 */
final class StorageMounts
{
    /** Filesystems Docker mounts by UUID. */
    public const array DISK_FILESYSTEMS = ['ext4', 'xfs', 'btrfs'];

    /** Whether a server's mount point may hold a storage. */
    public static function allowed(string $path): bool
    {
        if (strlen($path) > Limits::STORAGE_MOUNT_PATH_BYTES || preg_match(Grammar::CONTAINER_PATH, $path) !== 1 || str_contains($path, ',')) {
            return false;
        }

        if (array_intersect(explode('/', $path), ['.', '..']) !== []) {
            return false;
        }

        return array_all(Grammar::FORBIDDEN_STORAGE_MOUNTS, static fn (string $forbidden): bool => $path !== $forbidden && ! str_starts_with($path, $forbidden.'/'));
    }
}
