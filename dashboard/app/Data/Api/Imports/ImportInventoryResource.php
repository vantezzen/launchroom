<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * What launchroom read at the source (docs/25 §3.1): projects, their
 * environments, services and databases with variable keys and flags.
 * Never a value: those stay sealed in the import's vault.
 */
final class ImportInventoryResource extends Data
{
    /**
     * @param  list<ImportInventoryProjectData>  $projects
     * @param  list<string>  $warnings
     */
    public function __construct(
        public ImportSourceKind $source,
        public string $account,
        public string $readAt,
        public array $projects,
        public array $warnings,
    ) {}
}
