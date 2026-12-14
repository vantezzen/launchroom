<?php

declare(strict_types=1);

use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Drivers\DatabaseEngines\Meilisearch;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Support\Variables\GeneratedValues;
use App\Support\Variables\MeilisearchKeys;

test('launchroom’s Meilisearch keys are the HMAC of their fixed uids, as Meilisearch derives them (D161)', function (): void {
    // Checked against Meilisearch 1.60: its Default Search API Key under this master key.
    expect(hash_hmac('sha256', '586dad4d-8f92-43ff-b4df-86d0214c7fae', 'masterKey1234567890abcdef'))
        ->toBe('36d910c717a21c0c2810bea168412b9ec0482c9654cf96c8fa64736a0c3e9503')
        ->and(MeilisearchKeys::key('search', 'masterKey1234567890abcdef'))->toBe(hash_hmac('sha256', MeilisearchKeys::uid('search'), 'masterKey1234567890abcdef'))
        ->and(MeilisearchKeys::key('search', 'masterKey1234567890abcdef'))->not->toBe(MeilisearchKeys::key('admin', 'masterKey1234567890abcdef'))
        ->and(fn (): string => MeilisearchKeys::key('search', 'short'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): string => MeilisearchKeys::uid('owner'))->toThrow(InvalidArgumentException::class);
});

test('meilisearch_key() is a signed generator derived from the master key', function (): void {
    $generator = GeneratedValues::sole('${{ meilisearch_key("admin", MEILI_MASTER_KEY) }}');

    expect($generator)->toBe('meilisearch_key("admin",MEILI_MASTER_KEY)')
        ->and(GeneratedValues::signingKey($generator))->toBe('MEILI_MASTER_KEY')
        ->and(GeneratedValues::evaluate('${{ meilisearch_key("search", MEILI_MASTER_KEY) }}', static fn (string $key): ?string => $key === 'MEILI_MASTER_KEY' ? 'masterKey1234567890abcdef' : null))
        ->toBe(MeilisearchKeys::key('search', 'masterKey1234567890abcdef'))
        ->and(fn (): string => GeneratedValues::evaluate('${{ meilisearch_key("search", MEILI_MASTER_KEY) }}'))->toThrow(InvalidArgumentException::class)
        ->and(GeneratedValues::isFunction('meilisearch_key("owner", X)'))->toBeFalse();
});

test('the driver pins Meilisearch images, stops it with SIGINT as PID 1 and injects keys by framework', function (): void {
    $driver = DatabaseEngines::fromConfig()->for(DatabaseEngine::Meilisearch);

    expect($driver->versions())->toBe(['1.60', '1.59'])
        ->and($driver->image('1.60')->isPinned())->toBeTrue()
        ->and($driver->entrypoint())->toBe(['/bin/meilisearch'])
        ->and($driver->stopSignal())->toBe('SIGINT')
        ->and($driver->health()->path)->toBe('/health')
        ->and($driver->volumeMountPath('1.60'))->toBe('/meili_data')
        ->and($driver->importFormat()->urlSchemes)->toBe([]);

    $laravel = $driver->connectionVariables(ConnectionStyle::Laravel, 'search');
    expect($laravel)->toMatchArray(['SCOUT_DRIVER' => 'meilisearch', 'MEILISEARCH_HOST' => '${{search.MEILI_HOST}}', 'MEILISEARCH_KEY' => '${{search.MEILI_ADMIN_KEY}}']);

    foreach (ConnectionStyle::cases() as $style) {
        expect(implode(' ', $driver->connectionVariables($style, 'search')))->not->toContain('MEILI_MASTER_KEY');
    }

    expect(Meilisearch::keys())->toBe([
        ['uid' => '6c61756e-6368-4000-8000-000000000001', 'access' => 'search'],
        ['uid' => '6c61756e-6368-4000-8000-000000000002', 'access' => 'admin'],
    ]);
});
