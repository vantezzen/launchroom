<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Why data can't go to a storage (D170, contract §10).
 */
enum StoragePlanRefusal: string
{
    case NoSpace = 'no_space';
    case StorageMissing = 'storage_missing';
    case WrongServer = 'wrong_server';
    /** Two servers report a storage only one may use. */
    case Conflict = 'conflict';
    case UnsupportedServer = 'unsupported_server';
    case SameStorage = 'same_storage';
    case Unsuitable = 'unsuitable';
    case SizeUnknown = 'size_unknown';
}
