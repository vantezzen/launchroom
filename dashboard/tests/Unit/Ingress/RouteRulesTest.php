<?php

declare(strict_types=1);

use App\Enums\Domains\DnsProvider;
use App\Support\Ingress\RouteRules;
use Tests\Support\ProtocolSchemas;

/*
| The grammar of typed routing rules (D126-D128, docs/09 rule 5): the same
| values launchroomd accepts (state.RouteSpec.validate), never more.
*/

test('path prefixes are canonical and never climb out', function (string $input, ?string $expected): void {
    expect(RouteRules::pathPrefix($input))->toBe($expected);
})->with([
    ['/api', '/api'],
    ['/api/', '/api'],
    [' /api/v1 ', '/api/v1'],
    ['/a.b_c~d-e', '/a.b_c~d-e'],
    ['/', null],
    ['api', null],
    ['/api//v1', null],
    ['/../admin', null],
    ['/api/./x', null],
    ['/api/..', null],
    ['/api%2F..', null],
    ['/api?x=1', null],
    ['/{env.SECRET}', null],
    ['/'.str_repeat('a', 128), null],
]);

test('redirect targets are http(s) URLs on a valid hostname without placeholders', function (string $input, bool $keepPath, ?string $expected): void {
    expect(RouteRules::redirectUrl($input, $keepPath))->toBe($expected);
})->with([
    ['https://new.example.com', true, 'https://new.example.com'],
    ['HTTPS://New.Example.com/blog/', true, 'https://new.example.com/blog'],
    ['https://new.example.com/blog/', false, 'https://new.example.com/blog/'],
    ['http://example.com:8080/a?b=c', false, 'http://example.com:8080/a?b=c'],
    ['https://example.com/{http.request.uri}', true, null],
    ['https://example.com/#top', false, null],
    ['ftp://example.com', false, null],
    ['javascript:alert(1)', false, null],
    ['https://10.0.0.5/', false, null],
    ['https://exa mple.com', false, null],
    ['//example.com', false, null],
]);

test('response headers: grammar, deny-list and safe values', function (): void {
    expect(RouteRules::headerName('Access-Control-Allow-Origin'))->toBe('Access-Control-Allow-Origin')
        ->and(RouteRules::headerName('Cache-Control'))->toBe('Cache-Control')
        ->and(RouteRules::headerName('Set-Cookie'))->toBeNull()
        ->and(RouteRules::headerName('set-cookie'))->toBeNull()
        ->and(RouteRules::headerName('Transfer-Encoding'))->toBeNull()
        ->and(RouteRules::headerName('X-Launchroom-Ray'))->toBeNull()
        ->and(RouteRules::headerName('x-launchroom-anything'))->toBeNull()
        ->and(RouteRules::headerName('X Bad'))->toBeNull()
        ->and(RouteRules::headerName('X_Bad'))->toBeNull()
        ->and(RouteRules::headerValue("default-src 'self'"))->toBe("default-src 'self'")
        ->and(RouteRules::headerValue(''))->toBe('')
        ->and(RouteRules::headerValue('{env.SECRET}'))->toBeNull()
        ->and(RouteRules::headerValue("a\r\nSet-Cookie: x"))->toBeNull()
        ->and(RouteRules::headerValue(str_repeat('a', 1025)))->toBeNull();
});

test('the deny-list is the one launchroomd enforces', function (): void {
    $vocabulary = json_decode((string) file_get_contents(ProtocolSchemas::root().'/schema/v1/vocabulary.json'), true);
    $ours = [...RouteRules::DENIED_HEADERS, RouteRules::DENIED_HEADER_PREFIX.'*'];
    sort($ours);

    expect($ours)->toBe($vocabulary['deniedResponseHeaders']);
});

test('allow-list entries use the access allow-list grammar', function (): void {
    expect(RouteRules::allowedRange('203.0.113.7'))->toBe('203.0.113.7/32')
        ->and(RouteRules::allowedRange('2001:db8::/48'))->toBe('2001:db8::/48')
        ->and(RouteRules::allowedRange('10.0.0.0/8'))->toBe('10.0.0.0/8')
        ->and(RouteRules::allowedRange('0.0.0.0/0'))->toBeNull()
        ->and(RouteRules::allowedRange('169.254.169.254'))->toBeNull()
        ->and(RouteRules::allowedRange('10.0.0.1/8'))->toBeNull()
        ->and(RouteRules::allowedRange('example.com'))->toBeNull();
});

test('nameservers tell the DNS provider', function (string $nameserver, ?DnsProvider $provider): void {
    expect(DnsProvider::fromNameserver($nameserver))->toBe($provider);
})->with([
    ['lara.ns.cloudflare.com.', DnsProvider::Cloudflare],
    ['ns07.domaincontrol.com', DnsProvider::GoDaddy],
    ['dns1.registrar-servers.com', DnsProvider::Namecheap],
    ['ns-1234.awsdns-26.org', DnsProvider::Route53],
    ['ns-12.awsdns-01.co.uk', DnsProvider::Route53],
    ['helium.ns.hetzner.de', DnsProvider::Hetzner],
    ['ns1065.ui-dns.de', DnsProvider::Ionos],
    ['ns1.example-dns.net', null],
    ['evilcloudflare.com', null],
]);
