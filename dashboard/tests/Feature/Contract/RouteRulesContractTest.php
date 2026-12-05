<?php

declare(strict_types=1);

use App\Data\Protocol\V1\RouteSpec;
use Tests\Support\ProtocolSchemas;

// The route rules (D126-D128) survive the PHP mirror both ways: what the
// dashboard decodes from launchroomd's fixture it encodes back unchanged.
test('route rules round-trip through RouteSpec', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.route-rules.json');
    $state = json_decode($fixture, false);
    $routes = array_map(RouteSpec::fromProtocol(...), $state->routes);

    $encoded = json_decode((string) json_encode(array_map(static fn (RouteSpec $route): array => $route->toProtocol(), $routes)), true);
    $expected = json_decode($fixture, true)['routes'];

    expect($encoded)->toEqual($expected)
        ->and($routes[1]->redirect)->toBe(['url' => 'https://shop.example.com', 'status' => 308, 'keepPath' => true])
        ->and($routes[2]->protection['except'] ?? null)->toBe(['/api/webhooks', '/stripe'])
        ->and($routes[2]->paths[0]['strip'] ?? null)->toBeTrue()
        ->and($routes[0]->allowFrom)->toBe(['203.0.113.0/24', '2001:db8::/48']);
});
