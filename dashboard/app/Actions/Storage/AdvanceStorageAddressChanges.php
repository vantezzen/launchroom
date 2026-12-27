<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Enums\HoldKind;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Events\NodeStateInvalidated;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Services\Holds\Holds;
use App\Services\Holds\StorageAddressHolds;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Puts the new address of a network storage in place once no service on it
 * runs any more (D170, docs/14 §19.8). The services start again with the
 * desired state that names the new address. Idempotent.
 */
final readonly class AdvanceStorageAddressChanges
{
    /**
     * @return bool whether a change waits for services to stop (the caller looks again soon)
     */
    public function handle(): bool
    {
        /** @var list<int> $ids */
        $ids = StorageAddressChange::query()->where('status', StorageAddressChangeStatus::Stopping->value)->orderBy('id')->pluck('id')->all();
        $waiting = false;

        foreach ($ids as $id) {
            try {
                $waiting = DB::transaction(fn (): bool => $this->advance($id)) || $waiting;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $waiting;
    }

    private function advance(int $id): bool
    {
        $change = StorageAddressChange::query()->whereKey($id)->lockForUpdate()->first();

        if (! $change instanceof StorageAddressChange || $change->status !== StorageAddressChangeStatus::Stopping) {
            return false;
        }

        $held = StorageAddressHolds::heldBy($change->storage_id);

        if (! Holds::released($held)) {
            return true;
        }

        $storage = Storage::query()->whereKey($change->storage_id)->with('servers')->lockForUpdate()->firstOrFail();
        $storage->fill([...$change->address()->columns(), 'source' => $change->address()->label()])->save();
        $change->transitionTo(StorageAddressChangeStatus::Done);
        Holds::changed(HoldKind::StorageAddress, $held);
        NodeStateInvalidated::servers($storage->servers->pluck('server_id')->all());

        return false;
    }
}
