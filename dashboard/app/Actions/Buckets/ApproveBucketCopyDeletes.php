<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketStandby;
use App\Models\ServiceInstance;
use App\Services\Buckets\BucketCopyEligibility;
use Illuminate\Support\Facades\DB;

/**
 * Confirms the deletions a standby copy's guard held back (D160): more
 * than a tenth of the copy's files were deleted on the primary, so the
 * sync stopped mirroring deletions. The next pass may delete up to the
 * count the last report named; the approval ends once a pass completes
 * without the guard.
 */
final readonly class ApproveBucketCopyDeletes
{
    public function __construct(
        private BucketCopyEligibility $eligibility,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, AuditActor $actor): int
    {
        $instance->loadMissing(['service', 'environment']);

        $count = DB::transaction(function () use ($instance): int {
            $standby = BucketStandby::query()->where('service_instance_id', $instance->id)->lockForUpdate()->first();

            if (! $standby instanceof BucketStandby || $standby->guard_since === null || $standby->pending_deletes <= 0) {
                throw DomainRuleViolation::conflict('No deletions are waiting on the copy.');
            }

            $standby->forceFill(['approved_deletes' => $standby->pending_deletes, 'approved_at' => now()])->save();
            NodeStateInvalidated::servers(array_filter([$this->eligibility->primaryServer($instance)?->id]));

            return $standby->pending_deletes;
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceBucketCopyDeletesApproved,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: ['environment' => $instance->environment->public_id, 'count' => $count],
        ));

        return $count;
    }
}
