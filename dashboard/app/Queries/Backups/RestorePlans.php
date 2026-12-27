<?php

declare(strict_types=1);

namespace App\Queries\Backups;

use App\Data\Backups\RestorePlanData;
use App\Data\Backups\RestorePlanQuery;
use App\Data\Servers\DeviceData;
use App\Data\Storage\DataSize;
use App\Data\Storage\StorageChoiceData;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StorageTargetData;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Permission;
use App\Models\Backups\BackupRun;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use App\Services\Backups\BackupSubjects;
use App\Services\Backups\PointInTimeRecovery;
use App\Services\Backups\RestorePlan;
use App\Services\Storage\DataSizes;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StoragePlanner;
use App\Services\Storage\VolumePlaces;

/** What the restore dialog shows about space and places (D170). Callers authorize. */
final readonly class RestorePlans
{
    public function __construct(
        private RestorePlan $plan,
        private StoragePlanner $planner,
        private PointInTimeRecovery $pointInTime,
    ) {}

    public function for(ServiceInstance $source, RestorePlanQuery $query, User $user): RestorePlanData
    {
        $source->loadMissing(['service', 'volumes.storage.servers', 'volumes.server']);
        $volume = RestorePlan::volume($source, $query->pointInTime ? null : $this->plan->snapshotVolume($source, (string) $query->snapshot));
        $size = $this->size($source, $query);

        return $query->mode === RestoreMode::InPlace
            ? $this->inPlace($source, $volume, $size, $user)
            : $this->asNew($source, $volume, $size, $user);
    }

    private function inPlace(ServiceInstance $source, ?Volume $volume, DataSize $size, User $user): RestorePlanData
    {
        $server = $volume?->taskServer();

        if (! $volume instanceof Volume || ! $server instanceof Server) {
            return $this->data($size, null, [], null, null, null, false);
        }

        $targets = $this->planner->targets($this->plan->inPlace($source, $volume, $server, $size));
        $key = VolumePlaces::key($volume);
        $lost = RestorePlan::lost($volume) ? $volume->storage?->name : null;
        $current = array_find($targets, static fn (StorageTargetData $target): bool => $target->place->key === $key);
        $refused = $this->planner->plan($this->plan->inPlace($source, $volume, $server, $size, $key))->refused();

        return $this->data(
            $size,
            $server,
            // One place is no choice, except when the data isn't on it any more.
            count($targets) > 1 || $lost !== null ? array_map(static fn (StorageTargetData $target): StorageChoiceData => new StorageChoiceData($target->place->key, $server->name, $target), $targets) : [],
            array_find($targets, static fn (StorageTargetData $target): bool => $target->suggested)?->place->key,
            $lost,
            $current instanceof StorageTargetData ? $current : null,
            $this->canAdd($server, $user),
            $refused instanceof StoragePlanItemData ? RestorePlan::refusal($refused) : null,
        );
    }

    private function asNew(ServiceInstance $source, ?Volume $volume, DataSize $size, User $user): RestorePlanData
    {
        $before = $volume?->storage?->public_id;
        $places = [];
        $suggested = null;

        foreach (Server::query()->where('team_id', $source->team_id)->approved()->orderBy('name')->get() as $server) {
            if (! DeclaredStorages::supported($server)) {
                continue;
            }

            foreach ($this->planner->targets($this->plan->asNew($source, $server, $size, $before)) as $target) {
                if ($target->place->key === StoragePlaceData::OWN) {
                    continue;
                }

                $places[$target->place->key] ??= new StorageChoiceData($target->place->key, $server->name, $target);

                if ($target->suggested && $target->place->key === $before) {
                    $suggested = $before;
                }
            }
        }

        $only = RestorePlan::onlyServer($source->team_id);
        $own = $only instanceof Server
            ? array_find($this->planner->targets($this->plan->asNew($source, $only, $size, null)), static fn (StorageTargetData $target): bool => $target->place->key === StoragePlaceData::OWN)
            : null;

        // The built-in disk is full: the best storage with room instead.
        if ($suggested === null && $own?->refusal !== null) {
            $suggested = array_find($places, static fn (StorageChoiceData $choice): bool => $choice->target->refusal === null && ! $choice->target->needsConfirmation)?->id;
        }

        return $this->data($size, $only, array_values($places), $suggested, $before !== null && ! isset($places[$before]) ? $volume->storage->name : null, $own, $only instanceof Server && $this->canAdd($only, $user), $own?->refusal, true);
    }

    /**
     * @param  list<StorageChoiceData>  $places
     */
    private function data(DataSize $size, ?Server $server, array $places, ?string $suggested, ?string $lost, ?StorageTargetData $default, bool $canAdd, ?string $refusal = null, bool $anyServer = false): RestorePlanData
    {
        return new RestorePlanData(
            bytes: $size->bytes,
            estimatedFromBytes: $size->atLeastBytes === $size->bytes ? null : $size->atLeastBytes,
            server: $server?->name,
            device: $server instanceof Server ? DeviceData::fromServer($server) : null,
            places: $places,
            suggested: $suggested,
            current: $anyServer ? null : $default?->place->key,
            anyServer: $anyServer,
            lost: $lost,
            refusal: $refusal,
            warnings: $default->warnings ?? [],
            needsConfirmation: $default->needsConfirmation ?? false,
            canAddStorage: $canAdd,
        );
    }

    private function size(ServiceInstance $source, RestorePlanQuery $query): DataSize
    {
        if ($query->pointInTime) {
            $base = $this->pointInTime->baseFor($source, $query->point());

            return $base instanceof BackupRun ? DataSizes::backup($base) : new DataSize;
        }

        return $this->plan->size($source, (string) $query->snapshot, BackupSubjects::for($source) ?? BackupSubject::Volume);
    }

    private function canAdd(Server $server, User $user): bool
    {
        return DeclaredStorages::supported($server) && $user->hasTeamPermission($server->team_id, Permission::ManageServers);
    }
}
