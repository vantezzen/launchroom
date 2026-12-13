<?php

declare(strict_types=1);

namespace App\Listeners\Buckets;

use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\DaemonTaskType;
use App\Events\DaemonTaskFinished;
use App\Jobs\Buckets\AdvanceBucketBackingsJob;
use App\Models\Buckets\BucketBacking;
use App\Models\DaemonTask;

/**
 * An object_copy task finished: a move of Bucket service files waiting for
 * it continues (D150).
 */
final class AdvanceBackingsOnTask
{
    public function handle(DaemonTaskFinished $event): void
    {
        if (DaemonTask::query()->whereKey($event->taskId)->value('type') !== DaemonTaskType::ObjectCopy->value) {
            return;
        }

        if (BucketBacking::query()->whereIn('status', [BucketBackingStatus::Copying->value, BucketBackingStatus::Returning->value])->exists()) {
            dispatch(new AdvanceBucketBackingsJob);
        }
    }
}
