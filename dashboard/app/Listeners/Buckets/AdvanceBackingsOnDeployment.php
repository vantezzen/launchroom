<?php

declare(strict_types=1);

namespace App\Listeners\Buckets;

use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\DeploymentStatus;
use App\Events\DeploymentStatusChanged;
use App\Jobs\Buckets\AdvanceBucketBackingsJob;
use App\Models\Buckets\BucketBacking;
use App\Models\Deployment;

/**
 * The bucket on the server runs again: a move back copies the files from
 * the provider right away (D150).
 */
final class AdvanceBackingsOnDeployment
{
    public function handle(DeploymentStatusChanged $event): void
    {
        if ($event->to !== DeploymentStatus::Active) {
            return;
        }

        $instanceId = Deployment::query()->whereKey($event->deploymentId)->value('service_instance_id');

        if (is_numeric($instanceId) && BucketBacking::query()->where('service_instance_id', (int) $instanceId)->where('status', BucketBackingStatus::Returning->value)->exists()) {
            dispatch(new AdvanceBucketBackingsJob);
        }
    }
}
