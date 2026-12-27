<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageSharing;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\Storage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A person says several servers may use a storage at the same time (D170),
 * for filesystems launchroom can’t judge. Never for one only one server can use.
 */
final readonly class ConfirmSharedStorage
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, User $user, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $user, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->lockForUpdate()->firstOrFail();

            if ($storage->isShared()) {
                return $storage;
            }

            if ($storage->sharing !== StorageSharing::Unknown) {
                throw DomainRuleViolation::conflict("Only one server can use {$storage->name} at a time. A second one would damage its data.");
            }

            $storage->forceFill(['shared_confirmed_at' => now(), 'shared_confirmed_by' => $user->id, 'owner_server_id' => null])->save();
            $this->audit->handle(new AuditEntryData(AuditAction::StorageSharedConfirmed, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name]));
            StorageUpdated::about($storage);

            return $storage;
        });
    }
}
