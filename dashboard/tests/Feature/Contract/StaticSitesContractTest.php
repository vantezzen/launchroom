<?php

declare(strict_types=1);

use App\Data\Protocol\V1\BuildSummary;
use App\Data\Protocol\V1\Report;
use App\Data\Protocol\V1\RouteSpec;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Protocol\V1\StaticSiteStatus;
use App\Enums\Builds\StaticKept;
use App\Enums\StaticSites\StaticSiteFailure;
use App\Enums\StaticSites\StaticSiteState;
use App\Services\NodeStates\NodeStateValidator;
use Tests\Support\ProtocolSchemas;

// Static sites served by the edge (D149) survive the PHP mirror both ways:
// what the dashboard decodes from launchroomd's fixtures it encodes back
// unchanged, and the site ids are the ones launchroomd computes.
test('static routes and paths round-trip through RouteSpec', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.static-site.json');
    $state = json_decode($fixture, false);
    $routes = array_map(RouteSpec::fromProtocol(...), $state->routes);

    $encoded = json_decode((string) json_encode(array_map(static fn (RouteSpec $route): array => $route->toProtocol(), $routes)), true);
    $expected = json_decode($fixture, true)['routes'];

    expect($encoded)->toEqual($expected)
        ->and($routes[0]->static?->spa)->toBeTrue()
        ->and($routes[0]->upstreams)->toBe([])
        ->and($routes[0]->paths[0]['static']['site'] ?? null)->toBe('f4b3ed0a6f1f6655b64ab3939a65cbacbe07c534ac335e087a29ef3b6b824396')
        ->and($routes[1]->static?->base)->toBe('/app')
        ->and($routes[2]->assets?->versions)->toHaveCount(2);
});

test('static site ids are the SHA-256 of image and root, and the fixture passes the dashboard\'s validator', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.static-site.json');
    $sites = json_decode($fixture, true)['staticSites'];

    foreach ($sites as $site) {
        $spec = new StaticSiteSpec($site['id'], $site['image'], $site['root'], $site['service']);

        expect(StaticSiteSpec::idFor($site['image'], $site['root']))->toBe($site['id'])
            ->and($spec->toProtocol())->toBe($site);
    }

    expect(resolve(NodeStateValidator::class)->problems($fixture))->toBe([]);
});

test('the validator refuses a static route with upstreams, an unknown site and a forged id', function (): void {
    $state = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.static-site.json'), true);
    $state['routes'][0]['static']['site'] = str_repeat('a', 64);
    $state['routes'][1]['upstreams'] = [['address' => '100.64.0.9:31002']];
    $state['staticSites'][1]['root'] = '/app/other';
    $state['routes'][1]['static']['fallback'] = [$state['routes'][1]['static']['site'], str_repeat('b', 64)];

    $problems = array_map(strval(...), resolve(NodeStateValidator::class)->problems((string) json_encode($state)));

    expect(implode("\n", $problems))
        ->toContain('routes[0].static.site: references unknown static site')
        ->toContain('routes[1].upstreams: a static route has no upstreams')
        ->toContain('staticSites[1].id: is not the id of this image and root')
        ->toContain("routes[1].static.fallback[0]: is the route's own site")
        ->toContain('routes[1].static.fallback[1]: references unknown static site');
});

test('the validator refuses assets on a route without an app, unknown sites and unsafe headers', function (): void {
    $state = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.static-site.json'), true);
    $assets = $state['routes'][2]['assets'];
    $state['routes'][0]['assets'] = $assets;
    $state['routes'][2]['assets'] = [...$assets, 'versions' => [['site' => str_repeat('b', 64)]], 'headers' => ['Set-Cookie' => 'a=b', 'X-A' => '{env.X}']];

    $problems = implode("\n", array_map(strval(...), resolve(NodeStateValidator::class)->problems((string) json_encode($state))));

    expect($problems)
        ->toContain('routes[0].assets: only a route that proxies to an app has assets')
        ->toContain('routes[2].assets.versions[0].site: references unknown static site')
        ->toContain('routes[2].assets.headers["Set-Cookie"]: is a header a route may not set')
        ->toContain('routes[2].assets.headers["X-A"]: must not contain { or }');
});

test('a report\'s static sites are read with their states and failures', function (): void {
    $report = Report::validateAndCreate(json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.static-sites.json'), true));
    $sites = $report->staticSites;

    expect($sites)->toBeArray()->toHaveCount(3)
        ->and($sites[0])->toBeInstanceOf(StaticSiteStatus::class)
        ->and($sites[0]->state)->toBe(StaticSiteState::Ready)
        ->and($sites[0]->files)->toBe(42)
        ->and($sites[0]->bytes)->toBe(1843200)
        ->and($sites[1]->state)->toBe(StaticSiteState::Pending)
        ->and($sites[2]->failure)->toBe(StaticSiteFailure::TooLarge);
});

test('a build summary carries the static output or why it keeps its container', function (): void {
    $static = BuildSummary::validateAndCreate(['builder' => 'railpack', 'builderReason' => 'preset', 'static' => ['root' => '/app/dist', 'spa' => true, 'base' => '/app']]);
    $kept = BuildSummary::validateAndCreate(['builder' => 'railpack', 'builderReason' => 'preset', 'staticKept' => 'turned-off']);

    expect($static->static?->root)->toBe('/app/dist')
        ->and($static->static?->spa)->toBeTrue()
        ->and($static->static?->base)->toBe('/app')
        ->and($kept->static)->toBeNull()
        ->and($kept->staticKept)->toBe(StaticKept::TurnedOff);
});
