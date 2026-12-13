<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Buckets\MoveStorageHereInput;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketBackingStatus;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Buckets\BucketBackings;
use Illuminate\Support\Facades\DB;

/**
 * Brings a Bucket service's files back to its server in one environment
 * (D150, docs/14 §16). With a copy: the bucket on the server starts again
 * with the next deploy, the files come back from the provider
 * (AdvanceBucketBackings), and only then do apps switch to it (another
 * staged change). Without: apps switch to the bucket on the server with
 * the next deploy, with whatever its volume still holds. Nothing at the
 * provider is deleted.
 */
final readonly class MoveStorageHere
{
    public function __construct(
        private BucketBackings $backings,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, MoveStorageHereInput $input, User $user, AuditActor $actor): ?BucketBacking
    {
        $instance->loadMissing(['service', 'environment']);

        $backing = DB::transaction(function () use ($instance, $input, $user): ?BucketBacking {
            $backing = BucketBacking::query()->where('service_instance_id', $instance->id)->with('serviceInstance.environment.project', 'serviceInstance.service')->lockForUpdate()->first();

            if (! $backing instanceof BucketBacking || $backing->status !== BucketBackingStatus::Active) {
                throw DomainRuleViolation::conflict('Its files aren’t at a provider here, or a move is running.');
            }

            if (! $input->copyFiles) {
                $this->backings->finishReturn($backing, $user);

                return null;
            }

            $backing->forceFill(['copy_files' => true, 'copy_task_ids' => null, 'copy_result' => null])->save();
            $backing->transitionTo(BucketBackingStatus::Returning);
            // The bucket on the server runs again with the next deploy; apps keep the provider.
            $backing->serviceInstance->forceFill(['storage_provider' => null])->save();

            return $backing;
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceStorageMoved,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: ['environment' => $instance->environment->public_id, 'to' => 'server', 'copy' => $input->copyFiles],
        ));
        CanvasChanged::forService($instance->service);

        return $backing;
    }
}
