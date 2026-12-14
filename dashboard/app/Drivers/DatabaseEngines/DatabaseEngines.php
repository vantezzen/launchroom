<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Data\Canvas\DatabaseEngineOptionData;
use App\Data\Canvas\DatabaseFlavourOptionData;
use App\Data\Services\DatabaseSource;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Support\Databases\FlavourAvailability;
use App\Support\Images\ImageReference;
use App\Support\NextCache\NextCache;

/**
 * The typed registry of engine drivers (docs/10 §2.1).
 */
final readonly class DatabaseEngines
{
    public function __construct(
        private ConfiguredImages $images,
    ) {}

    public static function fromConfig(): self
    {
        $engines = config()->array('launchroom.database_engines');
        /** @var array<string, array<string, string>> $images */
        $images = array_map(
            static fn (mixed $engine): array => is_array($engine) && is_array($engine['images'] ?? null) ? array_filter($engine['images'], is_string(...)) : [],
            $engines,
        );
        /** @var array<string, array<string, string>> $flavours */
        $flavours = [];

        foreach ($engines as $engine) {
            foreach (is_array($engine) && is_array($engine['flavours'] ?? null) ? $engine['flavours'] : [] as $flavour => $versions) {
                foreach (is_array($versions) ? $versions : [] as $version => $reference) {
                    if (is_string($reference)) {
                        $flavours[(string) $flavour][(string) $version] = $reference;
                    }
                }
            }
        }

        return new self(new ConfiguredImages($images, $flavours));
    }

    /**
     * The digest-pinned image a database service runs: its flavour's image
     * when it has one (D132), else the engine's.
     */
    public function image(DatabaseSource $source): ImageReference
    {
        return $source->flavour instanceof DatabaseFlavour
            ? $this->images->for($source->engine, $source->version, $source->flavour)
            : $this->for($source->engine)->image($source->version);
    }

    /**
     * The command a database service starts with: the engine's, or the
     * cache settings for a Valkey or Redis cache (D155; half the size in a
     * preview).
     *
     * @return list<string>|null
     */
    public function startCommand(DatabaseSource $source, bool $preview = false): ?array
    {
        $driver = $this->for($source->engine);

        return $source->isCache() && $driver instanceof RedisCompatible
            ? $driver->cacheArgs($preview ? NextCache::PREVIEW_MEMORY_MB : NextCache::MEMORY_MB)
            : $driver->args($source->version);
    }

    /**
     * The versions a database service may run.
     *
     * @return list<string>
     */
    public function versions(DatabaseEngine $engine, ?DatabaseFlavour $flavour = null): array
    {
        return $flavour instanceof DatabaseFlavour ? $this->images->versions($engine, $flavour) : $this->for($engine)->versions();
    }

    public function for(DatabaseEngine $engine): DatabaseEngineDriver
    {
        return match ($engine) {
            DatabaseEngine::Postgres => new Postgres($this->images),
            DatabaseEngine::MySql => new MySql($this->images),
            DatabaseEngine::MariaDb => new MariaDb($this->images),
            DatabaseEngine::Redis => new Redis($this->images),
            DatabaseEngine::Valkey => new Valkey($this->images),
            DatabaseEngine::MongoDb => new MongoDb($this->images),
            DatabaseEngine::ClickHouse => new ClickHouse($this->images),
            DatabaseEngine::Meilisearch => new Meilisearch($this->images),
        };
    }

    /**
     * Every engine as the "Add database" pickers offer it; with a team, a
     * flavour its servers can't run says why (D132).
     *
     * @return list<DatabaseEngineOptionData>
     */
    public function options(?int $teamId = null): array
    {
        return array_map(fn (DatabaseEngine $engine): DatabaseEngineOptionData => DatabaseEngineOptionData::fromDriver(
            $this->for($engine),
            array_map(fn (DatabaseFlavour $flavour): DatabaseFlavourOptionData => new DatabaseFlavourOptionData(
                $flavour,
                $flavour->label(),
                $flavour->tagline(),
                $this->images->versions($engine, $flavour),
                $teamId === null ? null : FlavourAvailability::reason($flavour, $teamId),
            ), $this->images->flavours($engine)),
        ), DatabaseEngine::cases());
    }
}
