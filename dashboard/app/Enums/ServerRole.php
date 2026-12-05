<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a server is used for (docs/02, docs/03 §1). A server has a set of roles.
 */
enum ServerRole: string
{
    /** Runs Caddy and receives public traffic. */
    case Edge = 'edge';

    /** Runs app and database workloads. */
    case Runtime = 'runtime';

    /** Runs BuildKit and leases build tasks. */
    case Build = 'build';

    /** Hosts the registry (Zot). */
    case Registry = 'registry';

    /** The role card words (design-system §3.3): never "edge" or "runtime" in copy. */
    public function label(): string
    {
        return match ($this) {
            self::Runtime => 'Run apps',
            self::Edge => 'Serve traffic',
            self::Build => 'Build',
            self::Registry => 'Store images',
        };
    }
}
