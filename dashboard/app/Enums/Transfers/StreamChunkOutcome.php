<?php

declare(strict_types=1);

namespace App\Enums\Transfers;

/** What happened to a chunk the source of a stream sent (D170). */
enum StreamChunkOutcome: string
{
    /** Stored, or stored before with the same content. */
    case Stored = 'stored';
    /** Not the chunk that comes next. */
    case NotNext = 'not_next';
    /** Not what was stored for it before, or not a chunk. */
    case Refused = 'refused';
    /** The other server has to catch up first. */
    case Full = 'full';
    /** The stream takes nothing more from this server. */
    case Ended = 'ended';
}
