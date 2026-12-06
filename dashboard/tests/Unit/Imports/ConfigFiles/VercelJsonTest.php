<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\HeaderRule;
use App\Support\Imports\ConfigFiles\PathRule;
use App\Support\Imports\ConfigFiles\VercelConfig;
use App\Support\Imports\ConfigFiles\VercelJson;

/*
| docs/25 §2.3: vercel.json parsed for crons, redirects, rewrites, headers,
| function runtimes and build overrides, with limits.
*/

it('reads crons, redirects, rewrites, headers and the build overrides', function (): void {
    $config = VercelJson::parse((string) json_encode([
        'framework' => 'nextjs',
        'buildCommand' => 'pnpm build',
        'outputDirectory' => 'dist',
        'crons' => [['path' => '/api/cron', 'schedule' => '0 5 * * *'], ['path' => 'no-slash', 'schedule' => '* * * * *'], ['schedule' => '* * * * *']],
        'redirects' => [
            ['source' => '/old', 'destination' => '/new'],
            ['source' => '/temp', 'destination' => '/x', 'permanent' => false],
            ['source' => '/code', 'destination' => '/y', 'statusCode' => 301, 'has' => [['type' => 'header', 'key' => 'x-beta']]],
        ],
        'rewrites' => [['source' => '/api/:path*', 'destination' => 'https://api.example.com/:path*']],
        'headers' => [['source' => '/(.*)', 'headers' => [['key' => 'X-Frame-Options', 'value' => 'DENY'], ['key' => 'Vary', 'value' => 'Accept'], ['key' => 'Vary', 'value' => 'Cookie']]]],
        'functions' => ['api/*.py' => ['runtime' => 'vercel-python@4.3.0'], 'api/*.ts' => ['memory' => 1024]],
        'routes' => [['src' => '/a', 'dest' => '/b']],
    ]));

    expect($config->crons)->toBe([['path' => '/api/cron', 'schedule' => '0 5 * * *']])
        ->and(array_map(fn (PathRule $rule): array => [$rule->from, $rule->to, $rule->status, $rule->conditional], $config->redirects))->toBe([['/old', '/new', 308, false], ['/temp', '/x', 307, false], ['/code', '/y', 301, true]])
        ->and($config->rewrites[0]->isRewrite())->toBeTrue()
        ->and($config->rewrites[0]->toHost())->toBe('api.example.com')
        ->and(array_map(fn (HeaderRule $rule): array => $rule->headers, $config->headers))->toBe([['X-Frame-Options' => 'DENY', 'Vary' => 'Accept, Cookie']])
        ->and($config->headers[0]->everyPath())->toBeTrue()
        ->and($config->functions)->toBe(['api/*.py' => 'vercel-python@4.3.0', 'api/*.ts' => null])
        ->and([$config->framework, $config->buildCommand, $config->outputDirectory, $config->legacyRoutes])->toBe(['nextjs', 'pnpm build', 'dist', 1]);
});

it('refuses files that aren’t a JSON object or are too large', function (string $content): void {
    expect(fn (): VercelConfig => VercelJson::parse($content))->toThrow(ConfigFileInvalid::class);
})->with([
    'broken' => ['{"crons": ['],
    'a list' => ['[1, 2]'],
    'too large' => [str_repeat(' ', VercelJson::MAX_BYTES + 1).'{}'],
]);

it('reads at most 1024 rules per list and says so', function (): void {
    $redirects = array_map(fn (int $n): array => ['source' => "/a{$n}", 'destination' => '/b'], range(1, VercelJson::MAX_RULES + 5));
    $config = VercelJson::parse((string) json_encode(['redirects' => $redirects]));

    expect($config->redirects)->toHaveCount(VercelJson::MAX_RULES)
        ->and($config->notes)->toBe(['vercel.json has more than 1024 redirects; launchroom read the first 1024.']);
});

it('ignores keys it doesn’t know and malformed entries', function (): void {
    $config = VercelJson::parse('{"regions": ["fra1"], "crons": "nope", "headers": [{"source": "/x", "headers": "nope"}], "redirects": [42]}');

    expect($config->crons)->toBe([])->and($config->headers)->toBe([])->and($config->redirects)->toBe([]);
});
