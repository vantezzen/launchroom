<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What a volume holds, for choosing its storage (D170).
 */
enum StorageItemKind: string
{
    case Database = 'database';
    case Bucket = 'bucket';
    case Files = 'files';
}
