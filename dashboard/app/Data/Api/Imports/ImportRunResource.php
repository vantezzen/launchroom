<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\Pages\ImportDoneData;
use App\Data\Imports\Pages\ImportRunProgressData;
use App\Data\Imports\Pages\ImportRunProjectData;
use App\Data\Imports\Pages\ImportSourceData;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * One import from another platform through the API (D134, docs/16 §2.2):
 * its status, the reading while it discovers, and once it runs the rows
 * per project with the questions it waits on. Names, kinds, counts and
 * steps only; never a token or a value.
 */
final class ImportRunResource extends Data
{
    /**
     * @param  list<ImportRunProjectData>  $projects  one block per created project, once the run started
     * @param  list<NeedsYouQuestion>  $questions  open questions the run waits on, once it started
     */
    public function __construct(
        /** `irn_…` */
        public string $id,
        public ImportRunStatus $status,
        /** The run ended (finished, with issues or cancelled): nothing changes anymore. */
        public bool $finished,
        public ImportSourceKind $sourceKind,
        public string $sourceLabel,
        /** The account or team the source token belongs to. */
        public ?string $account,
        /** The connected source; null once it was removed. */
        public ?ImportSourceData $source,
        public string $createdAt,
        public ?string $startedAt,
        public ?string $finishedAt,
        /** Why reading the source stopped. */
        public ?string $error,
        /** The import's page in the dashboard. */
        public string $url,
        /** While launchroom reads the source, or when the reading stopped. */
        public ?ImportDiscoveryData $discovery,
        /** Once the run started. */
        public ?ImportRunProgressData $progress,
        public array $projects,
        public array $questions,
        /** Once the run ended: what came across and what stays at the source. */
        public ?ImportDoneData $done,
    ) {}
}
