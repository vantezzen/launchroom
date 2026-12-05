<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\ServerPlatform;

/**
 * An engine image with extensions built in (D132): the same driver, the same
 * credentials, volume, backups and point-in-time recovery, from a pinned
 * image of its own (`launchroom.database_engines.<engine>.flavours`).
 */
enum DatabaseFlavour: string
{
    case Pgvector = 'pgvector';
    case Postgis = 'postgis';

    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::Postgres;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pgvector => 'pgvector',
            self::Postgis => 'PostGIS',
        };
    }

    /** One line for the Add database flavour cards. */
    public function tagline(): string
    {
        return match ($this) {
            self::Pgvector => 'Vector search for AI embeddings',
            self::Postgis => 'Maps and location queries',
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
            self::Pgvector => null,
            self::Postgis => ServerPlatform::AMD64,
        };
    }

    /** The extension apps turn on, `CREATE EXTENSION <name>`. */
    public function extension(): string
    {
        return match ($this) {
            self::Pgvector => 'vector',
            self::Postgis => 'postgis',
        };
    }
}
