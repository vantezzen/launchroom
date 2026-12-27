<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\VolumeCopyStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\VolumeCopy;
use App\Models\User;
use App\Services\Storage\LastCopy;
use Illuminate\Support\Facades\DB;

/**
 * Deletes an old copy of a service's data (D170). Its server does it with
 * its next state. While a move waits for the service to run on the new
 * storage, the old copy is the way back and stays.
 */
final readonly class DeleteStorageCopy
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(VolumeCopy $copy, User $user, AuditActor $actor): VolumeCopy
    {
        return DB::transaction(function () use ($copy, $user, $actor): VolumeCopy {
            $copy = VolumeCopy::query()->whereKey($copy->id)->with('storage')->lockForUpdate()->firstOrFail();

            if ($copy->status !== VolumeCopyStatus::Kept) {
                return $copy;
            }

            if (DB::table('storage_moves')->where('id', $copy->storage_move_id)->whereIn('status', StorageMoveStatus::open())->exists()) {
                throw DomainRuleViolation::conflict('The service isn’t running on its new storage yet. The old copy is the way back until then.');
            }

            $lost = LastCopy::unreadable($copy);

            if ($lost !== null) {
                throw DomainRuleViolation::conflict("{$lost}, so this may be the only copy left. You can delete it once {$copy->label} runs again.");
            }

            $copy->forceFill(['requested_by' => $user->id]);
            $copy->transitionTo(VolumeCopyStatus::Requested);
            $this->audit->handle(new AuditEntryData(AuditAction::StorageCopyDeleted, $actor, $copy->team_id, 'storage', $copy->storage?->public_id, ['copy' => $copy->public_id, 'data' => $copy->label, 'sizeBytes' => $copy->size_bytes]));
            NodeStateInvalidated::servers([$copy->server_id]);
            StorageUpdated::team($copy->team_id, $copy->storage);

            return $copy;
        });
    }
}
