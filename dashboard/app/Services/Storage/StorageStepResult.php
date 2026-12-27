<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\StoragePlanData;
use App\Data\Storage\StoragePlanItemData;
use App\Enums\Storage\StoragePlanRefusal;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Volume;

/** What {@see StorageStep} planned for the services of one server (D170). */
final readonly class StorageStepResult
{
    /**
     * @param  list<Volume>  $volumes  everything the services keep on the old server
     * @param  array<int, true>  $later  ids of the services left out for now
     * @param  array<int, ServiceInstance>  $instances  by id
     * @param  list<Storage>  $bring  disks that are attached to the new server
     */
    public function __construct(
        public StoragePlanData $plan,
        public array $volumes,
        public array $later,
        public array $instances,
        /** Either server has a storage. */
        public bool $storages,
        /** People see the step. Without it everything stays on the servers' built-in disks, as before Storage. */
        public bool $shown,
        public array $bring = [],
    ) {}

    public function brings(Volume $volume): bool
    {
        return array_any($this->bring, static fn (Storage $storage): bool => $storage->id === $volume->storage_id);
    }

    public function leavesOut(ServiceInstance $instance): bool
    {
        return isset($this->later[$instance->id]);
    }

    public function item(Volume $volume): ?StoragePlanItemData
    {
        return array_find($this->plan->items, static fn (StoragePlanItemData $item): bool => $item->key === $volume->public_id);
    }

    /** Where the volume goes: `own` or a storage's public id; null when its service is left out. */
    public function place(Volume $volume): ?string
    {
        $item = $this->item($volume);

        return $item instanceof StoragePlanItemData ? $item->chosen ?? $item->suggested : null;
    }

    /**
     * Why it can't start like this, one sentence per service.
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        $out = [];

        foreach ($this->plan->items as $item) {
            if ($item->refusal instanceof StoragePlanRefusal) {
                $out[] = "{$item->name}: {$item->refusalText}";
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @throws DomainRuleViolation on `places`, or `confirmed` for the plan's warnings
     */
    public function assertReady(bool $confirmed): void
    {
        if (! $this->shown) {
            return;
        }

        $refusals = $this->refusals();

        if ($refusals !== []) {
            throw DomainRuleViolation::on('places', $refusals[0]);
        }

        if ($this->plan->needsConfirmation && ! $confirmed) {
            throw DomainRuleViolation::on('confirmed', implode(' ', $this->plan->warningTexts()).' Confirm that you want to go on anyway.');
        }
    }
}
