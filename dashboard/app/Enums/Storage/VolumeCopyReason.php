<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Why an old copy exists (D170).
 */
enum VolumeCopyReason: string
{
    case Moved = 'moved';
    /** The service went back to its old copy: this is the newer data it left. */
    case MovedBack = 'moved_back';
    case Restored = 'restored';
    /** The target of a move that didn't finish; deleted right away and never listed. */
    case Unfinished = 'unfinished';
}
