<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\ProxyLabels;

/*
| docs/25 §2.4: the domains of containers behind the user's own proxy
| (Traefik labels, caddy-docker-proxy, nginx-proxy).
*/

it('reads Traefik router rules', function (string $rule, array $domains, array $unread): void {
    $proxy = ProxyLabels::read(['traefik.http.routers.web.rule' => $rule]);

    expect($proxy->domains)->toBe($domains)
        ->and($proxy->unread)->toBe($unread);
})->with([
    'one host' => ['Host(`shop.example.com`)', [['host' => 'shop.example.com', 'path' => null]], []],
    'or' => ['Host(`a.example.com`) || Host(`www.a.example.com`)', [['host' => 'a.example.com', 'path' => null], ['host' => 'www.a.example.com', 'path' => null]], []],
    'v1 list' => ['Host:`a.example.com`', [], ['Host:`a.example.com`']],
    'v2 several' => ['Host(`a.example.com`, `b.example.com`)', [['host' => 'a.example.com', 'path' => null], ['host' => 'b.example.com', 'path' => null]], []],
    'path' => ['Host(`a.example.com`) && PathPrefix(`/api`)', [['host' => 'a.example.com', 'path' => '/api']], []],
    'regexp' => ['HostRegexp(`{sub:[a-z]+}.example.com`)', [], ['HostRegexp(`{sub:[a-z]+}.example.com`)']],
    'uppercase' => ['Host(`Shop.Example.COM`)', [['host' => 'shop.example.com', 'path' => null]], []],
]);

it('reads the port, middlewares and basic auth', function (): void {
    $proxy = ProxyLabels::read([
        'traefik.http.routers.web.rule' => 'Host(`a.example.com`)',
        'traefik.http.services.web.loadbalancer.server.port' => '3000',
        'traefik.http.middlewares.https.redirectscheme.scheme' => 'https',
        'traefik.http.middlewares.limit.ratelimit.average' => '10',
        'traefik.http.middlewares.auth.basicauth.users' => 'admin:$apr1$x',
    ]);

    expect([$proxy->port, $proxy->middlewares, $proxy->basicAuth])->toBe([3000, ['limit'], true]);
});

it('ignores a container Traefik is told to skip', function (): void {
    expect(ProxyLabels::read(['traefik.enable' => 'false', 'traefik.http.routers.web.rule' => 'Host(`a.example.com`)'])->domains)->toBe([]);
});

it('reads caddy-docker-proxy labels and nginx-proxy variables', function (): void {
    $caddy = ProxyLabels::read(['caddy' => 'a.example.com www.a.example.com', 'caddy.reverse_proxy' => '{{upstreams 8080}}']);
    $nginx = ProxyLabels::read([], ['VIRTUAL_HOST' => 'b.example.com,c.example.com', 'VIRTUAL_PORT' => '9000']);

    expect(array_column($caddy->domains, 'host'))->toBe(['a.example.com', 'www.a.example.com'])
        ->and($caddy->port)->toBe(8080)
        ->and(array_column($nginx->domains, 'host'))->toBe(['b.example.com', 'c.example.com'])
        ->and($nginx->port)->toBe(9000);
});

it('drops what isn’t a plain host name', function (): void {
    expect(ProxyLabels::read(['caddy' => ':80 *.example.com localhost'])->domains)->toBe([]);
});
