<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Servers\RunServerTest;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\ServerTestSpec;
use App\Enums\AuditAction;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\StorageStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Services\Storage\DeclaredStorages;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Measures how fast a storage is (D170, contract §11.3): the disk part of
 * `server_test` in a throwaway folder on it. Never while data moves to or
 * from it, because both would slow each other down.
 */
final readonly class TestStorage
{
    public function __construct(
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, ?User $user = null, ?AuditActor $actor = null): Storage
    {
        return DB::transaction(function () use ($storage, $user, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->with(['servers.server', 'testTask'])->lockForUpdate()->firstOrFail();

            if ($storage->testTask !== null && ! $storage->testTask->status->isTerminal()) {
                return $storage;
            }

            $server = $storage->servers->first(static fn (StorageServer $seen): bool => $seen->isReady() && $seen->server->status === ServerStatus::Online && DeclaredStorages::supported($seen->server))?->server;

            if ($storage->status !== StorageStatus::Ready || ! $server instanceof Server) {
                throw DomainRuleViolation::conflict("{$storage->name} isn’t connected, so it can’t be tested now.");
            }

            $moving = StorageMove::query()
                ->whereIn('status', StorageMoveStatus::open())
                ->where(static fn (Builder $query) => $query
                    ->where('to_storage_id', $storage->id)
                    ->orWhereExists(static fn (Builder $from) => $from->selectRaw('1')->from('storage_move_volumes')->whereColumn('storage_move_volumes.storage_move_id', 'storage_moves.id')->where('from_storage_id', $storage->id)))
                ->exists();

            if ($moving) {
                throw DomainRuleViolation::conflict("Data is moving to or from {$storage->name}. Test it once that has finished.");
            }

            $task = $this->tasks->create($storage->team_id, new ServerTestSpec($storage->public_id), RunServerTest::TIMEOUT_SECONDS, pin: $server, requestedById: $user?->id);
            $storage->forceFill(['test_task_id' => $task->id])->save();

            if ($actor instanceof AuditActor) {
                $this->audit->handle(new AuditEntryData(AuditAction::StorageTested, $actor, $storage->team_id, 'storage', $storage->public_id, ['name' => $storage->name, 'server' => $server->public_id]));
            }

            StorageUpdated::about($storage);

            return $storage;
        });
    }
}
