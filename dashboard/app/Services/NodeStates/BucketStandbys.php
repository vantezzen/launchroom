<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\BucketMirrorSpec;
use App\Data\Protocol\V1\MeshAllowRule;
use App\Data\Protocol\V1\WorkloadSpec;
use App\Data\Services\BucketSource;
use App\Enums\NodeStateField;
use App\Enums\WorkloadRole;
use App\Models\Buckets\BucketStandby;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Support\Network\Mesh;

/**
 * Standby copies of Bucket services in NodeStates (D160, docs/14 §17).
 * Reads only.
 *
 * - On the copy's server: a second workload of the instance, built like the
 *   primary from its active deployment (NodeStateContent), mounting the
 *   bucket's own volume ids there (the same Docker volume names), on the
 *   environment network without an alias (apps there never reach it),
 *   published on the mesh at the copy's port and allowed only from the
 *   primary's server.
 * - On the primary's server: a `bucketMirrors` entry that points its
 *   serving workload at the copy's mesh address; launchroomd keeps the copy
 *   in sync from there, also while the dashboard is down.
 *
 * Only for servers announcing `bucketMirror`, with the mesh on and both
 * servers approved with a mesh IP. A copy that would sit on the server that
 * holds the bucket's volume (after a server move onto it) is never rendered.
 */
final readonly class BucketStandbys
{
    public function __construct(
        private MeshLinks $meshLinks,
    ) {}

    /**
     * The copies kept on $server, each as an unsaved placement of the
     * instance's active deployment (its workload id is the copy's) with the
     * copy's mesh port and the rule that lets the primary's server in.
     *
     * @param  array<int, true>  $held  instance ids held (NodeStateContent)
     * @return list<array{placement: Placement, meshPort: int, allow: MeshAllowRule}>
     */
    public function copiesOn(Server $server, array $held): array
    {
        if (! $this->usable($server)) {
            return [];
        }

        $out = [];

        $standbys = BucketStandby::query()
            ->where('server_id', $server->id)
            ->whereNotNull('mesh_port')
            ->with([
                'serviceInstance.service',
                'serviceInstance.allVolumes',
                'serviceInstance.environment.project',
                'serviceInstance.environment.lastAppliedRevision',
                'serviceInstance.activeDeployment.revision',
                'serviceInstance.activeDeployment.environment.project',
            ])
            ->orderBy('id')
            ->get();

        foreach ($standbys as $standby) {
            $instance = $standby->serviceInstance;
            $primary = self::primaryPlacement($instance);

            if (! $this->runs($instance, $held) || ! $primary instanceof Placement || $primary->server_id === $server->id || $standby->mesh_port === null) {
                continue;
            }

            $primaryIp = Mesh::ip($primary->server->mesh_ip);

            if ($primaryIp === null || ! $primary->server->status->isApproved() || $this->volumeHere($instance, $server)) {
                continue;
            }

            $deployment = $instance->activeDeployment;

            if ($deployment === null) {
                continue;
            }

            $placement = new Placement([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'deployment_id' => $deployment->id,
                'server_id' => $server->id,
                'slot' => 0,
                'workload_id' => $standby->workload_id,
                'memory_mb' => $primary->memory_mb,
                'cpus' => $primary->cpus,
                'role' => WorkloadRole::Serving->value,
            ]);
            $placement->setRelation('deployment', $deployment);
            $placement->setRelation('serviceInstance', $instance);
            $placement->setRelation('server', $server);

            $out[] = ['placement' => $placement, 'meshPort' => $standby->mesh_port, 'allow' => new MeshAllowRule($standby->mesh_port, [$primaryIp])];
        }

        return $out;
    }

    /**
     * The `bucketMirrors` of $server: one per standby copy whose primary
     * (the serving placement of the instance's active deployment) is one of
     * the rendered workloads here.
     *
     * @param  list<WorkloadSpec>  $workloads  the rendered workloads
     * @return list<BucketMirrorSpec>
     */
    public function mirrorsFrom(Server $server, array $workloads): array
    {
        if (! $this->usable($server) || $workloads === []) {
            return [];
        }

        $rendered = [];

        foreach ($workloads as $workload) {
            if ($workload->buckets !== null && $workload->role === WorkloadRole::Serving->value) {
                $rendered[$workload->id] = true;
            }
        }

        if ($rendered === []) {
            return [];
        }

        $mirrors = [];

        $placements = Placement::query()
            ->where('server_id', $server->id)
            ->whereIn('workload_id', array_keys($rendered))
            ->whereHas('serviceInstance.bucketStandby')
            ->with(['serviceInstance.bucketStandby.server'])
            ->orderBy('id')
            ->get();

        foreach ($placements as $placement) {
            $instance = $placement->serviceInstance;
            $standby = $instance->bucketStandby;

            if (! $standby instanceof BucketStandby || $placement->deployment_id !== $instance->active_deployment_id || $standby->server_id === $server->id) {
                continue;
            }

            $copy = $standby->server;
            $target = Mesh::publishedAddress($copy->mesh_ip, $standby->mesh_port);

            if ($target === null || ! $copy->status->isApproved()) {
                continue;
            }

            $mirrors[] = new BucketMirrorSpec(
                id: $instance->public_id,
                workload: $placement->workload_id,
                target: $target,
                targetServer: $copy->public_id,
                interval: BucketStandby::INTERVAL,
                reclaim: $standby->reclaim,
                approvedDeletes: $standby->approved_deletes !== null && $standby->approved_deletes > 0 ? $standby->approved_deletes : null,
            );
        }

        return $mirrors;
    }

    /**
     * The serving placement of the instance's active deployment (a Bucket
     * runs one replica), on any server.
     */
    public static function primaryPlacement(ServiceInstance $instance): ?Placement
    {
        if ($instance->active_deployment_id === null) {
            return null;
        }

        return Placement::query()
            ->where('service_instance_id', $instance->id)
            ->where('deployment_id', $instance->active_deployment_id)
            ->where('role', WorkloadRole::Serving->value)
            ->with('server')
            ->orderBy('id')
            ->first();
    }

    private function usable(Server $server): bool
    {
        return $this->meshLinks->active()
            && Mesh::ip($server->mesh_ip) !== null
            && FeatureGate::accepts($server, NodeStateField::BucketMirrors);
    }

    /**
     * @param  array<int, true>  $held
     */
    private function runs(ServiceInstance $instance, array $held): bool
    {
        return $instance->removed_at === null
            && $instance->stopped_at === null
            && ! isset($held[$instance->id])
            && ! $instance->storedAtProvider()
            && $instance->service->source instanceof BucketSource;
    }

    /** A volume of the bucket lives on $server: the copy can't be there too. */
    private function volumeHere(ServiceInstance $instance, Server $server): bool
    {
        return $instance->allVolumes->contains(static fn (Volume $volume): bool => $volume->removed_at === null && $volume->server_id === $server->id);
    }
}
