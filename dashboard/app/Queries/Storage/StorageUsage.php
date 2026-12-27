<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Storage\StorageServiceData;
use App\Enums\Storage\VolumeAccess;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Volume;
use App\Queries\Backups\LiveVolumeSizes;
use App\Support\Canvas\ServiceGlyph;
use App\Support\Links;
use App\Support\Servers\DiskSize;
use Illuminate\Contracts\Database\Query\Builder;

/** The services of a team by where their data is (D170). Callers authorize the team. */
final readonly class StorageUsage
{
    /**
     * @return array<string, list<StorageServiceData>> "storage:<id>" and "server:<id>" (its built-in disk), biggest first
     */
    public function of(int $teamId): array
    {
        $volumes = Volume::query()
            ->where('team_id', $teamId)
            ->where(static fn (Builder $query) => $query->whereNotNull('server_id')->orWhere('access', VolumeAccess::SeveralServers->value))
            ->whereNull('removed_at')
            ->whereHas('serviceInstance', static fn (Builder $instance) => $instance->whereNull('removed_at'))
            ->with(['server', 'serviceInstance.service', 'serviceInstance.activeDeployment', 'serviceInstance.environment.project'])
            ->orderBy('id')
            ->get();
        $sizes = LiveVolumeSizes::of($volumes);
        $out = [];

        foreach ($volumes as $volume) {
            $server = $volume->taskServer();

            if (! $server instanceof Server) {
                continue;
            }

            $key = $volume->storage_id === null ? "server:{$server->id}" : "storage:{$volume->storage_id}";
            $instance = $volume->serviceInstance;
            $bytes = $sizes[$volume->public_id] ?? $volume->size_bytes;
            $known = $out[$key][$instance->id] ?? null;

            if ($known instanceof StorageServiceData) {
                $known->bytes = $bytes === null && $known->bytes === null ? null : ($known->bytes ?? 0) + ($bytes ?? 0);

                continue;
            }

            $out[$key][$instance->id] = new StorageServiceData(
                $instance->public_id,
                $instance->service->name,
                "{$instance->environment->project->name} / {$instance->environment->name}",
                ServiceGlyph::forInstance($instance),
                $bytes,
                Links::service($instance),
                $server->name,
            );
        }

        return array_map(static function (array $services): array {
            usort($services, static fn (StorageServiceData $a, StorageServiceData $b): int => ($b->bytes ?? -1) <=> ($a->bytes ?? -1));

            return $services;
        }, $out);
    }

    /** "The most space goes to postgres (Shop / production): 80 GB.", or nothing when nothing stands out. */
    public function sentence(Storage $storage): string
    {
        $top = $this->of($storage->team_id)["storage:{$storage->id}"][0] ?? null;

        return $top?->bytes === null || $top->bytes === 0 ? '' : "The most space goes to {$top->name} ({$top->detail}): ".DiskSize::text(intdiv($top->bytes, 1024 * 1024)).'.';
    }
}
