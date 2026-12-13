<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketBackingStatus;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\ServiceInstance;
use App\Services\Buckets\BackingCopyTasks;
use App\Services\Tasks\TaskCancellation;
use Illuminate\Support\Facades\DB;

/**
 * Stops a move of a Bucket service's files (D150): a copy to the provider
 * is dropped (apps keep the bucket on the server; files copied so far stay
 * at the provider), a move back keeps the provider (the bucket on the
 * server stops again with the next deploy; files copied back stay on its
 * volume).
 */
final readonly class CancelStorageMove
{
    public function __construct(
        private TaskCancellation $cancellation,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, AuditActor $actor): void
    {
        $instance->loadMissing(['service', 'environment']);

        DB::transaction(function () use ($instance): void {
            $backing = BucketBacking::query()->where('service_instance_id', $instance->id)->with('serviceInstance')->lockForUpdate()->first();

            if (! $backing instanceof BucketBacking || ! in_array($backing->status, [BucketBackingStatus::Copying, BucketBackingStatus::CopyFailed, BucketBackingStatus::Returning, BucketBackingStatus::ReturnFailed], true)) {
                throw DomainRuleViolation::conflict('No move of its files is running here.');
            }

            foreach (BackingCopyTasks::tasks($backing->copy_task_ids) as $task) {
                $this->cancellation->cancel($task);
            }

            if ($backing->status === BucketBackingStatus::Copying || $backing->status === BucketBackingStatus::CopyFailed) {
                $backing->delete();

                return;
            }

            $backing->forceFill(['copy_task_ids' => null])->save();
            $backing->transitionTo(BucketBackingStatus::Active);
            $backing->serviceInstance->forceFill(['storage_provider' => $backing->provider])->save();
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceStorageMoved,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: ['environment' => $instance->environment->public_id, 'cancelled' => true],
        ));
        CanvasChanged::forService($instance->service);
    }
}
