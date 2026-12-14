<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceUnsupported;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Support\Images\ImageReference;
use App\Support\Imports\SealedValues;

/**
 * Databases that are ordinary containers at the source (CapRover's
 * one-click apps, Portainer's containers, docs/25 §2.4): the engine comes
 * from the image, the logins from the image's documented variables
 * (`POSTGRES_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `MONGO_INITDB_ROOT_*`, …),
 * the dump URL from a published port when there is one, else the
 * container's private name with the platform's unlock step.
 */
final class ContainerDatabases
{
    /** Image repositories (Docker Hub names without `library/`) per engine. */
    private const array IMAGES = [
        'postgres' => SourceDatabaseEngine::Postgres,
        'bitnami/postgresql' => SourceDatabaseEngine::Postgres,
        'pgvector/pgvector' => SourceDatabaseEngine::Postgres,
        'postgis/postgis' => SourceDatabaseEngine::Postgres,
        'timescale/timescaledb' => SourceDatabaseEngine::Postgres,
        'timescale/timescaledb-ha' => SourceDatabaseEngine::Postgres,
        'mysql' => SourceDatabaseEngine::MySql,
        'bitnami/mysql' => SourceDatabaseEngine::MySql,
        'mysql/mysql-server' => SourceDatabaseEngine::MySql,
        'mariadb' => SourceDatabaseEngine::MariaDb,
        'bitnami/mariadb' => SourceDatabaseEngine::MariaDb,
        'linuxserver/mariadb' => SourceDatabaseEngine::MariaDb,
        'yobasystems/alpine-mariadb' => SourceDatabaseEngine::MariaDb,
        'mongo' => SourceDatabaseEngine::MongoDb,
        'bitnami/mongodb' => SourceDatabaseEngine::MongoDb,
        'mongodb/mongodb-community-server' => SourceDatabaseEngine::MongoDb,
        'redis' => SourceDatabaseEngine::Redis,
        'bitnami/redis' => SourceDatabaseEngine::Redis,
        'redis/redis-stack-server' => SourceDatabaseEngine::Redis,
        'valkey/valkey' => SourceDatabaseEngine::Valkey,
        'bitnami/valkey' => SourceDatabaseEngine::Valkey,
        'eqalpha/keydb' => SourceDatabaseEngine::KeyDb,
        'dragonflydb/dragonfly' => SourceDatabaseEngine::Dragonfly,
        'clickhouse/clickhouse-server' => SourceDatabaseEngine::ClickHouse,
        'yandex/clickhouse-server' => SourceDatabaseEngine::ClickHouse,
        'getmeili/meilisearch' => SourceDatabaseEngine::Meilisearch,
    ];

    /** The engine an image runs, null for anything that isn't a known database image. */
    public static function engine(?string $image): ?SourceDatabaseEngine
    {
        $reference = $image === null ? null : ImageReference::tryParse($image);

        if (! $reference instanceof ImageReference) {
            return null;
        }

        $repository = str_starts_with($reference->repository, 'library/') ? substr($reference->repository, 8) : $reference->repository;

        return self::IMAGES[$repository] ?? (str_ends_with($repository, '/dragonfly') ? SourceDatabaseEngine::Dragonfly : null);
    }

    /** The port the engine listens on inside its container. */
    public static function port(SourceDatabaseEngine $engine): int
    {
        return match ($engine) {
            SourceDatabaseEngine::Postgres => 5432,
            SourceDatabaseEngine::MySql, SourceDatabaseEngine::MariaDb => 3306,
            SourceDatabaseEngine::MongoDb => 27017,
            SourceDatabaseEngine::ClickHouse => 9000,
            SourceDatabaseEngine::Meilisearch => 7700,
            default => 6379,
        };
    }

    /**
     * A database container as a SourceDatabase. Passwords and the URL go
     * into the vault; `$publicHost`/`$publicPort` are the server's address
     * and the port it publishes the engine's port on, when it does.
     *
     * @param  array<string, string>  $env  the container's variables
     * @param  list<string>  $hostnames  how other containers reach it
     * @param  list<SourceUnsupported>  $unsupported
     */
    public static function database(
        SealedValues $values,
        string $ref,
        string $name,
        string $image,
        SourceDatabaseEngine $engine,
        array $env,
        array $hostnames,
        ?string $publicHost,
        ?int $publicPort,
        DataUnlock $unlock,
        array $unsupported = [],
    ): SourceDatabase {
        [$user, $password, $database, $rootPassword] = self::login($engine, $env);
        $users = [];

        if ($rootPassword !== null && in_array($engine, [SourceDatabaseEngine::MySql, SourceDatabaseEngine::MariaDb], true)) {
            $users[] = new SourceDatabaseUser('root', $values->seal($rootPassword));
        }

        if ($user !== null && ($user !== 'root' || $users === [])) {
            $users[] = new SourceDatabaseUser($user, $password === null ? null : $values->seal($password));
        }

        // MySQL and MariaDB dump every logical database with root, like the Dokploy reader.
        [$loginUser, $loginPassword] = $rootPassword !== null && $users !== [] && $users[0]->name === 'root' ? ['root', $rootPassword] : [$user, $password];
        $public = $publicHost !== null && $publicHost !== '' && $publicPort !== null;
        $private = $hostnames[0] ?? $name;
        $query = $engine === SourceDatabaseEngine::MongoDb ? 'authSource=admin&directConnection=true' : '';
        $scheme = match ($engine) {
            SourceDatabaseEngine::Postgres => 'postgresql',
            SourceDatabaseEngine::MySql => 'mysql',
            SourceDatabaseEngine::MariaDb => 'mariadb',
            SourceDatabaseEngine::MongoDb => 'mongodb',
            SourceDatabaseEngine::ClickHouse => 'clickhouse',
            SourceDatabaseEngine::Meilisearch => 'http',
            default => 'redis',
        };
        $logical = $engine->dumpEngine() === null || $engine === SourceDatabaseEngine::MongoDb ? null : $database;
        $url = SourceValues::url($scheme, $loginUser, $loginPassword, $public ? (string) $publicHost : $private, $public ? $publicPort : self::port($engine), $logical, $query);

        return new SourceDatabase(
            ref: $ref,
            name: $name,
            engine: $engine,
            version: SourceValues::version($image),
            image: $image,
            flavour: $engine === SourceDatabaseEngine::Postgres ? SourceValues::flavour($image) : null,
            hostnames: array_values(array_unique([...$hostnames, ...($public ? ["{$publicHost}:{$publicPort}"] : [])])),
            databases: $database === null ? [] : [$database],
            users: $users,
            access: new DataAccess(
                url: $values->seal($url),
                public: $public,
                unlock: $public ? null : $unlock,
            ),
            unsupported: $unsupported,
        );
    }

    /**
     * The login the image's variables set: user, password, logical
     * database and root password (MySQL, MariaDB), each null when unset.
     *
     * @param  array<string, string>  $env
     * @return array{?string, ?string, ?string, ?string}
     */
    public static function login(SourceDatabaseEngine $engine, array $env): array
    {
        $first = static function (string ...$keys) use ($env): ?string {
            foreach ($keys as $key) {
                if (isset($env[$key]) && trim($env[$key]) !== '') {
                    return $env[$key];
                }
            }

            return null;
        };

        return match ($engine) {
            SourceDatabaseEngine::Postgres => [
                $user = $first('POSTGRES_USER', 'POSTGRESQL_USERNAME') ?? 'postgres',
                $first('POSTGRES_PASSWORD', 'POSTGRESQL_PASSWORD'),
                $first('POSTGRES_DB', 'POSTGRESQL_DATABASE') ?? $user,
                null,
            ],
            SourceDatabaseEngine::MySql, SourceDatabaseEngine::MariaDb => [
                $first('MARIADB_USER', 'MYSQL_USER') ?? 'root',
                $first('MARIADB_PASSWORD', 'MYSQL_PASSWORD') ?? $first('MARIADB_ROOT_PASSWORD', 'MYSQL_ROOT_PASSWORD'),
                $first('MARIADB_DATABASE', 'MYSQL_DATABASE'),
                $first('MARIADB_ROOT_PASSWORD', 'MYSQL_ROOT_PASSWORD'),
            ],
            SourceDatabaseEngine::Meilisearch => [null, $first('MEILI_MASTER_KEY'), null, null],
            SourceDatabaseEngine::MongoDb => [
                $first('MONGO_INITDB_ROOT_USERNAME', 'MONGODB_ROOT_USER') ?? ($first('MONGODB_ROOT_PASSWORD') === null ? null : 'root'),
                $first('MONGO_INITDB_ROOT_PASSWORD', 'MONGODB_ROOT_PASSWORD'),
                $first('MONGO_INITDB_DATABASE', 'MONGODB_DATABASE'),
                null,
            ],
            default => [
                ($password = $first('REDIS_PASSWORD', 'VALKEY_PASSWORD')) === null ? null : 'default',
                $password,
                null,
                null,
            ],
        };
    }
}
