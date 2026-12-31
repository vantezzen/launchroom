<?php

declare(strict_types=1);

namespace App\Listeners\Backups;

use App\Events\Backups\BackupRunFinished;
use App\Jobs\Backups\AdvanceRestoresJob;

/**
 * A backup finished: a restore waiting for its safety snapshot starts right
 * away instead of at the next tick.
 */
final class AdvanceRestoresOnBackupFinished
{
    public function handle(BackupRunFinished $event): void
    {
        dispatch(new AdvanceRestoresJob);
    }
}
