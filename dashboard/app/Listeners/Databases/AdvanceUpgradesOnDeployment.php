<?php

declare(strict_types=1);

namespace App\Listeners\Databases;

use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\DeploymentStatus;
use App\Events\DeploymentStatusChanged;
use App\Jobs\Databases\AdvanceDatabaseUpgradesJob;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;

/**
 * The new version of an upgrade became ready or active, a roll back's
 * deployment finished, or either failed: the upgrade continues right away
 * (D148).
 */
final class AdvanceUpgradesOnDeployment
{
    public function handle(DeploymentStatusChanged $event): void
    {
        if (! $event->to->isFinished() && $event->to !== DeploymentStatus::Ready) {
            return;
        }

        $instanceId = Deployment::query()->whereKey($event->deploymentId)->value('service_instance_id');

        if (is_numeric($instanceId) && DatabaseUpgradeRun::query()->where('service_instance_id', (int) $instanceId)->whereIn('status', array_map(static fn (DatabaseUpgradeStatus $status): string => $status->value, DatabaseUpgradeStatus::open()))->exists()) {
            dispatch(new AdvanceDatabaseUpgradesJob);
        }
    }
}
