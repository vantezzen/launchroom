<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What a server sees of a storage (Report.storage.storages[].state, D170). Services only start on `ready`.
 */
enum StorageState: string
{
    case Ready = 'ready';
    /** The disk or mount isn't there. */
    case Missing = 'missing';
    /** Something else is there: another filesystem or marker. */
    case Mismatch = 'mismatch';
    case ReadOnly = 'read_only';
    case Error = 'error';
}
