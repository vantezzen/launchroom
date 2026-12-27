<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanRequest;
use App\Enums\DeploymentStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageItemKind;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StorageSizeSource;
use App\Models\Deployment;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Volume;
use App\Queries\Backups\LiveVolumeSizes;
use App\Services\Databases\DatabaseUpgrades;
use App\Services\Volumes\StagedVolumes;
use App\Support\Refusal;
use Illuminate\Contracts\Database\Query\Builder;

/** What moving a service's data on its server involves (D170): asked by the dialog and again by StartStorageMove. */
final readonly class StorageMovePlan
{
    public function __construct(
        private DatabaseUpgrades $upgrades,
    ) {}

    /**
     * Why no move can start right now, whatever the target, or null.
     *
     * @param  bool  $changingAddress  asked by the change of the storage's address itself
     */
    public function busy(ServiceInstance $instance, bool $changingAddress = false): ?Refusal
    {
        $instance->loadMissing(['service', 'volumes']);
        $name = $instance->service->name;
        $server = $this->server($instance);

        if ($instance->removed_at !== null || $instance->volumes->isEmpty()) {
            return Refusal::conflict("{$name} keeps no data on a server.");
        }

        if (! $server instanceof Server) {
            return Refusal::conflict("{$name} hasn’t been deployed yet, so there is nothing to move.");
        }

        if ($instance->volumes->contains(static fn (Volume $volume): bool => $volume->onSeveralServers())) {
            return Refusal::conflict('Several servers use this data. Turn that off first.');
        }

        if ($server->status !== ServerStatus::Online) {
            return Refusal::conflict("{$server->name} is offline. Try again once it is back.");
        }

        if (StorageMove::openFor($instance->id) instanceof StorageMove) {
            return Refusal::conflict("The data of {$name} is already moving.");
        }

        $moving = ServerMove::query()
            ->where('source_server_id', $server->id)
            ->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))
            ->whereHas('items', static fn (Builder $item) => $item->where('service_instance_id', $instance->id))
            ->exists();

        if ($moving) {
            return Refusal::conflict("{$name} is part of moving {$server->name} to another server. Try again once that is done.");
        }

        // A database's backups and imports name the service, not its volume.
        $busy = $instance->service->kind === ServiceKind::Database ? $this->upgrades->busy($instance) : null;

        if ($busy instanceof Refusal) {
            return Refusal::conflict(str_replace('Upgrade once', 'Try again once', $busy->message));
        }

        $storage = $changingAddress ? null : Storage::query()->whereIn('id', $instance->volumes->pluck('storage_id')->filter()->all())->whereHas('addressChange', static fn (Builder $change) => $change->whereIn('status', StorageAddressChangeStatus::nonTerminal()))->first();

        if ($storage instanceof Storage) {
            return Refusal::conflict("{$storage->name} is getting another address. Try again once that is done.");
        }

        foreach ($instance->volumes as $volume) {
            $busy = StagedVolumes::busy($volume);

            if ($busy !== null) {
                return Refusal::conflict($busy);
            }
        }

        if (Deployment::query()->where('service_instance_id', $instance->id)->whereIn('status', DeploymentStatus::values([DeploymentStatus::Queued, ...DeploymentStatus::inFlight()]))->exists()) {
            return Refusal::conflict("A deployment of {$name} is running. Try again once it has finished.");
        }

        return null;
    }

    public function server(ServiceInstance $instance): ?Server
    {
        $instance->loadMissing('volumes');

        return ($instance->volumes->first(static fn (Volume $volume): bool => $volume->server_id !== null) ?? $instance->volumes->first(static fn (Volume $volume): bool => $volume->isPlaced()))?->taskServer();
    }

    /**
     * @param  list<Volume>  $volumes
     */
    public function request(ServiceInstance $instance, Server $server, array $volumes, ?string $target = null): StoragePlanRequest
    {
        $sizes = LiveVolumeSizes::of($volumes);
        $kind = self::kind($instance->service->kind);

        return new StoragePlanRequest($server, StoragePlanPurpose::Move, array_map(static function (Volume $volume) use ($sizes, $kind, $target): StoragePlanItem {
            $bytes = $sizes[$volume->public_id] ?? $volume->size_bytes;

            return new StoragePlanItem(
                key: $volume->public_id,
                name: $volume->mount_path,
                kind: $kind,
                bytes: $bytes,
                source: $bytes === null ? StorageSizeSource::Unknown : StorageSizeSource::Live,
                current: $volume->storage->public_id ?? StoragePlaceData::OWN,
                chosen: $target,
            );
        }, $volumes));
    }

    public static function kind(ServiceKind $kind): StorageItemKind
    {
        return match ($kind) {
            ServiceKind::Database => StorageItemKind::Database,
            ServiceKind::Bucket => StorageItemKind::Bucket,
            default => StorageItemKind::Files,
        };
    }
}
