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
use Illuminate\Support\Facades\DB;

/** Uses a disconnected storage again on the server it belongs to (D170). */
final readonly class AttachStorage
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->with('servers')->lockForUpdate()->firstOrFail();

            if ($storage->status !== StorageStatus::Detached) {
                throw DomainRuleViolation::conflict("{$storage->name} isn’t disconnected.");
            }

            $storage->transitionTo(StorageStatus::Ready);
            $this->audit->handle(new AuditEntryData(AuditAction::StorageAttached, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name]));
            NodeStateInvalidated::servers($storage->servers->pluck('server_id')->all());

            return $storage;
        });
    }
}
