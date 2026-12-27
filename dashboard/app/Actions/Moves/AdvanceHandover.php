<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Actions\Servers\RenderNodeState;
use App\Data\Protocol\V1\FoundStorage;
use App\Data\Protocol\V1\StorageClaim;
use App\Data\Protocol\V1\StorageMarker;
use App\Data\Protocol\V1\StorageMarkerVolume;
use App\Data\Protocol\V1\Tasks\StorageMarkerRef;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Enums\DaemonTaskStatus;
use App\Enums\Moves\HandoverStep;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageBlock;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupAction;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\VolumeCopyStatus;
use App\Enums\VolumeRetirementStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Models\DaemonTask;
use App\Models\Moves\ServerMove;
use App\Models\Moves\VolumeTakeover;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Services\Moves\HandoverServices;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\DiskIdentity;
use App\Services\Tasks\DaemonTasks;
use App\Services\Tasks\TaskCancellation;
use App\Support\Storage\StorageWords;
use Carbon\CarbonInterface;

/**
 * Gives data to another server without copying it (D170, docs/14 §13.8),
 * once every service that uses it is held. Called by AdvanceServerMoves in
 * its transaction, with the move locked.
 *
 * The source gives it up first: it gets a desired state without the data and
 * has to report that nothing uses it there. A disk is then attached to the
 * target by a person, found there, marked as the target's and compared with
 * the records. A service on shared storage waits until the source's claim is
 * gone. Then the records switch in one transaction. Nothing is ever put in
 * `deleteVolumes`, and until the switch a cancel gives everything back.
 */
final readonly class AdvanceHandover
{
    public const int TASK_SECONDS = 900;

    public function __construct(
        private RenderNodeState $render,
        private DaemonTasks $tasks,
        private TaskCancellation $cancellation,
    ) {}

    public function handle(ServerMove $move): HandoverStep
    {
        if ($move->status === ServerMoveStatus::Cancelling) {
            return $this->giveBack($move);
        }

        if (! $move->released_at instanceof CarbonInterface) {
            return $this->release($move);
        }

        return $move->scope === ServerMoveScope::Service ? $this->switch($move) : $this->takeOver($move);
    }

    private function release(ServerMove $move): HandoverStep
    {
        // Someone said that the source is off: nothing there answers.
        if ($move->takeover_confirmed_at !== null) {
            $move->forceFill(['release_version' => $move->release_version ?? 0, 'released_at' => now()])->save();
            NodeStateInvalidated::servers([$move->source_server_id]);

            return HandoverStep::Changed;
        }

        if ($move->release_version === null) {
            if ($move->scope === ServerMoveScope::Storage) {
                // Until the server reports without it, the disk may still be mounted there.
                StorageServer::query()->where('storage_id', $move->storage_id)->where('server_id', $move->source_server_id)->update(['in_use' => true]);
            }

            $move->forceFill(['release_version' => 0])->save();
            $this->render->handle($move->source);
            $move->forceFill(['release_version' => $move->source->refresh()->desired_version])->save();

            return HandoverStep::Waiting;
        }

        if ($move->source->observed_version < $move->release_version || ! $this->isReleased($move)) {
            return HandoverStep::Waiting;
        }

        $move->forceFill(['released_at' => now()])->save();

        return HandoverStep::Changed;
    }

    private function isReleased(ServerMove $move): bool
    {
        if ($move->scope === ServerMoveScope::Storage) {
            return $this->row($move, $move->source_server_id)?->in_use === false
                && ! $this->blocks($this->found($move, $move->source));
        }

        foreach (HandoverServices::volumes($move) as $volume) {
            $seen = StorageServer::query()->where('storage_id', $volume->storage_id)->whereIn('server_id', [$move->source_server_id, $move->target_server_id])->get()->keyBy('server_id');
            // The source knows at once that its claim is gone, the target only when it
            // looks again, up to 5 minutes later. It looks before the start in any case.
            $gone = static fn (?StorageServer $row): bool => $row?->claims !== null
                && ! array_any($row->claims->items(), static fn (StorageClaim $claim): bool => $claim->name === $volume->dockerName() && $claim->server === $move->source->public_id);

            if ($seen->get($move->target_server_id)?->isReady() !== true || (! $gone($seen->get($move->source_server_id)) && ! $gone($seen->get($move->target_server_id)))) {
                return false;
            }
        }

        return true;
    }

    private function takeOver(ServerMove $move): HandoverStep
    {
        $task = $move->storageTask;

        if (! $task instanceof DaemonTask) {
            $found = $this->found($move, $move->target);

            // A disk both servers still see isn't detached yet.
            if (! $found instanceof FoundStorage || $found->blocked instanceof StorageBlock || $this->stillAttached($move, $move->source)) {
                return HandoverStep::Waiting;
            }

            $move->forceFill(['found_at' => now(), 'error' => null]);
            $this->mark($move, $move->target, $move->source);

            return HandoverStep::Changed;
        }

        if (! $task->status->isTerminal() || $move->error !== null) {
            return HandoverStep::Waiting;
        }

        $marker = $this->marker($task);
        $missing = $marker instanceof StorageMarker ? $this->missing($move, $marker) : [];
        $error = match (true) {
            ! $marker instanceof StorageMarker => $this->failure($move, $task, $move->target),
            $missing !== [] => 'These services’ data isn’t on the disk: '.implode(', ', $missing).'. Nothing was started. Cancel the move and attach the disk to '.$move->source->name.' again.',
            default => null,
        };

        if ($error !== null) {
            $move->forceFill(['error' => $error])->save();

            return HandoverStep::Changed;
        }

        return $this->switch($move);
    }

    /** The records name the target from here on; names and storages stay. */
    private function switch(ServerMove $move): HandoverStep
    {
        $volumes = HandoverServices::volumes($move);

        if ($move->scope === ServerMoveScope::Storage) {
            $storage = Storage::query()->whereKey($move->storage_id)->lockForUpdate()->firstOrFail();
            $storage->forceFill(['owner_server_id' => $move->target_server_id])->save();
            StorageServer::query()->where('storage_id', $storage->id)->where('server_id', $move->source_server_id)->delete();
            StorageServer::query()->updateOrCreate(['storage_id' => $storage->id, 'server_id' => $move->target_server_id], ['kind' => StorageKind::Disk, 'connected' => true]);
            VolumeCopy::query()->where('storage_id', $storage->id)->where('server_id', $move->source_server_id)->update(['server_id' => $move->target_server_id]);
            VolumeRetirement::query()->where('storage_id', $storage->id)->where('server_id', $move->source_server_id)->update(['server_id' => $move->target_server_id]);
            StorageUpdated::about($storage);
        }

        foreach ($volumes as $volume) {
            $volume->forceFill(['server_id' => $move->target_server_id])->save();

            if ($move->scope === ServerMoveScope::Service) {
                $this->rememberTakeover($move, $volume);
            }
        }

        Placement::query()->whereIn('service_instance_id', $move->items()->select('service_instance_id'))->where('server_id', $move->source_server_id)->delete();
        $move->forceFill(['release_version' => null])->save();
        NodeStateInvalidated::servers([$move->source_server_id, $move->target_server_id]);

        return HandoverStep::Switched;
    }

    /**
     * Only a person's word that the old server is off lets the new one pass
     * over its claim and stop its database (contract-2 §3.8).
     */
    private function rememberTakeover(ServerMove $move, Volume $volume): void
    {
        // Back on a server it was taken from: that one uses it rightfully again.
        VolumeTakeover::query()->open()->where('volume_id', $volume->id)->where('from_server_id', $move->target_server_id)->update(['ended_at' => now()]);

        if ($move->takeover_confirmed_at === null || $volume->storage_id === null) {
            return;
        }

        VolumeTakeover::query()->create([
            'team_id' => $move->team_id,
            'volume_id' => $volume->id,
            'service_instance_id' => $volume->service_instance_id,
            'storage_id' => $volume->storage_id,
            'from_server_id' => $move->source_server_id,
            'server_move_id' => $move->id,
            'confirmed_by' => $move->takeover_confirmed_by,
            'confirmed_at' => $move->takeover_confirmed_at,
            'workloads' => Placement::query()->where('server_id', $move->source_server_id)->where('service_instance_id', $volume->service_instance_id)->pluck('workload_id')->all(),
        ]);
    }

    /**
     * After a cancel. Once the target may have marked the disk as its own,
     * the source refuses it, so it has to be marked back there first.
     */
    private function giveBack(ServerMove $move): HandoverStep
    {
        $task = $move->storageTask;

        if ($move->returning_at === null) {
            if ($task instanceof DaemonTask && ! $task->status->isTerminal()) {
                $this->cancellation->cancel($task);

                if (! $task->refresh()->status->isTerminal()) {
                    return HandoverStep::Waiting;
                }
            }

            if (! $task instanceof DaemonTask || $this->wroteNothing($task)) {
                return $this->given($move);
            }

            $move->forceFill(['returning_at' => now(), 'storage_task_id' => null, 'error' => null])->save();

            return HandoverStep::Changed;
        }

        if (! $task instanceof DaemonTask) {
            $found = $this->found($move, $move->source);

            if (! $found instanceof FoundStorage || $found->blocked instanceof StorageBlock || $this->stillAttached($move, $move->target)) {
                return HandoverStep::Waiting;
            }

            $this->mark($move, $move->source, $move->target);

            return HandoverStep::Changed;
        }

        if (! $task->status->isTerminal() || $move->error !== null) {
            return HandoverStep::Waiting;
        }

        if ($this->marker($task) instanceof StorageMarker) {
            return $this->given($move);
        }

        $move->forceFill(['error' => $this->failure($move, $task, $move->source)])->save();

        return HandoverStep::Changed;
    }

    private function given(ServerMove $move): HandoverStep
    {
        $move->forceFill(['release_version' => null, 'released_at' => null, 'error' => null])->save();
        NodeStateInvalidated::servers([$move->source_server_id]);

        if ($move->storage instanceof Storage) {
            StorageUpdated::about($move->storage);
        }

        return HandoverStep::GivenBack;
    }

    /** Marks the disk as $server's, when it is $from's until now. */
    private function mark(ServerMove $move, Server $server, Server $from): void
    {
        $storage = $move->storage()->firstOrFail();
        $task = $this->tasks->create($move->team_id, new StorageSetupSpec(
            storage: DeclaredStorages::spec($storage, new StorageServer(['kind' => StorageKind::Disk])),
            action: StorageSetupAction::TakeOver,
            expect: new StorageMarkerRef($storage->public_id, DeclaredStorages::installation(), $from->public_id),
        ), self::TASK_SECONDS, pin: $server, requestedById: $move->created_by);
        $move->forceFill(['storage_task_id' => $task->id])->save();
        $move->unsetRelation('storageTask');
    }

    private function marker(DaemonTask $task): ?StorageMarker
    {
        $result = $task->result?->storageSetup;

        return $task->status === DaemonTaskStatus::Succeeded && $result !== null && $result->refusal === null ? $result->marker : null;
    }

    private function wroteNothing(DaemonTask $task): bool
    {
        $refusal = $task->result?->storageSetup?->refusal;

        return ($refusal instanceof StorageSetupRefusal && $refusal !== StorageSetupRefusal::Interrupted)
            // No server ever took it.
            || ($task->status !== DaemonTaskStatus::Succeeded && $task->attempt === 0);
    }

    private function failure(ServerMove $move, DaemonTask $task, Server $server): string
    {
        $refusal = $task->result?->storageSetup?->refusal;

        return $refusal instanceof StorageSetupRefusal
            ? StorageWords::setupRefusal($refusal)
            : "{$server->name} didn’t finish taking over {$move->storage?->name}. Try again.";
    }

    /**
     * What the records have on the disk and its own list doesn't.
     *
     * @return list<string> names of the services
     */
    private function missing(ServerMove $move, StorageMarker $marker): array
    {
        $listed = array_map(static fn (StorageMarkerVolume $volume): string => "{$volume->volume}|{$volume->name}", $marker->volumes ?? []);
        $names = [];

        foreach (Volume::query()->where('storage_id', $move->storage_id)->where('server_id', $move->source_server_id)->whereNull('pending_at')->with('serviceInstance.service')->orderBy('id')->get() as $volume) {
            // One that was never deployed has no folder yet.
            if ($volume->serviceInstance->active_deployment_id !== null && ! in_array("{$volume->public_id}|{$volume->dockerName()}", $listed, true)) {
                $names[] = $volume->serviceInstance->service->name;
            }
        }

        foreach (VolumeCopy::query()->where('storage_id', $move->storage_id)->where('server_id', $move->source_server_id)->where('status', VolumeCopyStatus::Kept->value)->get() as $copy) {
            if (! in_array("{$copy->volume_public_id}|{$copy->docker_name}", $listed, true)) {
                $names[] = "an old copy of {$copy->label}";
            }
        }

        foreach (VolumeRetirement::query()->where('storage_id', $move->storage_id)->where('server_id', $move->source_server_id)->where('status', '!=', VolumeRetirementStatus::Deleted->value)->get() as $retired) {
            if (! in_array("{$retired->volume_public_id}|{$retired->docker_name}", $listed, true)) {
                $names[] = 'a deleted service';
            }
        }

        return array_values(array_unique($names));
    }

    private function found(ServerMove $move, Server $server): ?FoundStorage
    {
        $storage = $move->storage()->firstOrFail();

        return array_find($server->found_storages->items ?? [], static fn (FoundStorage $found): bool => DiskIdentity::is($storage, $found));
    }

    private function blocks(?FoundStorage $found): bool
    {
        return $found?->blocked === StorageBlock::InUse;
    }

    /** An offline server's last report says nothing about where the disk is now. */
    private function stillAttached(ServerMove $move, Server $server): bool
    {
        return $server->status === ServerStatus::Online && $this->found($move, $server) instanceof FoundStorage
            && $this->row($move, $server->id)?->state !== StorageState::Missing;
    }

    private function row(ServerMove $move, int $serverId): ?StorageServer
    {
        return StorageServer::query()->where('storage_id', $move->storage_id)->where('server_id', $serverId)->first();
    }
}
