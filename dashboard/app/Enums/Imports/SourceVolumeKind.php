<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * A mount at the source: a named volume, a host path (never mounted by
 * launchroom, R4: it becomes an empty volume) or a file whose content the
 * source keeps (it becomes a config file, D65).
 */
enum SourceVolumeKind: string
{
    case Volume = 'volume';
    case Bind = 'bind';
    case File = 'file';
}
