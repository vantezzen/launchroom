<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\StorageSpec;
use App\Data\Storage\NetworkAddress;
use App\Enums\DaemonFeature;
use App\Enums\Storage\NfsVersion;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageUnavailable;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Services\Moves\HandoverServices;
use App\Support\Protocol\NfsAddress;
use App\Support\Storage\StorageWords;

/**
 * The storages of a server's desired state (NodeState `storages`, D170,
 * contract §3): every one that is set up and its own, or shared and used
 * there, whether or not something runs on it. So a stopped service's disk
 * stays checked and a deletion always finds its storage.
 */
final readonly class DeclaredStorages
{
    /**
     * @return list<StorageSpec>
     */
    public function for(Server $server): array
    {
        return array_values(Storage::query()
            ->declaredOn($server)
            // Given up for the server it moves to (docs/14 §13.8).
            ->whereNotIn('public_id', HandoverServices::withheld($server->id)['storages'])
            ->with('servers')
            ->orderBy('public_id')
            ->get()
            ->map(static function (Storage $storage) use ($server): ?StorageSpec {
                $seen = $storage->seenBy($server->id);

                return $seen instanceof StorageServer ? self::spec($storage, $seen) : null;
            })
            ->filter()
            ->all());
    }

    public static function installation(): string
    {
        return InstanceSettings::instanceId();
    }

    public static function spec(Storage $storage, StorageServer $on): StorageSpec
    {
        if ($on->kind === StorageKind::Nfs) {
            return self::network($storage, new NetworkAddress((string) $storage->host, (string) $storage->export_path, $storage->port ?? NfsAddress::PORT, $storage->nfs_version ?? NfsVersion::V42));
        }

        return new StorageSpec(
            id: $storage->public_id,
            installation: InstanceSettings::instanceId(),
            kind: $on->kind,
            filesystem: $storage->filesystem,
            uuid: $on->kind === StorageKind::Disk ? $storage->uuid : null,
            mountPoint: $on->kind === StorageKind::Mount ? $on->mount_point : null,
        );
    }

    /** The storage as launchroom mounts it from $address. */
    public static function network(Storage $storage, NetworkAddress $address): StorageSpec
    {
        return new StorageSpec(
            id: $storage->public_id,
            installation: InstanceSettings::instanceId(),
            kind: StorageKind::Nfs,
            filesystem: NfsAddress::FILESYSTEM,
            host: $address->host,
            port: $address->port,
            exportPath: $address->path,
            nfsVersion: $address->version,
            allowPublic: $storage->public_confirmed_at === null ? null : true,
        );
    }

    /**
     * Why $server can't get a new desired state, or null (contract §3.4): it
     * has data on a storage but no Storage right now. Leaving those services
     * out would stop them, and leaving their storage out would start them on
     * an empty volume, so the version it has stays.
     */
    public function blocked(Server $server): ?string
    {
        if ($server->supportsDaemonFeature(DaemonFeature::Storage)) {
            if ($this->lostNetwork($server)) {
                return "{$server->name} runs an older launchroom version that can’t mount its network storage. Its running services keep running, and changes wait until it is updated.";
            }

            return StorageClaims::lost($server)
                ? "{$server->name} runs an older launchroom version that can’t tell whether another server uses its data on network storage. Its running services keep running, and changes wait until it is updated."
                : null;
        }

        $holdsData = Volume::query()->onServer($server->id)->whereNotNull('storage_id')->exists()
            || VolumeRetirement::query()->where('server_id', $server->id)->whereNotNull('storage_id')->pending()->exists()
            || VolumeCopy::query()->where('server_id', $server->id)->pending()->exists();

        if (! $holdsData) {
            return null;
        }

        return "{$server->name} can’t use its storage right now: ".StorageWords::unavailable($server->storage_unavailable).'. Its running services keep running, and changes wait until this is fixed.';
    }

    /** Whether $server has data on network storage it can no longer mount. */
    private function lostNetwork(Server $server): bool
    {
        return ! $server->supportsDaemonFeature(DaemonFeature::NetworkStorage)
            && Volume::query()
                ->onServer($server->id)
                ->whereIn('storage_id', StorageServer::query()->select('storage_id')->where('server_id', $server->id)->where('kind', StorageKind::Nfs->value))
                ->exists();
    }

    /** Whether new data may go to an extra disk of $server at all. */
    public static function supported(Server $server): bool
    {
        return $server->supportsDaemonFeature(DaemonFeature::Storage) && ! $server->storage_unavailable instanceof StorageUnavailable;
    }
}
