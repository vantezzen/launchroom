<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\VolumeCopySpec;
use App\Data\Protocol\V1\Tasks\VolumeLocation;
use App\Data\Protocol\V1\VolumeCopyResult;
use App\Data\Storage\StoragePlaceData;
use App\Enums\AuditAction;
use App\Enums\DaemonTaskStatus;
use App\Enums\HoldKind;
use App\Enums\ServiceKind;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\VolumeCopyPass;
use App\Enums\Storage\VolumeCopyReason;
use App\Enums\Storage\VolumeCopyRefusal;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Services\Holds\HoldBlocker;
use App\Services\Holds\Holds;
use App\Services\Holds\StorageMoveHolds;
use App\Services\Storage\StorageMoveLeftovers;
use App\Services\Storage\StorageMoveTime;
use App\Services\Tasks\DaemonTasks;
use App\Services\Tasks\TaskCancellation;
use App\Support\ByteSize;
use App\Support\Storage\StorageWords;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes every open move between storages one step further (D170, docs/14
 * §19, contract §5). Each run is one transaction under the move's row lock
 * and idempotent: a second look changes nothing until something happened.
 *
 * - copying: live passes while the service runs, until one is small enough;
 * - waiting: the last changes would stop the service for much longer than
 *   someone agreed to, so it keeps running until they decide;
 * - stopping: the service is held until none of its containers runs;
 * - finishing: a final pass per volume, checked by the server;
 * - switching: one transaction made the new location current; waits until
 *   the service runs;
 * - unhealthy: it didn't, the user decides; it counts when it recovers;
 * - going_back: held again, then the old copy is current;
 * - reverting: the old location, never touched, runs again.
 *
 * One pass runs at a time per move, because they share the disks.
 */
final readonly class AdvanceStorageMoves
{
    /** A pass over many TB of small files takes days on a slow disk. */
    private const int COPY_TIMEOUT_SECONDS = 7 * 86400;

    /** Another live pass is worth it while the last one copied more than this and this share. */
    private const int CLOSE_BYTES = 1024 ** 3;

    private const float CLOSE_SHARE = 0.05;

    private const int MAX_LIVE_PASSES = 5;

    /** The first pass copies everything, so one that took longer than this says nothing about the last changes. */
    private const int FIRST_PASS_COUNTS_MS = 60_000;

    private const int MAX_TRIES = 3;

    /** "Running" without a health check counts once it lasted. */
    private const int SETTLE_SECONDS = 20;

    public function __construct(
        private DaemonTasks $tasks,
        private TaskCancellation $cancellation,
        private StorageMoveLeftovers $leftovers,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @return bool whether a move waits for its server to report (the caller looks again soon)
     */
    public function handle(): bool
    {
        /** @var list<int> $ids */
        $ids = StorageMove::query()->whereIn('status', StorageMoveStatus::open())->orderBy('id')->pluck('id')->all();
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

    private function advance(int $id): bool
    {
        $move = StorageMove::query()
            ->whereKey($id)
            ->with(['serviceInstance.service', 'serviceInstance.environment.project', 'server', 'toStorage.servers', 'volumes.volume', 'volumes.fromStorage.servers', 'volumes.task'])
            ->lockForUpdate()
            ->first();

        if (! $move instanceof StorageMove) {
            return false;
        }

        return match ($move->status) {
            StorageMoveStatus::Copying => $this->copying($move),
            StorageMoveStatus::Waiting => $this->waiting($move),
            StorageMoveStatus::Stopping => $this->stopping($move),
            StorageMoveStatus::Finishing => $this->finishing($move),
            StorageMoveStatus::Switching => $this->switching($move),
            StorageMoveStatus::Unhealthy => $this->unhealthy($move),
            StorageMoveStatus::GoingBack => $this->goingBack($move),
            StorageMoveStatus::Reverting => $this->reverting($move),
            StorageMoveStatus::Succeeded, StorageMoveStatus::Cancelled, StorageMoveStatus::Failed, StorageMoveStatus::RolledBack => false,
        };
    }

    private function copying(StorageMove $move): bool
    {
        if ($this->endedWhileRunning($move)) {
            return false;
        }

        foreach ($move->volumes as $row) {
            if ($row->caught_up_at !== null) {
                continue;
            }

            if ($row->task === null) {
                $this->startPass($move, $row, VolumeCopyPass::Live);

                return false;
            }

            if (! $row->task->status->isTerminal()) {
                return false;
            }

            $result = $this->succeeded($row->task);

            if (! $result instanceof VolumeCopyResult) {
                [$final, $failure, $message] = $this->problem($move, $row, $row->task);

                if ($final || $row->retries + 1 >= self::MAX_TRIES) {
                    return $this->fail($move, $failure, $message);
                }

                $row->forceFill(['retries' => $row->retries + 1]);
                $this->startPass($move, $row, VolumeCopyPass::Live);

                return false;
            }

            $row->forceFill([
                'passes' => $row->passes + 1,
                'retries' => 0,
                'source_bytes' => $result->sourceBytes,
                'pass_copied_bytes' => $result->copiedBytes,
                'pass_duration_ms' => $result->durationMs,
                'copied_bytes' => null,
                'total_bytes' => null,
                'daemon_task_id' => null,
            ]);
            $row->setRelation('task', null);
            $close = ($row->passes > 1 || $result->durationMs <= self::FIRST_PASS_COUNTS_MS)
                && ($result->copiedBytes <= self::CLOSE_BYTES || $result->copiedBytes <= $result->sourceBytes * self::CLOSE_SHARE);
            $this->estimate($move);

            // After someone's yes there is one more pass, whatever it finds.
            if (! $close && $move->downtime_confirmed_at === null && $row->passes < self::MAX_LIVE_PASSES) {
                $this->startPass($move, $row, VolumeCopyPass::Live);

                return false;
            }

            $row->forceFill(['caught_up_at' => now()])->save();
        }

        $seconds = StorageMoveTime::measured($move->volumes);
        $move->forceFill(['estimated_downtime_seconds' => $seconds]);

        if ($move->downtime_confirmed_at === null && $seconds > StorageMoveTime::asksAfter($move->accepted_downtime_seconds)) {
            $move->transitionTo(StorageMoveStatus::Waiting);

            return false;
        }

        $move->forceFill(['stopping_since' => now()]);
        $move->transitionTo(StorageMoveStatus::Stopping);
        $this->holdChanged($move);

        return true;
    }

    /** Only a cancel or a disk that is gone ends it here; ConfirmStorageMoveDowntime takes it on. */
    private function waiting(StorageMove $move): bool
    {
        $this->endedWhileRunning($move);

        return false;
    }

    /** Cancelled, or a disk of the move is gone, while the service still runs on the old location. */
    private function endedWhileRunning(StorageMove $move): bool
    {
        if ($move->cancel_requested_at !== null) {
            if (! $this->copyRuns($move)) {
                $move->transitionTo(StorageMoveStatus::Cancelled);
                $this->leftovers->discardTargets($move);
            }

            return true;
        }

        $gone = $this->gone($move);

        if ($gone !== null) {
            $this->fail($move, 'storage_missing', trim("{$gone[0]}, so the copy stopped. {$gone[1]}"));
        }

        return $gone !== null;
    }

    /** What the panel shows between passes, once every volume was copied again after its first pass. */
    private function estimate(StorageMove $move): void
    {
        if ($move->volumes->every(static fn (StorageMoveVolume $row): bool => $row->passes > 1 || $row->caught_up_at !== null)) {
            $move->forceFill(['estimated_downtime_seconds' => StorageMoveTime::measured($move->volumes)])->save();
        }
    }

    private function stopping(StorageMove $move): bool
    {
        if ($this->interrupted($move)) {
            return true;
        }

        $running = Holds::running(StorageMoveHolds::heldBy($move));

        if ($running !== []) {
            return $this->waitForStop($move, $running, $move->stopping_since?->lt($this->stopDeadline()) === true);
        }

        $move->forceFill(['stopped_at' => now()]);
        $move->transitionTo(StorageMoveStatus::Finishing);

        return $this->finishing($move);
    }

    private function finishing(StorageMove $move): bool
    {
        if ($move->cancel_requested_at !== null && $this->copyRuns($move)) {
            return false;
        }

        if ($this->interrupted($move)) {
            return true;
        }

        foreach ($move->volumes as $row) {
            if ($row->verified_at !== null) {
                continue;
            }

            if ($row->task === null) {
                return $this->startFinalPass($move, $row);
            }

            if (! $row->task->status->isTerminal()) {
                return false;
            }

            $result = $this->succeeded($row->task);

            // Only a comparison that began after the last container stopped counts.
            if ($result instanceof VolumeCopyResult && $result->pass === VolumeCopyPass::Final && $result->verified && $move->stopped_at !== null && $row->task->created_at?->gte($move->stopped_at) === true) {
                $row->forceFill(['verified_at' => now(), 'source_bytes' => $result->sourceBytes, 'copied_bytes' => null, 'total_bytes' => null])->save();

                continue;
            }

            [$final, $failure, $message] = $this->problem($move, $row, $row->task);
            $row->forceFill(['final_attempts' => $row->final_attempts + 1, 'daemon_task_id' => null])->save();
            $row->setRelation('task', null);

            if ($final || $row->final_attempts >= self::MAX_TRIES) {
                return $this->revert($move, $failure, $message);
            }

            return $this->startFinalPass($move, $row);
        }

        return $this->switch($move);
    }

    /** The new location becomes current: names, storages, old copies and the hold's end in one transaction. */
    private function switch(StorageMove $move): bool
    {
        $volumes = Volume::query()->whereKey($move->volumes->pluck('volume_id')->all())->with('storage')->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($move->volumes as $row) {
            $volume = $volumes->get($row->volume_id);

            if (! $volume instanceof Volume || $volume->dockerName() !== $row->from_name || $volume->server_id !== $move->server_id) {
                return $this->revert($move, 'failed', 'The service’s data was changed by something else during the move, so nothing was switched.');
            }
        }

        foreach ($move->volumes as $row) {
            /** @var Volume $volume */
            $volume = $volumes->get($row->volume_id);
            $this->leftovers->remember($move, $volume, $row->from_name, $row->from_storage_id, VolumeCopyReason::Moved, $row->source_bytes);
            // Servers measure every 30 minutes; until then this is its size, so it can move or be restored again.
            $volume->forceFill(['docker_name' => $row->to_name, 'storage_id' => $move->to_storage_id, 'size_bytes' => $row->source_bytes ?? $volume->size_bytes])->save();
        }

        $move->forceFill(['switched_at' => now()]);
        $move->transitionTo(StorageMoveStatus::Switching);
        $this->holdChanged($move);

        return true;
    }

    private function switching(StorageMove $move): bool
    {
        if ($this->runs($move)) {
            return $this->succeed($move);
        }

        if ($move->step_since?->lt(now()->subSeconds(config()->integer('launchroom.storage.start_timeout_seconds'))) === true) {
            $name = $move->serviceInstance->service->name;
            $gone = $this->gone($move, target: true);
            $why = $gone !== null ? trim("{$gone[0]}. {$gone[1]}") : $this->placementMessage($move);
            $move->forceFill(['failure' => 'unhealthy']);
            $move->transitionTo(StorageMoveStatus::Unhealthy, trim("{$name} doesn’t run on its new storage yet. {$why}"));

            return false;
        }

        return true;
    }

    private function unhealthy(StorageMove $move): bool
    {
        return $this->runs($move) && $this->succeed($move);
    }

    private function goingBack(StorageMove $move): bool
    {
        $running = Holds::running(StorageMoveHolds::heldBy($move));

        if ($running !== []) {
            if ($move->stopping_since?->lt($this->stopDeadline()) === true) {
                $move->transitionTo(StorageMoveStatus::Unhealthy, trim('The service didn’t stop, so it still uses its new storage. '.(HoldBlocker::describe($running) ?? '')));
                $this->holdChanged($move);

                return false;
            }

            return true;
        }

        foreach ($move->volumes as $row) {
            $volume = Volume::query()->whereKey($row->volume_id)->lockForUpdate()->firstOrFail();
            $this->leftovers->remember($move, $volume, $row->to_name, $move->to_storage_id, VolumeCopyReason::MovedBack, $row->source_bytes);
            // The old copy is the data again.
            VolumeCopy::query()->where('server_id', $move->server_id)->where('docker_name', $row->from_name)->delete();
            $volume->forceFill(['docker_name' => $row->from_name, 'storage_id' => $row->from_storage_id])->save();
        }

        $move->transitionTo(StorageMoveStatus::RolledBack);
        $this->holdChanged($move);

        return false;
    }

    private function reverting(StorageMove $move): bool
    {
        // The old location was never changed. When the service has a problem
        // of its own, its page shows it and the move ends anyway.
        $over = $move->step_since?->lt(now()->subSeconds(config()->integer('launchroom.storage.start_timeout_seconds'))) === true;

        if ($this->copyRuns($move) || (! $over && ! $this->runs($move))) {
            return true;
        }

        $cancelled = $move->cancel_requested_at !== null && $move->failure === null;
        $move->transitionTo($cancelled ? StorageMoveStatus::Cancelled : StorageMoveStatus::Failed);
        $this->leftovers->discardTargets($move);

        if (! $cancelled) {
            $this->record($move, AuditAction::ServiceDataMoveFailed, ['reason' => $move->failure]);
        }

        return false;
    }

    /** Cancelled, or a disk of the move is gone, while the service is held: back to the old location. */
    private function interrupted(StorageMove $move): bool
    {
        if ($move->cancel_requested_at !== null) {
            $this->revert($move, null, null);

            return true;
        }

        $gone = $this->gone($move);

        if ($gone === null) {
            return false;
        }

        $this->revert($move, 'storage_missing', trim("{$gone[0]}, so the move stopped. {$gone[1]}"));

        return true;
    }

    /**
     * @param  list<int>  $running
     */
    private function waitForStop(StorageMove $move, array $running, bool $over): bool
    {
        if (! $over) {
            return true;
        }

        return $this->revert($move, 'not_stopped', trim("{$move->serviceInstance->service->name} didn’t stop in time, so nothing was switched. ".(HoldBlocker::describe($running) ?? '')));
    }

    private function revert(StorageMove $move, ?string $failure, ?string $message): bool
    {
        foreach ($move->volumes as $row) {
            if ($row->task !== null && ! $row->task->status->isTerminal()) {
                $this->cancellation->cancel($row->task);
            }
        }

        $move->forceFill(['failure' => $failure]);
        $move->transitionTo(StorageMoveStatus::Reverting, $message);
        $this->holdChanged($move);

        return true;
    }

    private function fail(StorageMove $move, string $failure, string $message): bool
    {
        foreach ($move->volumes as $row) {
            if ($row->task !== null && ! $row->task->status->isTerminal()) {
                $this->cancellation->cancel($row->task);
            }
        }

        $move->forceFill(['failure' => $failure]);
        $move->transitionTo(StorageMoveStatus::Failed, $message);
        $this->leftovers->discardTargets($move);
        $this->record($move, AuditAction::ServiceDataMoveFailed, ['reason' => $failure]);

        return false;
    }

    private function succeed(StorageMove $move): bool
    {
        $move->transitionTo(StorageMoveStatus::Succeeded);
        $this->record($move, AuditAction::ServiceDataMoveFinished, [
            'bytes' => array_sum($move->volumes->map(static fn (StorageMoveVolume $row): int => $row->source_bytes ?? 0)->all()),
            'downtimeSeconds' => $move->stopping_since === null ? null : (int) $move->stopping_since->diffInSeconds(now()),
        ]);

        return false;
    }

    private function startPass(StorageMove $move, StorageMoveVolume $row, VolumeCopyPass $pass): void
    {
        $instance = $move->serviceInstance;
        $task = $this->tasks->create($move->team_id, new VolumeCopySpec(
            volume: $row->volume->public_id,
            service: $instance->service->public_id,
            environment: $instance->environment->public_id,
            source: new VolumeLocation($row->from_name, $row->fromStorage?->public_id),
            target: new VolumeLocation($row->to_name, $move->toStorage?->public_id),
            pass: $pass,
        ), self::COPY_TIMEOUT_SECONDS, pin: $move->server, requestedById: $move->started_by);
        $row->forceFill(['daemon_task_id' => $task->id, 'pass' => $pass, 'copied_bytes' => null, 'total_bytes' => null])->save();
        $row->setRelation('task', $task);
    }

    private function startFinalPass(StorageMove $move, StorageMoveVolume $row): bool
    {
        $running = Holds::running(StorageMoveHolds::heldBy($move));

        if ($running !== []) {
            return $this->waitForStop($move, $running, $move->step_since?->lt($this->stopDeadline()) === true);
        }

        $this->startPass($move, $row, VolumeCopyPass::Final);

        return false;
    }

    private function succeeded(DaemonTask $task): ?VolumeCopyResult
    {
        $result = $task->result?->volumeCopy;

        return $task->status === DaemonTaskStatus::Succeeded && $result instanceof VolumeCopyResult && ! $result->refusal instanceof VolumeCopyRefusal ? $result : null;
    }

    /**
     * Why a pass didn't work: whether another try is pointless, the stored
     * reason and the sentence.
     *
     * @return array{bool, string, string}
     */
    private function problem(StorageMove $move, StorageMoveVolume $row, DaemonTask $task): array
    {
        $result = $task->result?->volumeCopy;
        $refusal = $result?->refusal;

        if (! $refusal instanceof VolumeCopyRefusal) {
            return [false, 'failed', 'The copy stopped: '.rtrim($task->error ?? ($result instanceof VolumeCopyResult && ! $result->verified ? 'the new copy couldn’t be checked' : 'it ended early'), '.').'.'];
        }

        $own = "{$move->server->name}’s built-in disk";
        $message = StorageWords::copyRefusal($refusal, $row->fromStorage->name ?? $own, $move->toStorage->name ?? $own);

        if ($refusal === VolumeCopyRefusal::NoSpace && $result->neededBytes !== null && $result->freeBytes !== null) {
            $message .= ' It needs '.ByteSize::format($result->neededBytes).' and '.ByteSize::format($result->freeBytes).' is free.';
        }

        return [in_array($refusal, [VolumeCopyRefusal::NoSpace, VolumeCopyRefusal::UnsupportedFiles, VolumeCopyRefusal::TargetDiffers], true), $refusal->value, $message];
    }

    /**
     * Why a storage of the move can't be used now and what its server says about it, or null when it can.
     *
     * @return array{string, string}|null
     */
    private function gone(StorageMove $move, bool $target = false): ?array
    {
        $storages = $target ? [$move->toStorage] : [$move->toStorage, ...$move->volumes->map(static fn (StorageMoveVolume $row): ?Storage => $row->fromStorage)->all()];

        foreach ($storages as $storage) {
            $seen = $storage?->seenBy($move->server_id);

            if ($storage instanceof Storage && ($seen === null || ($seen->state !== null && ! $seen->isReady()))) {
                return StorageWords::unusable($seen?->state, $storage->name, $seen?->message);
            }
        }

        return null;
    }

    private function copyRuns(StorageMove $move): bool
    {
        return $move->volumes->contains(static fn (StorageMoveVolume $row): bool => $row->task !== null && ! $row->task->status->isTerminal());
    }

    /**
     * Whether every service of the move runs since this step began. One
     * without a running version, a cron or a hibernating one has nothing to
     * wait for.
     */
    private function runs(StorageMove $move): bool
    {
        $since = $move->step_since ?? now();

        return $this->serving($move)->every(static fn (Placement $placement): bool => $placement->phase === WorkloadPhase::Hibernating || (
            $placement->updated_at?->gte($since) === true
            && ($placement->phase === WorkloadPhase::Healthy || ($placement->phase === WorkloadPhase::Running && $placement->phase_changed_at?->lt(now()->subSeconds(self::SETTLE_SECONDS)) === true))
        ));
    }

    /**
     * @return Collection<int, Placement>
     */
    private function serving(StorageMove $move): Collection
    {
        $instances = ServiceInstance::query()
            ->whereKey(StorageMoveHolds::heldBy($move))
            ->whereNotNull('active_deployment_id')
            ->whereHas('service', static fn (Builder $service) => $service->where('kind', '!=', ServiceKind::Cron->value))
            ->pluck('active_deployment_id');

        return Placement::query()->whereIn('deployment_id', $instances)->where('role', WorkloadRole::Serving->value)->orderBy('id')->get()->toBase();
    }

    private function placementMessage(StorageMove $move): string
    {
        $message = $this->serving($move)->first(static fn (Placement $placement): bool => $placement->message !== null)?->message;

        return $message === null ? 'Its logs say more.' : 'The server says: '.rtrim(mb_substr($message, 0, 300), '.').'.';
    }

    private function stopDeadline(): CarbonInterface
    {
        return now()->subSeconds(config()->integer('launchroom.storage.stop_timeout_seconds'));
    }

    private function holdChanged(StorageMove $move): void
    {
        Holds::changed(HoldKind::StorageMove, StorageMoveHolds::heldBy($move), [$move->server_id]);
    }

    /**
     * @param  array<string, string|int|null>  $meta
     */
    private function record(StorageMove $move, AuditAction $action, array $meta): void
    {
        $this->audit->handle(new AuditEntryData($action, AuditActor::system(), $move->team_id, 'service', $move->serviceInstance->service->public_id, array_filter([
            'move' => $move->public_id,
            'environment' => $move->serviceInstance->environment->public_id,
            'from' => $move->volumes->first()?->fromStorage->public_id ?? StoragePlaceData::OWN,
            'to' => $move->toStorage->public_id ?? StoragePlaceData::OWN,
            ...$meta,
        ], static fn (mixed $value): bool => $value !== null)));
    }
}
