<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Data\Protocol\V1\StorageSetupResult;
use App\Data\Storage\NetworkAddress;
use App\Enums\DaemonTaskStatus;
use App\Enums\HoldKind;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageServer;
use App\Services\Holds\Holds;
use App\Services\Holds\StorageAddressHolds;
use App\Services\Storage\NetworkStorages;
use App\Services\Storage\StorageAddressBlockers;
use App\Support\Storage\StorageWords;
use Illuminate\Support\Facades\DB;

/**
 * A `storage_setup` task ended (D170): the storage is ready and its server
 * gets it declared, or it failed with the server's reason. A ready one is
 * tested once, so the page can say how fast it is. For network storage it
 * is also how another server joins and how a new address is checked.
 */
final readonly class FinishStorageSetup
{
    public function __construct(
        private NetworkStorages $networks,
        private StorageAddressBlockers $blockers,
    ) {}

    public function handle(DaemonTask $task): void
    {
        DB::transaction(function () use ($task): void {
            $storage = Storage::query()->where('setup_task_id', $task->id)->lockForUpdate()->first();

            if ($storage instanceof Storage) {
                $this->setUp($storage, $task);

                return;
            }

            $joining = StorageServer::query()->where('connect_task_id', $task->id)->where('connected', false)->first();

            if ($joining instanceof StorageServer) {
                $this->joined($joining, $task);

                return;
            }

            $change = StorageAddressChange::query()->where('daemon_task_id', $task->id)->lockForUpdate()->first();

            if ($change instanceof StorageAddressChange && $change->status === StorageAddressChangeStatus::Checking) {
                $this->checked($change, $task);
            }
        });
    }

    private function setUp(Storage $storage, DaemonTask $task): void
    {
        if ($storage->status !== StorageStatus::SettingUp) {
            return;
        }

        $result = $this->result($task);
        $row = StorageServer::query()->where('storage_id', $storage->id)->where('server_id', $task->server_id)->first();

        if (! $result instanceof StorageSetupResult) {
            // What was found there: joining or taking over an earlier storage needs it.
            $row?->forceFill(['marker' => $task->result?->storageSetup?->marker, 'address' => $task->result?->storageSetup?->address])->save();
            [$failure, $message] = $this->failure($task, $storage->kind === StorageKind::Nfs ? NetworkAddress::of($storage) : null, $storage->team_id);
            $storage->forceFill(['failure' => $failure]);
            $storage->transitionTo(StorageStatus::Failed, $message);

            return;
        }

        $row?->forceFill($this->found($result))->save();
        $storage->forceFill(['checks' => $result->checks]);
        $storage->transitionTo(StorageStatus::Ready);
        // Its server can test it once it uses it: RecordStorage starts the test then.
        $storage->forceFill(['first_test_due_at' => now(), 'first_test_tries' => 0])->save();
        NodeStateInvalidated::servers([$task->server_id]);
    }

    private function joined(StorageServer $row, DaemonTask $task): void
    {
        $storage = Storage::query()->whereKey($row->storage_id)->lockForUpdate()->firstOrFail();
        $result = $this->result($task);

        if (! $result instanceof StorageSetupResult) {
            [$failure, $message] = $this->failure($task, NetworkAddress::of($storage), $storage->team_id);
            $row->forceFill(['connect_failure' => $failure, 'connect_message' => $message, 'address' => $task->result?->storageSetup?->address])->save();
            StorageUpdated::about($storage);

            return;
        }

        $row->forceFill([...$this->found($result), 'connected' => true, 'connect_failure' => null, 'connect_message' => null])->save();
        $storage->forceFill(['checks' => $storage->checks ?? $result->checks])->save();
        StorageUpdated::about($storage);
        // Every server of a shared storage says whose data it uses now.
        NodeStateInvalidated::servers(array_values(StorageServer::query()->where('storage_id', $storage->id)->get()->map(static fn (StorageServer $seen): int => $seen->server_id)->all()));
    }

    private function checked(StorageAddressChange $change, DaemonTask $task): void
    {
        $storage = Storage::query()->whereKey($change->storage_id)->lockForUpdate()->firstOrFail();

        if (! $this->result($task) instanceof StorageSetupResult) {
            [$failure, $message] = $this->failure($task, $change->address(), $change->team_id);

            if ($failure === StorageSetupRefusal::Unreachable->value && StorageServer::query()->where('storage_id', $storage->id)->where('server_id', $task->server_id)->where('state', StorageState::Missing->value)->exists()) {
                $message .= ' '.StorageWords::holdsOldAddress($change->server->name);
            }

            $change->forceFill(['failure' => $failure, 'found_address' => $task->result?->storageSetup?->address]);
            $change->transitionTo(StorageAddressChangeStatus::Failed, $message);

            return;
        }

        // A backup or a move may have started while the server looked.
        $busy = $this->blockers->reason($storage, changing: true);

        if ($busy !== null) {
            $change->forceFill(['failure' => 'failed']);
            $change->transitionTo(StorageAddressChangeStatus::Failed, $busy);

            return;
        }

        $change->transitionTo(StorageAddressChangeStatus::Stopping);
        Holds::changed(HoldKind::StorageAddress, StorageAddressHolds::heldBy($storage->id));
        dispatch(new AdvanceStorageMovesJob)->afterCommit();
    }

    /** What a successful task found; null when it failed or was refused. */
    private function result(DaemonTask $task): ?StorageSetupResult
    {
        $result = $task->result?->storageSetup;

        return $task->status === DaemonTaskStatus::Succeeded && $result?->refusal === null ? $result : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function found(StorageSetupResult $result): array
    {
        return [
            'state' => StorageState::Ready,
            'state_since' => now(),
            'total_mb' => $result->totalMb,
            'free_mb' => $result->freeMb,
            'address' => $result->address,
            'address_since' => $result->address === null ? null : now(),
        ];
    }

    /**
     * @return array{string, string} the reason to keep and its text
     */
    private function failure(DaemonTask $task, ?NetworkAddress $address, int $teamId): array
    {
        $result = $task->result?->storageSetup;
        $refusal = $result?->refusal;

        if (! $address instanceof NetworkAddress) {
            return [$refusal->value ?? 'failed', $refusal instanceof StorageSetupRefusal ? StorageWords::setupRefusal($refusal) : 'The server didn’t finish setting up the disk: '.rtrim($task->error ?? 'it stopped early', '.').'.'];
        }

        $this->networks->record($teamId, $refusal);
        $server = Server::query()->whereKey($task->server_id)->first();

        return [
            $refusal->value ?? 'failed',
            $refusal instanceof StorageSetupRefusal
                ? StorageWords::networkRefusal($refusal, $address->host, $address->port, $server->name ?? 'The server', $result?->address, $server instanceof Server ? NetworkStorages::seenAs($server, $result->address ?? $address->host) : null)
                : ($server->name ?? 'The server').' didn’t finish checking the network storage. Try again.',
        ];
    }
}
