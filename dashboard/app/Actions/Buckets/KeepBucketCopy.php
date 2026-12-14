<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketStandbyStatus;
use App\Events\CanvasChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketStandby;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Buckets\BucketCopyEligibility;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a standby copy of a Bucket service's files on another server
 * (D160, docs/14 §17). Not a staged change: apps don't see the copy. The
 * copy's server runs a second workload of the bucket (its mesh port comes
 * with the next render) and the primary's server starts syncing it every
 * minute; the copy can take over once a first pass completed.
 */
final readonly class KeepBucketCopy
{
    public function __construct(
        private BucketCopyEligibility $eligibility,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, string $serverId, User $user, AuditActor $actor): BucketStandby
    {
        [$standby, $primary, $target] = DB::transaction(function () use ($instance, $serverId, $user): array {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment', 'allVolumes'])->lockForUpdate()->firstOrFail();

            if ($instance->removed_at !== null) {
                throw DomainRuleViolation::on('server', 'This service is being removed from the environment.');
            }

            if (($reason = $this->eligibility->instanceReason($instance)) !== null) {
                throw DomainRuleViolation::on('server', $reason);
            }

            if (BucketStandby::query()->where('service_instance_id', $instance->id)->exists()) {
                throw DomainRuleViolation::conflict('This bucket already keeps a copy on another server.');
            }

            $primary = $this->eligibility->primaryServer($instance);
            $target = Server::query()->where('team_id', $instance->team_id)->where('public_id', $serverId)->approved()->first();

            if (! $target instanceof Server || ! $primary instanceof Server) {
                throw DomainRuleViolation::on('server', 'Pick one of your servers.');
            }

            $candidate = array_find($this->eligibility->servers($instance), static fn ($server): bool => $server->id === $target->public_id);

            if ($candidate === null) {
                throw DomainRuleViolation::on('server', "The bucket’s files already live on {$target->name}. Pick another server.");
            }

            if (! $candidate->eligible) {
                throw DomainRuleViolation::on('server', $candidate->reason ?? "{$target->name} can’t keep the copy.");
            }

            $standby = new BucketStandby([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'server_id' => $target->id,
                'workload_id' => BucketStandby::newWorkloadId(),
                'created_by' => $user->id,
            ]);
            $standby->status = BucketStandbyStatus::Copying;
            $standby->save();

            NodeStateInvalidated::servers([$primary->id, $target->id]);

            return [$standby, $primary, $target];
        });

        $instance->loadMissing(['service', 'environment']);
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceBucketCopyAdded,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: ['environment' => $instance->environment->public_id, 'server' => $target->public_id, 'from' => $primary->public_id],
        ));
        CanvasChanged::forService($instance->service);

        return $standby;
    }
}
