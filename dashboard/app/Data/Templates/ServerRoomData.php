<?php

declare(strict_types=1);

namespace App\Data\Templates;

use Spatie\LaravelData\Data;

/**
 * Room for something new on the team's servers (U27): the server with the
 * most free memory, as the template sheet says "Fits on fra-1 (2.1 GB
 * free)", and the biggest server's memory for the gallery's "larger than
 * your biggest server" note.
 */
final class ServerRoomData extends Data
{
    public function __construct(
        /** Display name of the server with the most free memory. */
        public string $server,
        /** Memory free for new workloads there; null without a report. */
        public ?int $freeMb,
        /** Total memory of the biggest server that runs apps; null when unknown. */
        public ?int $largestMb,
        /** What a new replica is expected to need at least (placement, D72). */
        public int $replicaMemoryMb,
    ) {}
}
