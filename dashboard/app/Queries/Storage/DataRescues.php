<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Storage\DataRescueData;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\Storage\RescueKind;
use App\Enums\Storage\StorageState;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use App\Services\Moves\HandoverServices;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * Whether the data of a dead server's services is somewhere another server
 * can use (D170, docs/14 §13.8). An offer only: the dialog plans the move
 * and asks whether the old server is off.
 */
final class DataRescues
{
    public static function of(ServiceInstance $instance, Server $dead): ?DataRescueData
    {
        $first = $instance->mountedVolumes()->first(static fn (Volume $volume): bool => $volume->server_id === $dead->id);

        if (! $first instanceof Volume || $first->storage_id === null) {
            return null;
        }

        // A service that only mounts the data goes along with the one that owns it.
        $owner = $first->service_instance_id === $instance->id ? $instance : $first->serviceInstance()->with('service')->sole();
        $storage = Storage::query()->whereKey($first->storage_id)->sole();
        $together = $storage->isShared() ? HandoverServices::together($owner, $dead->id) : HandoverServices::onDisk($storage, $dead->id);
        $ids = array_map(static fn (ServiceInstance $moving): int => $moving->id, $together);

        if ($ids === [] || self::moving($ids) instanceof ServerMove) {
            return null;
        }

        $volumes = Volume::query()->whereIn('service_instance_id', $ids)->where('server_id', $dead->id)->get();
        $places = array_values(array_unique($volumes->map(static fn (Volume $volume): int => $volume->storage_id ?? 0)->all()));
        $names = array_map(static fn (ServiceInstance $moving): string => $moving->service->name, $together);

        if (! $storage->isShared()) {
            // Data elsewhere on the dead server can't come along.
            return $places === [$storage->id] && Handovers::canMove($storage)
                ? new DataRescueData(RescueKind::Disk, $storage->public_id, $storage->name, $storage->name, null, $names)
                : null;
        }

        $server = self::reader($places, $dead);

        return $server instanceof Server
            ? new DataRescueData(RescueKind::Service, $owner->public_id, $owner->service->name, $storage->name, $server->name, $names)
            : null;
    }

    /** What to do now, for the placement issue: the backup comes last. */
    public static function advice(ServiceInstance $instance, Server $dead, ?DataRescueData $rescue): string
    {
        $name = $instance->service->name;
        $move = $rescue instanceof DataRescueData ? null : self::moving([$instance->id]);

        if ($move instanceof ServerMove) {
            return "{$dead->name} is unreachable. {$name} is on its way to {$move->target->name}.".($move->scope === ServerMoveScope::Storage && $move->storage instanceof Storage ? " {$move->storage->name}’s page shows what is left to do." : '');
        }

        return match ($rescue?->kind) {
            RescueKind::Service => "{$dead->name} is unreachable. The data of {$name} is still there: it is on {$rescue->storage}, which {$rescue->server} can use too. Start it on another server, or bring {$dead->name} back online. If the data is damaged, restore the latest backup.",
            RescueKind::Disk => "{$dead->name} is unreachable. The data of {$name} is on the disk {$rescue->storage}. Bring {$dead->name} back online, or attach the disk to another server and move it there. If the disk is lost, restore the latest backup on another server.",
            null => "{$dead->name} is unreachable. {$name} keeps its data there and isn’t moved automatically. Bring the server back online, or restore the latest backup on another server.",
        };
    }

    /**
     * Everything on $dead that can run elsewhere, each disk or service once.
     *
     * @return list<DataRescueData>
     */
    public static function on(Server $dead): array
    {
        $found = [];

        foreach (Volume::query()->where('server_id', $dead->id)->whereNotNull('storage_id')->with(['serviceInstance' => ['service', 'volumes', 'volumeMounts.volume']])->orderBy('id')->get() as $volume) {
            $rescue = $volume->serviceInstance->isStateful() ? self::of($volume->serviceInstance, $dead) : null;

            if ($rescue instanceof DataRescueData) {
                $found[$rescue->id] ??= $rescue;
            }
        }

        return array_values($found);
    }

    /**
     * The open move these services are part of.
     *
     * @param  list<int>  $instances
     */
    private static function moving(array $instances): ?ServerMove
    {
        return ServerMove::query()->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->whereHas('items', static fn (Builder $item): Builder => $item->whereIn('service_instance_id', $instances))->with(['target', 'storage'])->latest('id')->first();
    }

    /**
     * A running server that reports every one of these storages ready.
     *
     * @param  list<int>  $storages
     */
    private static function reader(array $storages, Server $dead): ?Server
    {
        $query = Server::query()->where('team_id', $dead->team_id)->whereKeyNot($dead->id)->approved()->notRevoked()->where('status', ServerStatus::Online->value);

        foreach ($storages as $storage) {
            $query->whereIn('id', StorageServer::query()->select('server_id')->where('storage_id', $storage)->where('connected', true)->where('state', StorageState::Ready->value));
        }

        return $query->orderBy('name')->first();
    }
}
