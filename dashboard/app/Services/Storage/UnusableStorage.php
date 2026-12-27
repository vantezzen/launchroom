<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StorageStatus;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Volume;
use App\Support\Storage\StorageWords;
use Illuminate\Database\Eloquent\Collection;

/** Whether the storages a service's data is on can be used where it is about to start (D170). */
final class UnusableStorage
{
    /**
     * Why a deploy can't start on the server, or null. A storage without a
     * state yet was just set up: its server checks it before it starts anything.
     *
     * @param  Collection<int, Volume>  $volumes
     */
    public static function reason(Collection $volumes, int $serverId): ?string
    {
        $ids = $volumes->pluck('storage_id')->filter()->unique()->all();

        if ($ids === []) {
            return null;
        }

        $storages = Storage::query()->whereIn('id', $ids)->with('servers.server')->orderBy('id')->get();
        $conflicts = StorageConflicts::of($storages);

        foreach ($storages as $storage) {
            $seen = $storage->seenBy($serverId);
            $server = $seen->server ?? Server::query()->whereKey($serverId)->firstOrFail();

            if ($seen === null || $storage->status !== StorageStatus::Ready) {
                return "Its data is on {$storage->name}, which {$server->name} doesn’t use. Connect the storage to this server, then deploy again.";
            }

            if (isset($conflicts[$storage->id])) {
                return "Its data is on {$storage->name}, which is connected to two servers. Disconnect it from the other one, then deploy again.";
            }

            if ($seen->state !== null && ! $seen->isReady()) {
                return StorageWords::state($seen->state, $storage->name, $server->name, $storage->isNetwork()).'. '.StorageWords::stateHint($seen->state, $server->name, $storage->isNetwork()).' Then deploy again.';
            }

            if ($seen->problem?->blocksStarts() === true) {
                return implode('. ', StorageWords::addressProblem($seen->problem, $storage->name, (string) $storage->host, $seen->address, $server->name)).' Then deploy again.';
            }
        }

        return null;
    }
}
