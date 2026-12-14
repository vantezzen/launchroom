<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\ServerPlatform;

/**
 * A variant of an engine with the same driver and credentials. pgvector and
 * PostGIS (D132) are images with extensions built in, from a pinned image of
 * their own (`launchroom.database_engines.<engine>.flavours`), with the
 * engine's volume, backups and point-in-time recovery. Cache (D155) is
 * Valkey's own image configured as a cache: a memory limit with LRU
 * eviction, nothing written to disk, nothing to back up.
 */
enum DatabaseFlavour: string
{
    case Pgvector = 'pgvector';
    case Postgis = 'postgis';
    case Cache = 'cache';

    public function engine(): DatabaseEngine
    {
        return match ($this) {
            self::Pgvector, self::Postgis => DatabaseEngine::Postgres,
            self::Cache => DatabaseEngine::Valkey,
        };
    }

    /** It runs the engine's own image with different settings (no image of its own). */
    public function usesEngineImage(): bool
    {
        return $this === self::Cache;
    }

    /** Whether it keeps data worth backing up (a cache doesn't). */
    public function keepsData(): bool
    {
        return $this !== self::Cache;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pgvector => 'pgvector',
            self::Postgis => 'PostGIS',
            self::Cache => 'Cache',
        };
    }

    /** One line for the Add database flavour cards. */
    public function tagline(): string
    {
        return match ($this) {
            self::Pgvector => 'Vector search for AI embeddings',
            self::Postgis => 'Maps and location queries',
            self::Cache => 'Keeps the most used keys in 64 MB, nothing on disk',
        };
    }

    /**
     * The only container platform its image is published for, or null for
     * every platform launchroom runs. PostGIS uses the official
     * `postgis/postgis` image, which is built for amd64 only (D132).
     */
    public function onlyPlatform(): ?string
    {
        return match ($this) {
            self::Pgvector, self::Cache => null,
            self::Postgis => ServerPlatform::AMD64,
        };
    }

    /** The extension apps turn on, `CREATE EXTENSION <name>`, if it has one. */
    public function extension(): ?string
    {
        return match ($this) {
            self::Pgvector => 'vector',
            self::Postgis => 'postgis',
            self::Cache => null,
        };
    }
}
