<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\ImportServerData;
use App\Enums\DaemonFeature;
use App\Enums\ServerRole;
use App\Models\Server;
use App\Models\Team;
use App\Scheduling\SchedulableServer;
use App\Services\Deployments\Placer;

/**
 * The team's servers as the import fit check sees them (docs/25 §3.3 step
 * 7): online servers that run production apps, with free memory measured
 * like the scheduler measures it (as App\Queries\TemplateRoom does, D72),
 * free disk from the latest report and the platform. The planner itself
 * never reads the database.
 */
final readonly class ImportServers
{
    public function __construct(private Placer $placer) {}

    /**
     * @return list<ImportServerData>
     */
    public function for(Team $team): array
    {
        $schedulable = array_values(array_filter(
            $this->placer->servers($team->id),
            static fn (SchedulableServer $server): bool => $server->online
                && ! $server->draining
                && $server->allowProduction
                && $server->hasRole(ServerRole::Runtime),
        ));
        $servers = Server::query()->whereIn('id', array_map(static fn (SchedulableServer $server): int => $server->id, $schedulable))->get()->keyBy('id');
        $rows = [];

        foreach ($schedulable as $server) {
            $model = $servers->get($server->id);

            if (! $model instanceof Server) {
                continue;
            }

            $free = $server->availableMemoryMb ?? ($server->memoryMb === null ? null : $server->memoryMb - $server->reservedMemoryMb - $server->allocatedMemoryMb);
            $rows[] = new ImportServerData(
                id: $model->public_id,
                name: $server->displayName(),
                freeMemoryMb: $free === null ? null : max(0, $free),
                freeDiskMb: $model->host_status?->volumeDiskFreeMb(),
                platform: $server->platform,
                publicIp: $model->public_ipv4 ?? $model->public_ipv6,
                importRelay: $model->supportsDaemonFeature(DaemonFeature::ImportRelay),
                foreignVolumeCopy: $model->supportsDaemonFeature(DaemonFeature::ForeignVolumeCopy),
            );
        }

        return $rows;
    }
}
