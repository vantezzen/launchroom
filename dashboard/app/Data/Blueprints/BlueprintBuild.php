<?php

declare(strict_types=1);

namespace App\Data\Blueprints;

use Spatie\LaravelData\Data;

/**
 * An app service built from a repository: the root directory (Compose
 * `build.context`, '' = the repository root) and, when given, its
 * Dockerfile relative to that directory and the stage to build (Compose
 * `build.target`, D132).
 *
 * `repository` and `branch` name the service's own repository (imports,
 * D134: apps of one project can come from different repositories); null
 * builds from the repository ApplyBlueprint is given. `builder` and the
 * install and build commands carry the source's build settings
 * (App\Data\Services\BuildSettings).
 */
final class BlueprintBuild extends Data
{
    public const array BUILDERS = ['auto', 'dockerfile', 'railpack', 'static'];

    public function __construct(
        public string $context = '',
        public ?string $dockerfile = null,
        public ?string $target = null,
        /** Picker repository id (`ghr_…`, `gir_…`). */
        public ?string $repository = null,
        public ?string $branch = null,
        public ?string $builder = null,
        public ?string $installCommand = null,
        public ?string $buildCommand = null,
    ) {}

    /** Whether ApplyBlueprint changes the build settings AddService gave the app. */
    public function hasSettings(): bool
    {
        return $this->dockerfile !== null || $this->target !== null || $this->builder !== null || $this->installCommand !== null || $this->buildCommand !== null;
    }
}
