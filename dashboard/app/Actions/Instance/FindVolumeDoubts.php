<?php

declare(strict_types=1);

namespace App\Actions\Instance;

use App\Enums\HoldKind;
use App\Models\Backups\RestoreRun;
use App\Models\Moves\ServerMoveItem;
use App\Models\Server;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeCopy;
use App\Models\Storage\VolumeDoubt;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Services\Holds\Holds;
use App\Services\Holds\VolumeDoubtHolds;
use App\Services\Instance\RecoveryMode;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * After a restore of the dashboard, compares what a server reports with the
 * records (D170, docs/14 §19): data of a known volume under a name nobody
 * here knows may be newer than what the records call current. Runs inside
 * the report, so the first state the server gets already leaves the service
 * out.
 */
final readonly class FindVolumeDoubts
{
    private const int MIB = 1024 * 1024;

    public function handle(Server $server): void
    {
        if (! RecoveryMode::active()) {
            return;
        }

        $found = $this->found($server);

        if ($found === []) {
            return;
        }

        $volumes = Volume::query()
            ->where('team_id', $server->team_id)
            ->whereIn('public_id', array_values(array_unique(array_column($found, 'volume'))))
            ->whereNull('removed_at')
            ->get()
            ->keyBy('public_id');
        $names = array_keys($found);
        $known = [
            ...VolumeCopy::query()->where('server_id', $server->id)->whereIn('docker_name', $names)->pluck('docker_name')->all(),
            ...VolumeRetirement::query()->where('server_id', $server->id)->whereIn('docker_name', $names)->pluck('docker_name')->all(),
        ];

        foreach ($found as $name => $data) {
            $volume = $volumes->get($data['volume']);

            if (! $volume instanceof Volume || in_array($name, $known, true) || $this->expected($volume, $server, $name)) {
                continue;
            }

            $doubt = VolumeDoubt::query()->firstOrNew(['volume_id' => $volume->id, 'server_id' => $server->id, 'docker_name' => $name], ['team_id' => $volume->team_id]);
            $new = ! $doubt->exists;
            $doubt->forceFill(['storage_id' => $data['storage'], 'size_bytes' => $data['bytes'] ?? $doubt->size_bytes])->save();

            if ($new) {
                Holds::changed(HoldKind::VolumeDoubt, VolumeDoubtHolds::heldBy($volume->id, $volume->service_instance_id));
            }
        }
    }

    private function expected(Volume $volume, Server $server, string $name): bool
    {
        if ($volume->server_id === $server->id && $volume->dockerName() === $name) {
            return true;
        }

        // The usual name on another server is a bucket's copy, or what a
        // move before D170 left behind. Those were never recorded.
        if ($volume->server_id !== $server->id && $name === $volume->derivedDockerName()) {
            return true;
        }

        // What a move or a restore is busy with, or ended with.
        return StorageMoveVolume::query()->where('volume_id', $volume->id)->where(static fn (Builder $query) => $query->where('from_name', $name)->orWhere('to_name', $name))->exists()
            || RestoreRun::query()->where('from_name', $name)->exists()
            || ServerMoveItem::query()->where('service_instance_id', $volume->service_instance_id)->whereJsonContains('places', [['fromName' => $name]])->exists();
    }

    /**
     * @return array<string, array{volume: string, storage: int|null, bytes: int|null}> by name
     */
    private function found(Server $server): array
    {
        $found = [];

        foreach ($server->host_status->health->disk->volumes ?? [] as $usage) {
            if (! $usage->retired) {
                $found[$usage->name ?? Volume::dockerNameOf($usage->id)] = ['volume' => $usage->id, 'storage' => null, 'bytes' => $usage->sizeMb * self::MIB];
            }
        }

        foreach (StorageServer::query()->where('server_id', $server->id)->get() as $row) {
            foreach ($row->folders ?? [] as $folder) {
                if ($folder->volume !== null) {
                    $found[$folder->name] = ['volume' => $folder->volume, 'storage' => $row->storage_id, 'bytes' => $folder->sizeMb === null ? null : $folder->sizeMb * self::MIB];
                }
            }
        }

        return $found;
    }
}
