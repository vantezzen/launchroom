<?php

declare(strict_types=1);

namespace App\Services\Deployments;

use App\Data\Services\CronRequest;
use App\Data\Services\DatabaseSource;
use App\Data\Services\ScalingSettings;
use App\Data\Specs\ServiceSpec;
use App\Enums\DatabaseEngine;
use App\Enums\EnvironmentKind;
use App\Enums\NodeStateField;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\Storage\VolumeAccess;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Scheduling\MemoryShortfall;
use App\Scheduling\PlacementFailed;
use App\Scheduling\PlacementPlan;
use App\Scheduling\PlacementRequest;
use App\Scheduling\SchedulableServer;
use App\Scheduling\Scheduler;
use App\Services\Backups\DataToRestore;
use App\Services\Moves\MovingServers;
use App\Services\NodeStates\FeatureGate;
use App\Services\Storage\SharedVolumeServers;
use App\Services\Storage\UnusableStorage;
use App\Services\Volumes\MountedVolumes;
use App\Support\PublicId;
use App\Support\ServerPlatform;
use App\Support\Servers\HostRoleLimits;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bridges the pure scheduler (App\Scheduling\Scheduler) and the database:
 * builds the scheduler's view of the team's servers and of a replica set's
 * needs, and creates placement rows (one workload per replica slot).
 *
 * Limits are caps, not reservations (D72): a replica is expected to use its
 * measured peak over the last 6 hours (`workload_metric_samples`), at least
 * `replica_memory_mb`, at most its limit. A server's free memory is what it
 * reports available, minus `reserved_memory_mb` of headroom and what
 * workloads its report doesn't show yet are expected to use.
 */
final class Placer
{
    /** A service that started this recently may still grow: it counts with its share, not as measured. */
    private const int SETTLES_AFTER_SECONDS = 20;

    /**
     * @return list<int> ids of the servers that received workloads
     *
     * @throws PlacementFailed
     */
    public function place(Deployment $deployment, ServiceSpec $spec, bool $afterStop = false): array
    {
        $plan = $this->plan($deployment, $spec, afterStop: $afterStop);

        foreach ($plan->serverIds as $slot => $serverId) {
            $this->createPlacement($deployment, $spec, $slot, $serverId);
        }

        return array_values(array_unique($plan->serverIds));
    }

    /**
     * The scheduler's plan for $deployment's replica set, without creating
     * rows. Pins a stateful service's unpinned volumes to the chosen server.
     *
     * @param  list<int>  $existingServerIds  replicas of the set that stay running
     * @param  bool  $afterStop  the set's previous copies stopped for this rollout (the short gap): their memory is free
     *
     * @throws PlacementFailed
     */
    public function plan(Deployment $deployment, ServiceSpec $spec, ?int $replicas = null, array $existingServerIds = [], bool $afterStop = false): PlacementPlan
    {
        $instance = $deployment->loadMissing('serviceInstance')->serviceInstance;
        $instance->loadMissing(['volumes', 'service', 'environment']);

        // Shared volumes (D73): every service that mounts one runs on its server.
        $apart = MountedVolumes::apart($instance);

        if ($apart !== null) {
            throw new PlacementFailed($apart);
        }

        // Nothing of its data is back yet: not tied to the replacement server (D194).
        $anywhere = DataToRestore::mayStartAnywhere($instance);
        $request = $this->request($instance, $spec->scaling, $deployment, $replicas ?? $spec->scaling->replicas, $existingServerIds, $anywhere);
        $requestsPath = $spec->kind === ServiceKind::Cron && $spec->deploy->schedule?->request instanceof CronRequest;

        if ($requestsPath) {
            $request = $this->besideApp($instance, $request);
        }

        $this->assertReachable($instance);
        $servers = $this->servers($instance->team_id, $instance->id);
        $plan = Scheduler::place($afterStop ? $this->freeingStopped($deployment, $servers) : $servers, $request);
        $mounted = MountedVolumes::for($instance);

        if ($requestsPath && $plan->serverIds !== [] && ($first = Server::query()->whereKey($plan->serverIds[0])->first()) instanceof Server && ! FeatureGate::accepts($first, NodeStateField::CronRequests)) {
            throw new PlacementFailed('This cron requests a path on its app, and the app\'s server runs an older version of launchroom that can\'t do that. Update launchroom on the server, then deploy again.');
        }

        if ($plan->serverIds !== [] && MountedVolumes::shared($instance)->isNotEmpty() && ($first = Server::query()->whereKey($plan->serverIds[0])->first()) instanceof Server && ! FeatureGate::accepts($first, NodeStateField::SharedVolume)) {
            throw new PlacementFailed('This service mounts a volume of another service, and its server runs an older version of launchroom that can\'t share volumes. Update launchroom on the server, then deploy again.');
        }

        // Meilisearch (D161): an older launchroomd would run it without launchroom's search and admin keys, so refuse instead.
        $source = $spec->kind === ServiceKind::Database ? $spec->source() : null;
        if ($source instanceof DatabaseSource && $source->engine === DatabaseEngine::Meilisearch
            && $plan->serverIds !== [] && ($first = Server::query()->whereKey($plan->serverIds[0])->first()) instanceof Server && ! FeatureGate::accepts($first, NodeStateField::WorkloadMeilisearch)) {
            throw new PlacementFailed("Meilisearch needs a newer version of launchroom on {$first->name}. Update launchroom on the server, then deploy again.");
        }

        foreach (array_unique($plan->serverIds) as $serverId) {
            $unusable = UnusableStorage::reason($mounted, $serverId);

            if ($unusable !== null) {
                throw new PlacementFailed($unusable);
            }
        }

        // Services with volumes (databases, apps with uploads) are pinned to their volume's server.
        if ($anywhere && $plan->serverIds !== []) {
            $instance->volumes()->update(['server_id' => $plan->serverIds[0]]);
        } elseif ($instance->isStateful() && $plan->serverIds !== []) {
            Volume::query()->whereKey($mounted->reject(static fn (Volume $volume): bool => $volume->isPlaced())->modelKeys())->update(['server_id' => $plan->serverIds[0]]);
            $instance->volumes()->whereNull('server_id')->where('access', VolumeAccess::OneServer->value)->update(['server_id' => $plan->serverIds[0]]);
        }

        return $plan;
    }

    /** @throws PlacementFailed when no server can reach data that several use */
    private function assertReachable(ServiceInstance $instance): void
    {
        foreach (MountedVolumes::for($instance) as $volume) {
            if ($volume->onSeveralServers() && SharedVolumeServers::of($volume) === []) {
                throw new PlacementFailed(($volume->storage->name ?? 'Its storage')." isn’t available on any server that has room for {$instance->service->name}.");
            }
        }
    }

    /**
     * The plan when the replica set's serving copies stop before the new
     * ones start (the short gap, docs/04 §8, D118): each server gets back
     * what those copies are expected to use. Null when it still doesn't
     * fit, when nothing of the set runs yet, or when the service stops
     * first anyway (volumes, databases) or keeps the old copies serving (a
     * staged deployment).
     */
    public function shortGapPlan(Deployment $deployment, ServiceSpec $spec): ?PlacementPlan
    {
        $instance = $deployment->loadMissing('serviceInstance')->serviceInstance;

        if ($deployment->hold_traffic || $instance->stopsBeforeStart($spec)) {
            return null;
        }

        $servers = $this->freeingServing($instance, $this->servers($instance->team_id, $instance->id), $deployment->id);

        if ($servers === null) {
            return null;
        }

        try {
            return Scheduler::place($servers, $this->request($instance, $spec->scaling, $deployment, $spec->scaling->replicas));
        } catch (PlacementFailed) {
            return null;
        }
    }

    /**
     * Why a service that stops before it starts (volumes, databases) won't
     * fit even once its serving copies stopped, asked before they do, so it
     * keeps running instead (D194). Null when it fits or nothing of it runs.
     */
    public function refusalAfterStop(Deployment $deployment, ServiceSpec $spec): ?PlacementFailed
    {
        $instance = $deployment->loadMissing('serviceInstance')->serviceInstance;
        $servers = $this->freeingServing($instance, $this->servers($instance->team_id, $instance->id), $deployment->id);

        if ($servers === null) {
            return null;
        }

        try {
            Scheduler::place($servers, $this->request($instance, $spec->scaling, $deployment, $spec->scaling->replicas));

            return null;
        } catch (PlacementFailed $e) {
            return $e->memory instanceof MemoryShortfall ? $e : null;
        }
    }

    /**
     * Before Apply (the review sheet, U02/U33): whether the next rollout of
     * $instance with $spec fits only with the short gap. The id of the
     * server it would use then; null when it fits as it is, doesn't fit
     * either way, or stops first anyway (volumes, databases). Creates
     * nothing.
     */
    public function shortGapNeeded(ServiceInstance $instance, ServiceSpec $spec): ?int
    {
        if ($instance->active_deployment_id === null || $instance->stopsBeforeStart($spec)) {
            return null;
        }

        $request = $this->request($instance, $spec->scaling, null, $spec->scaling->replicas);
        $servers = $this->servers($instance->team_id, $instance->id);

        try {
            Scheduler::place($servers, $request);

            return null;
        } catch (PlacementFailed $e) {
            if (! $e->memory instanceof MemoryShortfall) {
                return null;
            }
        }

        $freed = $this->freeingServing($instance, $servers);

        try {
            return $freed === null ? null : (Scheduler::place($freed, $request)->serverIds[0] ?? null);
        } catch (PlacementFailed) {
            return null;
        }
    }

    /**
     * $servers with the memory of the set's serving copies given back, as
     * if they stopped (the short gap). Null when nothing of the set serves.
     *
     * @param  list<SchedulableServer>  $servers
     * @param  int|null  $exceptDeploymentId  the rollout's own deployment
     * @return list<SchedulableServer>|null
     */
    private function freeingServing(ServiceInstance $instance, array $servers, ?int $exceptDeploymentId = null): ?array
    {
        $serving = Placement::query()
            ->where('service_instance_id', $instance->id)
            ->when($exceptDeploymentId !== null, static fn (Builder $query) => $query->where('deployment_id', '!=', $exceptDeploymentId))
            ->where('role', WorkloadRole::Serving->value)
            ->get(['server_id', 'memory_mb']);

        if ($serving->isEmpty()) {
            return null;
        }

        $peak = $this->measuredMemory([$instance->id])[$instance->id] ?? null;
        $freed = [];

        foreach ($serving as $placement) {
            $freed[$placement->server_id] = ($freed[$placement->server_id] ?? 0) + $this->expected($placement->memory_mb, $peak);
        }

        return array_map(static fn (SchedulableServer $server): SchedulableServer => $server->freeing($freed[$server->id] ?? 0), $servers);
    }

    /**
     * $servers with the memory of the set's copies this rollout stopped
     * added back where the server's last measurement still counts them
     * (D72).
     *
     * @param  list<SchedulableServer>  $servers
     * @return list<SchedulableServer>
     */
    private function freeingStopped(Deployment $deployment, array $servers): array
    {
        $stopped = Placement::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->where('deployment_id', '!=', $deployment->id)
            ->where('role', WorkloadRole::Draining->value)
            ->get(['server_id', 'memory_mb', 'phase_changed_at', 'updated_at']);

        if ($stopped->isEmpty()) {
            return $servers;
        }

        $peak = $this->measuredMemory([$deployment->service_instance_id])[$deployment->service_instance_id] ?? null;
        $measuredAt = Server::query()->whereKey($stopped->pluck('server_id')->unique()->all())->get()
            ->mapWithKeys(static fn (Server $server): array => [$server->id => $server->availableMemory()[1] ?? null])
            ->all();
        $freed = [];

        foreach ($stopped as $placement) {
            $at = $measuredAt[$placement->server_id] ?? null;
            $since = $placement->phase_changed_at ?? $placement->updated_at;

            if ($at !== null && $since !== null && $at->lessThan($since)) {
                $freed[$placement->server_id] = ($freed[$placement->server_id] ?? 0) + $this->expected($placement->memory_mb, $peak);
            }
        }

        return array_map(static fn (SchedulableServer $server): SchedulableServer => $server->freeing($freed[$server->id] ?? 0), $servers);
    }

    /**
     * A request-path cron (D139) runs no container: launchroomd on its app's
     * server requests the path at the app's private address, never another
     * host's. So it goes where the app serves in its environment, within the
     * cron's own allow-list, and needs no memory.
     *
     * @throws PlacementFailed
     */
    private function besideApp(ServiceInstance $instance, PlacementRequest $request): PlacementRequest
    {
        $app = $instance->service->parent;
        $servers = $app === null ? [] : Placement::query()
            ->join('service_instances as si', 'si.id', '=', 'placements.service_instance_id')
            ->where('si.service_id', $app->id)
            ->where('si.environment_id', $instance->environment_id)
            ->where('placements.role', WorkloadRole::Serving->value)
            ->distinct()
            ->orderBy('placements.server_id')
            ->pluck('placements.server_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all();

        if ($servers === []) {
            throw new PlacementFailed('This cron requests a path on '.($app->name ?? 'its app').', which doesn\'t run in this environment yet. Deploy the app first.');
        }

        return new PlacementRequest(
            replicas: 1,
            memoryMb: $request->memoryMb,
            cpus: $request->cpus,
            requiredLabels: $request->requiredLabels,
            previousServerIds: $request->previousServerIds,
            strategy: $request->strategy,
            allowServerIds: array_values($request->allowServerIds === null ? $servers : array_intersect($request->allowServerIds, $servers)),
            denyServerIds: $request->denyServerIds,
            preview: $request->preview,
            production: $request->production,
            existingServerIds: $request->existingServerIds,
            expectedMemoryMb: 0,
        );
    }

    public function createPlacement(Deployment $deployment, ServiceSpec $spec, int $slot, int $serverId): Placement
    {
        return Placement::query()->create([
            'team_id' => $deployment->team_id,
            'service_instance_id' => $deployment->service_instance_id,
            'deployment_id' => $deployment->id,
            'server_id' => $serverId,
            'slot' => $slot,
            'workload_id' => PublicId::generate('wl'),
            'memory_mb' => $spec->scaling->memoryMb,
            'cpus' => $spec->scaling->cpus,
        ]);
    }

    /**
     * The same replica again under a fresh workload id (a stopped stateful
     * replica that comes back after a failed rollout), keeping its limits.
     */
    public function recreatePlacement(Placement $placement): Placement
    {
        $placement->delete();

        return Placement::query()->create([
            'team_id' => $placement->team_id,
            'service_instance_id' => $placement->service_instance_id,
            'deployment_id' => $placement->deployment_id,
            'server_id' => $placement->server_id,
            'slot' => $placement->slot,
            'workload_id' => PublicId::generate('wl'),
            'memory_mb' => $placement->memory_mb,
            'cpus' => $placement->cpus,
        ]);
    }

    /**
     * The scheduler's view of the team's approved servers. Only `online`
     * servers are eligible; the workloads counted are the serving ones of
     * every other service instance.
     *
     * @return list<SchedulableServer>
     */
    public function servers(int $teamId, ?int $excludeInstanceId = null): array
    {
        $servers = Server::query()
            ->where('team_id', $teamId)
            ->approved()
            ->orderBy('id')
            ->get();

        $placements = Placement::query()
            ->whereIn('server_id', $servers->modelKeys())
            ->when($excludeInstanceId !== null, static fn ($query) => $query->where('service_instance_id', '!=', $excludeInstanceId))
            ->where('role', WorkloadRole::Serving->value)
            ->get(['server_id', 'service_instance_id', 'memory_mb', 'cpus', 'phase', 'created_at']);
        $peaks = $this->measuredMemory(array_values(array_unique($placements->map(static fn (Placement $placement): int => $placement->service_instance_id)->all())));
        // Hibernating replicas (docs/24 §8.2): no recent samples, so their 7-day peak.
        $asleep = $placements->filter(static fn (Placement $placement): bool => $placement->phase === WorkloadPhase::Hibernating);
        $asleepIds = array_values(array_unique($asleep->map(static fn (Placement $placement): int => $placement->service_instance_id)->all()));
        $asleepPeaks = $this->measuredMemory($asleepIds, hours: 24 * 7);
        $previews = [];

        if ($asleepIds !== []) {
            foreach (ServiceInstance::query()->whereKey($asleepIds)->whereHas('environment', static fn (Builder $query) => $query->where('kind', EnvironmentKind::Preview->value))->get(['id']) as $instance) {
                $previews[$instance->id] = true;
            }
        }
        $placements = $placements->groupBy('server_id');

        $headroom = config()->integer('launchroom.scheduling.reserved_memory_mb');
        $controlPlane = config()->integer('launchroom.scheduling.control_plane_reserved_memory_mb');
        // Sources of open server moves drain (docs/14 §13.2).
        $moving = MovingServers::targets($teamId);

        return array_values($servers->map(function (Server $server) use ($placements, $peaks, $asleepPeaks, $previews, $headroom, $controlPlane, $moving): SchedulableServer {
            /** @var Collection<int, Placement> $here */
            $here = $placements->get($server->id) ?? new Collection;
            $expected = 0;
            $limits = 0;
            $cpus = 0.0;
            $unseen = 0;
            $unmeasured = 0;
            $measured = $server->availableMemory();

            foreach ($here as $placement) {
                $hibernating = $placement->phase === WorkloadPhase::Hibernating;

                // A hibernating preview counts nothing: previews are overcommitted on
                // purpose and the server's wake admission is the guard (docs/24 §8.2).
                if ($hibernating && isset($previews[$placement->service_instance_id])) {
                    continue;
                }

                $need = $this->expected($placement->memory_mb, $hibernating ? ($asleepPeaks[$placement->service_instance_id] ?? null) : ($peaks[$placement->service_instance_id] ?? null));
                $expected += $need;
                $limits += $placement->memory_mb;
                $cpus += $placement->cpus;

                // Not in the measurement yet: placed after it, or not running yet.
                // A hibernating lasting service keeps its room: its memory is
                // free in the measurement but it comes back on the next request.
                if ($measured !== null && ($hibernating || in_array($placement->phase, WorkloadPhase::starting(), true) || $placement->created_at?->addSeconds(self::SETTLES_AFTER_SECONDS)->greaterThan($measured[1]) === true)) {
                    $unseen += $need;
                    $unmeasured += $hibernating ? 0 : $need;
                }
            }

            return new SchedulableServer(
                id: $server->id,
                // A role the machine can't take (a Mac on Docker Desktop, D53) doesn't place.
                roles: array_values(array_filter($server->roles->all(), static fn (ServerRole $role): bool => HostRoleLimits::refusal($server, $role) === null)),
                labels: $server->labels,
                online: $server->status === ServerStatus::Online,
                memoryMb: $server->memoryMb(),
                allocatedMemoryMb: $expected,
                cpus: $server->cpus(),
                allocatedCpus: round($cpus, 2),
                allowPreviews: $server->allow_previews,
                allowProduction: $server->allow_production,
                platform: ServerPlatform::of($server),
                reservedMemoryMb: $headroom + ($server->is_control_plane ? $controlPlane : 0),
                name: $server->name,
                draining: isset($moving[$server->id]),
                availableMemoryMb: $measured === null ? null : $measured[0] - $headroom - $unseen,
                limitMemoryMb: $limits,
                unmeasuredMemoryMb: $unmeasured,
            );
        })->all());
    }

    /**
     * What one replica of $instance is expected to use with $limitMb: its
     * measured peak, at least `replica_memory_mb`, at most the limit (D72).
     */
    public function expectedMemoryMb(ServiceInstance $instance, int $limitMb): int
    {
        return $this->expected($limitMb, $this->measuredMemory([$instance->id])[$instance->id] ?? null);
    }

    /**
     * @param  list<int>  $instanceIds
     * @return array<int, int> service instance id => MB
     */
    public function measuredMemory(array $instanceIds, int $hours = 6): array
    {
        if ($instanceIds === []) {
            return [];
        }

        /** @var array<int, int> */
        return DB::table('workload_metric_samples')
            ->whereIn('service_instance_id', $instanceIds)
            ->where('resolution', $hours > 24 ? 10 : 1)
            ->where('at', '>=', now()->subHours($hours))
            ->whereNotNull('mem_mb')
            ->groupBy('service_instance_id')
            ->selectRaw('service_instance_id, max(mem_mb) as peak')
            ->pluck('peak', 'service_instance_id')
            ->map(static fn (mixed $peak): int => is_numeric($peak) ? (int) $peak : 0)
            ->all();
    }

    private function expected(int $limitMb, ?int $peakMb): int
    {
        return min($limitMb, max(config()->integer('launchroom.scheduling.replica_memory_mb'), $peakMb ?? 0));
    }

    /**
     * @param  list<int>  $existingServerIds
     * @param  bool  $anywhere  where its volumes are doesn't matter: they are empty
     */
    public function request(ServiceInstance $instance, ScalingSettings $scaling, ?Deployment $deployment, int $replicas, array $existingServerIds = [], bool $anywhere = false): PlacementRequest
    {
        $instance->loadMissing(['volumes', 'service', 'environment']);
        $mounted = MountedVolumes::for($instance);
        $stateful = $instance->isStateful();
        $ids = $this->serverIds($instance->team_id, [...$scaling->allowServers, ...$scaling->denyServers]);
        $allowed = $scaling->allowServers === [] ? null : array_values(array_filter(array_map(static fn (string $id): ?int => $ids[$id] ?? null, $scaling->allowServers), is_int(...)));

        // An allow-list naming a server that is being moved away from also
        // allows the move's target (docs/14 §13.2).
        if ($allowed !== null) {
            foreach (MovingServers::targets($instance->team_id) as $source => $target) {
                if (in_array($source, $allowed, true) && ! in_array($target, $allowed, true)) {
                    $allowed[] = $target;
                }
            }
        }
        // Data several servers use: only on those that can reach it now (D170).
        foreach ($mounted as $volume) {
            if ($volume->onSeveralServers()) {
                $reach = SharedVolumeServers::of($volume);
                $allowed = $allowed === null ? $reach : array_values(array_intersect($allowed, $reach));
            }
        }

        $source = $instance->service->source;
        // A built image has one platform; so has a flavour image published
        // for one only (PostGIS: amd64, D132).
        $platform = $deployment?->plan->platform
            ?? ($source instanceof DatabaseSource ? $source->flavour?->onlyPlatform() : null);

        /** @var list<int> $previous */
        $previous = $instance->active_deployment_id === null ? [] : Placement::query()
            ->where('deployment_id', $instance->active_deployment_id)
            ->get(['server_id'])
            ->map(static fn (Placement $placement): int => $placement->server_id)
            ->unique()
            ->values()
            ->all();

        return new PlacementRequest(
            replicas: $replicas,
            memoryMb: $scaling->memoryMb,
            cpus: $scaling->cpus,
            requiredLabels: $scaling->placementLabels,
            stateful: $stateful,
            pinnedServerId: $stateful && ! $anywhere ? $mounted->first(static fn (Volume $volume): bool => $volume->server_id !== null)?->server_id : null,
            previousServerIds: $previous,
            strategy: $scaling->strategy,
            // An allow-list naming only servers that are gone allows nothing.
            allowServerIds: $allowed,
            denyServerIds: array_values(array_filter(array_map(static fn (string $id): ?int => $ids[$id] ?? null, $scaling->denyServers), is_int(...))),
            preview: $instance->environment->kind === EnvironmentKind::Preview,
            production: $instance->environment->kind === EnvironmentKind::Production,
            platform: $platform,
            existingServerIds: $existingServerIds,
            expectedMemoryMb: $this->expectedMemoryMb($instance, $scaling->memoryMb),
        );
    }

    /**
     * @param  list<string>  $publicIds
     * @return array<string, int>
     */
    private function serverIds(int $teamId, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        $ids = [];

        // A server replaced by "Replace server" stands for its replacement (docs/14 §5.3).
        foreach (Server::query()->where('team_id', $teamId)->whereIn('public_id', $publicIds)->get(['id', 'public_id', 'replaced_by_server_id']) as $server) {
            $ids[$server->public_id] = $server->replaced_by_server_id ?? $server->id;
        }

        return $ids;
    }
}
