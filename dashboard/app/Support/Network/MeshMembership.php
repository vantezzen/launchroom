<?php

declare(strict_types=1);

namespace App\Support\Network;

use App\Enums\Mesh\MeshClientState;
use App\Enums\ServerStatus;
use App\Models\Server;
use Carbon\CarbonImmutable;

/**
 * Whether a server is in the private network right now, by its own recent
 * reports (docs/05 §2). The stored address (`mesh_ip`) alone doesn't say so:
 * it stays while a server is logged out.
 */
final class MeshMembership
{
    /** Reports arrive every few seconds; anything older says nothing about now. */
    public const int FRESH_SECONDS = 120;

    /** launchroomd asks its client about every half minute. */
    public const int CHECKED_SECONDS = 600;

    /** How long a server reports "needs login" before it gets a new key, and the gaps before the next ones. */
    public const array GAPS_SECONDS = [120, 600, 3600];

    /** How long the last key may take before the page asks for help. */
    private const int LAST_WAIT_SECONDS = 600;

    public static function connected(Server $server): bool
    {
        return $server->mesh_ip !== null && self::reports($server, MeshClientState::Connected);
    }

    /** It was in the private network, and its latest report asks for a login. */
    public static function needsLogin(Server $server): bool
    {
        return $server->mesh_login_lost_at !== null && self::reports($server, MeshClientState::NeedsLogin);
    }

    /** Whether the next key is due without anyone asking for it. */
    public static function due(Server $server): bool
    {
        $gap = self::GAPS_SECONDS[$server->mesh_rejoin_tries] ?? null;
        $since = $server->mesh_rejoin_tries === 0 ? $server->mesh_login_lost_at : $server->mesh_rejoin_at;

        return $gap !== null && $since !== null && $since->lte(now()->subSeconds($gap))
            && ($server->mesh_rejoin_tries === 0 ? self::needsLogin($server) : self::mayAsk($server));
    }

    /** Whether someone may ask for a new key now: also when the last one was refused. */
    public static function mayAsk(Server $server): bool
    {
        return self::needsLogin($server) || ($server->mesh_login_lost_at !== null && self::reports($server, MeshClientState::Error));
    }

    /** The last key had its time and no further one comes by itself: someone has to look. */
    public static function needsHelp(Server $server): bool
    {
        return self::mayAsk($server)
            && $server->mesh_rejoin_tries >= count(self::GAPS_SECONDS)
            && $server->mesh_rejoin_at?->gt(now()->subSeconds(self::LAST_WAIT_SECONDS)) !== true;
    }

    private static function reports(Server $server, MeshClientState $state): bool
    {
        $status = $server->mesh_status;

        return $server->status === ServerStatus::Online
            && $status?->state === $state
            && $server->mesh_status_at?->gte(now()->subSeconds(self::FRESH_SECONDS)) === true
            && ($status->checkedAt === null || CarbonImmutable::parse($status->checkedAt)->gte(now()->subSeconds(self::CHECKED_SECONDS)));
    }
}
