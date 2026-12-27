<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StorageMoveStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Volume;
use App\Services\Holds\StorageAddressHolds;
use App\Support\Refusal;

/** What works with a network storage right now, so its address can't change (D170). */
final readonly class StorageAddressBlockers
{
    public function __construct(
        private StorageMovePlan $services,
    ) {}

    /**
     * @throws DomainRuleViolation naming what is in the way
     */
    public function assertNone(Storage $storage): void
    {
        $reason = $this->reason($storage);

        if ($reason !== null) {
            throw DomainRuleViolation::conflict($reason);
        }
    }

    /** @param  bool  $changing  the change already runs, so it doesn't stand in its own way */
    public function reason(Storage $storage, bool $changing = false): ?string
    {
        if (StorageMove::query()->where('to_storage_id', $storage->id)->whereIn('status', StorageMoveStatus::open())->exists()) {
            return "Data is moving to {$storage->name}. Try again once that is done.";
        }

        $instances = ServiceInstance::query()
            ->whereIn('id', StorageAddressHolds::heldBy($storage->id))
            ->whereIn('id', Volume::query()->select('service_instance_id')->where('storage_id', $storage->id))
            ->whereNull('removed_at')
            ->with(['service', 'volumes'])
            ->orderBy('id')
            ->get();

        foreach ($instances as $instance) {
            $busy = $this->services->busy($instance, $changing);

            if ($busy instanceof Refusal) {
                return $busy->message;
            }
        }

        return null;
    }
}
