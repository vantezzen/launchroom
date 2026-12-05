<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

use App\Enums\Imports\ReferencePart;

/**
 * What a Railway reference reads (docs/25 §3.1): the planner never parses
 * `${{Postgres.PGPASSWORD}}`, the reader names the part. Database template
 * variables map to connection parts, Railway's own address variables to the
 * private or public host and port; any other variable is read by its key.
 * Railway variables without a launchroom counterpart (the TCP proxy's
 * domain and port, the environment's name) can't be kept as references.
 */
final class RailwayReferences
{
    private const array DATABASE_PARTS = [
        'url' => ['DATABASE_URL', 'DATABASE_PRIVATE_URL', 'DATABASE_PUBLIC_URL', 'MYSQL_URL', 'MYSQL_PUBLIC_URL', 'MARIADB_PRIVATE_URL', 'MARIADB_PUBLIC_URL', 'MONGO_URL', 'MONGO_PUBLIC_URL', 'REDIS_URL', 'REDIS_PRIVATE_URL', 'REDIS_PUBLIC_URL', 'VALKEY_URL', 'VALKEY_PUBLIC_URL', 'CLICKHOUSE_URL'],
        'host' => ['PGHOST', 'MYSQLHOST', 'MARIADB_HOST', 'MONGOHOST', 'REDISHOST', 'VALKEY_HOST', 'RAILWAY_PRIVATE_DOMAIN'],
        'port' => ['PGPORT', 'MYSQLPORT', 'MARIADB_PORT', 'MONGOPORT', 'REDISPORT', 'VALKEY_PORT'],
        'user' => ['PGUSER', 'POSTGRES_USER', 'MYSQLUSER', 'MYSQL_USER', 'MARIADB_USER', 'MONGOUSER', 'MONGO_INITDB_ROOT_USERNAME', 'REDISUSER', 'VALKEY_USER', 'CLICKHOUSE_USER'],
        'password' => ['PGPASSWORD', 'POSTGRES_PASSWORD', 'MYSQLPASSWORD', 'MYSQL_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'MARIADB_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'MONGOPASSWORD', 'MONGO_INITDB_ROOT_PASSWORD', 'REDISPASSWORD', 'REDIS_PASSWORD', 'VALKEY_PASSWORD', 'CLICKHOUSE_PASSWORD'],
        'database' => ['PGDATABASE', 'POSTGRES_DB', 'MYSQLDATABASE', 'MYSQL_DATABASE', 'MARIADB_DATABASE', 'MONGO_INITDB_DATABASE', 'CLICKHOUSE_DB'],
    ];

    /**
     * The part `$key` reads from its target: a database (`$database`), a
     * service, or the variable's own service. Null when it can't be kept.
     */
    public static function part(string $key, bool $database): ?ReferencePart
    {
        if ($database) {
            foreach (self::DATABASE_PARTS as $part => $keys) {
                if (in_array($key, $keys, true)) {
                    return ReferencePart::from($part);
                }
            }
        }

        return match ($key) {
            'RAILWAY_PRIVATE_DOMAIN' => ReferencePart::PrivateHost,
            'RAILWAY_PUBLIC_DOMAIN' => ReferencePart::PublicHost,
            'PORT' => ReferencePart::Port,
            default => str_starts_with($key, 'RAILWAY_') ? null : ReferencePart::Value,
        };
    }
}
