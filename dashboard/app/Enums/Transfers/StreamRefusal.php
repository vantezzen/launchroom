<?php

declare(strict_types=1);

namespace App\Enums\Transfers;

/** Why a copy from one server to another didn't run or was stopped (protocol StreamRefusal, D170). The source is unchanged each time. */
enum StreamRefusal: string
{
    case SourceInUse = 'source_in_use';
    case NoSpace = 'no_space';
    /** Damaged on the way, or a repeated export read something else than before: the stream starts over. */
    case StreamDiffers = 'stream_differs';
    /** A file read back from the target's disk isn't what arrived. */
    case TargetDiffers = 'target_differs';
}
