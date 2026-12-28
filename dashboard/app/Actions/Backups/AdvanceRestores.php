<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use App\Data\Protocol\V1\Resources;
use App\Data\Protocol\V1\Tasks\RestoreRuntime;
use App\Data\Services\DatabaseSource;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\HoldKind;
use App\Enums\ServerStatus;
use App\Enums\WorkloadPhase;
use App\Events\Backups\RestoreRunFinished;
use App\Models\Backups\RestoreRun;
use App\Models\Backups\WalArchive;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Volume;
use App\Services\Backups\BackupTasks;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Backups\PointInTimeRecovery;
use App\Services\Holds\Holds;
use App\Services\Holds\RestoreHolds;
use App\Services\Storage\RestoredPlace;
use App\Services\Storage\VolumePlaces;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Moves restores forward (docs/14 §5.1), called by the scheduler tick:
 *
 * - waiting_for_safety_backup → restoring once the safety snapshot
 *   succeeded (failed: the restore fails and nothing was changed);
 * - waiting_for_target → restoring once the new service runs (fails after
 *   `restore_target_wait_minutes`);
 * - restoring → succeeded/failed comes from the task ({@see SyncBackupTasks});
 *   a replay that ended early starts over at `retry_at`.
 *
 * The restore task is pinned to the server that runs the target database
 * and feeds `restic dump` into the engine's restore tool there. Volume
 * restores are pinned to the volume's server: once the target has been
 * deployed (its volume exists), the run turns `restoring`, which holds the
 * service (its workloads leave the NodeState, {@see RestoreHolds})
 * until the task finished.
 *
 * A restore to another storage (D170) first holds the service, points its
 * volume at an empty place there and waits until the server has it (a dump:
 * until the empty database runs). A failure from then on goes back.
 *
 * Restoring into a database holds its dependents (the services connected to
 * it in that environment) the same way: the run turns `restoring` without a
 * task, their servers re-render (launchroomd stops them), and the restore
 * task starts once none of their workloads is up any more, or after
 * `restore_hold_wait_seconds` (unreachable servers can't confirm; Postgres
 * restores are a single transaction anyway). The task's end releases them.
 */
final readonly class AdvanceRestores
{
    public function __construct(
        private BackupTasks $tasks,
        private PointInTimeRecovery $pointInTime,
        private SwitchRestorePlace $switch,
    ) {}

    public function handle(): int
    {
        $advanced = 0;

        /** @var list<int> $ids */
        $ids = RestoreRun::query()
            ->where(static fn (Builder $query) => $query
                ->whereIn('status', [RestoreRunStatus::WaitingForSafetyBackup->value, RestoreRunStatus::WaitingForTarget->value])
                ->orWhere(static fn (Builder $holding) => $holding->where('status', RestoreRunStatus::Restoring->value)->whereNull('daemon_task_id')))
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            try {
                $advanced += $this->advance($id) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $advanced;
    }

    private function advance(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $run = RestoreRun::query()->whereKey($id)->with(['safetyBackup', 'destination'])->lockForUpdate()->first();

            if (! $run instanceof RestoreRun || $run->retry_at?->isFuture() === true) {
                return false;
            }

            if ($run->status === RestoreRunStatus::WaitingForSafetyBackup) {
                $safety = $run->safetyBackup;

                if ($safety === null || $safety->status === BackupRunStatus::Failed) {
                    $run->transitionTo(RestoreRunStatus::Failed, 'The safety snapshot failed, so nothing was restored. The database is unchanged.');

                    return true;
                }

                if ($safety->status !== BackupRunStatus::Succeeded) {
                    return false;
                }
            }

            $target = $run->target_service_instance_id === null ? null
                : ServiceInstance::query()->whereKey($run->target_service_instance_id)->with('service')->first();

            if (! $target instanceof ServiceInstance) {
                $held = $run->status === RestoreRunStatus::Restoring ? RestoreHolds::heldBy($run) : [];
                $run->transitionTo(RestoreRunStatus::Failed, 'The target service no longer exists.');
                Holds::changed(HoldKind::Restore, $held);

                return true;
            }

            if ($run->storage_choice !== null) {
                $elsewhere = $this->elsewhere($run);

                if ($elsewhere !== null) {
                    return $elsewhere;
                }
            }

            if ($run->subject === BackupSubject::Volume) {
                return $this->volume($run, $target);
            }

            if ($run->subject === BackupSubject::BaseBackup) {
                return $this->replay($run, $target);
            }

            $placement = DatabaseWorkloads::servingPlacement($target);
            $source = DatabaseWorkloads::source($target);

            if (! $placement instanceof Placement || ! $source instanceof DatabaseSource) {
                if ($run->status === RestoreRunStatus::Restoring) {
                    if ($run->switched_at !== null) {
                        return $this->giveUpAfterWait($run, 'The empty database didn’t start on its new storage, so nothing was restored. It uses its data from before again.');
                    }

                    // Holding its dependents, but the database itself stopped.
                    if ($run->started_at !== null && $run->started_at->lt(now()->subSeconds(config()->integer('launchroom.backups.restore_hold_wait_seconds')))) {
                        $held = RestoreHolds::heldBy($run);
                        $run->transitionTo(RestoreRunStatus::Failed, 'The database stopped before the restore could start. Nothing was restored.');
                        Holds::changed(HoldKind::Restore, $held);

                        return true;
                    }

                    return false;
                }

                if ($run->created_at !== null && $run->created_at->lt(now()->subMinutes(config()->integer('launchroom.backups.restore_target_wait_minutes')))) {
                    $run->transitionTo(RestoreRunStatus::Failed, 'The database to restore into never started. Deploy it, then restore again.');

                    return true;
                }

                return false;
            }

            // Restoring into a database: its dependents stop first (docs/14 §5.1).
            $dependents = $run->mode === RestoreMode::InPlace ? Holds::dependentsOf($target) : [];

            if ($dependents !== [] && $run->status !== RestoreRunStatus::Restoring) {
                $run->transitionTo(RestoreRunStatus::Restoring);
                Holds::changed(HoldKind::Restore, $dependents);

                return true;
            }

            if ($dependents !== [] && ! Holds::released($dependents)
                && $run->started_at !== null && $run->started_at->gt(now()->subSeconds(config()->integer('launchroom.backups.restore_hold_wait_seconds')))) {
                return false;
            }

            if ($run->switched_at !== null && ($placement->phase !== WorkloadPhase::Healthy || $placement->updated_at?->lt($run->switched_at) !== false)) {
                return $this->giveUpAfterWait($run, 'The empty database didn’t become healthy on its new storage, so nothing was restored. It uses its data from before again.');
            }

            $task = $this->tasks->restore(
                $run->destination,
                $placement->server,
                $run->team_id,
                $run->snapshot_id,
                ['engine' => $source->engine->value, 'workload' => $placement->workload_id],
                $run->mode->value,
            );

            $run->daemon_task_id = $task->id;

            if ($run->status === RestoreRunStatus::Restoring) {
                $run->save();
            } else {
                $run->transitionTo(RestoreRunStatus::Restoring);
            }

            return true;
        });
    }

    /**
     * A volume restore starts once the target's volume exists on its server
     * (the target was deployed and its workload observed there).
     */
    private function volume(RestoreRun $run, ServiceInstance $target): bool
    {
        $volume = $run->volume_id === null ? null : Volume::query()->whereKey($run->volume_id)->where('service_instance_id', $target->id)->with('server')->first();

        if (! $volume instanceof Volume) {
            $run->transitionTo(RestoreRunStatus::Failed, 'The volume to restore into no longer exists.');

            return true;
        }

        $server = $volume->taskServer();
        $observed = $server instanceof Server && $target->active_deployment_id !== null && Placement::query()
            ->where('service_instance_id', $target->id)
            ->where('server_id', $server->id)
            ->whereIn('phase', [WorkloadPhase::Running->value, WorkloadPhase::Healthy->value, WorkloadPhase::Unhealthy->value, WorkloadPhase::Exited->value])
            ->exists();

        // Held since its volume went to another storage: the server has it.
        $observed = $observed || ($run->switched_at !== null && $server instanceof Server);

        if (! $observed || ! $server instanceof Server || $server->status !== ServerStatus::Online) {
            if ($run->created_at !== null && $run->created_at->lt(now()->subMinutes(config()->integer('launchroom.backups.restore_target_wait_minutes')))) {
                $run->transitionTo(RestoreRunStatus::Failed, 'The service to restore into never started on its server. Deploy it, then restore again.');

                return true;
            }

            return false;
        }

        $task = $this->tasks->volumeRestore($run->destination, $server, $run->team_id, $run->snapshot_id, $volume->public_id, $run->mode->value);

        $run->daemon_task_id = $task->id;

        if ($run->status === RestoreRunStatus::Restoring) {
            $run->save();

            return true;
        }

        $run->transitionTo(RestoreRunStatus::Restoring);

        // Holds the service: its workloads leave the server's NodeState.
        Holds::changed(HoldKind::Restore, [$target->id], [$server->id]);

        return true;
    }

    /**
     * A point-in-time restore (docs/14 §10.3) starts once the target runs on
     * its server (a copy: deployed and observed): the task replaces its data
     * volume, so the database (and, in place, its dependents) is held until
     * the task finished. In place with point-in-time recovery on, the replay
     * keeps archiving into the volume (the new timeline's history is shipped
     * when the database runs again).
     */
    private function replay(RestoreRun $run, ServiceInstance $target): bool
    {
        $volume = $run->volume_id === null ? null : Volume::query()->whereKey($run->volume_id)->where('service_instance_id', $target->id)->with('server')->first();
        $source = DatabaseWorkloads::source($target);
        $placement = DatabaseWorkloads::servingPlacement($target);

        if (! $volume instanceof Volume || ! $source instanceof DatabaseSource) {
            $run->transitionTo(RestoreRunStatus::Failed, 'The database volume to restore into no longer exists.');

            return true;
        }

        $server = $volume->server;
        $deployment = $target->active_deployment_id === null ? null : Deployment::query()->with('revision')->find($target->active_deployment_id);
        $env = $this->pointInTime->postgresEnv($target);

        // Held since its first attempt, so nothing of it runs.
        $held = $run->switched_at !== null || $run->attempts > 0;

        if (! $server instanceof Server || $server->status !== ServerStatus::Online || (! $placement instanceof Placement && ! $held) || ! $deployment instanceof Deployment || $deployment->image === null || $env === null) {
            if ($run->attempts > 0) {
                return ! $run->mayTryAgain() && $this->fail($run, $run->error ?? 'The server that holds the database didn’t come back.');
            }

            if ($run->created_at !== null && $run->created_at->lt(now()->subMinutes(config()->integer('launchroom.backups.restore_target_wait_minutes')))) {
                $run->transitionTo(RestoreRunStatus::Failed, 'The database to restore into never started on its server. Deploy it, then restore again.');

                return true;
            }

            return false;
        }

        $scaling = $deployment->revision?->spec->service($target->service->public_id)?->scaling;
        $archive = $run->mode === RestoreMode::InPlace ? $this->pointInTime->enabledFor($target) : null;
        $task = $this->tasks->pointInTimeRestore(
            $run->destination,
            $server,
            $target,
            $run->snapshot_id,
            $volume->public_id,
            $run->mode->value,
            $run->point_in_time?->toImmutable()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            $this->pointInTime->walTags($run->source()->firstOrFail()),
            new RestoreRuntime(
                image: $deployment->image,
                mountPath: $this->pointInTime->mountPath($source->version),
                dataDirectory: $this->pointInTime->dataDirectory($source->version),
                resources: new Resources($scaling->cpus ?? 1.0, max($scaling->memoryMb ?? 1024, 256), $scaling?->pids() ?? 512),
                archiveDirectory: $archive instanceof WalArchive ? $this->pointInTime->archiveDirectory($source->version) : null,
            ),
        );

        $run->forceFill(['daemon_task_id' => $task->id, 'retry_at' => null]);

        if ($run->status === RestoreRunStatus::Restoring) {
            $run->save();

            return true;
        }

        $run->transitionTo(RestoreRunStatus::Restoring);
        Holds::changed(HoldKind::Restore, RestoreHolds::heldBy($run));

        return true;
    }

    /**
     * Brings the service's volume to another storage before anything is
     * restored: null once the server has it.
     */
    private function elsewhere(RestoreRun $run): ?bool
    {
        $volume = RestoredPlace::volume($run);
        $server = $volume?->server;

        if (! $volume instanceof Volume || ! $server instanceof Server) {
            return $this->fail($run, 'The data to replace no longer exists.');
        }

        if ($run->switched_at !== null) {
            if ($run->switched_version !== null && $server->observed_version >= $run->switched_version) {
                return null;
            }

            return $this->giveUpAfterWait($run, "{$server->name} didn’t pick up the new storage, so nothing was restored. The service uses its data from before again.");
        }

        if ($run->status !== RestoreRunStatus::Restoring) {
            $run->transitionTo(RestoreRunStatus::Restoring);
            Holds::changed(HoldKind::Restore, RestoreHolds::heldBy($run), [$server->id]);

            return true;
        }

        $held = RestoreHolds::heldBy($run);

        if (! Holds::released($held)) {
            return $run->started_at?->lt(now()->subSeconds(config()->integer('launchroom.storage.stop_timeout_seconds'))) === true
                && $this->fail($run, 'The service didn’t stop in time, so nothing was restored. Its data is unchanged.');
        }

        $target = VolumePlaces::storage($run->team_id, $run->storage_choice);

        if ($target instanceof Storage && $target->seenBy($server->id)?->isReady() !== true) {
            return $this->fail($run, "{$target->name} isn’t connected any more, so nothing was restored. The data is unchanged.");
        }

        $this->switch->handle($run, $volume, $server);
        Holds::changed(HoldKind::Restore, $held, [$server->id]);

        return true;
    }

    private function giveUpAfterWait(RestoreRun $run, string $message): bool
    {
        return $run->switched_at?->lt(now()->subMinutes(config()->integer('launchroom.backups.restore_target_wait_minutes'))) === true
            && $this->fail($run, $message);
    }

    /** Ends the run and lets everything it held start again, on the data from before. */
    private function fail(RestoreRun $run, string $message): bool
    {
        $held = RestoreHolds::heldBy($run);
        $server = RestoredPlace::volume($run)?->taskServer()?->id;
        RestoredPlace::undo($run);
        $run->transitionTo(RestoreRunStatus::Failed, $message);
        event(new RestoreRunFinished($run->id, $run->team_id));
        Holds::changed(HoldKind::Restore, $held, $server === null ? [] : [$server]);

        return true;
    }
}
