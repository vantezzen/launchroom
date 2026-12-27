<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Data\Protocol\V1\Tasks\StorageDevice;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Data\Storage\NetworkAddress;
use App\Enums\DaemonTaskStatus;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\NetworkStorages;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * "Try again" on a storage whose setup failed (D170): the same task for the
 * same disk. The disk may have another number after a reconnect, so it is
 * looked up by serial and size in the server's last report.
 */
final readonly class RetryStorageSetup
{
    public function __construct(
        private DaemonTasks $tasks,
        private NetworkStorages $tries,
    ) {}

    public function handle(Storage $storage, User $user): Storage
    {
        return DB::transaction(function () use ($storage, $user): Storage {
            $storage = Storage::query()->whereKey($storage->id)->with('setupTask.server')->lockForUpdate()->firstOrFail();

            if ($storage->status !== StorageStatus::Failed) {
                throw DomainRuleViolation::conflict("{$storage->name} isn’t waiting for another try.");
            }

            $task = $storage->setupTask;
            $server = $task?->server;
            $spec = $task?->taskSpec();

            if (! $server instanceof Server || ! $spec instanceof StorageSetupSpec || $task->status === DaemonTaskStatus::Leased) {
                throw DomainRuleViolation::conflict('This setup can’t be repeated. Remove the storage and add the disk again.');
            }

            if ($server->status !== ServerStatus::Online || ! DeclaredStorages::supported($server)) {
                throw DomainRuleViolation::conflict("{$server->name} can’t set up storage right now. Try again once it is back.");
            }

            $retry = $this->tasks->create($server->team_id, new StorageSetupSpec(
                $storage->kind === StorageKind::Nfs ? DeclaredStorages::network($storage, NetworkAddress::of($storage)) : $spec->storage,
                $spec->action,
                $spec->disk instanceof StorageDevice ? $this->current($server, $spec->disk) : null,
                $spec->expect,
            ), AddStorage::TIMEOUT_SECONDS, pin: $server, requestedById: $user->id);

            if ($storage->kind === StorageKind::Nfs) {
                $this->tries->assertAllowed($storage->team_id);
            }

            $storage->forceFill(['setup_task_id' => $retry->id]);
            $storage->transitionTo(StorageStatus::SettingUp);

            return $storage;
        });
    }

    private function current(Server $server, StorageDevice $disk): StorageDevice
    {
        if ($disk->serial === null) {
            return $disk;
        }

        foreach ($server->found_storages->items ?? [] as $found) {
            if ($found->device !== null && $found->serial === $disk->serial && $found->sizeBytes === $disk->sizeBytes) {
                return new StorageDevice($found->device, $disk->sizeBytes, $disk->serial);
            }
        }

        return $disk;
    }
}
