<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Drivers\DatabaseEngines\DatabaseEngineCategory;
use App\Drivers\DatabaseEngines\DatabaseEngineDriver;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use Spatie\LaravelData\Data;

/**
 * An engine the "Add database" form offers, with its versions.
 */
final class DatabaseEngineOptionData extends Data
{
    /**
     * @param  list<string>  $versions
     * @param  list<string>  $provides  every variable a connection can inject, in any style
     * @param  list<DatabaseFlavourOptionData>  $flavours  images with extensions built in (D132)
     * @param  array<string, list<string>>  $connectionKeys  the variables a new connection sets, by style
     */
    public function __construct(
        public DatabaseEngine $engine,
        public string $label,
        public array $versions,
        public string $defaultVersion,
        public string $tagline = '',
        public array $provides = [],
        public DatabaseEngineCategory $category = DatabaseEngineCategory::Relational,
        public array $flavours = [],
        public array $connectionKeys = [],
    ) {}

    /**
     * @param  list<DatabaseFlavourOptionData>  $flavours
     */
    public static function fromDriver(DatabaseEngineDriver $driver, array $flavours = []): self
    {
        $engine = $driver->engine();
        $provides = $driver->exportedKeys();
        $connectionKeys = [];

        foreach (ConnectionStyle::cases() as $style) {
            $connectionKeys[$style->value] = array_keys($driver->connectionVariables($style, 'db'));
            $provides = [...$provides, ...$connectionKeys[$style->value]];
        }

        return new self($engine, $engine->label(), $driver->versions(), $driver->defaultVersion(), $engine->tagline(), array_values(array_unique($provides)), $driver->category(), $flavours, $connectionKeys);
    }
}
