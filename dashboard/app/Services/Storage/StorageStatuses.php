<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Canvas\WaitingStorage;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageStatus;
use App\Models\Placement;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use App\Models\VolumeMount;
use App\Services\Holds\StorageMoveHolds;
use App\Support\Canvas\NodeStatus;
use Illuminate\Contracts\Database\Query\Builder;

/** What storages mean for the status of services (D170), for {@see NodeStatus}. */
final class StorageStatuses
{
    /**
     * Services whose data is on a storage their server can't use now, or
     * that another server claims there.
     *
     * @param  list<int>  $instanceIds
     * @return array<int, WaitingStorage> instance id => the storage
     */
    public static function waiting(array $instanceIds): array
    {
        if ($instanceIds === []) {
            return [];
        }

        $broken = StorageServer::query()
            ->whereNotNull('state')
            ->where('connected', true)
            ->where(static fn (Builder $row) => $row->where('state', '!=', StorageState::Ready->value)->orWhereNotNull('claims'))
            ->whereHas('storage', static fn (Builder $storage) => $storage->where('status', StorageStatus::Ready->value))
            ->with(['storage', 'server'])
            ->get()
            ->keyBy(static fn (StorageServer $row): string => "{$row->storage_id}:{$row->server_id}");

        if ($broken->isEmpty()) {
            return [];
        }

        // The services that mount a volume of another one wait with it.
        $mounts = VolumeMount::query()->whereIn('service_instance_id', $instanceIds)->get(['volume_id', 'service_instance_id'])->groupBy('volume_id');
        $volumes = Volume::query()
            ->whereNotNull('storage_id')
            ->whereNull('removed_at')
            ->where(static fn (Builder $query) => $query->whereIn('service_instance_id', $instanceIds)->orWhereIn('id', $mounts->keys()->all()))
            ->orderBy('id')
            ->get();
        // Data several servers use has no server of its own: the ones that run it count.
        $several = $volumes->filter(static fn (Volume $volume): bool => $volume->onSeveralServers());
        /** @var array<int, list<int>> $placed */
        $placed = [];

        foreach ($several->isEmpty() ? [] : Placement::query()->whereIn('service_instance_id', $several->pluck('service_instance_id')->all())->get(['service_instance_id', 'server_id']) as $placement) {
            $placed[$placement->service_instance_id][] = $placement->server_id;
        }

        $out = [];

        foreach ($volumes as $volume) {
            $row = $volume->onSeveralServers()
                ? $broken->first(static fn (StorageServer $seen): bool => $seen->storage_id === $volume->storage_id && ! $seen->isReady() && in_array($seen->server_id, $placed[$volume->service_instance_id] ?? [], true))
                : $broken->get("{$volume->storage_id}:{$volume->server_id}");

            if (! $row instanceof StorageServer || $row->state === null) {
                continue;
            }

            $claimedBy = $row->isReady() ? StorageClaims::others($row, $volume->dockerName())[0] ?? null : null;

            if ($row->isReady() && $claimedBy === null) {
                continue;
            }

            $waiting = new WaitingStorage($row->storage->public_id, $row->storage->name, $row->server->name, $row->state, $claimedBy, $row->storage->isNetwork());
            $out[$volume->service_instance_id] ??= $waiting;

            foreach ($mounts->get($volume->id) ?? [] as $mount) {
                $out[$mount->service_instance_id] ??= $waiting;
            }
        }

        return $out;
    }

    /**
     * Services a move stopped, or starts again. Not while it copies (they
     * run) and not once it asks for help.
     *
     * @return array<int, string> instance id => "Moving to data-disk"
     */
    public static function moving(): array
    {
        $moves = StorageMove::query()
            ->whereIn('status', StorageMoveStatus::underway())
            ->with(['server', 'toStorage', 'volumes.fromStorage'])
            ->orderBy('id')
            ->get();
        $out = [];

        foreach ($moves as $move) {
            $own = "{$move->server->name}’s built-in disk";
            $label = in_array($move->status, [StorageMoveStatus::Reverting, StorageMoveStatus::GoingBack], true)
                ? 'Moving back to '.($move->volumes->first()?->fromStorage->name ?? $own)
                : 'Moving to '.($move->toStorage->name ?? $own);

            foreach (StorageMoveHolds::heldBy($move) as $id) {
                $out[$id] = $id === $move->service_instance_id ? $label : 'Waiting for a move';
            }
        }

        return $out;
    }
}
