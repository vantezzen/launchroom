<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\RouteSpec;
use App\Enums\CertStatus;
use App\Enums\DomainKind;
use App\Models\Domain;
use App\Models\Server;
use App\Services\Ingress\EdgeIngress;
use App\Support\GeneratedHostname;
use App\Support\Ingress\RouteId;

/**
 * Edge-wide route settings applied after routes are computed (docs/05 §5):
 *
 * - generated sslip.io hosts that name another edge's address are left out:
 *   DNS never sends them here, and this edge would ask for their
 *   certificates in vain;
 * - generated hosts under the platform domain use the DNS-01 wildcard
 *   certificate `*.<project>.<apps domain>` (`tls: wildcard`) when a DNS
 *   provider is configured and the edge image has the modules (immutable
 *   deployment URLs included: no per-host issuance, no rate limits);
 * - custom domains with HSTS on (the default) send Strict-Transport-Security
 *   once an edge reported their certificate as issued (no includeSubDomains,
 *   no preload).
 */
final readonly class EdgeRouting
{
    public const string HSTS = 'Strict-Transport-Security';

    public function __construct(
        private EdgeIngress $ingress,
    ) {}

    /**
     * @param  list<RouteSpec>  $routes
     * @return list<RouteSpec>
     */
    public function apply(array $routes, Server $server): array
    {
        $routes = $this->reachable($routes, $server);
        // The wildcard certificate needs the DNS-01 token: shared edges only.
        $wildcard = $server->isSharedEdge() ? $this->ingress->wildcardDomain($server) : null;
        $hsts = $this->hstsRouteIds($routes);
        $maxAge = 'max-age='.config()->integer('launchroom.ingress.hsts_max_age');

        return array_map(function (RouteSpec $route) use ($wildcard, $hsts, $maxAge): RouteSpec {
            if ($wildcard !== null && in_array($route->tls, ['acme', 'on_demand'], true) && $this->allUnder($route->hosts, $wildcard)) {
                $route = $route->withTls('wildcard');
            }

            return isset($hsts[$route->id]) ? $route->withHeader(self::HSTS, $maxAge) : $route;
        }, $routes);
    }

    /**
     * @param  list<RouteSpec>  $routes
     * @return list<RouteSpec>
     */
    private function reachable(array $routes, Server $server): array
    {
        if (! array_any($routes, static fn (RouteSpec $route): bool => array_any($route->hosts, static fn (string $host): bool => str_ends_with($host, '.sslip.io')))) {
            return $routes;
        }

        $others = array_values(array_filter(
            Server::query()->where('team_id', $server->team_id)->whereKeyNot($server->id)->edges()->get(['id', 'public_ipv4'])
                ->map(static fn (Server $edge): ?string => $edge->public_ipv4)->all(),
            static fn (?string $ip): bool => $ip !== null && $ip !== $server->public_ipv4,
        ));

        return array_values(array_filter($routes, static fn (RouteSpec $route): bool => ! array_all(
            $route->hosts,
            static fn (string $host): bool => array_any($others, static fn (string $ip): bool => GeneratedHostname::sslipPointsAt($host, $ip)),
        )));
    }

    /**
     * @param  list<string>  $hosts
     */
    private function allUnder(array $hosts, string $domain): bool
    {
        foreach ($hosts as $host) {
            if (! str_ends_with($host, '.'.$domain)) {
                return false;
            }
        }

        return $hosts !== [];
    }

    /**
     * Route ids (`rt_` + domain ULID) of custom domains with HSTS on and an issued certificate.
     *
     * @param  list<RouteSpec>  $routes
     * @return array<string, true>
     */
    private function hstsRouteIds(array $routes): array
    {
        $domainIds = [];

        foreach ($routes as $route) {
            $domainId = $route->tls === 'on_demand' ? RouteId::domainPublicId($route->id) : null;

            if ($domainId !== null) {
                $domainIds[] = $domainId;
            }
        }

        if ($domainIds === []) {
            return [];
        }

        $ids = [];

        $domains = Domain::query()
            ->whereIn('public_id', $domainIds)
            ->where('kind', DomainKind::Custom->value)
            ->where('hsts', true)
            ->where('cert_status', CertStatus::Issued->value)
            ->get(['public_id']);

        foreach ($domains as $domain) {
            $ids[RouteId::forDomain($domain->public_id)] = true;
        }

        return $ids;
    }
}
