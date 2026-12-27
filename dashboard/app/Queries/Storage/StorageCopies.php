<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Storage\StorageCopyData;
use App\Enums\Storage\StorageMoveStatus;
use App\Models\Storage\StorageMove;
use App\Models\Storage\VolumeCopy;
use App\Services\Storage\LastCopy;
use Illuminate\Support\Collection;

/** Old copies as the interface lists them (D170). */
final readonly class StorageCopies
{
    /**
     * @param  Collection<int, VolumeCopy>  $copies  with `storage` and `server` and, where there can be many, `volume.storage.servers`
     * @return list<StorageCopyData>
     */
    public function data(Collection $copies): array
    {
        $open = $copies->isEmpty() ? [] : StorageMove::query()->whereIn('id', $copies->pluck('storage_move_id')->filter()->all())->whereIn('status', StorageMoveStatus::open())->pluck('id')->all();

        return array_values($copies->map(static fn (VolumeCopy $copy): StorageCopyData => new StorageCopyData(
            $copy->public_id,
            $copy->label,
            $copy->size_bytes,
            $copy->reason,
            $copy->status,
            $copy->created_at,
            $copy->storage->name ?? "{$copy->server->name}’s built-in disk",
            $copy->message,
            in_array($copy->storage_move_id, $open, true),
            LastCopy::unreadable($copy),
        ))->all());
    }
}
