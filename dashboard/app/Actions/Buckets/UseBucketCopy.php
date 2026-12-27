<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Buckets\BucketCopyUsedData;
use App\Data\Specs\ServiceSpec;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketStandbyStatus;
use App\Enums\PlacementIssueKind;
use App\Enums\ServerStatus;
use App\Enums\Storage\VolumeCopyReason;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Events\CanvasChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketStandby;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Deployments\Placer;
use App\Services\NodeStates\BucketStandbys;
use App\Services\Storage\VolumePlaces;
use Illuminate\Support\Facades\DB;

/**
 * Switches a Bucket service to its standby copy while the primary's server
 * is offline (D160, docs/14 §17, "Use the copy"). Not a staged change: it
 * changes where the bucket runs, not what apps are told (they keep the same
 * variables and reach it on the other server through the ambassador like
 * any service across servers), and it acts at once, like Replace server.
 *
 * In one transaction: the bucket's volume rows move to the copy's server
 * (the copy mounts the same volume ids, so its files are the bucket's now),
 * the placement on the offline server is replaced by one on the copy's
 * server (same deployment and slot), the "server down" issue clears, and the
 * old server becomes the copy: when it is back, its launchroomd gets a state
 * with the copy's workload instead of the bucket, and the new primary first
 * copies the files only it holds over (reclaim, never overwriting), then
 * keeps it in sync. Files written after the last complete pass may be
 * missing; the result says how much.
 */
final readonly class UseBucketCopy
{
    public function __construct(
        private Placer $placer,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, AuditActor $actor): BucketCopyUsedData
    {
        $result = DB::transaction(function () use ($instance): BucketCopyUsedData {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment', 'allVolumes'])->lockForUpdate()->firstOrFail();
            $standby = BucketStandby::query()->where('service_instance_id', $instance->id)->with('server')->lockForUpdate()->first();

            if (! $standby instanceof BucketStandby) {
                throw DomainRuleViolation::conflict('This bucket keeps no copy on another server.');
            }

            if ($standby->status !== BucketStandbyStatus::Active || $standby->last_synced_at === null) {
                throw DomainRuleViolation::conflict('The copy isn’t complete yet.');
            }

            $placement = BucketStandbys::primaryPlacement($instance);

            if (! $placement instanceof Placement) {
                throw DomainRuleViolation::conflict('The bucket isn’t running anywhere, so there is nothing to switch.');
            }

            $old = $placement->server;
            $copy = $standby->server;

            if ($old->status === ServerStatus::Online) {
                throw DomainRuleViolation::conflict("{$old->name} is online. The copy takes over only while the bucket’s server is offline.");
            }

            if ($copy->status !== ServerStatus::Online) {
                throw DomainRuleViolation::conflict("{$copy->name} is offline too.");
            }

            $deployment = $placement->deployment;
            $spec = $deployment->revision?->spec->service($instance->service->public_id);

            if (! $spec instanceof ServiceSpec) {
                throw DomainRuleViolation::conflict('The bucket’s deployment can’t be placed again. Deploy it first.');
            }

            $facts = new BucketCopyUsedData(
                from: $old->name,
                to: $copy->name,
                lastSyncedAt: $standby->last_synced_at,
                offlineSince: $old->last_seen_at,
                objectsBehind: $standby->objects_behind,
                bytesBehind: $standby->bytes_behind,
            );

            // The copy's files are the bucket's now.
            foreach (Volume::query()->where('service_instance_id', $instance->id)->whereNull('removed_at')->with('storage')->get() as $volume) {
                $name = $volume->dockerName();
                $storage = $volume->storage_id;
                VolumePlaces::back($volume, $copy->id, null, $volume->derivedDockerName());

                // The old server keeps its new copy on its built-in disk under the
                // usual name. Files at another place are an old copy (D170).
                if ($name !== $volume->derivedDockerName()) {
                    VolumePlaces::remember($volume, $old->id, $name, $storage, VolumeCopyReason::Moved, $volume->size_bytes);
                }
            }

            $slot = $placement->slot;
            Placement::query()->where('service_instance_id', $instance->id)->where('server_id', $old->id)->delete();
            $this->placer->createPlacement($deployment, $spec, $slot, $copy->id);

            if ($instance->placement_issue?->kind === PlacementIssueKind::StatefulServerDown) {
                $instance->forceFill(['placement_issue' => null])->save();
            }

            $standby->forceFill([
                'server_id' => $old->id,
                'workload_id' => BucketStandby::newWorkloadId(),
                'mesh_port' => null,
                'reclaim' => true,
                'failed_over_at' => now(),
                'failed_over_from_server_id' => $old->id,
                'approved_deletes' => null,
                'approved_at' => null,
                'guard_since' => null,
                'pending_deletes' => 0,
                'objects_behind' => 0,
                'bytes_behind' => 0,
                'error' => null,
                'error_since' => null,
            ]);
            $standby->transitionTo(BucketStandbyStatus::Rejoining);

            NodeStateInvalidated::servers(Server::query()->where('team_id', $instance->team_id)->approved()->pluck('id'));

            return $facts;
        });

        $instance->loadMissing(['service', 'environment']);
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceBucketCopyUsed,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: [
                'environment' => $instance->environment->public_id,
                'from' => $result->from,
                'to' => $result->to,
                'lastSyncedAt' => $result->lastSyncedAt?->toIso8601String(),
                'objectsBehind' => $result->objectsBehind,
            ],
        ));
        CanvasChanged::forService($instance->service);
        ServiceStatusChanged::forInstances([$instance->id]);

        return $result;
    }
}
