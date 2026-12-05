<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Data;

/**
 * Whether the team has anywhere to deploy (docs/08 §13, U06): Projects, New
 * project and Get started say "This team has no server yet" without one.
 */
final class ServerReadinessData extends Data
{
    public function __construct(
        /** An approved server that isn't revoked (online or not). */
        public bool $hasServer,
        /** Servers that joined and wait for an owner's approval. */
        public int $waitingForApproval,
        /** The viewer may add (and approve) servers for this team. */
        public bool $canAddServer,
    ) {}
}
