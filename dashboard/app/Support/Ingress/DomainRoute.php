<?php

declare(strict_types=1);

namespace App\Support\Ingress;

use App\Data\Domains\DomainBotCheckData;
use App\Data\Domains\DomainHeaderData;
use App\Data\Domains\DomainPathData;
use App\Data\Domains\DomainRateLimitData;
use App\Data\Domains\DomainRedirectData;
use App\Data\Protocol\V1\RouteAssets;
use App\Data\Protocol\V1\RouteSpec;
use App\Data\Protocol\V1\RouteStatic;
use App\Data\Specs\DomainSpec;
use App\Support\Hostname;

/**
 * The one way an app's hosts become a NodeState route (docs/05 §5): the
 * certificate mode (Caddy's internal CA for `*.localhost`, on-demand ACME
 * for hosts that are not under the platform domain or are immutable
 * deployment URLs, ACME otherwise), the www redirect to the canonical host
 * and `X-Robots-Tag: noindex` on every non-production host (docs/06 §5).
 * `$service` is the `sin_` id the request trace names (docs/23 §5).
 * `$static` serves the route from a static site's files instead of
 * upstreams (D149).
 * {@see self::withRules()} adds a domain's typed routing (D126-D128).
 */
final class DomainRoute
{
    public const string NOINDEX_HEADER = 'X-Robots-Tag';

    /**
     * @param  list<string>  $hosts  the canonical host and its aliases
     * @param  list<array{workload: string, port: int}|array{address: string, server?: string}>  $upstreams
     * @param  array{forwardAuth: array{url: string, stripHeaders?: list<string>}, except?: list<string>}|null  $protection
     */
    public static function serving(
        string $id,
        string $canonical,
        array $hosts,
        bool $onDemand,
        bool $indexed,
        array $upstreams,
        ?array $protection = null,
        ?string $loadBalancing = null,
        ?string $service = null,
        ?RouteStatic $static = null,
        ?RouteAssets $assets = null,
    ): RouteSpec {
        return new RouteSpec(
            id: $id,
            hosts: $hosts,
            tls: self::tls($canonical, $onDemand),
            upstreams: $static instanceof RouteStatic ? [] : $upstreams,
            redirectWwwTo: count($hosts) > 1 ? $canonical : null,
            headers: $indexed ? null : [self::NOINDEX_HEADER => 'noindex'],
            protection: $protection,
            loadBalancing: $static instanceof RouteStatic ? null : $loadBalancing,
            service: $service,
            static: $static,
            assets: $static instanceof RouteStatic ? null : $assets,
        );
    }

    /**
     * The route of a service stopped in launchroom (D68): the edge answers
     * with its "stopped" page and has nothing to proxy to.
     *
     * @param  list<string>  $hosts
     */
    public static function stopped(string $id, string $canonical, array $hosts, bool $onDemand, bool $indexed, ?string $service = null): RouteSpec
    {
        $route = self::serving($id, $canonical, $hosts, $onDemand, $indexed, [], service: $service);
        $route->stopped = true;

        return $route;
    }

    /**
     * A held service's route while Copy latest data replaces its database
     * (D145): the edge answers with its maintenance page, no upstreams.
     *
     * @param  list<string>  $hosts
     */
    public static function maintenance(string $id, string $canonical, array $hosts, bool $onDemand, bool $indexed, ?string $service = null): RouteSpec
    {
        $route = self::serving($id, $canonical, $hosts, $onDemand, $indexed, [], service: $service);
        $route->maintenance = true;

        return $route;
    }

    /**
     * A domain's typed routing on its route (D126-D128, docs/05 §5):
     *
     * - a redirect domain answers with its redirect and has no upstreams;
     * - a second port proxies to that port of the replicas on this server
     *   only (mesh publishes the main port), and has no route without one;
     * - custom response headers, under launchroom's own (noindex, HSTS);
     * - the IP allow-list;
     * - path rules, longest prefix first, to services of the same
     *   environment (`$targets` by `svc_` id: their `sin_` id and
     *   upstreams; a service without a ready replica gets the edge's 503
     *   page for its prefix; a removed one loses its rule);
     * - the rate limit (D147), on routes that proxy to the app or serve
     *   its files;
     * - bot protection (D158), on routes that serve the app or its files to
     *   anyone: never with preview or environment protection (forward auth
     *   answers first there);
     * - a static route (D149) keeps every rule but a second port (files have
     *   no ports); a path to a static service serves that service's files.
     *
     * Edges without the `routeRules` feature (`$rules` false) fail closed:
     * no route for a redirect or allow-listed domain, no path rules.
     *
     * @param  array<string, array{instance: string, upstreams: list<array{workload: string, port: int}|array{address: string, server?: string}>, static?: RouteStatic}>  $targets
     */
    public static function withRules(RouteSpec $route, DomainSpec $domain, array $targets, bool $rules): ?RouteSpec
    {
        $route = clone $route;

        if ($domain->headers !== []) {
            $custom = [];

            foreach ($domain->headers as $header) {
                /** @var DomainHeaderData $header */
                $custom[$header->name] = $header->value ?? '';
            }

            $route->headers = [...$custom, ...($route->headers ?? [])];
        }

        if ($domain->allowFrom !== []) {
            if (! $rules) {
                return null;
            }

            $route->allowFrom = $domain->allowFrom;
        }

        if ($domain->redirect instanceof DomainRedirectData) {
            if (! $rules) {
                return null;
            }

            $route->redirect = ['url' => $domain->redirect->url, 'status' => $domain->redirect->status, ...($domain->redirect->keepPath ? ['keepPath' => true] : [])];
            $route->upstreams = [];
            // Every host of the group (www too) goes straight to the target.
            $route->redirectWwwTo = null;
            $route->stopped = false;
            $route->maintenance = false;
            $route->protection = null;
            $route->loadBalancing = null;
            $route->rateLimit = null;
            $route->botCheck = null;
            $route->static = null;
            $route->assets = null;

            return $route;
        }

        if ($domain->targetPort !== null && ! $route->stopped && ! $route->maintenance && ! $route->static instanceof RouteStatic) {
            $route->upstreams = self::onPort($route->upstreams, $domain->targetPort);
            $route->loadBalancing = null;
            // Another port is another app.
            $route->assets = null;

            if ($route->upstreams === []) {
                return null;
            }
        }

        // Rate limit (D147): only where an app answers. Edges without the
        // `rateLimit` feature lose it in FeatureGate::downgrade (fail open).
        if ($domain->rateLimit instanceof DomainRateLimitData && ! $route->stopped && ! $route->maintenance) {
            $route->rateLimit = $domain->rateLimit->toRoute();
        }

        // Bot protection (D158): launchroomd refuses it beside forward auth.
        // Edges without the `botCheck` feature lose it in FeatureGate::downgrade
        // (fail open).
        if ($domain->botCheck instanceof DomainBotCheckData && ! $route->stopped && ! $route->maintenance && $route->protection === null && $route->clientAuth === null) {
            $route->botCheck = $domain->botCheck->toRoute();
        }

        if ($rules && ! $route->stopped && ! $route->maintenance && $domain->paths !== []) {
            $paths = [];

            foreach ($domain->paths as $path) {
                /** @var DomainPathData $path */
                $target = $targets[$path->service] ?? null;

                if ($target === null) {
                    continue;
                }

                $static = $target['static'] ?? null;
                $paths[] = array_filter([
                    'prefix' => $path->prefix,
                    'upstreams' => $static instanceof RouteStatic ? [] : $target['upstreams'],
                    'strip' => $path->strip ?: null,
                    'service' => $target['instance'],
                    'static' => $static?->toProtocol(),
                ], static fn (mixed $value): bool => $value !== null);
            }

            usort($paths, static fn (array $a, array $b): int => [strlen($b['prefix']), $a['prefix']] <=> [strlen($a['prefix']), $b['prefix']]);
            $route->paths = $paths === [] ? null : $paths;
        }

        return $route;
    }

    /**
     * The replicas on this server, on another port of theirs.
     *
     * @param  list<array{workload: string, port: int}|array{address: string, server?: string}>  $upstreams
     * @return list<array{workload: string, port: int}>
     */
    private static function onPort(array $upstreams, int $port): array
    {
        $local = [];

        foreach ($upstreams as $upstream) {
            if (isset($upstream['workload'])) {
                $local[] = ['workload' => $upstream['workload'], 'port' => $port];
            }
        }

        return $local;
    }

    private static function tls(string $canonical, bool $onDemand): string
    {
        return match (true) {
            Hostname::isLocal($canonical) => 'internal',
            $onDemand => 'on_demand',
            default => 'acme',
        };
    }
}
