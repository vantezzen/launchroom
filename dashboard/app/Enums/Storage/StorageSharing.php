<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Whether other servers can reach the same filesystem, by its type (Report.storage.found[].sharing, D170).
 */
enum StorageSharing: string
{
    case OneServer = 'one_server';
    case Shared = 'shared';
    case Unknown = 'unknown';
}
