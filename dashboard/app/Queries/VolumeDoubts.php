<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Instance\VolumeDoubtData;
use App\Data\Instance\VolumeDoubtPlaceData;
use App\Data\Servers\DeviceData;
use App\Enums\Storage\StorageType;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeDoubt;
use App\Queries\Backups\LiveVolumeSizes;
use App\Support\Canvas\ServiceGlyph;

/** The recovery checklist's question about data in two places (D170). */
final class VolumeDoubts
{
    /**
     * @return list<VolumeDoubtData>
     */
    public static function all(): array
    {
        $out = [];
        $doubts = VolumeDoubt::query()
            ->with(['server', 'storage', 'volume.server', 'volume.storage', 'volume.serviceInstance.service', 'volume.serviceInstance.activeDeployment', 'volume.serviceInstance.environment.project'])
            ->orderBy('id')
            ->get();

        foreach ($doubts->groupBy('volume_id') as $group) {
            $volume = $group->firstOrFail()->volume;
            $instance = $volume->serviceInstance;
            $places = [self::place(null, $volume->server, $volume->storage, LiveVolumeSizes::of([$volume])[$volume->public_id] ?? $volume->size_bytes, $volume->dockerName())];

            foreach ($group as $doubt) {
                $places[] = self::place($doubt->public_id, $doubt->server, $doubt->storage, $doubt->size_bytes, $doubt->docker_name);
            }

            $out[] = new VolumeDoubtData($volume->public_id, ServicesOnServer::label($instance), ServiceGlyph::forInstance($instance), $volume->mount_path, $places);
        }

        return $out;
    }

    private static function place(?string $id, ?Server $server, ?Storage $storage, ?int $bytes, string $folder): VolumeDoubtPlaceData
    {
        $on = $server->name ?? 'No server';
        $seen = $server instanceof Server && $storage instanceof Storage ? StorageServer::query()->where('server_id', $server->id)->where('storage_id', $storage->id)->first() : null;

        return new VolumeDoubtPlaceData($id, $storage->name ?? "{$on}’s built-in disk", $on, match (true) {
            ! $storage instanceof Storage => StorageType::Own,
            $storage->isNetwork() => StorageType::Network,
            default => StorageType::Disk,
        }, $server instanceof Server ? DeviceData::fromServer($server) : null, $bytes, $seen?->folder($folder)?->lastChangedAt);
    }
}
