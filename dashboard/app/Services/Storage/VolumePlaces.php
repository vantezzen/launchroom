<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\StoragePlaceData;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\VolumeCopyReason;
use App\Enums\Storage\VolumeCopyStatus;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;

/**
 * Where a volume's data is (D170): its server, its storage and its name
 * there belong together. Everything that puts data somewhere else changes
 * them here. Callers own the transaction and render the servers.
 */
final readonly class VolumePlaces
{
    /** The volume's place as plans and choices name it. */
    public static function key(Volume $volume): string
    {
        return $volume->storage->public_id ?? StoragePlaceData::OWN;
    }

    /** The storage a choice names; null is the server's built-in disk. Callers planned it, so it exists. */
    public static function storage(int $teamId, ?string $key): ?Storage
    {
        return $key === null || $key === StoragePlaceData::OWN ? null : Storage::query()->where('team_id', $teamId)->where('public_id', $key)->firstOrFail();
    }

    /** Why data can't be written to that place of $server right now, or null. */
    public static function unusable(Server $server, string $key): ?string
    {
        if ($key === StoragePlaceData::OWN) {
            return null;
        }

        $storage = Storage::query()->declaredOn($server)->where('public_id', $key)->with('servers')->first();

        return match (true) {
            ! $storage instanceof Storage => "The storage picked for it isn’t on {$server->name} any more.",
            $storage->seenBy($server->id)?->state !== StorageState::Ready => "{$storage->name} isn’t available on {$server->name} right now.",
            StorageConflicts::on($storage) => "Another server uses {$storage->name} too.",
            default => null,
        };
    }

    /**
     * Points the volume at a place where its data starts empty. Data on or
     * for a storage gets a new name, because Docker can't change where a
     * volume with that name is. From one server's built-in disk to another's it
     * keeps the name it always had.
     */
    public static function point(Volume $volume, int $serverId, ?int $storageId): void
    {
        $plain = $volume->storage_id === null && $storageId === null && $volume->server_id !== $serverId;

        if ($plain) {
            // What an earlier attempt left under this name is written again, not deleted.
            VolumeCopy::query()->where('server_id', $serverId)->where('docker_name', $volume->dockerName())->delete();
        }

        self::set($volume, $serverId, $storageId, $plain ? $volume->docker_name : Volume::freshDockerName());
    }

    /** Points the volume at data it had before; that is no old copy any more. */
    public static function back(Volume $volume, int $serverId, ?int $storageId, string $name): void
    {
        VolumeCopy::query()->where('server_id', $serverId)->where('docker_name', $name)->delete();
        self::set($volume, $serverId, $storageId, $name === Volume::dockerNameOf($volume->public_id) ? null : $name);
    }

    /** Remembers data of $volume at another place than its current one. */
    public static function remember(Volume $volume, int $serverId, string $name, ?int $storageId, VolumeCopyReason $reason, ?int $bytes = null, ?int $moveId = null): VolumeCopy
    {
        $volume->loadMissing(['serviceInstance.service', 'serviceInstance.environment.project']);
        $instance = $volume->serviceInstance;
        $environment = $instance->environment;

        return VolumeCopy::query()->firstOrCreate(['server_id' => $serverId, 'docker_name' => $name], [
            'team_id' => $volume->team_id,
            'storage_id' => $storageId,
            'volume_id' => $volume->id,
            'volume_public_id' => $volume->public_id,
            'service_public_id' => $instance->service->public_id,
            'environment_public_id' => $environment->public_id,
            'label' => mb_substr("{$instance->service->name} in {$environment->project->name} / {$environment->name}", 0, 255),
            'size_bytes' => $bytes,
            'reason' => $reason,
            'storage_move_id' => $moveId,
        ]);
    }

    /** Data that was never complete there: deleted without asking. */
    public static function discard(Volume $volume, int $serverId, string $name, ?int $storageId): void
    {
        $copy = self::remember($volume, $serverId, $name, $storageId, VolumeCopyReason::Unfinished);

        if ($copy->status === VolumeCopyStatus::Kept) {
            $copy->transitionTo(VolumeCopyStatus::Requested);
        }
    }

    private static function set(Volume $volume, int $serverId, ?int $storageId, ?string $name): void
    {
        $volume->forceFill(['server_id' => $serverId, 'storage_id' => $storageId, 'docker_name' => $name])->save();
        $volume->unsetRelation('storage');
        $volume->unsetRelation('server');
    }
}
