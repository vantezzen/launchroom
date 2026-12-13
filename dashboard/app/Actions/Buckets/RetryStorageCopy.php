<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Enums\Buckets\BucketBackingStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Buckets\AdvanceBucketBackingsJob;
use App\Models\Buckets\BucketBacking;
use App\Models\ServiceInstance;
use App\Services\Buckets\BackingCopyTasks;
use Illuminate\Support\Facades\DB;

/**
 * Runs a stopped copy of Bucket service files again (D150). The other
 * side keeps what arrived, and objects it holds with the same size and
 * ETag are skipped, so the copy continues where it stopped.
 */
final readonly class RetryStorageCopy
{
    public function __construct(
        private BackingCopyTasks $copies,
    ) {}

    public function handle(ServiceInstance $instance): BucketBacking
    {
        return DB::transaction(function () use ($instance): BucketBacking {
            $backing = BucketBacking::query()->where('service_instance_id', $instance->id)->with('serviceInstance.service')->lockForUpdate()->first();

            if ($backing?->status === BucketBackingStatus::CopyFailed) {
                $backing->copy_task_ids = $this->copies->toProvider($backing);
                $backing->save();
                $backing->transitionTo(BucketBackingStatus::Copying);

                return $backing;
            }

            if ($backing?->status === BucketBackingStatus::ReturnFailed) {
                // The copy back starts again once the bucket on the server runs.
                $backing->copy_task_ids = null;
                $backing->save();
                $backing->transitionTo(BucketBackingStatus::Returning);
                dispatch(new AdvanceBucketBackingsJob);

                return $backing;
            }

            throw DomainRuleViolation::conflict('No stopped copy of its files to retry here.');
        });
    }
}
