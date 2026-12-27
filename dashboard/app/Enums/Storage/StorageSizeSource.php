<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * How the size of data in a storage plan is known (D170, contract §10).
 */
enum StorageSizeSource: string
{
    /** Measured on the server. */
    case Live = 'live';
    /** Its size when the backup ran (`backup_runs.live_bytes`). */
    case AtBackup = 'at_backup';
    /** From the backup's own size: an estimate. */
    case Snapshot = 'snapshot';
    /** Nothing is stored yet (a new service). */
    case Empty = 'empty';
    case Unknown = 'unknown';
}
