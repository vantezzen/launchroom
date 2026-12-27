<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\StorageMarker;
use App\Data\Protocol\V1\Tasks\StorageMarkerRef;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Data\Storage\AddNetworkStorageInput;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupAction;
use App\Enums\Storage\StorageSharing;
use App\Enums\Storage\StorageStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\EarlierStorage;
use App\Services\Storage\NetworkStorages;
use App\Services\Storage\StorageNames;
use App\Services\Tasks\DaemonTasks;
use App\Support\Protocol\NfsAddress;
use Illuminate\Support\Facades\DB;

/**
 * Uses a network share launchroom mounts itself (D170, docs/03 §14.7). The
 * server looks for it, tries writing, owners and locks in a folder it throws
 * away, and only then sets it up ({@see FinishStorageSetup}).
 */
final readonly class AddNetworkStorage
{
    public const int TIMEOUT_SECONDS = 300;

    public function __construct(
        private NetworkStorages $networks,
        private StorageNames $names,
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Server $server, AddNetworkStorageInput $input, User $user, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($server, $input, $user, $actor): Storage {
            $server = Server::query()->whereKey($server->id)->lock(Server::ROW_LOCK)->firstOrFail();
            $this->networks->assertCan($server);
            $this->networks->assertAllowed($server->team_id);
            $address = $this->networks->address($server, $input->address());
            $failed = $input->replaces === null ? null : Storage::query()
                ->where('team_id', $server->team_id)
                ->where('public_id', $input->replaces)
                ->where('kind', StorageKind::Nfs)
                ->where('status', StorageStatus::Failed)
                ->with('servers')
                ->lockForUpdate()
                ->first();
            $marker = $input->adopt && $failed instanceof Storage ? EarlierStorage::adoptable($failed) : null;

            if ($input->adopt && ! $marker instanceof StorageMarker) {
                throw DomainRuleViolation::conflict('The data of an earlier storage isn’t there any more. Connect again.');
            }

            $failed?->transitionTo(StorageStatus::Removed);
            $this->networks->assertFree($server->team_id, $address);

            $storage = Storage::query()->create([
                'team_id' => $server->team_id,
                'name' => $this->names->available($server->team_id, $input->name),
                'kind' => StorageKind::Nfs,
                'filesystem' => NfsAddress::FILESYSTEM,
                'source' => $address->label(),
                'sharing' => StorageSharing::Shared,
                ...$address->columns(),
            ]);
            // Another folder of the same address doesn't need the same answer again.
            $confirmed = $failed?->public_confirmed_at !== null && $failed->host === $address->host;
            $storage->forceFill(['public_confirmed_at' => $confirmed ? $failed->public_confirmed_at : null, 'public_confirmed_by' => $confirmed ? $failed->public_confirmed_by : null]);
            StorageServer::query()->create(['storage_id' => $storage->id, 'server_id' => $server->id, 'kind' => StorageKind::Nfs]);
            $task = $this->tasks->create($server->team_id, new StorageSetupSpec(
                storage: DeclaredStorages::network($storage, $address),
                action: $marker instanceof StorageMarker ? StorageSetupAction::Adopt : StorageSetupAction::Create,
                expect: $marker instanceof StorageMarker ? new StorageMarkerRef($marker->storage, $marker->installation) : null,
            ), self::TIMEOUT_SECONDS, pin: $server, requestedById: $user->id);
            $storage->forceFill(['setup_task_id' => $task->id])->save();
            $this->audit->handle(new AuditEntryData(AuditAction::StorageNetworkAdded, $actor, $storage->team_id, 'storage', $storage->public_id, [
                'name' => $storage->name,
                'server' => $server->public_id,
                'address' => $address->label(),
                'version' => $address->version->value,
                'adopted' => $marker instanceof StorageMarker,
            ]));
            StorageUpdated::about($storage);

            return $storage;
        });
    }
}
