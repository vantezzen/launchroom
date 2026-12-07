<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A database another platform runs on the same server as a launchroom
 * server (D142): which server, and the container (or swarm service) name
 * and port launchroomd looks for there. Never an address.
 */
final class SameHostTarget extends Data
{
    public function __construct(
        /** The launchroom server's public id (`srv_…`). */
        public string $server,
        public string $name,
        public int $port,
    ) {}
}
