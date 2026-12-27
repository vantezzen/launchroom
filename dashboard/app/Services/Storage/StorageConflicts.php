<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\FoundStorage;
use App\Data\Storage\FoundStoragesData;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\Storage\StorageState;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;

/**
 * A disk only one server may use that a second one reports as well (D170,
 * contract §3.5 rule 3). Two servers writing to one ext4, xfs or btrfs disk
 * destroy its data, so nothing new starts on it. Running services stay.
 *
 * When its own server reported the disk gone, it isn't a conflict: the disk
 * was moved to the other server.
 */
final readonly class StorageConflicts
{
    /**
     * @param  iterable<Storage>  $storages
     * @return array<int, list<string>> storage id => names of the other servers that report it
     */
    public static function of(iterable $storages): array
    {
        $watched = [];

        foreach ($storages as $storage) {
            if ($storage->removed_at === null && ! $storage->isShared() && $storage->owner_server_id !== null) {
                $watched[$storage->public_id] = $storage;
            }
        }

        if ($watched === []) {
            return [];
        }

        $seen = [];

        foreach (Server::query()->notRevoked()->whereNotNull('found_storages')->orderBy('name')->get(['id', 'team_id', 'name', 'found_storages']) as $server) {
            foreach ($server->found_storages instanceof FoundStoragesData ? $server->found_storages->items : [] as $found) {
                $storage = self::known($found, $watched);

                if ($storage instanceof Storage && $storage->owner_server_id !== $server->id && ! self::goneFromOwner($storage)) {
                    $seen[$storage->id][] = $server->team_id === $storage->team_id ? $server->name : 'a server of another team';
                }
            }
        }

        return array_map(static fn (array $names): array => array_values(array_unique($names)), $seen);
    }

    public static function on(Storage $storage): bool
    {
        return self::of([$storage]) !== [];
    }

    /**
     * @param  array<string, Storage>  $watched  by public id
     */
    private static function known(FoundStorage $found, array $watched): ?Storage
    {
        return array_find($watched, static fn (Storage $storage): bool => DiskIdentity::is($storage, $found));
    }

    private static function goneFromOwner(Storage $storage): bool
    {
        // Let go of on purpose, on its way to another server.
        return ServerMove::query()->where('storage_id', $storage->id)->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->whereNotNull('released_at')->exists()
            || StorageServer::query()
                ->where('storage_id', $storage->id)
                ->where('server_id', $storage->owner_server_id)
                ->where('state', StorageState::Missing->value)
                ->exists();
    }
}
