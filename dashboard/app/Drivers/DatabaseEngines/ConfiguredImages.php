<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Support\Images\ImageReference;
use InvalidArgumentException;

/**
 * Digest-pinned engine images from config (`launchroom.database_engines`),
 * plain and per flavour (D132). A flavour that uses the engine's image
 * (Cache, D155) has the engine's versions.
 */
final readonly class ConfiguredImages
{
    /**
     * @param  array<string, array<string, string>>  $images  engine => version => reference
     * @param  array<string, array<string, string>>  $flavours  flavour => version => reference
     */
    public function __construct(
        private array $images,
        private array $flavours = [],
    ) {}

    public function for(DatabaseEngine $engine, string $version, ?DatabaseFlavour $flavour = null): ImageReference
    {
        if ($flavour instanceof DatabaseFlavour && $flavour->usesEngineImage() && $flavour->engine() === $engine) {
            $flavour = null;
        }

        $reference = $flavour instanceof DatabaseFlavour
            ? ($flavour->engine() === $engine ? $this->flavours[$flavour->value][$version] ?? null : null)
            : $this->images[$engine->value][$version] ?? null;
        $image = is_string($reference) ? ImageReference::tryParse($reference) : null;

        if (! $image instanceof ImageReference || ! $image->isPinned()) {
            $name = $engine->value.($flavour instanceof DatabaseFlavour ? " with {$flavour->value}" : '');

            throw new InvalidArgumentException("No digest-pinned image is configured for {$name} {$version}.");
        }

        return $image;
    }

    /**
     * The first configured version: config lists them newest first, and
     * the newest is offered by default.
     */
    public function defaultVersion(DatabaseEngine $engine): string
    {
        return $this->versions($engine)[0] ?? throw new InvalidArgumentException("No version is configured for {$engine->value}.");
    }

    /**
     * @return list<string>
     */
    public function versions(DatabaseEngine $engine, ?DatabaseFlavour $flavour = null): array
    {
        if ($flavour instanceof DatabaseFlavour && $flavour->usesEngineImage()) {
            return $flavour->engine() === $engine ? $this->versions($engine) : [];
        }

        $images = $flavour instanceof DatabaseFlavour
            ? ($flavour->engine() === $engine ? $this->flavours[$flavour->value] ?? [] : [])
            : $this->images[$engine->value] ?? [];

        return array_map(strval(...), array_keys($images));
    }

    /**
     * The flavours of $engine with an image of their own and at least one
     * configured version: what Add database offers. The cache (D155) is
     * added with a Next.js app's replicas, not picked there.
     *
     * @return list<DatabaseFlavour>
     */
    public function flavours(DatabaseEngine $engine): array
    {
        return array_values(array_filter(DatabaseFlavour::cases(), fn (DatabaseFlavour $flavour): bool => ! $flavour->usesEngineImage() && $this->versions($engine, $flavour) !== []));
    }
}
