<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\Pages\ImportPlanStatsData;
use App\Data\Imports\Pages\ImportRepositoryData;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedService;
use App\Enums\Imports\ImportRunStatus;
use Spatie\LaravelData\Data;

/**
 * The plan for the current choices (docs/25 §3.4), as Review shows it:
 * the numbers, the launchroom projects with their services and why source
 * projects were joined, where each source item goes or why not, the data
 * copies and domains, and the Needs-you questions. Value-free.
 */
final class ImportPlanResource extends Data
{
    /**
     * @param  list<ImportPlanProjectData>  $projects
     * @param  list<ImportPlanEnvironmentData>  $environments  lasting environments created next to production
     * @param  list<PlannedService>  $items  every source service and database: where it goes, or why not
     * @param  list<ImportPlanDataItemData>  $data
     * @param  list<PlannedDomainItem>  $domains
     * @param  list<NeedsYouQuestion>  $questions
     * @param  list<string>  $warnings
     * @param  list<ImportServerData>  $servers  the team's app servers, for choose_server answers
     * @param  list<ImportRepositoryData>  $repositories  for pick_repository answers
     */
    public function __construct(
        /** `irn_…` */
        public string $run,
        public ImportRunStatus $status,
        /** POST /import-runs/{run}/start would be accepted now. */
        public bool $canStart,
        /** Why it can't start yet: no server, or a question that holds the start. */
        public ?string $startBlocked,
        public ImportPlanStatsData $stats,
        public ImportChoices $choices,
        public array $projects,
        public array $environments,
        public array $items,
        public array $data,
        public array $domains,
        public array $questions,
        public array $warnings,
        public array $servers,
        public array $repositories,
    ) {}
}
