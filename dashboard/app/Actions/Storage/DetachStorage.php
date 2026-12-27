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
use App\Models\Storage\StorageServer;
use App\Services\Storage\StorageUse;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lets go of a storage so its disk can be disconnected or used elsewhere
 * (D170). Its files stay. Only without data of launchroom on it.
 */
final readonly class DetachStorage
{
    public function __construct(
        private RecordAuditEvent $audit,
        private StorageUse $use,
    ) {}

    public function handle(Storage $storage, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->with('servers')->lockForUpdate()->firstOrFail();

            if ($storage->status !== StorageStatus::Ready) {
                throw DomainRuleViolation::conflict("{$storage->name} isn’t in use, so there is nothing to disconnect.");
            }

            $this->use->assertUnused($storage, 'disconnect');
            $servers = $storage->servers->pluck('server_id')->all();
            $storage->transitionTo(StorageStatus::Detached);
            // Until the server reports without it, the disk may still be mounted there.
            StorageServer::query()->where('storage_id', $storage->id)->whereHas('server', static fn (Builder $server) => $server->notRevoked())->update(['in_use' => true]);
            $this->audit->handle(new AuditEntryData(AuditAction::StorageDetached, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name]));
            NodeStateInvalidated::servers($servers);

            return $storage;
        });
    }
}
