<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\FoundStorage;
use App\Enums\Storage\FoundDiskAction;
use App\Models\Moves\ServerMove;
use App\Models\Storage\Storage;

/**
 * One found disk of a server with what can be done with it: an action, or
 * the reason why not ({@see FoundDisks}).
 */
final readonly class FoundDisk
{
    public function __construct(
        public FoundStorage $found,
        public ?FoundDiskAction $action,
        public ?string $reason = null,
        /** The storage it already is (join, conflict, detached). */
        public ?Storage $storage = null,
        /** The server can't tell whether the provider empties this disk. */
        public bool $askTemporary = false,
        /** The move that brings it here, or takes it elsewhere. */
        public ?ServerMove $move = null,
        /** Nobody but a person can say that the other server is off. */
        public bool $asksOff = false,
    ) {}
}
