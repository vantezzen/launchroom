<?php

declare(strict_types=1);

namespace App\Listeners\Backups;

use App\Enums\Backups\RestoreRunStatus;
use App\Events\DeploymentStatusChanged;
use App\Jobs\Backups\AdvanceRestoresJob;
use App\Models\Backups\RestoreRun;
use App\Models\Deployment;

/**
 * The service a restore writes into went live or failed: the restore
 * continues right away instead of at the next tick.
 */
final class AdvanceRestoresOnDeployment
{
    public function handle(DeploymentStatusChanged $event): void
    {
        if (! $event->to->isFinished()) {
            return;
        }

        $instanceId = Deployment::query()->whereKey($event->deploymentId)->value('service_instance_id');

        if (is_numeric($instanceId) && RestoreRun::query()->where('target_service_instance_id', (int) $instanceId)->whereIn('status', RestoreRunStatus::nonTerminal())->exists()) {
            dispatch(new AdvanceRestoresJob);
        }
    }
}
