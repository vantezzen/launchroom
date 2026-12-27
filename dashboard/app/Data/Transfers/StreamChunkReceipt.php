<?php

declare(strict_types=1);

namespace App\Data\Transfers;

use App\Enums\Transfers\StreamChunkOutcome;

/** The answer to one chunk of a stream: `next` is the one the source sends next. */
final readonly class StreamChunkReceipt
{
    public function __construct(
        public StreamChunkOutcome $outcome,
        public int $next = 0,
    ) {}
}
