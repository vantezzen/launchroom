<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Enums\HoldKind;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Services\Holds\Holds;
use App\Services\Holds\StorageAddressHolds;
use App\Services\Tasks\TaskCancellation;
use Illuminate\Support\Facades\DB;

/** Keeps the address a network storage has (D170). Services that stopped for the change start again. */
final readonly class CancelStorageAddressChange
{
    public function __construct(
        private TaskCancellation $tasks,
    ) {}

    public function handle(Storage $storage): Storage
    {
        return DB::transaction(function () use ($storage): Storage {
            $change = StorageAddressChange::query()
                ->where('storage_id', $storage->id)
                ->whereIn('status', StorageAddressChangeStatus::nonTerminal())
                ->with('task')
                ->lockForUpdate()
                ->first() ?? throw DomainRuleViolation::conflict("{$storage->name} isn’t getting another address.");
            $held = $change->status === StorageAddressChangeStatus::Stopping;
            $change->transitionTo(StorageAddressChangeStatus::Cancelled);

            if ($change->task !== null) {
                $this->tasks->cancel($change->task);
            }

            if ($held) {
                Holds::changed(HoldKind::StorageAddress, StorageAddressHolds::heldBy($storage->id));
            }

            return $storage;
        });
    }
}
