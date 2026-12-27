<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\StorageMarkerRef;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Data\Storage\NetworkAddress;
use App\Data\Storage\NetworkAddressInput;
use App\Enums\AuditAction;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupAction;
use App\Enums\Storage\StorageStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\InstanceSettings;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\NetworkStorages;
use App\Services\Storage\StorageAddressBlockers;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * Gives a network storage another address, port, folder or version (D170,
 * docs/14 §19.8). A server has to find the same storage there first. Then
 * {@see AdvanceStorageAddressChanges} stops the services on it for a moment.
 */
final readonly class ChangeStorageAddress
{
    public function __construct(
        private NetworkStorages $networks,
        private StorageAddressBlockers $blockers,
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, NetworkAddressInput $input, User $user, AuditActor $actor): StorageAddressChange
    {
        return DB::transaction(function () use ($storage, $input, $user, $actor): StorageAddressChange {
            $storage = Storage::query()->whereKey($storage->id)->with(['servers.server', 'addressChange'])->lockForUpdate()->firstOrFail();
            $rows = $storage->servers->filter(static fn (StorageServer $row): bool => $row->connected && $row->kind === StorageKind::Nfs);

            if ($storage->status !== StorageStatus::Ready || $rows->isEmpty()) {
                throw DomainRuleViolation::conflict("The address of {$storage->name} can’t be changed right now.");
            }

            $row = $rows->first(static fn (StorageServer $row): bool => $row->server->status === ServerStatus::Online && NetworkStorages::unavailable($row->server) === null)
                ?? throw DomainRuleViolation::conflict('Its servers are offline. Try again once they are back.');
            $server = $row->server;

            if ($storage->addressChange?->status->isTerminal() === false) {
                throw DomainRuleViolation::conflict("{$storage->name} is getting another address already.");
            }

            $this->networks->assertAllowed($storage->team_id);
            $address = $this->networks->address($server, $input);

            if ($address->equals(NetworkAddress::of($storage))) {
                throw DomainRuleViolation::on('host', 'This is the address it has now.');
            }

            $this->networks->assertFree($storage->team_id, $address, $storage);
            $this->blockers->assertNone($storage);
            $task = $this->tasks->create($storage->team_id, new StorageSetupSpec(
                storage: DeclaredStorages::network($storage, $address),
                action: StorageSetupAction::Adopt,
                expect: new StorageMarkerRef($storage->public_id, InstanceSettings::instanceId()),
            ), AddNetworkStorage::TIMEOUT_SECONDS, pin: $server, requestedById: $user->id);
            $change = StorageAddressChange::query()->create([
                'team_id' => $storage->team_id,
                'storage_id' => $storage->id,
                'server_id' => $server->id,
                'daemon_task_id' => $task->id,
                'started_by' => $user->id,
                ...$address->columns(),
            ]);
            $this->audit->handle(new AuditEntryData(AuditAction::StorageAddressChanged, $actor, $storage->team_id, 'storage', $storage->public_id, [
                'name' => $storage->name,
                'from' => NetworkAddress::of($storage)->label(),
                'to' => $address->label(),
                'version' => $address->version->value,
            ]));
            StorageUpdated::about($storage);

            return $change;
        });
    }
}
