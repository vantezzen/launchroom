<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Templates\ServerRoomData;
use App\Enums\ServerRole;
use App\Models\Team;
use App\Scheduling\SchedulableServer;
use App\Services\Deployments\Placer;

/**
 * Where a template would go (U27): of the team's online servers that run
 * production apps, the one with the most free memory, measured like the
 * scheduler measures it (Placer::servers, D72), and the biggest one.
 * Null when no server runs apps.
 */
final readonly class TemplateRoom
{
    public function __construct(private Placer $placer) {}

    public function for(Team $team): ?ServerRoomData
    {
        $servers = array_values(array_filter(
            $this->placer->servers($team->id),
            static fn (SchedulableServer $server): bool => $server->online
                && ! $server->draining
                && $server->allowProduction
                && $server->hasRole(ServerRole::Runtime),
        ));

        if ($servers === []) {
            return null;
        }

        $free = static fn (SchedulableServer $server): ?int => $server->availableMemoryMb
            ?? ($server->memoryMb === null ? null : $server->memoryMb - $server->reservedMemoryMb - $server->allocatedMemoryMb);

        usort($servers, static fn (SchedulableServer $a, SchedulableServer $b): int => ($free($b) ?? -1) <=> ($free($a) ?? -1));
        $best = $servers[0];
        $sizes = array_filter(array_map(static fn (SchedulableServer $server): ?int => $server->memoryMb, $servers), is_int(...));
        $freeMb = $free($best);

        return new ServerRoomData(
            server: $best->displayName(),
            freeMb: $freeMb === null ? null : max(0, $freeMb),
            largestMb: $sizes === [] ? null : max($sizes),
            replicaMemoryMb: config()->integer('launchroom.scheduling.replica_memory_mb'),
        );
    }
}
