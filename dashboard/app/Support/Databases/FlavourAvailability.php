<?php

declare(strict_types=1);

namespace App\Support\Databases;

use App\Enums\DatabaseFlavour;
use App\Enums\ServerRole;
use App\Models\Server;
use App\Support\ServerPlatform;

/**
 * Whether a team's servers can run a database flavour's image (D132): a
 * flavour published for one platform only (PostGIS: amd64) needs a server
 * that runs apps on that platform, or one whose platform isn't known yet.
 * A team without servers is not refused here; placement waits for one.
 */
final class FlavourAvailability
{
    /** Why the team can't run $flavour, or null when it can. */
    public static function reason(DatabaseFlavour $flavour, int $teamId): ?string
    {
        $only = $flavour->onlyPlatform();

        if ($only === null) {
            return null;
        }

        $servers = Server::query()
            ->where('team_id', $teamId)
            ->notRevoked()
            ->withRole(ServerRole::Runtime)
            ->get();

        foreach ($servers as $server) {
            $platform = ServerPlatform::of($server);

            if ($platform === null || $platform === $only) {
                return null;
            }
        }

        if ($servers->count() === 0) {
            return null;
        }

        return "{$flavour->label()} needs an x86 (amd64) server. Your servers that run apps are ARM.";
    }
}
