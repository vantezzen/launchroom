<?php

declare(strict_types=1);

namespace App\Listeners\Imports;

use App\Events\DaemonTaskFinished;
use App\Jobs\Imports\AdvanceImportRunsJob;
use App\Models\Imports\ImportRunItem;

/**
 * A db_import task an import item waits for finished: its run continues
 * right away (docs/25 §6.2).
 */
final class AdvanceImportsOnTask
{
    public function handle(DaemonTaskFinished $event): void
    {
        $runId = ImportRunItem::query()->where('daemon_task_id', $event->taskId)->value('import_run_id');

        if (is_int($runId)) {
            dispatch(new AdvanceImportRunsJob($runId));
        }
    }
}
