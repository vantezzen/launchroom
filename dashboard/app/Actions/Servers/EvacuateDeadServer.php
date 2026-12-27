<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Canvas\PlacementIssueData;
use App\Data\Specs\ServiceSpec;
use App\Data\Storage\DataRescueData;
use App\Enums\AuditAction;
use App\Enums\DeploymentStatus;
use App\Enums\PlacementIssueKind;
use App\Enums\ServerStatus;
use App\Enums\WorkloadRole;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Jobs\AdvanceDeploymentJob;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Queries\Storage\DataRescues;
use App\Scheduling\PlacementFailed;
use App\Services\Deployments\Placer;
use App\Services\Deployments\RequestCronPlacements;
use App\Services\Ingress\EdgeServers;
use Illuminate\Support\Facades\Log;

/**
 * Moves replicas off a dead server (docs/02 §6, research §3, §8). Runs in the
 * caller's transaction with the server row locked.
 *
 * - draining workloads on it are dropped (they were going away anyway);
 * - each serving replica of a stateless service gets a new placement (same
 *   deployment, same slot, new workload id) on a healthy server chosen by the
 *   scheduler with the set's other replicas as existing ones (anti-affinity
 *   and capacity), and the dead one is deleted. The dead server's NodeState
 *   is rendered without it, so when the server returns its launchroomd
 *   stops the orphan (the reconciler removes managed containers that left
 *   the desired state);
 * - a request-path cron (D139) follows its app: it moves to where the app's
 *   replicas went ({@see RequestCronPlacements});
 * - stateful services are never moved (their volume lives there; no fencing,
 *   so no split-brain): the instance is marked degraded
 *   (`placement_issue.kind = stateful_server_down`), audited once, and the
 *   UI offers what is possible: start it on another server that sees its
 *   data, move its disk, or restore a backup ({@see DataRescues});
 * - a replica no other server can take stays where it is (it may come back)
 *   and the instance is marked `unplaceable` with the scheduler's reason;
 *   the next liveness tick retries.
 */
final readonly class EvacuateDeadServer
{
    public function __construct(
        private Placer $placer,
        private RenderNodeState $renderNodeState,
        private RecordAuditEvent $audit,
        private RequestCronPlacements $requestCrons,
    ) {}

    /**
     * @return int replicas moved
     */
    public function handle(Server $dead): int
    {
        $placements = Placement::query()
            ->where('server_id', $dead->id)
            ->with(['deployment.revision', 'serviceInstance.service', 'serviceInstance.environment', 'serviceInstance.volumes', 'serviceInstance.volumeMounts.volume'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($placements->isEmpty()) {
            return 0;
        }

        $touched = [$dead->id];
        $advance = [];
        $moved = [];
        /** @var list<int> $apps */
        $apps = [];
        /** @var list<string> $followed */
        $followed = [];
        $dropped = 0;

        foreach ($placements as $placement) {
            $instance = $placement->serviceInstance;

            if ($placement->role === WorkloadRole::Draining) {
                $placement->delete();
                $dropped++;

                continue;
            }

            if ($instance->isStateful()) {
                $this->markStatefulDown($instance, $dead);

                continue;
            }

            if (RequestCronPlacements::requestsPath($placement)) {
                // It follows its app below, wherever the app's replicas go.
                $followed[] = $placement->workload_id;

                continue;
            }

            $deployment = $placement->deployment;
            $spec = $deployment->revision?->spec->service($instance->service->public_id);

            if (! $spec instanceof ServiceSpec) {
                continue;
            }

            $others = array_values(Placement::query()
                ->where('deployment_id', $deployment->id)
                ->whereKeyNot($placement->id)
                ->where('role', WorkloadRole::Serving->value)
                ->whereIn('server_id', Server::query()->select('id')->where('status', ServerStatus::Online->value))
                ->get(['server_id'])
                ->map(static fn (Placement $other): int => $other->server_id)
                ->all());

            try {
                $target = $this->placer->plan($deployment, $spec, 1, $others)->serverIds[0];
            } catch (PlacementFailed $e) {
                $this->mark($instance, PlacementIssueKind::Unplaceable, "Replicas on {$dead->name} could not move to another server: {$e->getMessage()}", $dead);

                continue;
            }

            $slot = $placement->slot;
            $placement->delete();
            $this->placer->createPlacement($deployment, $spec, $slot, $target);

            $touched[] = $target;
            $moved[] = $placement->workload_id;
            $apps[] = $instance->id;

            if (in_array($deployment->status, DeploymentStatus::inFlight(), true)) {
                $advance[$deployment->id] = true;
            }
        }

        if ($apps !== []) {
            $after = $this->requestCrons->follow(array_values(array_unique($apps)));
            $touched = [...$touched, ...$after];
            $moved = [...$moved, ...array_values(array_filter($followed, static fn (string $workload): bool => ! Placement::query()->where('workload_id', $workload)->exists()))];
        }

        if ($moved === [] && $dropped === 0) {
            return 0;
        }

        foreach (Server::query()->whereKey(array_unique([...$touched, ...EdgeServers::ids($dead->team_id)]))->orderBy('id')->get() as $server) {
            $this->renderNodeState->handle($server);
        }

        foreach (array_keys($advance) as $deploymentId) {
            dispatch(new AdvanceDeploymentJob($deploymentId))->afterCommit();
        }

        if ($moved !== []) {
            Log::warning('Rescheduled replicas off a dead server.', ['server' => $dead->public_id, 'workloads' => $moved]);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ReplicasRescheduled,
                actor: AuditActor::system(),
                teamId: $dead->team_id,
                subjectType: 'server',
                subjectId: $dead->public_id,
                meta: ['workloads' => $moved, 'lastSeenAt' => $dead->last_seen_at?->toIso8601String()],
            ));
        }

        return count($moved);
    }

    private function markStatefulDown(ServiceInstance $instance, Server $dead): void
    {
        $marked = $instance->placement_issue?->kind === PlacementIssueKind::StatefulServerDown;
        // Asked again every time: another server may see the data by now, or no longer.
        $rescue = DataRescues::of($instance, $dead);
        $this->mark($instance, PlacementIssueKind::StatefulServerDown, DataRescues::advice($instance, $dead, $rescue), $dead, $rescue);

        if ($marked) {
            return;
        }

        Log::warning('A stateful service is down with its server.', ['server' => $dead->public_id, 'instance' => $instance->public_id]);

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceDegraded,
            actor: AuditActor::system(),
            teamId: $instance->team_id,
            subjectType: 'service_instance',
            subjectId: $instance->public_id,
            meta: ['server' => $dead->public_id, 'reason' => PlacementIssueKind::StatefulServerDown->value],
        ));
    }

    private function mark(ServiceInstance $instance, PlacementIssueKind $kind, string $message, Server $server, ?DataRescueData $rescue = null): void
    {
        $current = $instance->placement_issue;
        $message = mb_substr($message, 0, 1000);

        if ($current !== null && $current->kind === $kind && $current->message === $message) {
            return;
        }

        $instance->forceFill(['placement_issue' => new PlacementIssueData(
            kind: $kind,
            message: $message,
            serverId: $server->public_id,
            since: $current->since ?? now()->toIso8601String(),
            rescue: $rescue,
        )])->save();
        // The service says "Degraded" or "Server down" (D108).
        ServiceStatusChanged::forInstances([$instance->id]);
    }
}
