<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\HeaderRule;
use App\Support\Imports\ConfigFiles\NetlifyConfig;
use App\Support\Imports\ConfigFiles\NetlifyToml;
use App\Support\Imports\ConfigFiles\NetlifyTomlSyntax;
use App\Support\Imports\ConfigFiles\PathRule;

/*
| docs/25 §2.3: netlify.toml parsed for build settings, contexts, redirects,
| headers, scheduled and edge functions and plugins, on a TOML reader of
| its own.
*/

it('reads the TOML netlify.toml files are written in', function (): void {
    $toml = <<<'TOML'
        # comment
        title = "x" # trailing comment
        number = 1_000
        float = 1.5
        flag = true
        hex = 0x1F
        list = [ "a", 'b',
          "c", ]
        inline = { a = 1, b.c = "d" }
        "quoted key" = 'literal \n stays'
        escaped = "tab\tquote\"unicodeé"
        multi = """
        one
        two"""
        date = 1979-05-27T07:32:00Z

        [a.b]
        c = 1

        [[items]]
        name = "first"
        [items.sub]
        x = 1

        [[items]]
        name = "second"

        [context."feature/x"]
        command = "make"
        TOML;

    expect(NetlifyTomlSyntax::decode($toml))->toBe([
        'title' => 'x',
        'number' => 1000,
        'float' => 1.5,
        'flag' => true,
        'hex' => 31,
        'list' => ['a', 'b', 'c'],
        'inline' => ['a' => 1, 'b' => ['c' => 'd']],
        'quoted key' => 'literal \n stays',
        'escaped' => "tab\tquote\"unicode\u{e9}",
        'multi' => "one\ntwo",
        'date' => '1979-05-27T07:32:00Z',
        'a' => ['b' => ['c' => 1]],
        'items' => [['name' => 'first', 'sub' => ['x' => 1]], ['name' => 'second']],
        'context' => ['feature/x' => ['command' => 'make']],
    ]);
});

it('refuses TOML it can’t read, with the line', function (string $toml, int $line): void {
    expect(fn (): array => NetlifyTomlSyntax::decode($toml))->toThrow(ConfigFileInvalid::class, "netlify.toml isn’t valid (line {$line}), so launchroom doesn’t read it.");
})->with([
    'no value' => ["a = 1\nb =\n", 2],
    'unclosed string' => ["a = \"x\n", 1],
    'unclosed table' => ["[build\n", 1],
    'junk after a value' => ["a = 1 2\n", 1],
    'nesting too deep' => ['a = '.str_repeat('[', 40).str_repeat(']', 40), 1],
]);

it('reads the build, contexts, rules and functions of a netlify.toml', function (): void {
    $config = NetlifyToml::parse((string) file_get_contents(__DIR__.'/../../../Fixtures/imports/netlify/repo/acme/marketing/netlify.toml'));

    expect([$config->command, $config->publish, $config->buildCommand(), $config->publishDirectory()])->toBe(['hugo --minify', 'public', 'hugo --minify', 'public'])
        ->and($config->environment)->toBe(['build' => ['HUGO_ENV' => 'production', 'NODE_VERSION' => '20'], 'deploy-preview' => ['HUGO_ENV' => 'preview']])
        ->and(array_map(fn (PathRule $rule): array => [$rule->from, $rule->to, $rule->status, $rule->force], $config->redirects))->toBe([['https://acme-old.com/*', 'https://acme.io/:splat', 301, true], ['/blog/*', '/news/:splat', 301, false]])
        ->and(array_map(fn (HeaderRule $rule): array => [$rule->path, $rule->headers], $config->headers))->toBe([['/*', ['X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'strict-origin-when-cross-origin']], ['/assets/*', ['Cache-Control' => 'public, max-age=31536000, immutable']]])
        ->and($config->plugins)->toBe(['netlify-plugin-hugo-cache-resources']);
});

it('reads context overrides, scheduled and edge functions, and drops Basic-Auth values', function (): void {
    $config = NetlifyToml::parse(<<<'TOML'
        [build]
          base = "site"
          command = "npm run build"
          publish = "dist"
          functions = "netlify/functions"

        [context.production]
          command = "npm run build:prod"
          [context.production.environment]
            API_URL = "https://api.example.com"
            RETRIES = 3

        [functions."nightly"]
          schedule = "@daily"

        [[edge_functions]]
          path = "/geo"
          function = "geo"

        [[redirects]]
          from = "/admin/*"
          to = "/admin/:splat"
          status = 200
          conditions = { Role = ["admin"] }

        [[headers]]
          for = "/private/*"
          [headers.values]
            Basic-Auth = "user:secret-password"
        TOML);

    expect([$config->base, $config->buildCommand(), $config->publishDirectory(), $config->functions])->toBe(['site', 'npm run build:prod', 'dist', 'netlify/functions'])
        ->and($config->environment)->toBe(['production' => ['API_URL' => 'https://api.example.com', 'RETRIES' => '3']])
        ->and($config->schedules)->toBe(['nightly' => '@daily'])
        ->and($config->edgeFunctions)->toBe(['geo'])
        ->and($config->redirects[0]->conditional)->toBeTrue()
        ->and($config->headers[0]->headers)->toBe(['Basic-Auth' => '']);
});

it('refuses a file that is too large', function (): void {
    expect(fn (): NetlifyConfig => NetlifyToml::parse(str_repeat('#', NetlifyToml::MAX_BYTES + 1)))->toThrow(ConfigFileInvalid::class, 'netlify.toml is larger than 256 KB, so launchroom doesn’t read it.');
});
