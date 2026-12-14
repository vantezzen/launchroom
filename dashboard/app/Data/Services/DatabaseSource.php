<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\ServiceSourceType;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * An engine driver and a major version (docs/04 §10), optionally a flavour:
 * the engine's image with extensions built in (D132, pgvector, PostGIS).
 */
final class DatabaseSource extends Data implements ServiceSource
{
    /** A major, optionally with a minor version ("16", "8.0"). */
    public const string VERSION = '/^[0-9]{1,3}(?:\.[0-9]{1,3})?$/D';

    public function __construct(
        public DatabaseEngine $engine,
        #[Regex(self::VERSION)]
        public string $version,
        public ?DatabaseFlavour $flavour = null,
    ) {}

    /**
     * Without `flavour` when there is none, so sources stored before D132
     * compare equal to the same source today.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        /** @var array<string, mixed> $array */
        $array = parent::toArray();

        if (! $this->flavour instanceof DatabaseFlavour) {
            unset($array['flavour']);
        }

        return $array;
    }

    /** `PostgreSQL 17`, `PostgreSQL 17 with pgvector`, `Valkey 8.1 cache`. */
    public function label(): string
    {
        return $this->engine->label().' '.$this->version.match (true) {
            $this->flavour === DatabaseFlavour::Cache => ' cache',
            $this->flavour instanceof DatabaseFlavour => ' with '.$this->flavour->label(),
            default => '',
        };
    }

    /** A cache (D155): nothing on disk, nothing to back up. */
    public function isCache(): bool
    {
        return $this->flavour === DatabaseFlavour::Cache;
    }

    public function type(): ServiceSourceType
    {
        return ServiceSourceType::Database;
    }
}
