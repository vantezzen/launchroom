<?php

declare(strict_types=1);

namespace App\Enums\Servers;

/**
 * The platform whose proxy held 80/443 when launchroom was installed beside
 * it (D141): which steps the server page shows to stop and start it.
 */
enum SideBySidePlatform: string
{
    case Dokploy = 'dokploy';
    case Coolify = 'coolify';
    case CapRover = 'caprover';
    case Easypanel = 'easypanel';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Dokploy => 'Dokploy',
            self::Coolify => 'Coolify',
            self::CapRover => 'CapRover',
            self::Easypanel => 'Easypanel',
            self::Other => 'Another program',
        };
    }
}
