<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\DataSize;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StoragePlanRequest;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StoragePlanRefusal;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;

/**
 * Whether data that arrives in a service fits on the storage the service
 * uses (D170, contract §10): environment copies, imports and database
 * upgrades. They never pick a place, so there is no choice to show.
 */
final readonly class IncomingData
{
    public function __construct(
        private StoragePlanner $planner,
    ) {}

    /**
     * Why it can't go there, or null. A size nobody knows passes: a safety
     * backup comes first, and nothing better can be said.
     *
     * @param  bool  $replaces  the data that is there makes room
     */
    public function refusal(ServiceInstance $instance, Volume $volume, DataSize $size, StoragePlanPurpose $purpose, bool $replaces): ?string
    {
        $server = $volume->taskServer();

        if (! $server instanceof Server) {
            return null;
        }

        $instance->loadMissing('service');
        $volume->loadMissing('storage');
        $key = VolumePlaces::key($volume);
        $plan = $this->planner->plan(new StoragePlanRequest($server, $purpose, [new StoragePlanItem(
            key: $volume->public_id,
            name: $instance->service->name,
            kind: StorageMovePlan::kind($instance->service->kind),
            bytes: $size->bytes,
            source: $size->source,
            atLeastBytes: $size->atLeastBytes,
            usedBefore: $key,
            chosen: $key,
            replacesBytes: $replaces ? DataSizes::live($instance, [$volume])[$volume->public_id]->bytes ?? 0 : 0,
        )]));
        $refused = $plan->refused();

        return match (true) {
            ! $refused instanceof StoragePlanItemData, $refused->refusal === StoragePlanRefusal::SizeUnknown => null,
            $refused->refusal === StoragePlanRefusal::NoSpace => "There isn’t enough room on {$plan->place($key)?->name}. {$refused->refusalText}",
            default => $refused->refusalText,
        };
    }
}
