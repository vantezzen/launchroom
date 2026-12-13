<?php

declare(strict_types=1);

namespace App\Services\Dns;

use App\Models\Server;
use App\Support\Network\ServerAddress;
use App\Support\Servers\PublicEdges;
use Illuminate\Support\Collection;

/**
 * Public addresses of the servers with the edge role: what DNS records of
 * custom domains and the platform domain must point at (docs/05 §5). An
 * edge behind NAT that the internet can't reach is left out while another
 * edge can take the traffic (D151).
 */
final class EdgeAddresses
{
    /**
     * @return list<array{string, string}> [record type, address] in server order
     */
    public function records(?int $teamId): array
    {
        return self::recordsOf(Server::query()
            ->when($teamId !== null, static fn ($query) => $query->where('team_id', $teamId))
            ->reachableEdges()
            ->orderByDesc('is_control_plane')
            ->orderBy('id')
            ->get(['public_ipv4', 'public_ipv6', 'behind_nat', 'public_reachable']));
    }

    /**
     * The records of edges a caller already loaded (reachable, control
     * plane first, then by id), so a page that lists the edges anyway
     * doesn't query them twice.
     *
     * @param  Collection<int, Server>  $edges
     * @return list<array{string, string}>
     */
    public static function recordsOf(Collection $edges): array
    {
        $records = [];

        // Edges the internet can't reach stay out while another can serve (D151).
        foreach (PublicEdges::prefer($edges) as $edge) {
            // Never a private or Docker address (ServerAddress, docs/05 §5).
            $ipv4 = ServerAddress::ipv4($edge->public_ipv4);
            $ipv6 = ServerAddress::ipv6($edge->public_ipv6);

            if ($ipv4 !== null) {
                $records[] = ['A', $ipv4];
            }

            if ($ipv6 !== null) {
                $records[] = ['AAAA', $ipv6];
            }
        }

        return array_values(array_unique($records, SORT_REGULAR));
    }

    /**
     * @return list<string>
     */
    public function addresses(?int $teamId): array
    {
        return array_values(array_unique(array_map(static fn (array $record): string => $record[1], $this->records($teamId))));
    }
}
