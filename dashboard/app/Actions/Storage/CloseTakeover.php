<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\VolumeTakeover;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Someone looked at the data after a database ran on two servers (contract-2 §3.8). */
final readonly class CloseTakeover
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(VolumeTakeover $takeover, User $user, AuditActor $actor): void
    {
        DB::transaction(function () use ($takeover, $user, $actor): void {
            $takeover = VolumeTakeover::query()->whereKey($takeover->id)->with(['serviceInstance.service', 'storage'])->lockForUpdate()->firstOrFail();

            if ($takeover->stopped_at === null || $takeover->closed_at !== null) {
                throw DomainRuleViolation::conflict('There is nothing to close here any more.');
            }

            $takeover->forceFill(['closed_at' => now(), 'closed_by' => $user->id])->save();
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::StorageTakeoverClosed,
                actor: $actor,
                teamId: $takeover->team_id,
                subjectType: 'service',
                subjectId: $takeover->serviceInstance->service->public_id,
                meta: ['takeover' => $takeover->public_id],
            ));
            StorageUpdated::about($takeover->storage);
        });
    }
}
