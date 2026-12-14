<?php

declare(strict_types=1);

namespace App\Enums\Imports;

use App\Enums\DatabaseEngine;

/**
 * A database engine as the source names it (docs/25 §4). Engines launchroom
 * doesn't manage map to the nearest one it does (KeyDB and
 * Dragonfly → Valkey) or to none (SQLite, libSQL).
 */
enum SourceDatabaseEngine: string
{
    case Postgres = 'postgres';
    case MySql = 'mysql';
    case MariaDb = 'mariadb';
    case MongoDb = 'mongodb';
    case Redis = 'redis';
    case Valkey = 'valkey';
    case KeyDb = 'keydb';
    case Dragonfly = 'dragonfly';
    case ClickHouse = 'clickhouse';
    case Meilisearch = 'meilisearch';
    case Sqlite = 'sqlite';
    case LibSql = 'libsql';

    public function label(): string
    {
        return match ($this) {
            self::Postgres => 'PostgreSQL',
            self::MySql => 'MySQL',
            self::MariaDb => 'MariaDB',
            self::MongoDb => 'MongoDB',
            self::Redis => 'Redis',
            self::Valkey => 'Valkey',
            self::KeyDb => 'KeyDB',
            self::Dragonfly => 'Dragonfly',
            self::ClickHouse => 'ClickHouse',
            self::Meilisearch => 'Meilisearch',
            self::Sqlite => 'SQLite',
            self::LibSql => 'libSQL',
        };
    }

    /** The managed engine it becomes, or null when launchroom has none. */
    public function managed(): ?DatabaseEngine
    {
        return match ($this) {
            self::Postgres => DatabaseEngine::Postgres,
            self::MySql => DatabaseEngine::MySql,
            self::MariaDb => DatabaseEngine::MariaDb,
            self::MongoDb => DatabaseEngine::MongoDb,
            self::Redis => DatabaseEngine::Redis,
            self::Valkey, self::KeyDb, self::Dragonfly => DatabaseEngine::Valkey,
            self::ClickHouse => DatabaseEngine::ClickHouse,
            self::Meilisearch => DatabaseEngine::Meilisearch,
            self::Sqlite, self::LibSql => null,
        };
    }

    /**
     * The `db_import` engine that dumps from it (D55: the source's dump
     * tool), or null when its data isn't copied (caches start empty).
     */
    public function dumpEngine(): ?string
    {
        return match ($this) {
            self::Postgres => 'postgres',
            self::MySql => 'mysql',
            self::MariaDb => 'mariadb',
            self::MongoDb => 'mongodb',
            default => null,
        };
    }

    /** Redis-like engines: used as caches, so they start empty unless the data must survive. */
    public function isCache(): bool
    {
        return in_array($this, [self::Redis, self::Valkey, self::KeyDb, self::Dragonfly], true);
    }
}
