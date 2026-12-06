<?php

declare(strict_types=1);

namespace App\Listeners\Security;

use App\Events\DeploymentStatusChanged;
use App\Jobs\Security\FinishSecurityPatchesJob;
use App\Models\Security\SecurityPatch;

/**
 * A deployment finished, failed or was replaced: close the security patch
 * rows it carries (D140). Never changes the deployment's outcome.
 */
final class FinishSecurityPatchesOnProgress
{
    public function handle(DeploymentStatusChanged $event): void
    {
        if (! $event->to->isFinished()) {
            return;
        }

        if (SecurityPatch::query()->where('deployment_id', $event->deploymentId)->exists()) {
            dispatch(new FinishSecurityPatchesJob($event->deploymentId));
        }
    }
}
