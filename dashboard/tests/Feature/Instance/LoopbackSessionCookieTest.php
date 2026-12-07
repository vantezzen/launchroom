<?php

declare(strict_types=1);

use App\Http\Middleware\UseDashboardOrigin;
use App\Services\Instance\DashboardOrigin;
use Symfony\Component\HttpFoundation\Cookie;

/*
 * The dashboard through an SSH tunnel (side-by-side installs, D141, proof
 * V3): WebKit drops Secure cookies on http://localhost, so plain-http
 * loopback requests get a session cookie without Secure and without the
 * `__Host-` prefix; every other request keeps both.
 */

beforeEach(function (): void {
    config(['app.url' => 'https://dash.example.com', 'session.cookie' => 'launchroom-session', 'session.domain' => null]);
});

it('drops Secure and __Host- for plain-http loopback requests only', function (string $url, bool $loopback): void {
    $this->get($url)->assertOk();

    if ($loopback) {
        expect(config('session.secure'))->toBeFalse()
            ->and(config('session.cookie'))->toBe(UseDashboardOrigin::LOOPBACK_COOKIE_PREFIX.'launchroom-session');
    } else {
        expect(config('session.secure'))->toBeTrue()
            ->and(config('session.cookie'))->toBe('__Host-launchroom-session');
    }
})->with([
    'localhost' => ['http://localhost:8000/up', true],
    '127.0.0.1' => ['http://127.0.0.1:8000/up', true],
    'the dashboard domain' => ['https://dash.example.com/up', false],
    'https on loopback' => ['https://localhost/up', false],
]);

it('sets the cookies without Secure on the login page through the tunnel', function (): void {
    $response = $this->get('http://localhost:8000/login')->assertOk();

    $session = collect($response->headers->getCookies())->first(fn (Cookie $c): bool => $c->getName() === UseDashboardOrigin::LOOPBACK_COOKIE_PREFIX.'launchroom-session');
    $xsrf = collect($response->headers->getCookies())->first(fn (Cookie $c): bool => $c->getName() === 'XSRF-TOKEN');

    expect($session)->not->toBeNull()
        ->and($session->isSecure())->toBeFalse()
        ->and($xsrf->isSecure())->toBeFalse();
});

it('keeps one cookie name across requests of a long-running worker', function (): void {
    $this->get('http://localhost:8000/up')->assertOk();
    $this->get('https://dash.example.com/up')->assertOk();
    expect(config('session.cookie'))->toBe('__Host-launchroom-session');
    $this->get('http://localhost:8000/up')->assertOk();
    expect(config('session.cookie'))->toBe('loopback-launchroom-session')
        ->and(DashboardOrigin::baseCookieName('__Host-loopback-__Host-x'))->toBe('x');
});

it('never treats a request through a proxy or with a spoofed host as the tunnel', function (array $headers, string $url): void {
    $this->get($url, $headers)->assertOk();

    expect(config('session.secure'))->toBeTrue()
        ->and(config('session.cookie'))->toBe('__Host-launchroom-session');
})->with([
    // Caddy forwards only its routes' hosts and always sets X-Forwarded-*;
    // a client's own X-Forwarded-Host: localhost from a trusted address
    // must not make getHost() loopback.
    'X-Forwarded-Host localhost via a trusted proxy' => [['X-Forwarded-Host' => 'localhost', 'X-Forwarded-Proto' => 'http', 'X-Forwarded-For' => '203.0.113.9'], 'http://dash.example.com/up'],
    'Host localhost forwarded by Caddy' => [['X-Forwarded-Proto' => 'http', 'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Host' => 'localhost'], 'http://localhost/up'],
    'Host localhost with only X-Forwarded-For' => [['X-Forwarded-For' => '203.0.113.9'], 'http://localhost:8000/up'],
    'Host localhost with Forwarded' => [['Forwarded' => 'for=203.0.113.9;proto=http'], 'http://localhost:8000/up'],
    'Host localhost with X-Real-IP' => [['X-Real-IP' => '203.0.113.9'], 'http://127.0.0.1:8000/up'],
    'a loopback-looking subdomain' => [[], 'http://localhost.attacker.example/up'],
    'a host that starts with 127. but is a name' => [[], 'http://127.0.0.1.nip.io/up'],
]);

it('restores the cookie settings for an http dashboard after a tunnel request in the same worker', function (): void {
    config(['app.url' => 'http://203.0.113.5:8000', 'session.secure' => null]);
    $this->get('http://203.0.113.5:8000/up')->assertOk();
    expect(config('session.cookie'))->toBe('launchroom-session');

    $this->get('http://localhost:8000/up')->assertOk();
    expect(config('session.cookie'))->toBe('loopback-launchroom-session');

    $this->get('http://203.0.113.5:8000/up')->assertOk();
    expect(config('session.cookie'))->toBe('launchroom-session')
        ->and(config('session.secure'))->toBeNull();
});
