<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * One pass of moving a volume to another storage (D170).
 */
enum VolumeCopyPass: string
{
    /** While the service runs; the copy isn't usable yet. */
    case Live = 'live';
    /** After the service stopped; only a verified final pass may be switched to. */
    case Final = 'final';
}
