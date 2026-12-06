<?php

declare(strict_types=1);

namespace App\Support\Ingress;

use App\Models\ServiceInstance;

/**
 * The ports a domain of a service may point at (D127, docs/05 §5): the main
 * port (Deploy setting, else what the build detected) first, then its
 * declared private ports (D137), the ports the running image EXPOSEs and
 * the latest plan found. A second port is
 * only ever one the service declares, never a free number.
 */
final class DomainPorts
{
    /**
     * @return list<int>
     */
    public static function for(ServiceInstance $instance): array
    {
        $instance->loadMissing('activeDeployment');
        $main = self::main($instance);
        $ports = [
            ...($main === null ? [] : [$main]),
            // Private ports it declares (D137).
            ...$instance->deploy->privatePorts,
            ...$instance->activeDeployment?->imageFacts()->exposedPorts ?? [],
            ...$instance->plan->summary->image->exposedPorts ?? [],
        ];

        return array_values(array_unique(array_filter($ports, static fn (int $port): bool => $port >= 1 && $port <= 65535)));
    }

    public static function main(ServiceInstance $instance): ?int
    {
        return $instance->deploy->port
            ?? $instance->activeDeployment?->plan->summary->port
            ?? $instance->plan->summary->port
            ?? null;
    }
}
