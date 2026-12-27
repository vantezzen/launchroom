<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StoragePlanPurpose;
use App\Models\Server;
use App\Services\Storage\StoragePlanner;

/** What {@see StoragePlanner} plans: data that goes to one server (D170). */
final readonly class StoragePlanRequest
{
    /**
     * @param  list<StoragePlanItem>  $items
     */
    public function __construct(
        public Server $server,
        public StoragePlanPurpose $purpose,
        public array $items,
    ) {}

    /** The same plan with every item on $place. */
    public function allOn(string $place): self
    {
        return new self($this->server, $this->purpose, array_map(static fn (StoragePlanItem $item): StoragePlanItem => new StoragePlanItem(
            $item->key, $item->name, $item->kind, $item->bytes, $item->source, $item->atLeastBytes, $item->usedBefore, $item->current, $place, $item->replacesBytes, $item->twice,
        ), $this->items));
    }
}
