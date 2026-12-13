<?php

declare(strict_types=1);

namespace App\Support\Servers;

use App\Models\Server;
use Illuminate\Support\Collection;

/**
 * Which edges DNS records and pages point visitors at (D151, docs/05 §4.4):
 * an edge the internet can't reach (behind NAT, failed check) is left out
 * while another one can take the traffic. When none can, they all stay:
 * the page then explains the problem instead of showing no records.
 */
final class PublicEdges
{
    /**
     * @template TKey of array-key
     *
     * @param  Collection<TKey, Server>  $edges
     * @return Collection<int, Server>
     */
    public static function prefer(Collection $edges): Collection
    {
        $visible = $edges->reject(static fn (Server $server): bool => $server->isHiddenFromInternet())->values();

        return $visible->isEmpty() ? $edges->values() : $visible;
    }
}
