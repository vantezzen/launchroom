<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Moves\HandoverData;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageStatus;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Builder;

/** Moves to another server without a copy, for the page of a disk or a service (D170, docs/14 §13.8). */
final class Handovers
{
    /** One that just ended stays, so its last step isn't a panel that vanishes. */
    private const int KEEP_MINUTES = 10;

    public static function of(Storage|ServiceInstance $of): ?HandoverData
    {
        $move = ServerMove::query()
            ->where('scope', '!=', ServerMoveScope::Server->value)
            ->when($of instanceof Storage, static fn (Builder $query) => $query->where('scope', ServerMoveScope::Storage->value)->where('storage_id', $of->id))
            ->when($of instanceof ServiceInstance, static fn (Builder $query) => $query->whereHas('items', static fn (Builder $item) => $item->where('service_instance_id', $of->id)))
            ->where(static fn (Builder $query) => $query->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->orWhere('finished_at', '>', now()->subMinutes(self::KEEP_MINUTES)))
            ->latest('id')
            ->first();

        return $move instanceof ServerMove ? HandoverData::of($move) : null;
    }

    public static function canMove(Storage|ServiceInstance $of): bool
    {
        if ($of instanceof Storage) {
            return $of->kind === StorageKind::Disk && ! $of->isShared() && $of->status === StorageStatus::Ready && $of->owner instanceof Server
                && Server::query()->where('team_id', $of->team_id)->whereKeyNot($of->owner->id)->approved()->notRevoked()->exists();
        }

        $of->loadMissing('volumes.storage');
        $volume = $of->volumes->first(static fn (Volume $volume): bool => $volume->server_id !== null && $volume->storage?->isShared() === true);

        return $volume instanceof Volume
            && StorageServer::query()->where('storage_id', $volume->storage_id)->where('connected', true)->where('server_id', '!=', $volume->server_id)->exists();
    }
}
