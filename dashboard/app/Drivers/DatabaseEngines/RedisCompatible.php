<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Data\Services\HealthcheckSettings;
use App\Enums\ConnectionStyle;
use App\Enums\Databases\PasswordChangeMode;
use App\Enums\RemoteAccess\RemoteAccessProtocol;
use App\Enums\VariableType;
use App\Support\Images\ImageReference;
use App\Support\NextCache\NextCache;

/**
 * Redis and Valkey share everything but the image and binary names.
 *
 * Neither image reads a password from the environment, and a password in
 * argv would be plaintext in the (unsealed) NodeState. So the driver-owned,
 * fixed args feed `requirepass` through stdin (`<server> -` reads its config
 * from stdin) from the sealed REDIS_PASSWORD env, re-entering the image
 * entrypoint so it still drops privileges. No user input reaches this string.
 */
abstract readonly class RedisCompatible implements DatabaseEngineDriver
{
    public function __construct(
        private ConfiguredImages $images,
    ) {}

    abstract protected function binary(): string;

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
        return 6379;
    }

    public function category(): DatabaseEngineCategory
    {
        return DatabaseEngineCategory::KeyValue;
    }

    public function volumeMountPath(string $version): string
    {
        return '/data';
    }

    public function dataDirectory(string $version): string
    {
        return $this->volumeMountPath($version);
    }

    public function variables(): array
    {
        return [
            new DriverVariable('REDIS_PASSWORD', '${{ secret(32) }}', VariableType::Secret),
            new DriverVariable('REDISCLI_AUTH', '${{REDIS_PASSWORD}}'),
            new DriverVariable('REDIS_HOST', '${{PRIVATE_HOST}}'),
            new DriverVariable('REDIS_PORT', '6379'),
            new DriverVariable('REDIS_URL', 'redis://default:${{REDIS_PASSWORD}}@${{PRIVATE_HOST}}:6379'),
        ];
    }

    public function exportedKeys(): array
    {
        return ['REDIS_URL', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD'];
    }

    public function exportedKey(ConnectionPart $part): ?string
    {
        return match ($part) {
            ConnectionPart::Url => 'REDIS_URL',
            ConnectionPart::Host => 'REDIS_HOST',
            ConnectionPart::Port => 'REDIS_PORT',
            ConnectionPart::Password => 'REDIS_PASSWORD',
            ConnectionPart::User => null,
            ConnectionPart::Database => null,
            ConnectionPart::NativePort => null,
        };
    }

    public function imageEnvAliases(): array
    {
        return ['password' => ['REDIS_PASSWORD']];
    }

    public function nativeSchemes(): array
    {
        return [];
    }

    public function urlQuery(): array
    {
        return [];
    }

    public function connectionVariables(ConnectionStyle $style, string $slug): array
    {
        return match ($style) {
            ConnectionStyle::Url => ['REDIS_URL' => "\${{{$slug}.REDIS_URL}}"],
            ConnectionStyle::Laravel, ConnectionStyle::Parts => [
                'REDIS_HOST' => "\${{{$slug}.REDIS_HOST}}",
                'REDIS_PORT' => "\${{{$slug}.REDIS_PORT}}",
                'REDIS_PASSWORD' => "\${{{$slug}.REDIS_PASSWORD}}",
            ],
            // The launchroom Next.js adapter's shared cache (D155): turned on
            // at build, the URL read at runtime.
            ConnectionStyle::NextCache => [
                NextCache::BUILD_VARIABLE => NextCache::BUILD_VALUE,
                NextCache::URL_VARIABLE => "\${{{$slug}.REDIS_URL}}",
            ],
            ConnectionStyle::Api, ConnectionStyle::Smtp => [],
        };
    }

    public function health(): HealthcheckSettings
    {
        return HealthcheckSettings::tcp(startPeriodSeconds: 20, intervalSeconds: 5, failureThreshold: 5);
    }

    public function capabilities(): array
    {
        return ['CHOWN', 'SETUID', 'SETGID', 'DAC_OVERRIDE', 'FOWNER'];
    }

    public function stopSignal(): string
    {
        // Saves the dataset (and fsyncs the AOF) before exiting.
        return 'SIGTERM';
    }

    public function stopTimeout(): string
    {
        return '60s';
    }

    public function entrypoint(): ?array
    {
        return null;
    }

    public function args(string $version): ?array
    {
        $binary = $this->binary();

        return ['sh', '-c', "exec docker-entrypoint.sh {$binary} - --appendonly yes <<EOF\nrequirepass \$REDIS_PASSWORD\nEOF\n"];
    }

    /**
     * The cache flavour (D155): the same password handling, a memory limit
     * with LRU eviction over every key, and nothing written to disk (no RDB
     * snapshots, no AOF). Fixed values, no user input.
     *
     * @return list<string>
     */
    public function cacheArgs(int $maxMemoryMb): array
    {
        $binary = $this->binary();

        return ['sh', '-c', "exec docker-entrypoint.sh {$binary} - --maxmemory {$maxMemoryMb}mb --maxmemory-policy allkeys-lru --save '' --appendonly no <<EOF\nrequirepass \$REDIS_PASSWORD\nEOF\n"];
    }

    public function client(): ?string
    {
        return str_replace('-server', '-cli', $this->binary());
    }

    public function passwordChange(): PasswordChange
    {
        return new PasswordChange('REDIS_PASSWORD', PasswordChangeMode::BothUntilRestart);
    }

    public function phpExtension(): ?string
    {
        return 'redis';
    }

    public function exportFileExtension(): string
    {
        return 'rdb';
    }

    /**
     * An RDB file, or a redis:// / rediss:// source that launchroomd copies
     * with a replication snapshot or key by key (docs/14 §12.3). Every
     * database of the source is copied, so the URL needs no path.
     */
    public function importFormat(): DumpImport
    {
        return new DumpImport(
            engine: $this->engine(),
            formats: ['redis_rdb'],
            formatsHint: 'An RDB file (dump.rdb), optionally gzipped',
            urlSchemes: ['redis', 'rediss'],
            urlExample: 'rediss://default:password@cache.example.com:6379',
            objects: 'keys',
            urlNeedsDatabase: false,
            versionChecked: false,
        );
    }

    public function restorable(): bool
    {
        return false;
    }

    public function pointInTimeRecoveryFrom(): null
    {
        return null;
    }

    public function remoteAccess(): ?RemoteAccessProtocol
    {
        return RemoteAccessProtocol::Redis;
    }
}
