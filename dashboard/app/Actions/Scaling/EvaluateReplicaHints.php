<?php

declare(strict_types=1);

namespace App\Actions\Scaling;

use App\Data\Protocol\V1\BuildSummary;
use App\Data\Scaling\ReplicaHintFinding;
use App\Data\Specs\ServiceSpec;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Events\CanvasChanged;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Queries\CurrentEnvironmentSpec;
use App\Queries\Metrics\ReplicaHintMetrics;
use App\Scheduling\PlacementFailed;
use App\Scheduling\Scheduler;
use App\Services\Deployments\Placer;
use App\Services\Variables\ReplicaWarnings;
use App\Support\Scaling\ReplicaHint;
use App\Support\Scaling\ReplicaHintInput;
use App\Support\Scaling\ReplicaHintVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The CPU-bound hint (D153, docs/15 §2.5), every 10 minutes
 * (`launchroom:scaling:replica-hints`): for every running app and image
 * service of a lasting environment whose replicas used a fair share of
 * their CPU in the last hour, ReplicaHint decides from the metrics and the
 * service's facts; a finding is stored on the instance
 * (`replica_hint`, `since` kept while it keeps holding) and cleared when it
 * no longer holds. A running service whose replicas didn't change keeps
 * its finding through misses shorter than GRACE_MINUTES, so one quieter
 * check doesn't restart the 24 hours before Needs attention. Idempotent: running
 * it twice in a minute writes the same thing. It never notifies anyone.
 */
final readonly class EvaluateReplicaHints
{
    /** How long a finding outlives evaluations that don't hold (three of them). */
    public const int GRACE_MINUTES = 30;

    public function __construct(
        private ReplicaHintMetrics $metrics,
        private Placer $placer,
        private ReplicaWarnings $warnings,
        private CurrentEnvironmentSpec $currentSpec,
    ) {}

    /**
     * @return array{evaluated: int, holding: int, cleared: int}
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $averages = $this->metrics->averageCores($now);
        /** @var list<int> $hinted */
        $hinted = ServiceInstance::query()->whereNotNull('replica_hint')->pluck('id')->all();
        $ids = array_values(array_unique([...array_keys($averages), ...$hinted]));
        $result = ['evaluated' => 0, 'holding' => 0, 'cleared' => 0];

        if ($ids === []) {
            return $result;
        }

        $instances = ServiceInstance::query()
            ->whereKey($ids)
            ->with(['service', 'environment.project', 'activeDeployment'])
            ->get();

        foreach ($instances as $instance) {
            $result['evaluated']++;
            $verdict = $this->verdict($instance, $averages[$instance->id] ?? 0.0, $now);
            $before = $instance->replica_hint;
            $finding = $verdict instanceof ReplicaHintVerdict && $verdict->holds() ? new ReplicaHintFinding(
                since: $before instanceof ReplicaHintFinding ? $before->since : $now->toIso8601String(),
                evaluatedAt: $now->toIso8601String(),
                replicas: $instance->scaling->replicas,
                cpuPct: (int) $verdict->cpuPct,
                memoryPct: $verdict->memoryPct,
                p95QuietMs: (float) $verdict->p95QuietMs,
                p95BusyMs: (float) $verdict->p95BusyMs,
                requestsPerMinute: (int) $verdict->requestsPerMinute,
                server: (string) $verdict->server,
            ) : null;

            if (! $finding instanceof ReplicaHintFinding && $before instanceof ReplicaHintFinding && $this->withinGrace($instance, $before, $now)) {
                continue;
            }

            if ($finding instanceof ReplicaHintFinding) {
                $result['holding']++;
            } elseif ($before instanceof ReplicaHintFinding) {
                $result['cleared']++;
            }

            if (! $finding instanceof ReplicaHintFinding && $before === null) {
                continue;
            }

            DB::transaction(static function () use ($instance, $finding, $before): void {
                $instance->forceFill(['replica_hint' => $finding])->save();

                // The panel shows or hides the insight; only a change of state redraws.
                if (($before === null) !== (! $finding instanceof ReplicaHintFinding)) {
                    CanvasChanged::forInstance($instance);
                }
            });
        }

        return $result;
    }

    /**
     * A miss that doesn't clear the finding yet: the service still runs
     * with the same replicas, and the last holding evaluation is less than
     * GRACE_MINUTES old.
     */
    private function withinGrace(ServiceInstance $instance, ReplicaHintFinding $before, CarbonImmutable $now): bool
    {
        return $instance->removed_at === null && $instance->stopped_at === null && $instance->active_deployment_id !== null
            && $instance->scaling->replicas === $before->replicas
            && CarbonImmutable::parse($before->evaluatedAt)->addMinutes(self::GRACE_MINUTES)->isAfter($now);
    }

    /**
     * Null when the service isn't one to look at closely (stopped, a
     * preview, never deployed, or clearly not busy).
     */
    private function verdict(ServiceInstance $instance, float $averageCores, CarbonImmutable $now): ?ReplicaHintVerdict
    {
        if ($instance->removed_at !== null || $instance->stopped_at !== null || $instance->active_deployment_id === null
            || $instance->environment->kind === EnvironmentKind::Preview) {
            return null;
        }

        $scaling = $instance->scaling;

        // Cheap first pass: a replica's capacity is at least min(limit, 1 core),
        // so below this share of it the hour can't have been busy.
        if ($averageCores < ReplicaHint::MIN_AVERAGE_PCT / 100 * min($scaling->cpus, 1.0)) {
            return null;
        }

        $kind = $instance->service->kind;
        $placements = Placement::query()
            ->where('service_instance_id', $instance->id)
            ->where('deployment_id', $instance->active_deployment_id)
            ->where('role', WorkloadRole::Serving->value)
            ->where('phase', '!=', WorkloadPhase::Removed->value)
            ->get(['server_id']);
        $serverIds = array_values(array_map(static fn (Placement $p): int => $p->server_id, $placements->all()));
        $cores = Server::query()->whereKey(array_unique($serverIds))->get()
            ->map(static fn (Server $server): ?int => $server->cpus())
            ->filter()
            ->min();

        [$usesSqlite, $hasWarnings] = in_array($kind, [ServiceKind::App, ServiceKind::Image], true) ? $this->stateFlags($instance) : [false, false];
        [$roomServer, $roomIdle] = $this->room($instance, $serverIds, $now);

        return ReplicaHint::evaluate(new ReplicaHintInput(
            kind: $kind,
            hasVolume: $instance->mountedVolumes()->contains(static fn (Volume $volume): bool => ! $volume->onSeveralServers()),
            usesSqlite: $usesSqlite,
            hasReplicaWarnings: $hasWarnings,
            replicas: $scaling->replicas,
            cpuLimit: $scaling->cpus,
            memoryLimitMb: $scaling->memoryMb,
            serverCores: is_int($cores) ? $cores : null,
            minutes: $this->metrics->minutes($instance->id, $now),
            buckets: $this->metrics->buckets($instance->id, $now),
            roomServer: $roomServer,
            roomIdleCores: $roomIdle,
        ));
    }

    /**
     * SQLite and Settings → Scaling's warnings, from the current spec and
     * the live version's build summary.
     *
     * @return array{bool, bool}
     */
    private function stateFlags(ServiceInstance $instance): array
    {
        $project = $instance->environment->project;
        $spec = $this->currentSpec->get($instance->environment);
        $service = $spec->service($instance->service->public_id);

        if (! $service instanceof ServiceSpec) {
            return [false, false];
        }

        $summary = $instance->activeDeployment?->plan?->summary;

        return [
            $this->warnings->usesSqlite($project, $spec, $service),
            $this->warnings->for($project, $spec, $service, $summary instanceof BuildSummary ? $summary : null) !== [],
        ];
    }

    /**
     * Where the scheduler would put one more replica, with the replicas
     * that run now staying, and that server's idle cores over the hour.
     *
     * @param  list<int>  $serverIds  servers of the live replicas
     * @return array{string|null, float|null}
     */
    private function room(ServiceInstance $instance, array $serverIds, CarbonImmutable $now): array
    {
        try {
            $request = $this->placer->request($instance, $instance->scaling, $instance->activeDeployment, 1, $serverIds);
            $plan = Scheduler::place($this->placer->servers($instance->team_id, $instance->id), $request);
        } catch (PlacementFailed) {
            return [null, null];
        }

        $server = ($plan->serverIds[0] ?? null) === null ? null : Server::query()
            ->where('team_id', $instance->team_id)
            ->whereKey($plan->serverIds[0])
            ->first();
        $cores = $server?->cpus();

        if (! $server instanceof Server || $cores === null) {
            return [null, null];
        }

        $pct = $this->metrics->serverCpuPct($server->id, $now);

        return [$server->name, $pct === null ? null : round($cores * (1 - min(100.0, $pct) / 100), 2)];
    }
}
