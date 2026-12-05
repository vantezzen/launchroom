<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Data\Blueprints\BlueprintPreviewData;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportPlan;
use App\Data\Imports\ImportServerData;
use App\Enums\Imports\ImportPlanStep;
use Spatie\LaravelData\Data;

/**
 * Props of `imports/plan` (status planning, docs/25 §6.3 Choose and
 * Review; `?step=choose|review`). The plan is the value-free ImportPlan as
 * the planner returned it for the current choices; the choices hold vault
 * refs for pasted values, never the values.
 */
final class ImportPlanPageData extends Data
{
    /**
     * @param  list<ImportSourceProjectData>  $projects  the source's projects, Choose cards
     * @param  list<string>  $warnings  the reader's
     * @param  list<ImportServerData>  $servers  the team's app servers (choose_server)
     * @param  array<string, BlueprintPreviewData>  $previews  plan project key => its mini canvas
     * @param  list<ImportRepositoryData>  $repositories  what `pick_repository` offers (only while the plan asks)
     */
    public function __construct(
        public ImportRunHeaderData $run,
        public ImportPlanStep $step,
        public ImportCountsData $counts,
        public array $projects,
        public array $warnings,
        public ImportPlan $plan,
        public ImportChoices $choices,
        public ImportPlanStatsData $stats,
        public bool $canStart,
        /** Why Start import is off, one sentence (no server, open questions, nothing chosen). */
        public ?string $startBlocked,
        public array $servers,
        public array $previews = [],
        public array $repositories = [],
    ) {}
}
