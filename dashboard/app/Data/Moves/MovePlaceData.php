<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Data;

/**
 * One entry of `server_move_items.places` (D170): where a volume goes on
 * the target, and from the cutover on where it was, for a rollback.
 */
final class MovePlaceData extends Data
{
    public function __construct(
        /** Public id. */
        public string $volume,
        /** `own`, or a storage's public id. */
        public string $to,
        /** What is expected to arrive. */
        public ?int $bytes = null,
        public ?int $fromStorage = null,
        public ?string $fromName = null,
    ) {}
}
