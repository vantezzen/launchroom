<?php

declare(strict_types=1);

namespace App\Services\Moves;

/** Where the streams of a move's service are ({@see MoveStreams::advance()}). */
final readonly class StreamStep
{
    public function __construct(
        /** Everything is on the new server and was compared. */
        public bool $done = false,
        public bool $changed = false,
        /** Why the service has to go back. */
        public ?string $failure = null,
    ) {}
}
