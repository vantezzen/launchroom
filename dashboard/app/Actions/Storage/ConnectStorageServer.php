<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\StorageMarkerRef;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupAction;
use App\Enums\Storage\StorageStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\NetworkStorages;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * Another server uses a network storage (D170). It has to find the same
 * storage there first; until then it isn't told to use it. `$found` is a
 * setup on that server that ended because the storage is this one.
 */
final readonly class ConnectStorageServer
{
    public function __construct(
        private NetworkStorages $networks,
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, Server $server, ?string $found, User $user, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $server, $found, $user, $actor): Storage {
            $server = Server::query()->whereKey($server->id)->lock(Server::ROW_LOCK)->firstOrFail();
            $storage = Storage::query()->whereKey($storage->id)->with(['servers', 'addressChange'])->lockForUpdate()->firstOrFail();
            $this->networks->assertCan($server);
            $this->networks->assertAllowed($storage->team_id);
            $failed = $found === null ? null : Storage::query()
                ->where('team_id', $storage->team_id)
                ->where('public_id', $found)
                ->where('kind', StorageKind::Nfs)
                ->where('status', StorageStatus::Failed)
                ->with('servers')
                ->lockForUpdate()
                ->first();

            if ($server->team_id !== $storage->team_id || $storage->status !== StorageStatus::Ready || ! $storage->isShared()) {
                throw DomainRuleViolation::conflict("{$storage->name} can’t be used on another server right now.");
            }

            if ($storage->addressChange?->status->isTerminal() === false) {
                throw DomainRuleViolation::conflict("{$storage->name} is getting another address. Try again once that is done.");
            }

            $row = $storage->servers->first(static fn (StorageServer $seen): bool => $seen->server_id === $server->id);

            if ($row?->connected === true || ($row instanceof StorageServer && $row->connect_failure === null)) {
                throw DomainRuleViolation::conflict($row->connected ? "{$server->name} already uses {$storage->name}." : "{$server->name} is connecting already.");
            }

            if ($storage->host === null) {
                // Its first server mounted it itself; this one found where it is.
                if ($failed?->servers->first()?->marker?->storage !== $storage->public_id) {
                    throw DomainRuleViolation::conflict("{$storage->name} was mounted by its server. Mount it on {$server->name} too, or add it as network storage there.");
                }

                $storage->fill(['host' => $failed->host, 'port' => $failed->port, 'export_path' => $failed->export_path, 'nfs_version' => $failed->nfs_version]);
                $storage->forceFill(['public_confirmed_at' => $failed->public_confirmed_at, 'public_confirmed_by' => $failed->public_confirmed_by]);
            }

            $failed?->transitionTo(StorageStatus::Removed);
            $storage->save();
            $row ??= new StorageServer(['storage_id' => $storage->id, 'server_id' => $server->id]);
            $row->fill(['kind' => StorageKind::Nfs, 'connected' => false]);
            $task = $this->tasks->create($storage->team_id, new StorageSetupSpec(
                storage: DeclaredStorages::spec($storage, $row),
                action: StorageSetupAction::Adopt,
                expect: new StorageMarkerRef($storage->public_id, InstanceSettings::instanceId()),
            ), AddNetworkStorage::TIMEOUT_SECONDS, pin: $server, requestedById: $user->id);
            $row->forceFill(['connect_task_id' => $task->id, 'connect_failure' => null, 'connect_message' => null, 'marker' => null])->save();
            $this->audit->handle(new AuditEntryData(AuditAction::StorageAttached, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name, 'server' => $server->public_id]));
            StorageUpdated::about($storage);

            return $storage;
        });
    }
}
