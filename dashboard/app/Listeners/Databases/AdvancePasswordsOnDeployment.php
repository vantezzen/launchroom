<?php

declare(strict_types=1);

namespace App\Listeners\Databases;

use App\Enums\Databases\DatabasePasswordStatus;
use App\Enums\DeploymentStatus;
use App\Events\DeploymentStatusChanged;
use App\Jobs\Databases\AdvanceDatabasePasswordsJob;
use App\Models\Databases\DatabasePasswordRun;

/**
 * A restart finished while a password change waits for restarts: it goes on
 * right away (D180).
 */
final class AdvancePasswordsOnDeployment
{
    public function handle(DeploymentStatusChanged $event): void
    {
        if (! $event->to->isFinished() && $event->to !== DeploymentStatus::Ready) {
            return;
        }

        if (DatabasePasswordRun::query()->where('status', DatabasePasswordStatus::Restarting->value)->exists()) {
            dispatch(new AdvanceDatabasePasswordsJob);
        }
    }
}
