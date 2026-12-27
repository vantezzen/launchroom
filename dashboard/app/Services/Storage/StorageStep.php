<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\DataSize;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanRequest;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StorageSizeSource;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Where the data of one server's services goes on another server (D170,
 * contract §10): the Storage step of Replace server, server moves and the
 * recovery checklist, and the same plan again when they start.
 *
 * A choice names a volume and `own`, a storage of the new server, or
 * {@see LATER}. One volume left out leaves out its whole service, because
 * it can't run with half of its data. Without a choice the plan's
 * suggestion counts.
 */
final readonly class StorageStep
{
    public const string LATER = 'later';

    /** Its disk is attached to the new server, with everything on it (docs/14 §13.8). */
    public const string BRING = 'bring';

    public function __construct(
        private StoragePlanner $planner,
    ) {}

    /**
     * @param  list<ServiceInstance>  $instances
     * @param  array<string, DataSize>  $sizes  by the volume's public id
     * @param  array<string, string>  $choices  by the volume's public id
     */
    public function plan(Server $old, Server $new, StoragePlanPurpose $purpose, array $instances, array $sizes, array $choices = []): StorageStepResult
    {
        $volumes = [];
        $byId = [];
        $later = [];
        $bring = [];

        foreach ($instances as $instance) {
            $instance->loadMissing(['service', 'volumes.storage']);
            $byId[$instance->id] = $instance;

            foreach ($instance->volumes as $volume) {
                if ($volume->server_id !== $old->id) {
                    continue;
                }

                $volumes[] = $volume;

                $choice = $choices[$volume->public_id] ?? null;

                if ($choice === self::LATER || ($choice === self::BRING && $volume->storage instanceof Storage)) {
                    $later[$instance->id] = true;
                }

                if ($choice === self::BRING && $volume->storage instanceof Storage) {
                    $bring[$volume->storage->public_id] = $volume->storage;
                }
            }
        }

        // A disk comes with everything on it.
        foreach ($volumes as $volume) {
            if ($volume->storage instanceof Storage && isset($bring[$volume->storage->public_id])) {
                $later[$volume->service_instance_id] = true;
            }
        }

        $storages = $this->hasStorage($old, $new, $volumes);
        $request = fn (bool $chosen): StoragePlanRequest => new StoragePlanRequest($new, $purpose, $this->items($volumes, $byId, $sizes, $chosen ? $choices : [], $chosen ? $later : [], $storages));
        $plan = $this->planner->plan($request(true));
        $first = $choices === [] ? $plan : $this->planner->plan($request(false));
        // A move between servers without a storage checks the space on its own (MovePlanner).
        $shown = $storages || ($purpose === StoragePlanPurpose::ReplaceServer && (! $first->ok || $first->needsConfirmation));

        return new StorageStepResult($plan, $volumes, $later, $byId, $storages, $shown, array_values($bring));
    }

    /**
     * @param  list<Volume>  $volumes
     * @param  array<int, ServiceInstance>  $instances
     * @param  array<string, DataSize>  $sizes
     * @param  array<string, string>  $choices
     * @param  array<int, true>  $later
     * @return list<StoragePlanItem>
     */
    private function items(array $volumes, array $instances, array $sizes, array $choices, array $later, bool $storages): array
    {
        $items = [];

        foreach ($volumes as $volume) {
            if (isset($later[$volume->service_instance_id])) {
                continue;
            }

            $service = $instances[$volume->service_instance_id]->service;
            $size = $sizes[$volume->public_id] ?? new DataSize;
            $items[] = new StoragePlanItem(
                key: $volume->public_id,
                name: $service->name,
                kind: StorageMovePlan::kind($service->kind),
                bytes: $size->bytes,
                // Without any storage there is nothing to choose, so a size nobody measured doesn't stop it.
                source: $size->source === StorageSizeSource::Unknown && ! $storages ? StorageSizeSource::Empty : $size->source,
                atLeastBytes: $size->atLeastBytes,
                usedBefore: VolumePlaces::key($volume),
                chosen: $choices[$volume->public_id] ?? null,
            );
        }

        return $items;
    }

    /**
     * @param  list<Volume>  $volumes
     */
    private function hasStorage(Server $old, Server $new, array $volumes): bool
    {
        return array_any($volumes, static fn (Volume $volume): bool => $volume->storage_id !== null)
            || Storage::query()->declaredOn($new)->exists()
            || StorageServer::query()->where('server_id', $old->id)->whereHas('storage', static fn (Builder $storage) => $storage->current())->exists();
    }
}
