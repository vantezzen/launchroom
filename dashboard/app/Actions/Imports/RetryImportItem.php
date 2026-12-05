<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\AdvanceImportRunsJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use Illuminate\Support\Facades\DB;

/**
 * Retries a failed import item from the step that failed (docs/25 §6.2):
 * one attempt more, ids it created before are reused. A run that ended
 * with issues runs again.
 */
final readonly class RetryImportItem
{
    public function handle(ImportRunItem $item): ImportRunItem
    {
        return DB::transaction(function () use ($item): ImportRunItem {
            $run = ImportRun::query()->whereKey($item->import_run_id)->lockForUpdate()->firstOrFail();
            $locked = ImportRunItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportItemStatus::Failed) {
                throw DomainRuleViolation::conflict('Only a failed item can be retried.');
            }

            if (! $run->status->isAdvancing() && $run->status !== ImportRunStatus::FinishedWithIssues) {
                throw DomainRuleViolation::conflict('This import has ended.');
            }

            if ($run->purged_at !== null) {
                throw DomainRuleViolation::conflict('What launchroom read from the old platform was deleted 7 days after the import. Start a new import instead.');
            }

            $locked->daemon_task_id = null;
            $locked->transitionTo(ImportItemStatus::Pending);

            if ($run->status === ImportRunStatus::FinishedWithIssues) {
                $run->transitionTo(ImportRunStatus::Running);
            }

            ImportChanged::about($run);
            dispatch(new AdvanceImportRunsJob($run->id));

            return $locked;
        });
    }
}
