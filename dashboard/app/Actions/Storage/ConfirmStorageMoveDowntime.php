<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageMoveStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Stop and move" (D170, docs/14 §19.3): someone agreed to a longer
 * downtime than the dialog said. The data is copied once more while the
 * service runs, because it changed while the move waited, and then the
 * move goes on without asking again.
 */
final readonly class ConfirmStorageMoveDowntime
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(StorageMove $move, User $user, AuditActor $actor): StorageMove
    {
        return DB::transaction(function () use ($move, $user, $actor): StorageMove {
            $move = StorageMove::query()->whereKey($move->id)->with('serviceInstance.service')->lockForUpdate()->firstOrFail();

            if ($move->status !== StorageMoveStatus::Waiting || $move->cancel_requested_at !== null) {
                throw DomainRuleViolation::conflict('This move isn’t waiting for an answer any more.');
            }

            StorageMoveVolume::query()->where('storage_move_id', $move->id)->update(['caught_up_at' => null, 'daemon_task_id' => null, 'copied_bytes' => null, 'total_bytes' => null]);
            $move->forceFill(['accepted_downtime_seconds' => $move->estimated_downtime_seconds, 'downtime_confirmed_at' => now(), 'downtime_confirmed_by' => $user->id]);
            $move->transitionTo(StorageMoveStatus::Copying);
            $this->audit->handle(new AuditEntryData(AuditAction::ServiceDataMoveDowntimeAccepted, $actor, $move->team_id, 'service', $move->serviceInstance->service->public_id, [
                'move' => $move->public_id,
                'downtimeSeconds' => $move->accepted_downtime_seconds,
            ]));
            dispatch(new AdvanceStorageMovesJob);

            return $move;
        });
    }
}
