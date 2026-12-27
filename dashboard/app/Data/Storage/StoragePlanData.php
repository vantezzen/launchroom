<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Services\Storage\StoragePlanner;
use App\Support\Storage\StorageWords;
use Spatie\LaravelData\Data;

/** What {@see StoragePlanner} says (D170, contract §10). */
final class StoragePlanData extends Data
{
    /**
     * @param  list<StoragePlanItemData>  $items
     * @param  list<StoragePlaceData>  $places
     */
    public function __construct(
        public array $items,
        public array $places,
        public bool $ok,
        public bool $needsConfirmation,
    ) {}

    /**
     * The sentences of its warnings.
     *
     * @return list<string>
     */
    public function warningTexts(): array
    {
        return array_map(StorageWords::planWarning(...), $this->warnings());
    }

    /** The first item that can't go where it is planned. */
    public function refused(): ?StoragePlanItemData
    {
        return array_find($this->items, static fn (StoragePlanItemData $item): bool => $item->refusal instanceof StoragePlanRefusal);
    }

    /**
     * @return list<StoragePlanWarning>
     */
    public function warnings(): array
    {
        $out = [];

        foreach ($this->items as $item) {
            foreach ($item->warnings as $warning) {
                $out[$warning->value] = $warning;
            }
        }

        return array_values($out);
    }

    public function place(string $key): ?StoragePlaceData
    {
        return array_find($this->places, static fn (StoragePlaceData $place): bool => $place->key === $key);
    }
}
