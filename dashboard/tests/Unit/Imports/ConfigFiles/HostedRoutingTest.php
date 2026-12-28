<?php

declare(strict_types=1);

use App\Data\Imports\SourceUnsupported;
use App\Enums\Imports\UnsupportedFeature;
use App\Support\Imports\ConfigFiles\HeaderRule;
use App\Support\Imports\ConfigFiles\HostedRouting;
use App\Support\Imports\ConfigFiles\PathRule;

/*
| docs/25 §2.3, D126, D127: what carries over from a hosted site's rules
| (domain redirects, headers on every path) and what becomes a note.
*/

it('turns a whole-domain redirect into the domain’s redirect and skips the SPA fallback', function (): void {
    $routes = HostedRouting::translate([
        new PathRule('https://old.example.com/*', 'https://example.com/:splat', 301, true),
        new PathRule('/*', '/index.html', 200),
    ], [], ['example.com', 'old.example.com'], 'Netlify');

    expect($routes->redirects)->toBe(['old.example.com' => 'example.com'])
        ->and($routes->unsupported)->toBe([]);
});

it('lists path rules and proxies to other addresses as notes', function (): void {
    $routes = HostedRouting::translate([
        new PathRule('/blog/*', '/news/:splat', 301),
        new PathRule('/docs/*', 'https://docs.example.org/:splat', 200),
        new PathRule('https://old.example.com/*', 'https://example.com/', 301, conditional: true),
    ], [], ['example.com'], 'Netlify');

    expect(array_map(fn (SourceUnsupported $note): array => [$note->kind, $note->detail], $routes->unsupported))->toBe([
        [UnsupportedFeature::PathRouting, 'Netlify passes these paths on to other addresses: /docs/* → https://docs.example.org/:splat (200). launchroom routes paths only to services of the same project; move them into the app, or add a path rule after the import if the target runs on launchroom too.'],
        [UnsupportedFeature::PathRouting, 'These redirect and rewrite rules aren’t imported: /blog/* → /news/:splat (301), https://old.example.com/* → https://example.com/ (301). launchroom has no redirects or rewrites for single paths; handle them in the app.'],
    ])->and($routes->redirects)->toBe([]);
});

it('keeps headers for every path that launchroom may set, and notes the rest', function (): void {
    $routes = HostedRouting::translate([], [
        new HeaderRule('/*', ['X-Frame-Options' => 'DENY', 'Set-Cookie' => 'a=b', 'X-Template' => '{env.SECRET}']),
        new HeaderRule('/(.*)', ['Referrer-Policy' => 'no-referrer']),
        new HeaderRule('/assets/*', ['Cache-Control' => 'immutable']),
        new HeaderRule('/admin/*', ['Basic-Auth' => '']),
    ], [], 'Vercel');

    expect($routes->headers)->toBe(['X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer'])
        ->and(array_map(fn (SourceUnsupported $note): array => [$note->kind, $note->detail], $routes->unsupported))->toBe([
            [UnsupportedFeature::BasicAuth, '/admin/* asks for a password at Vercel (Basic-Auth). Protect the service in launchroom instead.'],
            [UnsupportedFeature::Other, 'Headers for /assets/* aren’t imported: launchroom sets response headers for the whole domain.'],
            [UnsupportedFeature::Other, 'These headers can’t be set on a launchroom domain: Set-Cookie, X-Template.'],
        ]);
});

it('names three examples and counts the rest', function (): void {
    $rules = array_map(fn (int $n): PathRule => new PathRule("/p{$n}", '/x'), range(1, 5));

    expect(HostedRouting::translate($rules, [], [], 'Netlify')->unsupported[0]->detail)->toContain('/p1 → /x (301), /p2 → /x (301), /p3 → /x (301) and 2 more.');
});
