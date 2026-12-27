<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\Broadcasts\StorageUpdated;
use App\Models\Storage\Storage;
use App\Services\Storage\StorageNames;
use Illuminate\Support\Facades\DB;

/** Renames a storage (D170). Its name is display only. */
final readonly class RenameStorage
{
    public function __construct(
        private RecordAuditEvent $audit,
        private StorageNames $names,
    ) {}

    public function handle(Storage $storage, string $name, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $name, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->lockForUpdate()->firstOrFail();
            $before = $storage->name;
            $storage->forceFill(['name' => $this->names->available($storage->team_id, $name, $storage)])->save();

            if ($storage->name !== $before) {
                $this->audit->handle(new AuditEntryData(AuditAction::StorageRenamed, $actor, $storage->team_id, 'storage', $storage->public_id, ['from' => $before, 'to' => $storage->name]));
                StorageUpdated::about($storage);
            }

            return $storage;
        });
    }
}
