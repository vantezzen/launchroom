<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Data;

/**
 * `server_moves.options`: what the owner chose when starting the move.
 */
final class ServerMoveOptionsData extends Data
{
    /**
     * @param  list<string>  $bring
     */
    public function __construct(
        public bool $backupFirst = false,
        /** Images that don't name their processors move anyway. */
        public bool $acceptImages = false,
        /** Disks that are attached to the target instead of copied, by public id (D170). */
        public array $bring = [],
    ) {}
}
