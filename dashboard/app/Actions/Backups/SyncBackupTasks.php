<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use App\Data\Backups\BackupVerificationCheckData;
use App\Data\Protocol\V1\FileDetails;
use App\Data\Services\DatabaseSource;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\DestinationErrorKind;
use App\Enums\Backups\DestinationStatus;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Backups\VerificationStatus;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\DatabaseEngine;
use App\Enums\HoldKind;
use App\Enums\TaskFailureClass;
use App\Events\Backups\BackupRunFinished;
use App\Events\Backups\RestoreRunFinished;
use App\Models\Backups\BackupRun;
use App\Models\Backups\BackupVerification;
use App\Models\Backups\RestoreRun;
use App\Models\DaemonTask;
use App\Models\ServiceInstance;
use App\Services\Backups\SnapshotCache;
use App\Services\Holds\Holds;
use App\Services\Holds\RestoreHolds;
use App\Services\Storage\RestoredPlace;
use App\Support\Backups\SnapshotFloor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors daemon task outcomes onto backup and restore runs (docs/14 §7).
 *
 * Called for one task right after a daemon completes it, and for every
 * in-flight run by the scheduler tick (which also catches tasks that ended
 * without a completion, e.g. an expired lease). Idempotent: terminal runs
 * never change again.
 */
final readonly class SyncBackupTasks
{
    public function __construct(
        private SnapshotCache $snapshots,
    ) {}

    public function handle(?DaemonTask $task = null): void
    {
        if ($task instanceof DaemonTask) {
            $this->sync($task);

            return;
        }

        $taskIds = [
            ...BackupRun::query()->whereIn('status', BackupRunStatus::nonTerminal())->whereNotNull('daemon_task_id')->pluck('daemon_task_id')->all(),
            ...RestoreRun::query()->where('status', RestoreRunStatus::Restoring->value)->whereNotNull('daemon_task_id')->pluck('daemon_task_id')->all(),
            ...BackupVerification::query()->whereIn('status', VerificationStatus::nonTerminal())->whereNotNull('daemon_task_id')->pluck('daemon_task_id')->all(),
        ];

        foreach (DaemonTask::query()->whereIn('id', $taskIds)->get() as $daemonTask) {
            $this->sync($daemonTask);
        }
    }

    private function sync(DaemonTask $task): void
    {
        match ($task->type) {
            DaemonTaskType::Backup => $this->backup($task),
            DaemonTaskType::Restore => $this->restore($task),
            DaemonTaskType::BackupSnapshots => $this->snapshots->storeFromTask($task),
            DaemonTaskType::VerifyRestore => $this->verification($task),
            default => null,
        };
    }

    private function backup(DaemonTask $task): void
    {
        DB::transaction(function () use ($task): void {
            $run = BackupRun::query()->where('daemon_task_id', $task->id)->lockForUpdate()->first();

            if (! $run instanceof BackupRun || $run->status->isTerminal()) {
                return;
            }

            if ($task->status === DaemonTaskStatus::Leased && $run->status === BackupRunStatus::Pending) {
                $run->transitionTo(BackupRunStatus::Running);

                return;
            }

            if ($task->status === DaemonTaskStatus::Succeeded) {
                $result = $task->result?->backup;

                if ($result === null) {
                    $run->transitionTo(BackupRunStatus::Failed, 'The server reported success without a snapshot id.');
                    event(new BackupRunFinished($run->id, $run->team_id));

                    return;
                }

                $engine = $this->engine($run);

                // A dump below its engine's floor holds nothing to restore (U48).
                if (SnapshotFloor::isEmpty($run->subject, $engine, $result->sizeBytes)) {
                    $run->forceFill(['size_bytes' => $result->sizeBytes, 'duration_ms' => $result->durationMs]);
                    $run->transitionTo(BackupRunStatus::Failed, SnapshotFloor::message($result->sizeBytes));
                    event(new BackupRunFinished($run->id, $run->team_id));

                    return;
                }

                $run->forceFill([
                    'snapshot_id' => $result->snapshotId,
                    'size_bytes' => $result->sizeBytes,
                    'added_bytes' => is_int($result->addedBytes) ? $result->addedBytes : null,
                    // What a restore needs room for (D170); a dump or a compressed snapshot is smaller.
                    'live_bytes' => is_int($result->liveBytes) ? $result->liveBytes : null,
                    'duration_ms' => $result->durationMs,
                    'details_missing' => FileDetails::missing($result->fileDetails),
                ]);
                $run->transitionTo(BackupRunStatus::Succeeded);
                event(new BackupRunFinished($run->id, $run->team_id));
                $run->destination()->first()?->markChecked(DestinationStatus::Ok);

                return;
            }

            if ($task->status === DaemonTaskStatus::Failed || $task->status === DaemonTaskStatus::Cancelled) {
                $run->transitionTo(BackupRunStatus::Failed, $task->error ?? 'The backup task '.$task->status->value.'.');
                event(new BackupRunFinished($run->id, $run->team_id));

                // The storage refused it or didn't answer: its card says so too, until a backup reaches it again.
                if ($this->blamesDestination($task->error)) {
                    $run->destination()->first()?->markChecked(DestinationStatus::Failing, $task->error);
                }
            }
        });
    }

    /**
     * A refused key, password or bucket is always the storage's. "Connection
     * refused" can also come from the database being dumped, so only
     * restic's own network errors count.
     */
    private function blamesDestination(?string $error): bool
    {
        return match (DestinationErrorKind::classify($error)) {
            DestinationErrorKind::WrongCredentials, DestinationErrorKind::WrongRepositoryPassword, DestinationErrorKind::BucketMissing => true,
            DestinationErrorKind::Unreachable => str_contains((string) $error, 'restic ') && ! str_contains((string) $error, 'exited with code'),
            default => false,
        };
    }

    private function engine(BackupRun $run): ?DatabaseEngine
    {
        if ($run->subject !== BackupSubject::Database || $run->service_instance_id === null) {
            return null;
        }

        $source = ServiceInstance::query()->whereKey($run->service_instance_id)->with('service')->first()?->service->source;

        return $source instanceof DatabaseSource ? $source->engine : null;
    }

    /** Minutes until a replay that failed starts over, by attempt. */
    private const array REPLAY_DELAYS = [0, 1, 2, 5, 10, 15];

    private function restore(DaemonTask $task): void
    {
        DB::transaction(function () use ($task): void {
            $run = RestoreRun::query()->where('daemon_task_id', $task->id)->lockForUpdate()->first();

            if (! $run instanceof RestoreRun || $run->status !== RestoreRunStatus::Restoring) {
                return;
            }

            $unusable = $task->result?->failure?->failureClass() === TaskFailureClass::ArchiveUnusable;

            if ($task->status === DaemonTaskStatus::Failed && ! $unusable) {
                $run->attempts++;

                // Stays restoring, so everything stays held: AdvanceRestores starts the next attempt.
                if ($run->mayTryAgain()) {
                    $run->forceFill([
                        'daemon_task_id' => null,
                        'retry_at' => now()->addMinutes(self::REPLAY_DELAYS[min($run->attempts, count(self::REPLAY_DELAYS)) - 1]),
                        'error' => $task->error,
                    ])->save();

                    return;
                }
            }

            // Held while it ran (volume: the service; database in place: its dependents).
            $held = RestoreHolds::heldBy($run);

            if ($task->status === DaemonTaskStatus::Succeeded) {
                $result = $task->result?->restore;
                $run->forceFill([
                    'size_bytes' => $result?->sizeBytes,
                    'restored_to' => is_string($result?->restoredTo) ? CarbonImmutable::parse($result->restoredTo) : null,
                    'details_missing' => FileDetails::missing($result?->fileDetails),
                ]);
                $run->transitionTo(RestoreRunStatus::Succeeded);
            } elseif ($task->status === DaemonTaskStatus::Failed || $task->status === DaemonTaskStatus::Cancelled) {
                RestoredPlace::undo($run);
                $run->forceFill(['archive_unusable' => $unusable]);
                $run->transitionTo(RestoreRunStatus::Failed, $task->error ?? 'The restore task '.$task->status->value.'.');
            } else {
                return;
            }

            event(new RestoreRunFinished($run->id, $run->team_id));

            // A finished restore releases the held services (and their queued deployments).
            $volumeServer = ($run->switched_at !== null || $run->subject === BackupSubject::Volume || $run->subject === BackupSubject::BaseBackup) && $task->server_id !== null ? [$task->server_id] : [];
            Holds::changed(HoldKind::Restore, $held, $volumeServer);
        });
    }

    private function verification(DaemonTask $task): void
    {
        DB::transaction(function () use ($task): void {
            $verification = BackupVerification::query()->where('daemon_task_id', $task->id)->lockForUpdate()->first();

            if (! $verification instanceof BackupVerification || $verification->status->isTerminal()) {
                return;
            }

            if ($task->status === DaemonTaskStatus::Leased && $verification->status === VerificationStatus::Pending) {
                $verification->transitionTo(VerificationStatus::Running);

                return;
            }

            if ($task->status === DaemonTaskStatus::Succeeded) {
                $result = $task->result?->verify;
                $checks = [];

                foreach ($result->checks ?? [] as $check) {
                    $checks[] = new BackupVerificationCheckData($check['name'], $check['passed'], isset($check['detail']) ? mb_substr($check['detail'], 0, 512) : null);
                }

                $int = static fn (mixed $value): ?int => is_int($value) ? $value : null;
                $verification->forceFill([
                    'checks' => $checks,
                    'tables' => $int($result?->tables),
                    'rows' => $int($result?->rows),
                    'files' => $int($result?->files),
                    'bytes' => $int($result?->bytes),
                    'duration_ms' => $result?->durationMs,
                    'restored_to' => is_string($result?->restoredTo) ? CarbonImmutable::parse($result->restoredTo) : null,
                    'details_missing' => FileDetails::missing($result?->fileDetails),
                ]);
                $passed = $result?->passed === true;
                $failed = array_values(array_filter($checks, static fn (BackupVerificationCheckData $check): bool => ! $check->passed));
                $verification->transitionTo(
                    $passed ? VerificationStatus::Passed : VerificationStatus::Failed,
                    $passed ? null : (isset($failed[0]) ? $failed[0]->name.': '.($failed[0]->detail ?? 'failed') : 'A check failed.'),
                );

                return;
            }

            if ($task->status === DaemonTaskStatus::Failed || $task->status === DaemonTaskStatus::Cancelled) {
                $verification->transitionTo(VerificationStatus::Failed, $task->error ?? 'The verification task '.$task->status->value.'.');
            }
        });
    }
}
