<?php

declare(strict_types=1);

namespace App\Listeners\Databases;

use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Events\Backups\BackupRunFinished;
use App\Jobs\Databases\AdvanceDatabaseUpgradesJob;
use App\Models\Databases\DatabaseUpgradeRun;

/**
 * A safety backup finished: an upgrade waiting for it continues (D148).
 */
final class AdvanceUpgradesOnBackup
{
    public function handle(BackupRunFinished $event): void
    {
        if (DatabaseUpgradeRun::query()->where('status', DatabaseUpgradeStatus::Preparing->value)->exists()) {
            dispatch(new AdvanceDatabaseUpgradesJob);
        }
    }
}
