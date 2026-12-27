<?php

declare(strict_types=1);

namespace App\Listeners\Moves;

use App\Enums\Transfers\TransferMode;
use App\Events\DaemonTaskLeased;
use App\Jobs\Moves\AdvanceServerMovesJob;
use App\Models\Transfers\DataImportRun;

/** The target of a stream is there: the source can start sending (D170, docs/14 §13.5). */
final class AdvanceMovesOnStreamLeased
{
    public function handle(DaemonTaskLeased $event): void
    {
        if (DataImportRun::query()->where('daemon_task_id', $event->taskId)->whereRelation('transfer', 'mode', TransferMode::Stream->value)->exists()) {
            dispatch(new AdvanceServerMovesJob);
        }
    }
}
