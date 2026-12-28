<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Data\Services\HealthcheckSettings;
use App\Enums\ConnectionStyle;
use App\Enums\Databases\PasswordChangeMode;
use App\Enums\VariableType;
use App\Support\Images\ImageReference;

/**
 * MySQL and MariaDB share the protocol, port, data directory, stops and
 * health check; they differ in images, env names, client tools and dumps
 * (D135: MariaDB is its own engine, its dumps don't restore into MySQL).
 */
abstract readonly class MySqlCompatible implements DatabaseEngineDriver
{
    public function __construct(
        private ConfiguredImages $images,
    ) {}

    /**
     * The env names of the service's own login, as the image reads them
     * and as connections reference them.
     *
     * @return array{user: string, password: string, root: string, database: string, host: string, port: string}
     */
    abstract protected function keys(): array;

    /**
     * The prefix of the Parts connection style (MYSQL_HOST, MARIADB_HOST).
     */
    abstract protected function partsPrefix(): string;

    /**
     * Driver variables only this engine's image reads.
     *
     * @return list<DriverVariable>
     */
    protected function extraVariables(): array
    {
        return [];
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
        return 3306;
    }

    public function category(): DatabaseEngineCategory
    {
        return DatabaseEngineCategory::Relational;
    }

    public function volumeMountPath(string $version): string
    {
        return '/var/lib/mysql';
    }

    public function dataDirectory(string $version): string
    {
        return $this->volumeMountPath($version);
    }

    public function variables(): array
    {
        $k = $this->keys();

        return [
            new DriverVariable($k['user'], 'app'),
            new DriverVariable($k['password'], '${{ secret(32) }}', VariableType::Secret),
            new DriverVariable($k['root'], '${{ secret(32) }}', VariableType::Secret),
            new DriverVariable($k['database'], 'app'),
            new DriverVariable($k['host'], '${{PRIVATE_HOST}}'),
            new DriverVariable($k['port'], '3306'),
            ...$this->extraVariables(),
            // mysql:// for both engines: the protocol is MySQL's, and every
            // MySQL client library and ORM (Prisma included) reads it.
            new DriverVariable('DATABASE_URL', "mysql://\${{{$k['user']}}}:\${{{$k['password']}}}@\${{PRIVATE_HOST}}:3306/\${{{$k['database']}}}"),
        ];
    }

    public function exportedKeys(): array
    {
        $k = $this->keys();

        return ['DATABASE_URL', $k['host'], $k['port'], $k['user'], $k['password'], $k['database']];
    }

    public function exportedKey(ConnectionPart $part): ?string
    {
        $k = $this->keys();

        return match ($part) {
            ConnectionPart::Url => 'DATABASE_URL',
            ConnectionPart::Host => $k['host'],
            ConnectionPart::Port => $k['port'],
            ConnectionPart::User => $k['user'],
            ConnectionPart::Password => $k['password'],
            ConnectionPart::Database => $k['database'],
            ConnectionPart::NativePort => null,
        };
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
        $k = $this->keys();
        $prefix = $this->partsPrefix();

        return match ($style) {
            ConnectionStyle::Url => ['DATABASE_URL' => "\${{{$slug}.DATABASE_URL}}"],
            // Laravel's `mysql` connection talks to MariaDB too and exists in
            // every Laravel version (the `mariadb` one only since 11).
            ConnectionStyle::Laravel => [
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => "\${{{$slug}.{$k['host']}}}",
                'DB_PORT' => "\${{{$slug}.{$k['port']}}}",
                'DB_DATABASE' => "\${{{$slug}.{$k['database']}}}",
                'DB_USERNAME' => "\${{{$slug}.{$k['user']}}}",
                'DB_PASSWORD' => "\${{{$slug}.{$k['password']}}}",
            ],
            ConnectionStyle::Parts => [
                "{$prefix}_HOST" => "\${{{$slug}.{$k['host']}}}",
                "{$prefix}_PORT" => "\${{{$slug}.{$k['port']}}}",
                "{$prefix}_USER" => "\${{{$slug}.{$k['user']}}}",
                "{$prefix}_PASSWORD" => "\${{{$slug}.{$k['password']}}}",
                "{$prefix}_DATABASE" => "\${{{$slug}.{$k['database']}}}",
            ],
            // Only Valkey and Redis hold a Next.js cache (D155).
            ConnectionStyle::NextCache, ConnectionStyle::Api, ConnectionStyle::Smtp => [],
        };
    }

    public function health(): HealthcheckSettings
    {
        return HealthcheckSettings::tcp(startPeriodSeconds: 90, intervalSeconds: 10, failureThreshold: 6);
    }

    public function capabilities(): array
    {
        return ['CHOWN', 'SETUID', 'SETGID', 'DAC_OVERRIDE', 'FOWNER'];
    }

    public function stopSignal(): string
    {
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
        return null;
    }

    public function passwordChange(): PasswordChange
    {
        return new PasswordChange($this->keys()['password'], PasswordChangeMode::Both);
    }

    public function phpExtension(): string
    {
        return 'pdo_mysql';
    }

    public function exportFileExtension(): string
    {
        return 'sql.gz';
    }

    public function restorable(): bool
    {
        return true;
    }

    public function pointInTimeRecoveryFrom(): null
    {
        return null;
    }

    public function remoteAccess(): null
    {
        return null;
    }
}
