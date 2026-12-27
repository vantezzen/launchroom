<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Services\Storage\StorageUse;
use App\Services\Tasks\TaskCancellation;
use Illuminate\Support\Facades\DB;

/**
 * One of several servers stops using a storage (D170), or gives up
 * connecting to it. Only without data of its services there; the last
 * server goes with DetachStorage.
 */
final readonly class DisconnectStorageServer
{
    public function __construct(
        private StorageUse $use,
        private TaskCancellation $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, Server $server, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $server, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->with('servers.connectTask')->lockForUpdate()->firstOrFail();
            $row = $storage->servers->first(static fn (StorageServer $seen): bool => $seen->server_id === $server->id)
                ?? throw DomainRuleViolation::conflict("{$server->name} doesn’t use {$storage->name}.");

            if ($row->connected) {
                if (! $storage->servers->contains(static fn (StorageServer $seen): bool => $seen->connected && $seen->server_id !== $server->id)) {
                    throw DomainRuleViolation::conflict("{$server->name} is the only server that uses {$storage->name}. Disconnect the storage instead.");
                }

                $this->use->assertUnused($storage, 'disconnect', $server);
            } elseif ($row->connectTask !== null) {
                $this->tasks->cancel($row->connectTask);
            }

            $row->delete();
            $this->audit->handle(new AuditEntryData(AuditAction::StorageServerDisconnected, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name, 'server' => $server->public_id]));
            NodeStateInvalidated::servers([$server->id]);
            StorageUpdated::about($storage);

            return $storage;
        });
    }
}
