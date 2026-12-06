<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Enums\Imports\SourceServiceKind;
use Spatie\LaravelData\Data;

/**
 * A service at the source: how it builds, its schedule, its custom domains
 * and its variables by key, and what launchroom can't bring along.
 */
final class ImportInventoryServiceData extends Data
{
    /**
     * @param  list<string>  $domains  custom domains (the platform's own addresses are left out)
     * @param  list<ImportInventoryVariableData>  $variables
     * @param  list<string>  $unsupported  what stays at the source, one sentence each
     */
    public function __construct(
        public string $ref,
        public string $name,
        public SourceServiceKind $kind,
        /** "owner/name" at its git provider. */
        public ?string $repository,
        public ?string $branch,
        /** The image it runs, for image services. */
        public ?string $image,
        /** Cron services: when it runs. */
        public ?string $schedule,
        public ?int $replicas,
        public array $domains,
        public array $variables,
        public array $unsupported,
    ) {}
}
