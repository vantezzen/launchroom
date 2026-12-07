<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\SameHostTarget;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceVolumeKind;
use App\Support\Protocol\Grammar;

/**
 * What a same-server copy reads (D142, docs/25 §4.6): the container (or
 * swarm service) name and port launchroomd looks for, and the Docker
 * volume name of a volume. Only names: launchroomd resolves them among the
 * old platform's containers and volumes itself.
 */
final class SameHostRules
{
    /** Sources whose volume names are the Docker volumes on the server. */
    private const array VOLUME_NAMES = [ImportSourceKind::DockerHost, ImportSourceKind::Dokploy, ImportSourceKind::Coolify, ImportSourceKind::Portainer];

    /** CapRover runs a database as the swarm service `srv-captain--<app>`. */
    private const string CAPROVER_SERVICE = 'srv-captain--';

    /**
     * The database's container name and port on $server, null when the
     * source names no container launchroom can look for.
     */
    public static function target(SourceDatabase $database, ?ConnectionString $url, ImportSourceKind $source, string $server): ?SameHostTarget
    {
        $names = array_values(array_filter($database->hostnames, static fn (string $host): bool => preg_match(Grammar::FOREIGN_OBJECT_NAME, $host) === 1 && ! str_contains($host, '.')));

        if ($source === ImportSourceKind::CapRover) {
            $names = array_values(array_filter($names, static fn (string $host): bool => str_starts_with($host, self::CAPROVER_SERVICE)));
        }

        $name = $names[0] ?? null;

        if ($name === null) {
            return null;
        }

        $port = $url instanceof ConnectionString && $url->host === $name && $url->port !== null ? $url->port : self::port($database->engine);

        return $port === null ? null : new SameHostTarget($server, $name, $port);
    }

    /** The Docker volume a source volume is on the server, null when it isn't one. */
    public static function volume(SourceVolume $volume, ImportSourceKind $source): ?string
    {
        if ($volume->kind !== SourceVolumeKind::Volume || ! in_array($source, self::VOLUME_NAMES, true)) {
            return null;
        }

        return preg_match(Grammar::FOREIGN_OBJECT_NAME, $volume->name) === 1 ? $volume->name : null;
    }

    /** The port an engine's official image listens on. */
    private static function port(SourceDatabaseEngine $engine): ?int
    {
        return match ($engine) {
            SourceDatabaseEngine::Postgres => 5432,
            SourceDatabaseEngine::MySql, SourceDatabaseEngine::MariaDb => 3306,
            SourceDatabaseEngine::MongoDb => 27017,
            SourceDatabaseEngine::Redis, SourceDatabaseEngine::Valkey, SourceDatabaseEngine::KeyDb, SourceDatabaseEngine::Dragonfly => 6379,
            default => null,
        };
    }
}
