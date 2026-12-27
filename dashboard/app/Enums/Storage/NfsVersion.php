<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * The NFS version a network storage is mounted with (D170). 4.2 keeps
 * extended attributes, which Buckets need.
 */
enum NfsVersion: string
{
    case V42 = '4.2';
    case V41 = '4.1';
}
