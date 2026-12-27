<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Why a server has no Storage (Report.storage.unavailable, D170).
 */
enum StorageUnavailable: string
{
    /** Docker is older than 26. */
    case DockerVersion = 'docker_version';
    /** The server's compose file is from before D170. */
    case MountTable = 'mount_table';
    /** Rootless Docker, or not a Linux host. */
    case UnsupportedHost = 'unsupported_host';
}
