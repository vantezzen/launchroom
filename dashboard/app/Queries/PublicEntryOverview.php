<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\DeviceData;
use App\Data\Servers\PublicEntryData;
use App\Data\Servers\PublicEntryServerData;
use App\Enums\ServerRole;
use App\Enums\Servers\PublicEntryStatus;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Support\Network\ServerAddress;
use App\Support\Servers\HostRoleLimits;
use App\Support\Servers\RoleHints;
use Illuminate\Support\Facades\Gate;

/**
 * Can a team's traffic reach it (D151, docs/05 §4.4)? "Needed" when every
 * edge of the team sits behind NAT and failed the dashboard's check from
 * outside: the domains point at addresses the internet can't reach. The
 * fix is a public server in front (Add server → Public server in front),
 * or turning on Serve traffic on a server of the team that has a public
 * address. Also reports a public entry being set up, and the control-plane
 * server that keeps its edge role for the dashboard after a move.
 */
final class PublicEntryOverview
{
    /** A moved entry is still mentioned on the pages this long. */
    private const int MOVED_DAYS = 7;

    public function forTeam(Team $team, User $user): PublicEntryData
    {
        $servers = Server::query()
            ->where('team_id', $team->id)
            ->approved()
            ->orderBy('id')
            ->get();

        $edges = $servers->filter(static fn (Server $server): bool => $server->hasRole(ServerRole::Edge));
        $hidden = $edges->filter(static fn (Server $server): bool => $server->isHiddenFromInternet());
        $needed = $edges->isNotEmpty() && $hidden->count() === $edges->count();

        $entry = $servers
            ->filter(static fn (Server $server): bool => $server->public_entry instanceof PublicEntryStatus
                && ($server->public_entry !== PublicEntryStatus::Moved || ($server->public_entry_moved_at?->gt(now()->subDays(self::MOVED_DAYS)) ?? false)))
            ->sortByDesc('id')
            ->first();

        $candidate = $needed ? $servers->first(static fn (Server $server): bool => ! $server->hasRole(ServerRole::Edge)
            && $server->behind_nat !== true
            && ServerAddress::ipv4($server->public_ipv4) !== null
            && HostRoleLimits::refusal($server, ServerRole::Edge) === null) : null;

        $keepsDashboard = $entry?->public_entry === PublicEntryStatus::Moved
            ? $hidden->first(static fn (Server $server): bool => $server->is_control_plane)?->name
            : null;

        return new PublicEntryData(
            needed: $needed,
            hidden: array_values($hidden->map($this->ref(...))->all()),
            entry: $entry instanceof Server ? $this->ref($entry) : null,
            entryStatus: $entry?->public_entry,
            entryError: $entry?->public_entry === PublicEntryStatus::Moved ? null : $entry?->public_reach_error,
            candidate: $candidate instanceof Server ? $this->ref($candidate) : null,
            keepsDashboard: $keepsDashboard,
            addUrl: Gate::forUser($user)->allows('create', [Server::class, $team])
                ? route('servers.create', ['machine' => 'entry', 'step' => 'roles'])
                : null,
        );
    }

    private function ref(Server $server): PublicEntryServerData
    {
        return new PublicEntryServerData(
            $server->public_id,
            $server->name,
            route('servers.show', $server),
            in_array(DeviceData::fromServer($server)->kind, RoleHints::AT_HOME, true),
        );
    }
}
