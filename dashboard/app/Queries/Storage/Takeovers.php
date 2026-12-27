<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Storage\TakeoverData;
use App\Models\Moves\VolumeTakeover;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Services\Storage\TakeoverWords;
use Illuminate\Database\Eloquent\Builder;

/** What someone has to look at after a server came back that was said to be off. */
final class Takeovers
{
    /**
     * @return list<TakeoverData>
     */
    public static function on(Storage|ServiceInstance $of): array
    {
        return array_values(VolumeTakeover::query()
            ->where($of instanceof Storage ? 'storage_id' : 'service_instance_id', $of->id)
            ->where(static fn (Builder $query) => $query
                ->where(static fn (Builder $stopped) => $stopped->whereNotNull('stopped_at')->whereNull('closed_at'))
                ->orWhere(static fn (Builder $running) => $running->whereNull('ended_at')->whereNotNull('running_since')))
            ->with(['from', 'volume.server', 'serviceInstance.service'])
            ->orderByDesc('id')
            ->get()
            ->map(static fn (VolumeTakeover $takeover): TakeoverData => new TakeoverData($takeover->public_id, TakeoverWords::title($takeover), TakeoverWords::text($takeover), $takeover->running_since === null))
            ->all());
    }
}
