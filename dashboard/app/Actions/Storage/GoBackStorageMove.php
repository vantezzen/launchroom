<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\HoldKind;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\VolumeCopyStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Storage\VolumeCopy;
use App\Services\Holds\Holds;
use App\Services\Holds\StorageMoveHolds;
use Illuminate\Support\Facades\DB;

/**
 * "Use the old copy again" (D170, contract §5.4) while the service doesn't
 * run on its new storage. Everything written since the move stays in the
 * new location, which becomes an old copy.
 */
final readonly class GoBackStorageMove
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(StorageMove $move, AuditActor $actor): StorageMove
    {
        return DB::transaction(function () use ($move, $actor): StorageMove {
            $move = StorageMove::query()->whereKey($move->id)->with(['serviceInstance.service', 'server'])->lockForUpdate()->firstOrFail();

            if ($move->status !== StorageMoveStatus::Unhealthy) {
                throw DomainRuleViolation::conflict('Only a service that doesn’t run on its new storage can go back. Move it again instead.');
            }

            foreach (StorageMoveVolume::query()->where('storage_move_id', $move->id)->with('fromStorage.servers')->get() as $row) {
                if (! VolumeCopy::query()->where('server_id', $move->server_id)->where('docker_name', $row->from_name)->where('status', VolumeCopyStatus::Kept->value)->exists()) {
                    throw DomainRuleViolation::conflict('The old copy is gone, so the service can’t go back to it.');
                }

                if ($row->fromStorage instanceof Storage && $row->fromStorage->seenBy($move->server_id)?->isReady() !== true) {
                    throw DomainRuleViolation::conflict("{$row->fromStorage->name} isn’t connected to {$move->server->name}. Connect it first.");
                }
            }

            $move->forceFill(['stopping_since' => now()]);
            $move->transitionTo(StorageMoveStatus::GoingBack);
            Holds::changed(HoldKind::StorageMove, StorageMoveHolds::heldBy($move), [$move->server_id]);
            $this->audit->handle(new AuditEntryData(AuditAction::ServiceDataMoveReverted, $actor, $move->team_id, 'service', $move->serviceInstance->service->public_id, ['move' => $move->public_id]));
            dispatch(new AdvanceStorageMovesJob);

            return $move;
        });
    }
}
