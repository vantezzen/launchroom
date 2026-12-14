<?php

declare(strict_types=1);

use App\Data\Protocol\V1\IngressSpec;
use App\Data\Protocol\V1\RouteSpec;
use Tests\Support\ProtocolSchemas;

// Bot protection (D158) survives the PHP mirror both ways: what the
// dashboard decodes from launchroomd's fixture it encodes back unchanged.
test('bot checks round-trip through RouteSpec', function (): void {
    $fixture = (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.bot-check.json');
    $state = json_decode($fixture, false);
    $routes = array_map(RouteSpec::fromProtocol(...), $state->routes);

    $encoded = json_decode((string) json_encode(array_map(static fn (RouteSpec $route): array => $route->toProtocol(), $routes)), true);
    $expected = json_decode($fixture, true)['routes'];

    expect($encoded)->toEqual($expected)
        ->and($routes[0]->botCheck)->toBe(['mode' => 'on', 'except' => ['/webhooks', '/embed']])
        ->and($routes[1]->botCheck)->toBe(['mode' => 'log']);
});

test('the ingress bot check key has the fixture\'s wire shape', function (): void {
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/node-state.bot-check.json'), true);
    $sealed = $fixture['ingress']['botCheck']['sealed'];
    $spec = new IngressSpec(botCheck: ['sealed' => $sealed, 'fingerprint' => 'f']);

    expect($spec->toProtocol())->toBe($fixture['ingress'])
        ->and($spec->toFingerprint())->toBe(['botCheck' => ['fingerprint' => 'f']])
        ->and($spec->isEmpty())->toBeFalse();
});
