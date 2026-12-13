<?php

declare(strict_types=1);

use App\Data\Domains\DomainHeaderData;
use App\Data\Domains\DomainPathData;
use App\Data\Domains\DomainRedirectData;
use App\Data\Protocol\V1\NodeState;
use App\Data\Protocol\V1\RouteSpec;
use App\Data\Protocol\V1\RouteStatic;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Protocol\V1\SystemContainer;
use App\Data\Protocol\V1\SystemSpec;
use App\Data\Protocol\V1\TailscaleSpec;
use App\Data\Specs\DomainSpec;
use App\Enums\DaemonFeature;
use App\Enums\DomainKind;
use App\Models\Server;
use App\Services\NodeStates\FeatureGate;
use App\Support\Ingress\DomainRoute;

/*
| Static routes (D149): a static route keeps every domain rule but a second
| port, a path to a static service serves that service's files, and an edge
| without edgeStatic gets neither.
*/

const SR_SITE = 'a9bffb24cf9680f65c2c950a0ef5b636b3d3faf62b58538fdaa56bc5a9ac4e3c';
const SR_DOCS = 'f4b3ed0a6f1f6655b64ab3939a65cbacbe07c534ac335e087a29ef3b6b824396';

/**
 * @param  array<string, array<string, mixed>>  $targets
 */
function srRoute(DomainSpec $domain, array $targets = []): ?RouteSpec
{
    return DomainRoute::withRules(DomainRoute::serving('rt_01J9Z8X7W6V5T4S3R2Q1P0N9P1', $domain->hostname, [$domain->hostname], false, true, [['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', 'port' => 3000]], service: 'sin_01J9Z8X7W6V5T4S3R2Q1P0N9P2', static: new RouteStatic(SR_SITE, true)), $domain, $targets, true);
}

test('a static route serves files with the domain\'s rules and no upstreams', function (): void {
    $route = srRoute(new DomainSpec(
        'dom_01J9Z8X7W6V5T4S3R2Q1P0N9P1',
        'shop.example.com',
        DomainKind::Custom,
        targetPort: 9000,
        headers: [new DomainHeaderData('X-Frame-Options', 'DENY')],
        allowFrom: ['198.51.100.0/24'],
        paths: [new DomainPathData('/docs', 'svc_01J9Z8X7W6V5T4S3R2Q1P0N9N3', strip: true), new DomainPathData('/api', 'svc_01J9Z8X7W6V5T4S3R2Q1P0N9N4')],
    ), [
        'svc_01J9Z8X7W6V5T4S3R2Q1P0N9N3' => ['instance' => 'sin_01J9Z8X7W6V5T4S3R2Q1P0N9P3', 'upstreams' => [], 'static' => new RouteStatic(SR_DOCS)],
        'svc_01J9Z8X7W6V5T4S3R2Q1P0N9N4' => ['instance' => 'sin_01J9Z8X7W6V5T4S3R2Q1P0N9P5', 'upstreams' => [['address' => '100.64.0.9:31002', 'server' => 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9P4']]],
    ]);

    expect(json_decode((string) json_encode($route?->toProtocol()), true))->toMatchArray([
        'upstreams' => [],
        'static' => ['site' => SR_SITE, 'spa' => true],
        'headers' => ['X-Frame-Options' => 'DENY'],
        'allowFrom' => ['198.51.100.0/24'],
        'paths' => [
            ['prefix' => '/docs', 'upstreams' => [], 'strip' => true, 'service' => 'sin_01J9Z8X7W6V5T4S3R2Q1P0N9P3', 'static' => ['site' => SR_DOCS]],
            ['prefix' => '/api', 'upstreams' => [['address' => '100.64.0.9:31002', 'server' => 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9P4']], 'service' => 'sin_01J9Z8X7W6V5T4S3R2Q1P0N9P5'],
        ],
    ]);
});

test('a redirect domain of a static service redirects and serves no files', function (): void {
    $route = srRoute(new DomainSpec('dom_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'old.example.com', DomainKind::Custom, redirect: new DomainRedirectData('https://new.example.com', 308, false)));

    expect($route?->static)->toBeNull()
        ->and($route?->redirect)->toBe(['url' => 'https://new.example.com', 'status' => 308]);
});

test('an edge without edgeStatic gets no static site, route or path', function (): void {
    $route = srRoute(new DomainSpec('dom_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'shop.example.com', DomainKind::Custom));
    $other = DomainRoute::withRules(DomainRoute::serving('rt_01J9Z8X7W6V5T4S3R2Q1P0N9P6', 'app.example.com', ['app.example.com'], false, true, [['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', 'port' => 3000]]), new DomainSpec(
        'dom_01J9Z8X7W6V5T4S3R2Q1P0N9P6',
        'app.example.com',
        DomainKind::Custom,
        paths: [new DomainPathData('/docs', 'svc_01J9Z8X7W6V5T4S3R2Q1P0N9N3')],
    ), ['svc_01J9Z8X7W6V5T4S3R2Q1P0N9N3' => ['instance' => 'sin_01J9Z8X7W6V5T4S3R2Q1P0N9P3', 'upstreams' => [], 'static' => new RouteStatic(SR_DOCS)]], true);

    $image = '127.0.0.1:5000/apps/svc_01j9z8x7w6v5t4s3r2q1p0n9n2@sha256:'.str_repeat('4', 64);
    $state = new NodeState('srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK', 1, now()->toImmutable(), new SystemSpec(new SystemContainer(true, 'caddy'), new SystemContainer(false), new TailscaleSpec(false)), routes: array_values(array_filter([$route, $other])), staticSites: [new StaticSiteSpec(StaticSiteSpec::idFor($image, '/app/dist'), $image, '/app/dist', 'svc_01J9Z8X7W6V5T4S3R2Q1P0N9N2')]);
    $features = array_values(array_diff(array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases()), [DaemonFeature::EdgeStatic->value]));
    $server = (new Server)->forceFill(['daemon_features' => $features]);

    $downgraded = FeatureGate::downgrade($state, $server);

    expect($downgraded->staticSites)->toBe([])
        ->and(array_map(static fn (RouteSpec $route): string => $route->hosts[0], $downgraded->routes))->toBe(['app.example.com'])
        ->and($downgraded->routes[0]->paths)->toBeNull();
});
