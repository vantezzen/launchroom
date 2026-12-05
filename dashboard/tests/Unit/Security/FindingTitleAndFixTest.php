<?php

declare(strict_types=1);

use App\Enums\Security\Severity;
use App\Support\Security\FindingFix;
use App\Support\Security\FindingTitle;

/*
| A finding's plain title and its "How to fix" step (docs/22 §9.3, D125).
*/

test('the title names the product, what it does to the service and the severity', function (string $package, array $cwe, Severity $severity, string $title): void {
    expect(FindingTitle::for($package, $cwe, 'clickhouse', $severity))->toBe($title);
})->with([
    'OpenSSL crash' => ['libssl3', ['CWE-476', 'CWE-400'], Severity::Medium, 'OpenSSL bug can crash clickhouse (medium)'],
    'code execution first' => ['lodash', ['CWE-400', 'CWE-94'], Severity::Critical, 'lodash bug lets attackers run code in clickhouse (critical)'],
    'Next.js authorization' => ['next', ['CWE-285'], Severity::High, 'Next.js bug lets attackers skip clickhouse’s access checks (high)'],
    'cross-site scripting' => ['react-dom', ['cwe-79'], Severity::Low, 'React bug can inject scripts into clickhouse’s pages (low)'],
    'no mapped weakness' => ['php8.3-fpm', ['CWE-1'], Severity::High, 'PHP vulnerability in clickhouse (high)'],
    'no severity published' => ['glibc', [], Severity::Unknown, 'glibc vulnerability in clickhouse'],
    'Go module path' => ['github.com/dunglas/frankenphp', ['CWE-22'], Severity::High, 'FrankenPHP bug can expose files in clickhouse (high)'],
    'Go standard library' => ['stdlib', ['CWE-770'], Severity::Medium, 'Go bug can crash clickhouse (medium)'],
]);

test('product names fall back to the package name', function (): void {
    expect(FindingTitle::product('left-pad'))->toBe('left-pad')
        ->and(FindingTitle::product('libcurl4'))->toBe('curl')
        ->and(FindingTitle::product('nodejs'))->toBe('Node.js')
        ->and(FindingTitle::product('golang.org/x/net'))->toBe('net');
});

test('an image service is fixed by a redeploy, other images by a newer version', function (): void {
    $image = FindingFix::for('deb', 'libssl3', '3.0.17', builtImage: false, serviceKind: 'image', service: 'clickhouse', lockfile: null);
    $database = FindingFix::for('deb', 'libssl3', '3.0.17', builtImage: false, serviceKind: 'database', service: 'postgres', lockfile: null);

    expect($image->kind)->toBe('redeploy')
        ->and($image->text)->toBe('Redeploy clickhouse to pull its image again. Once the image’s maintainers ship libssl3 3.0.17, that brings the fix.')
        ->and($database->kind)->toBe('new_image')
        ->and($database->text)->toContain('newer postgres image that includes libssl3 3.0.17');
});

test('a built app updates a library in its lockfile, with its package manager’s command', function (string $ecosystem, string $package, ?string $lockfile, ?string $command): void {
    $fix = FindingFix::for($ecosystem, $package, '2.0.1', builtImage: true, serviceKind: 'app', service: 'api', lockfile: $lockfile);

    expect($fix->kind)->toBe('update_dependency')
        ->and($fix->command)->toBe($command)
        ->and($fix->text)->toBe("Update {$package} to 2.0.1 or newer in ".($lockfile === null ? 'your dependencies' : basename($lockfile)).', then push the change and deploy it.');
})->with([
    'npm' => ['npm', 'next', 'package-lock.json', 'npm install next@2.0.1'],
    'pnpm' => ['npm', 'next', 'web/pnpm-lock.yaml', 'pnpm add next@2.0.1'],
    'yarn' => ['npm', 'next', 'yarn.lock', 'yarn add next@2.0.1'],
    'poetry' => ['pypi', 'django', 'poetry.lock', 'poetry add "django>=2.0.1"'],
    'pip' => ['pypi', 'django', null, 'pip install "django>=2.0.1"'],
    'composer' => ['packagist', 'guzzlehttp/guzzle', 'composer.lock', 'composer require "guzzlehttp/guzzle:^2.0.1"'],
    'go' => ['go', 'golang.org/x/net', 'go.sum', 'go get golang.org/x/net@v2.0.1'],
    'maven has no one-liner' => ['maven', 'log4j-core', null, null],
]);

test('an operating system package of a built app comes with a newer base image; no fix and fixed say so', function (): void {
    expect(FindingFix::for('apk', 'nodejs', '22.12.0', builtImage: true, serviceKind: 'app', service: 'web', lockfile: null)->kind)->toBe('rebuild')
        ->and(FindingFix::for('go', 'stdlib', '1.24.2', builtImage: true, serviceKind: 'app', service: 'web', lockfile: null)->kind)->toBe('rebuild')
        ->and(FindingFix::for('npm', 'next', null, builtImage: true, serviceKind: 'app', service: 'web', lockfile: null)->text)
        ->toBe('No fixed version of next yet. launchroom checks every day and shows the update here once there is one.')
        ->and(FindingFix::for('npm', 'next', '15.5.24', builtImage: true, serviceKind: 'app', service: 'web', lockfile: null, resolved: true)->kind)->toBe('fixed');
});
