<?php

declare(strict_types=1);

namespace App\Support\Storage;

/**
 * What a filesystem type says about a storage (D170).
 */
final class StorageNetwork
{
    /**
     * Adapters that show a remote folder or object store as a disk. They
     * don't keep a database's promises about saved writes and locks, so
     * databases are refused on them.
     */
    private const array ADAPTERS = ['fuse.sshfs', 'fuse.s3fs', 'fuse.rclone', 'fuse.goofys', 'fuse.gcsfuse', 'fuse.blobfuse', 'fuse.blobfuse2', 'fuse.davfs2', 'fuse.curlftpfs', 'fuse.mount-s3'];

    public static function unsuitableForDatabases(string $filesystem): bool
    {
        return in_array($filesystem, self::ADAPTERS, true);
    }
}
