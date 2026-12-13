<?php

declare(strict_types=1);

use App\Data\Protocol\V1\RouteSpec;
use App\Services\Dns\ProxyRanges;
use Tests\Support\ProtocolSchemas;

// Rate limits (D147) survive the PHP mirror both ways: what the dashboard
// decodes from launchroomd's fixture it encodes back unchanged.
test('rate limits round-trip through RouteSpec', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.rate-limit.json');
    $state = json_decode($fixture, false);
    $routes = array_map(RouteSpec::fromProtocol(...), $state->routes);

    $encoded = json_decode((string) json_encode(array_map(static fn (RouteSpec $route): array => $route->toProtocol(), $routes)), true);
    $expected = json_decode($fixture, true)['routes'];

    expect($encoded)->toEqual($expected)
        ->and($routes[0]->rateLimit['mode'] ?? null)->toBe('block')
        ->and($routes[0]->rateLimit['except'] ?? null)->toBe(['/health'])
        ->and($routes[1]->rateLimit['mode'] ?? null)->toBe('log');
});

// The dashboard names a domain "Through Cloudflare" from the same ranges
// launchroomd trusts CF-Connecting-IP from (vocabulary.json cloudflareRanges).
test('the dashboard\'s Cloudflare ranges are launchroomd\'s pinned list', function (): void {
    $vocabulary = json_decode((string) file_get_contents(ProtocolSchemas::root().'/schema/v1/vocabulary.json'), true);
    $ranges = $vocabulary['cloudflareRanges'] ?? [];

    expect($ranges)->not->toBe([])
        ->and(ProxyRanges::ranges('Cloudflare'))->toBe($ranges);
});
