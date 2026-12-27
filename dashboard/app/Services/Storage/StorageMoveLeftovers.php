<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\VolumeCopyReason;
use App\Enums\Storage\VolumeCopyStatus;
use App\Events\NodeStateInvalidated;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Services\Tasks\TaskCancellation;

/**
 * The copies a move between storages leaves (D170): the old location once
 * the new one is current, and the unfinished new one when it never was.
 */
final readonly class StorageMoveLeftovers
{
    public function __construct(
        private TaskCancellation $tasks,
    ) {}

    /** Remembers data of $volume at another place than its current one. */
    public function remember(StorageMove $move, Volume $volume, string $name, ?int $storageId, VolumeCopyReason $reason, ?int $bytes = null): VolumeCopy
    {
        return VolumePlaces::remember($volume, $move->server_id, $name, $storageId, $reason, $bytes, $move->id);
    }

    /**
     * Deletes the unfinished target of a move that ended before its switch.
     * It was never current, so it holds nothing anyone needs.
     */
    public function discardTargets(StorageMove $move): void
    {
        $volumes = StorageMoveVolume::query()->where('storage_move_id', $move->id)->with('volume')->get();

        foreach ($volumes as $row) {
            // The switch happened after all: the target is the data now.
            if ($row->volume->dockerName() === $row->to_name) {
                continue;
            }

            $copy = $this->remember($move, $row->volume, $row->to_name, $move->to_storage_id, VolumeCopyReason::Unfinished);

            if ($copy->status === VolumeCopyStatus::Kept) {
                $copy->transitionTo(VolumeCopyStatus::Requested);
            }
        }

        NodeStateInvalidated::servers([$move->server_id]);
    }

    /** Ends the open move of a service that is being deleted. */
    public function abandon(ServiceInstance $instance): void
    {
        $move = StorageMove::openFor($instance->id);

        if (! $move instanceof StorageMove) {
            return;
        }

        foreach (StorageMoveVolume::query()->where('storage_move_id', $move->id)->with('task')->get() as $row) {
            if ($row->task !== null) {
                $this->tasks->cancel($row->task);
            }
        }

        if ($move->status->beforeSwitch()) {
            if (in_array($move->status, [StorageMoveStatus::Stopping, StorageMoveStatus::Finishing], true)) {
                $move->transitionTo(StorageMoveStatus::Reverting);
            }

            $move->transitionTo(StorageMoveStatus::Cancelled, 'The service was deleted.');
            $this->discardTargets($move);

            return;
        }

        if ($move->status === StorageMoveStatus::GoingBack) {
            $move->transitionTo(StorageMoveStatus::Unhealthy);
        }

        $move->transitionTo(StorageMoveStatus::Succeeded);
    }
}
