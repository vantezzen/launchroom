<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\Broadcasts\StorageMoveUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Services\Tasks\TaskCancellation;
use Illuminate\Support\Facades\DB;

/**
 * Stops a move before its switch (D170). The old location is untouched and
 * current until then. AdvanceStorageMoves waits for the copy to end, starts
 * the service again when it was stopped and deletes the unfinished copy.
 */
final readonly class CancelStorageMove
{
    public function __construct(
        private TaskCancellation $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(StorageMove $move, AuditActor $actor): StorageMove
    {
        return DB::transaction(function () use ($move, $actor): StorageMove {
            $move = StorageMove::query()->whereKey($move->id)->with('serviceInstance.service')->lockForUpdate()->firstOrFail();

            if (! $move->status->cancellable()) {
                throw DomainRuleViolation::conflict($move->status->isTerminal() ? 'This move has ended.' : 'The service already uses its new storage, so there is nothing to cancel.');
            }

            if ($move->cancel_requested_at !== null) {
                return $move;
            }

            $move->forceFill(['cancel_requested_at' => now()])->save();

            foreach (StorageMoveVolume::query()->where('storage_move_id', $move->id)->with('task')->get() as $row) {
                if ($row->task !== null) {
                    $this->tasks->cancel($row->task);
                }
            }

            $this->audit->handle(new AuditEntryData(AuditAction::ServiceDataMoveCancelled, $actor, $move->team_id, 'service', $move->serviceInstance->service->public_id, ['move' => $move->public_id]));
            StorageMoveUpdated::about($move);
            dispatch(new AdvanceStorageMovesJob);

            return $move;
        });
    }
}
