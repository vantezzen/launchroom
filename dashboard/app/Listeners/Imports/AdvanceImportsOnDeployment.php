<?php

declare(strict_types=1);

namespace App\Listeners\Imports;

use App\Enums\DeploymentStatus;
use App\Events\DeploymentStatusChanged;
use App\Jobs\Imports\AdvanceImportRunsJob;
use App\Models\Imports\ImportRun;

/**
 * A deployment reached its health check, went live or failed: an import
 * waiting for it (a database started for the copy, a first deploy)
 * continues right away (docs/25 §6.2).
 */
final class AdvanceImportsOnDeployment
{
    public function handle(DeploymentStatusChanged $event): void
    {
        if (! $event->to->isFinished() && ! in_array($event->to, [DeploymentStatus::HealthChecking, DeploymentStatus::Ready], true)) {
            return;
        }

        if (ImportRun::query()->advancing()->exists()) {
            dispatch(new AdvanceImportRunsJob);
        }
    }
}
