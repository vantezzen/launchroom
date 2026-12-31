<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Actions\Recoveries\TrackRecoveries;
use App\Data\Deployments\ContainerExitData;
use App\Data\Holds\Hold;
use App\Data\Protocol\V1\LogLine;
use App\Data\Protocol\V1\WorkloadEvent;
use App\Data\Services\HealthcheckSettings;
use App\Data\Specs\ServiceSpec;
use App\Enums\DeploymentStatus;
use App\Enums\HealthcheckType;
use App\Enums\LogSourceKind;
use App\Enums\WorkloadEventKind;
use App\Enums\WorkloadEventReason;
use App\Enums\WorkloadFailureCode;
use App\Events\LogChunksStored;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\LogChunk;
use App\Models\Placement;
use App\Models\Server;
use App\Services\Deployments\DeploymentLogMasker;
use App\Services\Deployments\RetiredWorkloads;
use App\Services\Holds\Holds;
use App\Services\Logs\StoredLogLines;
use App\Services\Storage\StorageClaims;
use App\Support\Deployments\EffectiveDeploy;
use App\Support\Deployments\LifecycleLines;
use App\Support\Deployments\LogSections;
use App\Support\Logs\LogChunkRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

/**
 * Stores launchroomd's container lifecycle events (Report.events, D68,
 * docs/15 §6) as management lines of their deployment's log: one chunk per
 * event (`source_kind` deployment, `seq` = the event's seq, so a re-sent
 * event is stored once), in the step the deployment was in (rollout, health,
 * route; `runtime` once it is live), `stream` system. They show on the
 * deployment's Steps and in the service's Logs tab.
 *
 * A server only writes about what it runs: the workload's placement on this
 * server, else one launchroom just retired (RetiredWorkloads), else the
 * event's deployment with a task or placement here. An exit's last lines go
 * to the placement (`last_exit` with its signal, whether launchroom stopped
 * it and launchroomd's typed start failure, G1/G5) and, for a live
 * deployment, into the log after the exit line, as do the last lines of a
 * stopped, removed or health-restarted container (G8); while a deployment
 * rolls out, the container's output is in the log already (startup output).
 * Last lines that are stored as runtime output too stay with the exit, which
 * is kept for longer, but are marked as a `copy` the log explorer skips.
 * Events of a live deployment also feed the recovery stories (D167,
 * TrackRecoveries).
 */
final readonly class RecordWorkloadEvents
{
    public function __construct(
        private DeploymentLogMasker $masker,
        private TrackRecoveries $recoveries,
        private StoredLogLines $storedLines,
    ) {}

    /**
     * @param  list<WorkloadEvent>  $events
     */
    public function handle(Server $server, array $events): void
    {
        if ($events === []) {
            return;
        }

        $placements = Placement::query()
            ->where('server_id', $server->id)
            ->whereIn('workload_id', array_values(array_unique(array_map(static fn (WorkloadEvent $event): string => $event->workload, $events))))
            ->get()
            ->keyBy('workload_id');

        /** @var array<int, Deployment|null> $deployments */
        $deployments = [];
        /** @var list<array{WorkloadEvent, Deployment, non-empty-list<array<string, mixed>>}> $entries */
        $entries = [];
        $sources = [];

        foreach ($events as $event) {
            $placement = $placements->get($event->workload);
            $deploymentId = $placement instanceof Placement ? $placement->deployment_id : (RetiredWorkloads::deploymentOf($server->id, $event->workload) ?? $this->claimed($server, $event));

            if ($deploymentId === null) {
                continue;
            }

            $deployment = $deployments[$deploymentId] ??= Deployment::query()
                ->where('team_id', $server->team_id)
                ->whereKey($deploymentId)
                ->with(['revision', 'serviceInstance.service', 'environment'])
                ->first();

            if (! $deployment instanceof Deployment) {
                continue;
            }

            if ($event->code instanceof WorkloadFailureCode) {
                $event->message = StorageClaims::words($server->team_id, $event->code, is_string($event->message) ? $event->message : null) ?? new Optional;
            }

            $section = LogSections::current($deployment);
            $context = $this->context($server, $deployment, $placement);
            $line = $context->line($event);

            // A live container's restarts become recovery stories (D167).
            if ($section === 'runtime') {
                $this->recoveries->handle($server, $deployment, $event, $context->healthcheck instanceof HealthcheckSettings && $context->healthcheck->type !== HealthcheckType::None);
            }
            $lines = [['time' => $event->at, 'stream' => 'system', 'text' => $line['text'], 'step' => $section, 'level' => $line['level']]];

            $output = array_map(fn (LogLine $out): array => [
                'time' => $out->time,
                'stream' => $out->stream,
                'text' => $this->masker->mask($deployment->id, $out->text),
            ], $event->lines());
            $code = $event->code instanceof WorkloadFailureCode ? $event->code : null;
            $message = is_string($event->message) && $event->message !== '' ? $this->masker->mask($deployment->id, $event->message) : null;

            if ($event->kind === WorkloadEventKind::Exited && $placement instanceof Placement) {
                $placement->forceFill(['last_exit' => new ContainerExitData(
                    at: $event->at,
                    code: is_int($event->exitCode) ? $event->exitCode : null,
                    oomKilled: $event->oomKilled === true,
                    output: $output,
                    signal: is_int($event->signal) ? $event->signal : null,
                    byLaunchroom: $event->byLaunchroom === true,
                    failure: $code,
                    message: $code instanceof WorkloadFailureCode ? $message : null,
                )])->save();
            }

            // Hibernation stops its members on purpose (docs/24): the exit
            // just before is not a "last exit" worth showing in the panel.
            if ($event->kind === WorkloadEventKind::Stopped && $event->reason === WorkloadEventReason::Hibernated && $placement instanceof Placement
                && $placement->last_exit instanceof ContainerExitData && $placement->last_exit->byLaunchroom && $this->within($placement->last_exit->at, $event->at, 120)) {
                $placement->forceFill(['last_exit' => null])->save();
            }

            // A typed create or start failure (G5): kept like an exit, so
            // the failed step and the panel can say why.
            if ($event->kind === WorkloadEventKind::CreateFailed && $code instanceof WorkloadFailureCode && $placement instanceof Placement) {
                $placement->forceFill(['last_exit' => new ContainerExitData(
                    at: $event->at,
                    output: $output,
                    failure: $code,
                    message: $message,
                )])->save();
            }

            // The last lines of an exit, and of a container launchroom
            // stopped or removed (G8), follow the line once the deployment
            // is live; while it rolls out, its output is in the log already.
            if ($section === 'runtime' && in_array($event->kind, [WorkloadEventKind::Exited, WorkloadEventKind::Stopped, WorkloadEventKind::Removed, WorkloadEventKind::Restarted], true)) {
                foreach ($output as $out) {
                    $lines[] = [...$out, 'step' => $section];
                }
            }

            $entries[] = [$event, $deployment, $lines];
            $sources[$deployment->public_id] = ['kind' => LogSourceKind::Deployment, 'id' => $deployment->public_id];
        }

        if ($entries === []) {
            return;
        }

        DB::transaction(function () use ($server, $entries): void {
            $this->storedLines->hold($server->id, array_map(static fn (array $entry): int => $entry[1]->id, $entries));
            $scopes = array_map(static fn (array $entry): LogChunkRow => LogChunkRow::scopeOf($entry[1]), $entries);
            $known = $this->storedLines->known($server->id, array_map(static fn (LogChunkRow $scope, array $entry): array => [$scope, $entry[2]], $scopes, $entries));

            LogChunk::query()->insertOrIgnore(array_map(function (array $entry, LogChunkRow $scope, array $known) use ($server): array {
                [$event, $deployment, $lines] = $entry;
                $lines = array_map(static fn (array $line, bool $copy): array => $copy ? [...$line, 'copy' => true] : $line, $lines, $known);

                return LogChunkRow::build($server->team_id, $server->id, LogSourceKind::Deployment, $deployment->public_id, $event->seq, $lines, false, $scope);
            }, $entries, $scopes, $known));
        });
        event(new LogChunksStored($server->team_id, $server->id, array_values($sources)));
    }

    /**
     * The event's own deployment, if it ran here (a task or a placement).
     */
    private function claimed(Server $server, WorkloadEvent $event): ?int
    {
        if (! is_string($event->deployment)) {
            return null;
        }

        $id = Deployment::query()->where('team_id', $server->team_id)->where('public_id', $event->deployment)->value('id');

        if (! is_int($id)) {
            return null;
        }

        $ranHere = Placement::query()->where('server_id', $server->id)->where('deployment_id', $id)->exists()
            || DaemonTask::query()->where('server_id', $server->id)->where('deployment_id', $id)->exists();

        return $ranHere ? $id : null;
    }

    private function context(Server $server, Deployment $deployment, ?Placement $placement): LifecycleLines
    {
        $instance = $deployment->serviceInstance;
        $spec = $deployment->revision?->spec->service($instance->service->public_id);
        $effective = $spec instanceof ServiceSpec ? EffectiveDeploy::for($spec, $deployment) : null;

        $replacedBy = null;

        if ($instance->active_deployment_id !== null && $instance->active_deployment_id !== $deployment->id && $deployment->status === DeploymentStatus::Superseded) {
            $replacedBy = Deployment::query()->whereKey($instance->active_deployment_id)->value('public_id');
        }

        $hold = Holds::blocking($instance->id);
        $removedBecause = match (true) {
            $instance->stopped_at !== null => 'the service was stopped',
            $hold instanceof Hold => $hold->reason,
            $deployment->status === DeploymentStatus::Failed => "the deployment didn't go live",
            $deployment->status === DeploymentStatus::Cancelled => 'the deployment was cancelled',
            default => null,
        };

        return new LifecycleLines(
            server: $server->name,
            replica: $placement instanceof Placement ? $placement->slot + 1 : null,
            port: $effective?->port,
            healthcheck: $effective?->healthcheck,
            replacedBy: is_string($replacedBy) ? $replacedBy : null,
            removedBecause: $removedBecause,
        );
    }

    /** Whether $earlier is at most $seconds before $later (RFC 3339 times). */
    private function within(?string $earlier, string $later, int $seconds): bool
    {
        if ($earlier === null) {
            return false;
        }

        try {
            $gap = CarbonImmutable::parse($later)->getTimestamp() - CarbonImmutable::parse($earlier)->getTimestamp();
        } catch (\Throwable) {
            return false;
        }

        return $gap >= 0 && $gap <= $seconds;
    }
}
