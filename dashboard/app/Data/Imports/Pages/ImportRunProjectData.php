<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * One launchroom project of a run with its rows (docs/25 §6).
 *
 * `environments` are the persistent environments created from production
 * (project-kind items keyed `env:…`); `databases`, `volumes` and `domains`
 * of every environment of the project.
 */
final class ImportRunProjectData extends Data
{
    /**
     * @param  list<ImportRunItemData>  $environments
     * @param  list<ImportRunItemData>  $databases
     * @param  list<ImportRunItemData>  $volumes
     * @param  list<ImportRunItemData>  $domains
     * @param  list<ImportRunItemData>  $buckets  object storage (D144)
     */
    public function __construct(
        public string $key,
        public string $name,
        /** `prj_…` once created. */
        public ?string $projectId,
        public ?string $href,
        public ImportRunItemData $project,
        public array $environments,
        public array $databases,
        public array $volumes,
        public array $domains,
        public array $buckets = [],
    ) {}
}
