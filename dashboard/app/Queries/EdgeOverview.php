<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Ingress\EdgeOverviewData;
use App\Enums\ServerRole;
use App\Models\Server;
use App\Services\Ingress\EdgeServers;
use App\Support\DocsUrl;

/**
 * A team's (or the install's) edge servers at a glance: count, single point
 * of failure, degraded certificate storage (docs/02 §5, docs/05 §4–5).
 *
 * One server is the default and works well, so it is not a warning: the
 * single point of failure only counts once another server could take public
 * traffic too, that is one with a public address that may run apps or
 * already serves traffic (maintainer feedback 2026-10-19, D119). A build box
 * at home doesn't count. With one server the UI shows a gentle, optional
 * hint instead (`singleServer`). It is a calm row on Servers, Domains and
 * Settings → Network, never a badge in the project bar (docs/02 §5).
 */
final readonly class EdgeOverview
{
    public function __construct(
        private EdgeServers $edges,
    ) {}

    public function for(?int $teamId): EdgeOverviewData
    {
        $ids = $this->edges->ids($teamId);
        $degraded = array_values(Server::query()
            ->whereKey($ids)
            ->where('ingress_status->storage->state', 'degraded')
            ->orderBy('name')
            ->get(['name'])
            ->map(static fn (Server $server): string => $server->name)
            ->all());

        $servers = Server::query()
            ->when($teamId !== null, static fn ($query) => $query->where('team_id', $teamId))
            ->approved()
            ->count();

        return new EdgeOverviewData(
            edges: count($ids),
            singlePointOfFailure: count($ids) === 1 && $this->couldServeTraffic($teamId, $ids),
            servers: $servers,
            singleServer: $servers === 1,
            degradedStorage: $degraded,
            guideUrl: DocsUrl::to('servers/high-availability-ingress'),
        );
    }

    /**
     * Another approved server could take public traffic too: it has a public
     * address and may run apps.
     *
     * @param  list<int>  $edges
     */
    private function couldServeTraffic(?int $teamId, array $edges): bool
    {
        return Server::query()
            ->when($teamId !== null, static fn ($query) => $query->where('team_id', $teamId))
            ->approved()
            ->whereKeyNot($edges)
            ->where(static fn ($query) => $query->whereNotNull('public_ipv4')->orWhereNotNull('public_ipv6'))
            ->whereJsonContains('roles', ServerRole::Runtime->value)
            ->exists();
    }
}
