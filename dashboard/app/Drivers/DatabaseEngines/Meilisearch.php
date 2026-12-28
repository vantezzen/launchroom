<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Data\Services\HealthcheckSettings;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\HealthcheckType;
use App\Enums\RemoteAccess\RemoteAccessProtocol;
use App\Enums\VariableType;
use App\Support\Images\ImageReference;
use App\Support\Variables\MeilisearchKeys;

/**
 * Meilisearch (D161): a search engine run and backed up like a database.
 * The master key is generated per environment and stays with the service;
 * apps get two API keys derived from it (MeilisearchKeys): a search-only
 * key for browsers and an admin key for indexing. launchroomd creates both
 * keys through the keys API once the container runs (WorkloadSpec.meilisearch).
 *
 * The image's ENTRYPOINT is `tini --` with `sh -c /bin/meilisearch`:
 * replaced by the binary itself, so Meilisearch is PID 1 and gets the stop
 * signal (D42). It exits at once on SIGINT and ignores SIGTERM as PID 1.
 * Its data is LMDB, which stays consistent through any stop.
 */
final readonly class Meilisearch implements DatabaseEngineDriver
{
    public const string MOUNT_PATH = '/meili_data';

    public function __construct(
        private ConfiguredImages $images,
    ) {}

    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::Meilisearch;
    }

    public function category(): DatabaseEngineCategory
    {
        return DatabaseEngineCategory::Search;
    }

    public function versions(): array
    {
        return $this->images->versions($this->engine());
    }

    public function defaultVersion(): string
    {
        return $this->images->defaultVersion($this->engine());
    }

    public function image(string $version): ImageReference
    {
        return $this->images->for($this->engine(), $version);
    }

    public function port(): int
    {
        return 7700;
    }

    public function volumeMountPath(string $version): string
    {
        return self::MOUNT_PATH;
    }

    public function dataDirectory(string $version): string
    {
        return self::MOUNT_PATH;
    }

    public function variables(): array
    {
        return [
            new DriverVariable('MEILI_MASTER_KEY', '${{ secret(32) }}', VariableType::Secret),
            new DriverVariable('MEILI_ENV', 'production'),
            new DriverVariable('MEILI_NO_ANALYTICS', 'true'),
            new DriverVariable('MEILI_DB_PATH', self::MOUNT_PATH.'/data.ms'),
            new DriverVariable('MEILI_DUMP_DIR', self::MOUNT_PATH.'/dumps'),
            new DriverVariable('MEILI_PRIVATE_HOST', '${{PRIVATE_HOST}}'),
            new DriverVariable('MEILI_PORT', '7700'),
            new DriverVariable('MEILI_HOST', 'http://${{PRIVATE_HOST}}:7700'),
            new DriverVariable('MEILI_SEARCH_KEY', '${{ meilisearch_key("search", MEILI_MASTER_KEY) }}', VariableType::Secret),
            new DriverVariable('MEILI_ADMIN_KEY', '${{ meilisearch_key("admin", MEILI_MASTER_KEY) }}', VariableType::Secret),
        ];
    }

    public function exportedKeys(): array
    {
        return ['MEILI_HOST', 'MEILI_PRIVATE_HOST', 'MEILI_PORT', 'MEILI_SEARCH_KEY', 'MEILI_ADMIN_KEY', 'MEILI_MASTER_KEY'];
    }

    public function exportedKey(ConnectionPart $part): ?string
    {
        return match ($part) {
            ConnectionPart::Url => 'MEILI_HOST',
            ConnectionPart::Host => 'MEILI_PRIVATE_HOST',
            ConnectionPart::Port => 'MEILI_PORT',
            ConnectionPart::Password => 'MEILI_ADMIN_KEY',
            ConnectionPart::NativePort, ConnectionPart::User, ConnectionPart::Database => null,
        };
    }

    public function imageEnvAliases(): array
    {
        return [
            'password' => ['MEILI_MASTER_KEY'],
        ];
    }

    public function nativeSchemes(): array
    {
        return [];
    }

    public function urlQuery(): array
    {
        return [];
    }

    /**
     * The admin key indexes and changes settings (Laravel Scout,
     * meilisearch-rails, the JS and Python clients); the search key is the
     * one a browser may see (InstantSearch). The master key is never
     * injected: it only manages keys.
     */
    public function connectionVariables(ConnectionStyle $style, string $slug): array
    {
        $host = "\${{{$slug}.MEILI_HOST}}";
        $admin = "\${{{$slug}.MEILI_ADMIN_KEY}}";
        $search = "\${{{$slug}.MEILI_SEARCH_KEY}}";

        return match ($style) {
            ConnectionStyle::Url => [
                'MEILI_HOST' => $host,
                'MEILI_API_KEY' => $admin,
                'MEILI_SEARCH_KEY' => $search,
                'MEILISEARCH_HOST' => $host,
                'MEILISEARCH_API_KEY' => $admin,
                'MEILISEARCH_SEARCH_KEY' => $search,
            ],
            // Laravel Scout reads SCOUT_DRIVER, MEILISEARCH_HOST and MEILISEARCH_KEY.
            ConnectionStyle::Laravel => [
                'SCOUT_DRIVER' => 'meilisearch',
                'MEILISEARCH_HOST' => $host,
                'MEILISEARCH_KEY' => $admin,
                'MEILISEARCH_SEARCH_KEY' => $search,
            ],
            ConnectionStyle::Parts => [
                'MEILISEARCH_HOST' => $host,
                'MEILISEARCH_KEY' => $admin,
                'MEILISEARCH_API_KEY' => $admin,
                'MEILISEARCH_SEARCH_KEY' => $search,
            ],
            ConnectionStyle::NextCache, ConnectionStyle::Api, ConnectionStyle::Smtp => [],
        };
    }

    public function health(): HealthcheckSettings
    {
        // /health answers 200 without a key once the server serves; a dump
        // import at start finishes before it listens.
        return new HealthcheckSettings(HealthcheckType::Http, path: '/health', expectStatus: '200', startPeriodSeconds: 60, intervalSeconds: 10, failureThreshold: 5);
    }

    public function capabilities(): array
    {
        // Runs as root in its own volume; no entrypoint chown or user switch.
        return [];
    }

    public function stopSignal(): string
    {
        return 'SIGINT';
    }

    public function stopTimeout(): string
    {
        return '60s';
    }

    public function entrypoint(): array
    {
        return ['/bin/meilisearch'];
    }

    public function args(string $version): ?array
    {
        // With the entrypoint replaced, Docker doesn't append the image's CMD.
        return null;
    }

    public function client(): ?string
    {
        return null;
    }

    public function passwordChange(): ?PasswordChange
    {
        return null;
    }

    public function phpExtension(): ?string
    {
        return null;
    }

    public function exportFileExtension(): string
    {
        return 'dump';
    }

    public function importFormat(): DumpImport
    {
        return new DumpImport(
            engine: $this->engine(),
            formats: ['meilisearch_dump'],
            formatsHint: 'a Meilisearch dump (.dump)',
            urlSchemes: [],
            urlExample: '',
            objects: 'indexes',
            urlNeedsDatabase: false,
        );
    }

    public function restorable(): bool
    {
        return true;
    }

    public function pointInTimeRecoveryFrom(): null
    {
        return null;
    }

    public function remoteAccess(): ?RemoteAccessProtocol
    {
        return null;
    }

    /**
     * The keys launchroomd creates (WorkloadSpec.meilisearch.keys).
     *
     * @return list<array{uid: string, access: string}>
     */
    public static function keys(): array
    {
        return array_map(static fn (string $access): array => ['uid' => MeilisearchKeys::uid($access), 'access' => $access], MeilisearchKeys::ACCESS);
    }
}
