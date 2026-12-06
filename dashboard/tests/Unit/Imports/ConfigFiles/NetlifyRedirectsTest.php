<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\HeaderRule;
use App\Support\Imports\ConfigFiles\NetlifyHeaders;
use App\Support\Imports\ConfigFiles\NetlifyRedirects;
use App\Support\Imports\ConfigFiles\PathRule;

/*
| docs/25 §2.3: Netlify's _redirects and _headers files.
*/

it('reads _redirects rules with status, force, query and conditions', function (): void {
    $rules = NetlifyRedirects::parse(<<<'TXT'
        # comment
        /home              /                     301
        /blog/*            /news/:splat
        /api/*             https://api.example.com/:splat  200!
        /store id=:id      /products/:id         301
        /de/*              /de/index.html        200   Country=de
        https://old.example.com/* https://example.com/:splat 301!

        not-a-rule
        /lonely
        TXT);

    expect(array_map(fn (PathRule $rule): array => [$rule->from, $rule->to, $rule->status, $rule->force, $rule->conditional], $rules))->toBe([
        ['/home', '/', 301, false, false],
        ['/blog/*', '/news/:splat', 301, false, false],
        ['/api/*', 'https://api.example.com/:splat', 200, true, false],
        ['/store', '/products/:id', 301, false, true],
        ['/de/*', '/de/index.html', 200, false, true],
        ['https://old.example.com/*', 'https://example.com/:splat', 301, true, false],
    ])
        ->and($rules[5]->fromHost())->toBe('old.example.com')
        ->and($rules[5]->fromEveryPath())->toBeTrue()
        ->and($rules[5]->keepsPath())->toBeTrue();
});

it('reads at most 1024 _redirects rules', function (): void {
    expect(NetlifyRedirects::parse(str_repeat("/a /b\n", NetlifyRedirects::MAX_RULES + 10)))->toHaveCount(NetlifyRedirects::MAX_RULES);
});

it('reads _headers blocks and never keeps a Basic-Auth password', function (): void {
    $rules = NetlifyHeaders::parse(<<<'TXT'
        /*
          X-Frame-Options: DENY
          Link: </style.css>; rel=preload
          Link: </app.js>; rel=preload
        # comment
        /private/*
          Basic-Auth: someone:hunter2 other:pass
        /empty
        TXT);

    expect(array_map(fn (HeaderRule $rule): array => [$rule->path, $rule->headers], $rules))->toBe([
        ['/*', ['X-Frame-Options' => 'DENY', 'Link' => '</style.css>; rel=preload, </app.js>; rel=preload']],
        ['/private/*', ['Basic-Auth' => '']],
    ]);
});

it('refuses files that are too large', function (): void {
    expect(fn (): array => NetlifyRedirects::parse(str_repeat('x', NetlifyRedirects::MAX_BYTES + 1)))->toThrow(ConfigFileInvalid::class)
        ->and(fn (): array => NetlifyHeaders::parse(str_repeat('x', NetlifyHeaders::MAX_BYTES + 1)))->toThrow(ConfigFileInvalid::class);
});
