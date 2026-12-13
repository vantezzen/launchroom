<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\DataImportResult;
use App\Data\Services\DatabaseSource;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\DaemonTaskStatus;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\DeploymentTrigger;
use App\Enums\HoldKind;
use App\Enums\VolumeRetirementStatus;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Events\NodeStateInvalidated;
use App\Jobs\AdvanceDeploymentJob;
use App\Models\Backups\BackupRun;
use App\Models\DaemonTask;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Placement;
use App\Models\VolumeRetirement;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseUpgrades;
use App\Services\Databases\UpgradeSwitch;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Holds\HoldBlocker;
use App\Services\Holds\Holds;
use App\Services\Holds\UpgradeHolds;
use App\Services\Transfers\TransferTasks;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Moves major database upgrades forward (D148, docs/14 §15), from the
 * transfers tick, right after a step's deployment, backup or task finished,
 * and every few seconds while a run waits for servers to report. Each step
 * records its time on the run, so a restart continues where it was:
 *
 * - preparing: the safety backup finished (or there is none) and the new
 *   version runs on its volume (its staged deployment is ready) → the apps
 *   are held → holding;
 * - holding: once they stopped, the copy task starts → copying (they
 *   didn't stop in time: failed, nothing changed);
 * - copying: the task verified the copy → the old version stops →
 *   switching; it failed → failed, the old version keeps running;
 * - switching: once the old version stopped, the rows switch (UpgradeSwitch)
 *   and the new deployment is routed; once it is active the apps start →
 *   succeeded (the old one didn't stop: it serves again, failed);
 * - rolling_back: apps held, the old volume back, the old deployment run
 *   again; active → rolled_back, failed → succeeded with the reason;
 * - succeeded past `retain_until` → completed (the volume sweep deletes the
 *   old volume).
 *
 * Every failure before the switch takes the new version away
 * (AbandonUpgradeTarget) and releases the apps.
 */
final readonly class AdvanceDatabaseUpgrades
{
    public function __construct(
        private TransferTasks $tasks,
        private UpgradeSwitch $switch,
        private AbandonUpgradeTarget $abandon,
        private DeploymentFactory $factory,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @return bool whether a run waits for servers to report (the caller looks again soon)
     */
    public function handle(): bool
    {
        /** @var list<int> $ids */
        $ids = DatabaseUpgradeRun::query()
            ->where(static fn (Builder $query) => $query
                ->whereIn('status', [DatabaseUpgradeStatus::Preparing->value, DatabaseUpgradeStatus::Holding->value, DatabaseUpgradeStatus::Copying->value, DatabaseUpgradeStatus::Switching->value, DatabaseUpgradeStatus::RollingBack->value])
                ->orWhere(static fn (Builder $done) => $done->where('status', DatabaseUpgradeStatus::Succeeded->value)->where('retain_until', '<=', now())))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $waiting = false;

        foreach ($ids as $id) {
            try {
                $waiting = DB::transaction(fn (): bool => $this->advance($id)) || $waiting;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $waiting;
    }

    /**
     * @return bool whether the run waits for servers to report
     */
    private function advance(int $id): bool
    {
        $run = DatabaseUpgradeRun::query()->whereKey($id)->with(['serviceInstance.service', 'serviceInstance.environment'])->lockForUpdate()->first();

        if (! $run instanceof DatabaseUpgradeRun) {
            return false;
        }

        return match ($run->status) {
            DatabaseUpgradeStatus::Preparing => $this->preparing($run),
            DatabaseUpgradeStatus::Holding => $this->holding($run),
            DatabaseUpgradeStatus::Copying => $this->copying($run),
            DatabaseUpgradeStatus::Switching => $this->switching($run),
            DatabaseUpgradeStatus::RollingBack => $this->rollingBack($run),
            DatabaseUpgradeStatus::Succeeded => $this->windowOver($run),
            default => false,
        };
    }

    private function preparing(DatabaseUpgradeRun $run): bool
    {
        $name = $run->serviceInstance->service->name;
        $target = $this->target($run);

        if (! $target instanceof Deployment || $target->status->isTerminal()) {
            return $this->fail($run, "{$this->label($run, $run->to_version)} didn’t start: ".rtrim($target->failure_message ?? 'its deployment ended', '.').". {$name} keeps running {$this->label($run, $run->from_version)}.");
        }

        if ($run->backed_up_at === null) {
            $runs = BackupRun::query()->whereKey($run->safety_run_ids ?? [])->get();
            $failed = $runs->first(static fn (BackupRun $backup): bool => $backup->status === BackupRunStatus::Failed);

            if ($failed instanceof BackupRun) {
                return $this->fail($run, 'The safety backup failed: '.rtrim($failed->error ?? 'the backup ended early', '.').". {$name} wasn’t changed.");
            }

            if ($runs->every(static fn (BackupRun $backup): bool => $backup->status === BackupRunStatus::Succeeded)) {
                $run->forceFill(['backed_up_at' => now(), 'safety_snapshot_id' => $runs->first()?->snapshot_id])->save();
            }
        }

        if ($target->status === DeploymentStatus::Ready && $run->target_ready_at === null) {
            $run->forceFill(['target_ready_at' => now()])->save();
        }

        if ($run->backed_up_at === null || $run->target_ready_at === null) {
            return false;
        }

        $run->forceFill(['holding_since' => now()]);
        $run->transitionTo(DatabaseUpgradeStatus::Holding);
        Holds::changed(HoldKind::Upgrade, UpgradeHolds::heldBy($run));

        return true;
    }

    private function holding(DatabaseUpgradeRun $run): bool
    {
        $target = $this->target($run);
        $name = $run->serviceInstance->service->name;

        if ($target?->status !== DeploymentStatus::Ready) {
            return $this->fail($run, "{$this->label($run, $run->to_version)} stopped before the copy: ".rtrim($target->failure_message ?? 'its deployment ended', '.').". {$name} keeps running {$this->label($run, $run->from_version)}.");
        }

        $held = UpgradeHolds::heldBy($run);
        $running = Holds::running($held);

        if ($running !== []) {
            $timeout = config()->integer('launchroom.transfers.hold_timeout_seconds');

            if ($run->holding_since !== null && $run->holding_since->lt(now()->subSeconds($timeout))) {
                $blocker = HoldBlocker::describe($running);

                return $this->fail($run, "The apps that use {$name} didn’t stop within ".max(1, intdiv($timeout, 60))." minutes, so {$name} wasn’t changed.".($blocker === null ? ' Check that their servers are online and try again.' : " {$blocker} Try again once that’s resolved."));
            }

            return true;
        }

        $old = DatabaseWorkloads::servingOf($run->serviceInstance, $run->old_deployment_id);
        $new = Placement::query()->where('deployment_id', $target->id)->where('role', WorkloadRole::Serving->value)->where('phase', WorkloadPhase::Healthy->value)->with('server')->first();

        if (! $old instanceof Placement || ! $new instanceof Placement || $old->server_id !== $new->server_id) {
            return $this->fail($run, "{$name} or its new version isn’t running on its server any more, so nothing was copied. {$name} wasn’t changed.");
        }

        $source = $run->serviceInstance->databaseSource();
        $parallel = $source instanceof DatabaseSource && DatabaseUpgrades::parallel($source, $new, $run->size_bytes);
        $task = $this->tasks->copyWorkload($new->server, $run->team_id, $run->engine->value, $new->workload_id, $old->workload_id, $parallel);

        $run->forceFill(['copy_task_id' => $task->id, 'copy_started_at' => now()]);
        $run->transitionTo(DatabaseUpgradeStatus::Copying);

        return false;
    }

    private function copying(DatabaseUpgradeRun $run): bool
    {
        $task = $run->copy_task_id === null ? null : DaemonTask::query()->whereKey($run->copy_task_id)->first();
        $name = $run->serviceInstance->service->name;
        $from = $this->label($run, $run->from_version);

        if (! $task instanceof DaemonTask || $task->status === DaemonTaskStatus::Failed || $task->status === DaemonTaskStatus::Cancelled) {
            return $this->fail($run, 'Copying the data failed: '.rtrim($task->error ?? 'the copy ended early', '.').". {$name} keeps running {$from} with its data unchanged.");
        }

        if ($task->status !== DaemonTaskStatus::Succeeded) {
            return false;
        }

        $result = $task->result?->dataImport;

        if (! $result instanceof DataImportResult || $result->verified !== true) {
            return $this->fail($run, "The copy couldn’t be checked, so {$name} keeps running {$from} with its data unchanged.");
        }

        $run->result = array_filter([
            'tables' => is_int($result->tables) ? $result->tables : null,
            'rows' => is_int($result->rows) ? $result->rows : null,
            'databases' => is_int($result->databases) ? $result->databases : null,
            'jobs' => is_int($result->jobs) ? $result->jobs : null,
            'sizeBytes' => is_int($result->sizeBytes) ? $result->sizeBytes : null,
            'durationMs' => $result->durationMs,
            'warnings' => is_array($result->warnings) ? array_values(array_filter($result->warnings, is_string(...))) : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);

        // The old version stops before anything switches: two copies of
        // the database never serve the apps at once.
        $old = $this->oldPlacements($run);
        Placement::query()->whereKey($old->modelKeys())->update(['role' => WorkloadRole::Draining->value, 'drain_until' => now()]);
        NodeStateInvalidated::servers($old->pluck('server_id')->all());

        $run->forceFill(['copied_at' => now(), 'old_stopping_since' => now()]);
        $run->transitionTo(DatabaseUpgradeStatus::Switching);

        return true;
    }

    private function switching(DatabaseUpgradeRun $run): bool
    {
        $target = $this->target($run);
        $name = $run->serviceInstance->service->name;

        if ($run->switched_at === null) {
            $running = Holds::runningPlacements([$run->service_instance_id])->filter(static fn (Placement $placement): bool => $placement->deployment_id !== $run->target_deployment_id);

            if ($running->isNotEmpty()) {
                if ($run->old_stopping_since?->lt(now()->subSeconds(config()->integer('launchroom.database_upgrades.stop_timeout_seconds'))) === true) {
                    // It keeps serving: nothing switched.
                    $old = $this->oldPlacements($run);
                    Placement::query()->whereKey($old->modelKeys())->update(['role' => WorkloadRole::Serving->value, 'drain_until' => null]);
                    NodeStateInvalidated::servers($old->pluck('server_id')->all());

                    return $this->fail($run, "{$this->label($run, $run->from_version)} didn’t stop in time, so {$name} keeps running it with its data unchanged.");
                }

                return true;
            }

            if ($target?->status !== DeploymentStatus::Ready) {
                $old = $this->oldPlacements($run);
                Placement::query()->whereKey($old->modelKeys())->update(['role' => WorkloadRole::Serving->value, 'drain_until' => null]);
                NodeStateInvalidated::servers($old->pluck('server_id')->all());

                return $this->fail($run, "{$this->label($run, $run->to_version)} stopped before the switch, so {$name} keeps running {$this->label($run, $run->from_version)} with its data unchanged.");
            }

            $this->switch->toNew($run);
            DeploymentStep::begin($target, DeploymentStepName::Route);
            $target->transitionTo(DeploymentStatus::Routing);
            $run->forceFill(['switched_at' => now()])->save();
            dispatch(new AdvanceDeploymentJob($target->id))->afterCommit();

            return true;
        }

        if ($target?->status !== DeploymentStatus::Active) {
            return true;
        }

        $held = UpgradeHolds::heldBy($run);
        $run->transitionTo(DatabaseUpgradeStatus::Succeeded);
        Holds::changed(HoldKind::Upgrade, $held);
        $this->audit($run, AuditAction::DatabaseUpgradeFinished, 'succeeded');

        return false;
    }

    private function rollingBack(DatabaseUpgradeRun $run): bool
    {
        $held = UpgradeHolds::heldBy($run);
        $name = $run->serviceInstance->service->name;
        $to = $this->label($run, $run->to_version);

        if ($run->rollback_deployment_id === null) {
            $running = Holds::running($held);

            if ($running !== []) {
                $timeout = config()->integer('launchroom.transfers.hold_timeout_seconds');

                if ($run->holding_since?->lt(now()->subSeconds($timeout)) === true) {
                    $run->transitionTo(DatabaseUpgradeStatus::Succeeded, "The apps that use {$name} didn’t stop, so it keeps running {$to}. ".(HoldBlocker::describe($running) ?? 'Check that their servers are online and try again.'));
                    Holds::changed(HoldKind::Upgrade, $held);

                    return false;
                }

                return true;
            }

            $retirement = VolumeRetirement::query()->where('volume_public_id', $run->old_volume_public_id)->where('status', VolumeRetirementStatus::Retained->value)->lockForUpdate()->first();
            $old = $run->old_deployment_id === null ? null : Deployment::query()->whereKey($run->old_deployment_id)->first();

            if (! $retirement instanceof VolumeRetirement || ! $old instanceof Deployment) {
                $run->transitionTo(DatabaseUpgradeStatus::Succeeded, "The old version’s data is gone, so {$name} keeps running {$to}.");
                Holds::changed(HoldKind::Upgrade, $held);

                return false;
            }

            $this->switch->toOld($run, $retirement);
            $rollback = $this->factory->rerun($old, DeploymentTrigger::Rollback, $run->actor, rollback: true);
            $run->forceFill(['rollback_deployment_id' => $rollback->id])->save();

            return false;
        }

        $rollback = Deployment::query()->whereKey($run->rollback_deployment_id)->first();

        if ($rollback?->status === DeploymentStatus::Active) {
            $run->transitionTo(DatabaseUpgradeStatus::RolledBack);
            Holds::changed(HoldKind::Upgrade, $held);
            $this->audit($run, AuditAction::DatabaseUpgradeRolledBack, 'rolled_back');

            return false;
        }

        if ($rollback instanceof Deployment && ! $rollback->status->isTerminal()) {
            return false;
        }

        $this->switch->backToNew($run);
        $run->forceFill(['rollback_deployment_id' => null]);
        $run->transitionTo(DatabaseUpgradeStatus::Succeeded, 'Rolling back failed: '.rtrim($rollback->failure_message ?? 'its deployment ended', '.').". {$name} keeps running {$to}.");
        Holds::changed(HoldKind::Upgrade, $held);

        return false;
    }

    /** The window is over: the old volume goes with the volume sweep (its retirement ends now too). */
    private function windowOver(DatabaseUpgradeRun $run): bool
    {
        $run->transitionTo(DatabaseUpgradeStatus::Completed);

        return false;
    }

    private function fail(DatabaseUpgradeRun $run, string $message): bool
    {
        $held = $run->status->holds() ? UpgradeHolds::heldBy($run) : [];
        $this->abandon->handle($run);
        $run->transitionTo(DatabaseUpgradeStatus::Failed, $message);

        if ($held !== []) {
            Holds::changed(HoldKind::Upgrade, $held);
        }

        $this->audit($run, AuditAction::DatabaseUpgradeFinished, 'failed');

        return false;
    }

    private function target(DatabaseUpgradeRun $run): ?Deployment
    {
        return $run->target_deployment_id === null ? null : Deployment::query()->whereKey($run->target_deployment_id)->lockForUpdate()->first();
    }

    /**
     * @return Collection<int, Placement>
     */
    private function oldPlacements(DatabaseUpgradeRun $run): Collection
    {
        return Placement::query()->where('service_instance_id', $run->service_instance_id)->where('deployment_id', '!=', (int) $run->target_deployment_id)->get();
    }

    private function label(DatabaseUpgradeRun $run, string $version): string
    {
        return "{$run->engine->label()} {$version}";
    }

    private function audit(DatabaseUpgradeRun $run, AuditAction $action, string $outcome): void
    {
        $this->audit->handle(new AuditEntryData(
            action: $action,
            actor: AuditActor::system(),
            teamId: $run->team_id,
            subjectType: 'service',
            subjectId: $run->serviceInstance->service->public_id,
            meta: array_filter([
                'upgrade' => $run->public_id,
                'outcome' => $outcome,
                'from' => $run->from_version,
                'to' => $run->to_version,
                'environment' => $run->serviceInstance->environment->public_id,
                'durationMs' => $run->created_at === null ? null : (int) $run->created_at->diffInMilliseconds(now()),
            ], static fn (mixed $value): bool => $value !== null),
        ));
    }
}
