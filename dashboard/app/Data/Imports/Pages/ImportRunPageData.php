<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Data\Imports\ImportServerData;
use App\Data\Imports\NeedsYouQuestion;
use Spatie\LaravelData\Data;

/**
 * Props of `imports/run` (running, needs_you and every ended status,
 * docs/25 §6): the hero, one block per project, the Needs-you list (the
 * only place a run waits on the user) and, once ended, the done summary.
 */
final class ImportRunPageData extends Data
{
    /**
     * @param  list<ImportRunProjectData>  $projects
     * @param  list<NeedsYouQuestion>  $questions  open questions the run waits on
     * @param  list<ImportServerData>  $servers
     */
    public function __construct(
        public ImportRunHeaderData $run,
        public ImportRunProgressData $progress,
        public array $projects,
        public array $questions,
        public array $servers,
        public ?ImportDoneData $done,
    ) {}
}
