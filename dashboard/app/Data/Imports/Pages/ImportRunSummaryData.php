<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * One import in the list of a team's imports.
 */
final class ImportRunSummaryData extends Data
{
    public function __construct(
        public string $id,
        public ImportRunStatus $status,
        /** It ended (finished, with issues or cancelled): nothing changes anymore. */
        public bool $finished,
        public ImportSourceKind $sourceKind,
        public string $sourceLabel,
        public int $projectsTotal,
        public int $projectsReady,
        public string $createdAt,
        public ?string $startedAt,
        public ?string $finishedAt,
        public string $href,
    ) {}
}
