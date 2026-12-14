<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\CanvasChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketStandby;
use App\Models\ServiceInstance;
use App\Services\Buckets\BucketCopyEligibility;
use Illuminate\Support\Facades\DB;

/**
 * Stops keeping a Bucket service's standby copy (D160): the copy's workload
 * stops and the primary's server stops syncing. The copy's files stay on
 * that server's disk (the copy mounts the bucket's own volume id there, and
 * a volume retirement is one per volume id, so it can't be retired without
 * touching the bucket's own); keeping a copy there again continues from
 * them.
 */
final readonly class StopBucketCopy
{
    public function __construct(
        private BucketCopyEligibility $eligibility,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, AuditActor $actor): void
    {
        $instance->loadMissing(['service', 'environment']);

        $server = DB::transaction(function () use ($instance): string {
            $standby = BucketStandby::query()->where('service_instance_id', $instance->id)->with('server')->lockForUpdate()->first();

            if (! $standby instanceof BucketStandby) {
                throw DomainRuleViolation::conflict('This bucket keeps no copy on another server.');
            }

            $primary = $this->eligibility->primaryServer($instance);
            $standby->delete();
            NodeStateInvalidated::servers(array_filter([$standby->server_id, $primary?->id]));

            return $standby->server->public_id;
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceBucketCopyRemoved,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: ['environment' => $instance->environment->public_id, 'server' => $server],
        ));
        CanvasChanged::forService($instance->service);
    }
}
