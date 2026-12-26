<?php

declare(strict_types=1);

namespace App\Actions\Recoveries;

use App\Data\Protocol\V1\WorkloadEvent;
use App\Enums\Recoveries\RecoveryKind;
use App\Enums\Recoveries\RecoveryStatus;
use App\Enums\ServiceKind;
use App\Enums\WorkloadEventKind;
use App\Enums\WorkloadEventReason;
use App\Models\Deployment;
use App\Models\Recoveries\Recovery;
use App\Models\Server;
use App\Support\Deployments\ExitMeaning;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Turns a live container's workload events into recovery stories (D167,
 * docs/08 §26). Called by RecordWorkloadEvents for events of the live
 * deployment only (the `runtime` step): a rollout's failures belong to the
 * deployment, not to a story.
 *
 * - health failing: a watch starts; passing again without a restart drops it
 *   (it healed by itself, nothing launchroom did).
 * - an exit with an error that launchroom didn't cause: a crash watch.
 * - restarted (launchroomd's liveness restart, or Docker's restart policy):
 *   the watch is restarting. Without a health check a crash counts as
 *   recovered at the restart.
 * - health passing after a restart: recovered.
 * - failing again within SETTLE_SECONDS of the restart or recovery:
 *   relapsed, and no new watch for RELAPSE_QUIET_MINUTES (a crash loop is the
 *   service's Crashed status, not a stream of stories).
 * - launchroom stopping or replacing the container: the watch is dropped.
 *
 * Idempotent per event: the transitions only move forward, and a re-sent
 * event finds the row already past it.
 */
final readonly class TrackRecoveries
{
    /** No new watch for a workload this long after it relapsed. */
    public const int RELAPSE_QUIET_MINUTES = 10;

    public function handle(Server $server, Deployment $deployment, WorkloadEvent $event, bool $hasHealthCheck): void
    {
        $instance = $deployment->serviceInstance;

        if ($instance->service->kind === ServiceKind::Cron || $instance->active_deployment_id !== $deployment->id) {
            return;
        }

        $at = CarbonImmutable::parse($event->at);

        DB::transaction(function () use ($server, $deployment, $event, $hasHealthCheck, $at): void {
            $open = Recovery::query()
                ->where('server_id', $server->id)
                ->where('workload_id', $event->workload)
                ->whereIn('status', array_map(static fn (RecoveryStatus $status): string => $status->value, RecoveryStatus::open()))
                ->lockForUpdate()
                ->latest('id')
                ->first();

            match ($event->kind) {
                WorkloadEventKind::HealthFailing => $open instanceof Recovery || $this->relapsed($server, $event->workload, $at)
                    ? null
                    : $this->watch($server, $deployment, $event->workload, RecoveryKind::Unresponsive, null, $at),
                WorkloadEventKind::Exited => $this->exited($server, $deployment, $event, $open, $at),
                WorkloadEventKind::Restarted => $this->restarted($server, $deployment, $event, $open, $hasHealthCheck, $at),
                WorkloadEventKind::HealthPassing => $this->passing($open, $at),
                WorkloadEventKind::Stopped, WorkloadEventKind::Removed => $open?->delete(),
                default => null,
            };
        });
    }

    private function exited(Server $server, Deployment $deployment, WorkloadEvent $event, ?Recovery $open, CarbonImmutable $at): void
    {
        $code = is_int($event->exitCode) ? $event->exitCode : null;
        $oom = $event->oomKilled === true;

        if ($event->byLaunchroom === true || (! $oom && ($code === null || $code === 0))) {
            return;
        }

        // Down again soon after a restart: a loop, not a recovery.
        if ($open instanceof Recovery && $open->status === RecoveryStatus::Restarting && $this->soon($open->restarted_at, $at)) {
            $open->transitionTo(RecoveryStatus::Relapsed);

            return;
        }

        $recent = Recovery::query()
            ->where('server_id', $server->id)
            ->where('workload_id', $event->workload)
            ->where('status', RecoveryStatus::Recovered->value)
            ->where('recovered_at', '>=', $at->subSeconds(Recovery::SETTLE_SECONDS))
            ->latest('id')
            ->first();

        if ($recent instanceof Recovery) {
            $recent->transitionTo(RecoveryStatus::Relapsed);

            return;
        }

        if ($open instanceof Recovery || $this->relapsed($server, $event->workload, $at)) {
            return;
        }

        $meaning = ExitMeaning::notable($code, $oom, is_int($event->signal) ? $event->signal : null);
        $cause = $meaning === null ? ($code === null ? null : "exit code {$code}") : preg_replace('/^it /', '', $meaning);

        $this->watch($server, $deployment, $event->workload, RecoveryKind::Crashed, $cause, $at);
    }

    private function restarted(Server $server, Deployment $deployment, WorkloadEvent $event, ?Recovery $open, bool $hasHealthCheck, CarbonImmutable $at): void
    {
        $health = $event->reason === WorkloadEventReason::Health;

        if (! $open instanceof Recovery) {
            // A liveness restart whose failing checks came before this
            // dashboard saw them: the story starts at the restart.
            if (! $health || $this->relapsed($server, $event->workload, $at)) {
                return;
            }

            $open = $this->watch($server, $deployment, $event->workload, RecoveryKind::Unresponsive, null, $at);
        }

        if ($open->status !== RecoveryStatus::Watching) {
            return;
        }

        $open->restarted_at = $at;
        $open->transitionTo(RecoveryStatus::Restarting);

        // Nothing will say "passing": running again is the recovery.
        if (! $hasHealthCheck && $open->kind === RecoveryKind::Crashed) {
            $open->recovered_at = $at;
            $open->transitionTo(RecoveryStatus::Recovered);
        }
    }

    private function passing(?Recovery $open, CarbonImmutable $at): void
    {
        if (! $open instanceof Recovery) {
            return;
        }

        if ($open->status === RecoveryStatus::Watching) {
            $open->delete();

            return;
        }

        $open->recovered_at = $at;
        $open->transitionTo(RecoveryStatus::Recovered);
    }

    private function watch(Server $server, Deployment $deployment, string $workload, RecoveryKind $kind, ?string $cause, CarbonImmutable $at): Recovery
    {
        $recovery = new Recovery([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'environment_id' => $deployment->environment_id,
            'service_instance_id' => $deployment->service_instance_id,
            'deployment_id' => $deployment->id,
            'workload_id' => $workload,
            'kind' => $kind,
            'cause' => $cause === null ? null : mb_substr($cause, 0, 200),
            'started_at' => $at,
        ]);
        $recovery->status = RecoveryStatus::Watching;
        $recovery->save();

        return $recovery;
    }

    private function relapsed(Server $server, string $workload, CarbonImmutable $at): bool
    {
        return Recovery::query()
            ->where('server_id', $server->id)
            ->where('workload_id', $workload)
            ->where('status', RecoveryStatus::Relapsed->value)
            ->where('updated_at', '>=', $at->subMinutes(self::RELAPSE_QUIET_MINUTES))
            ->exists();
    }

    private function soon(?CarbonInterface $then, CarbonImmutable $at): bool
    {
        return $then instanceof CarbonInterface && $at->getTimestamp() - $then->getTimestamp() <= Recovery::SETTLE_SECONDS;
    }
}
