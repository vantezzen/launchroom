<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageStatus;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\Storage;
use App\Services\Storage\StorageUse;
use Illuminate\Support\Facades\DB;

/**
 * Forgets a storage (D170). Never deletes files: it needs a storage without
 * data of launchroom, and the empty folder on the disk stays.
 */
final readonly class RemoveStorage
{
    public function __construct(
        private RecordAuditEvent $audit,
        private StorageUse $use,
    ) {}

    public function handle(Storage $storage, AuditActor $actor): void
    {
        DB::transaction(function () use ($storage, $actor): void {
            $storage = Storage::query()->whereKey($storage->id)->with('servers')->lockForUpdate()->firstOrFail();

            if ($storage->status === StorageStatus::SettingUp) {
                throw DomainRuleViolation::conflict("{$storage->name} is still being set up.");
            }

            $this->use->assertUnused($storage, 'remove');
            $servers = $storage->servers->pluck('server_id')->all();
            $storage->transitionTo(StorageStatus::Removed);
            $this->audit->handle(new AuditEntryData(AuditAction::StorageRemoved, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name]));
            NodeStateInvalidated::servers($servers);
        });
    }
}
