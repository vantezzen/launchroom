<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/** Whether a server uses a volume on a shared storage alone (protocol ClaimMode, D170). */
enum ClaimMode: string
{
    case Exclusive = 'exclusive';
    case Shared = 'shared';
}
