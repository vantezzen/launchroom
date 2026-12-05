<?php

declare(strict_types=1);

namespace App\Support\Ingress;

use App\Data\Domains\RoutingServiceData;
use App\Models\ServiceInstance;

/**
 * The services a domain's path rules may send requests to (D127): the
 * other web services of the same environment. Never another environment's,
 * never the domain's own service.
 */
final class PathTargets
{
    /**
     * @return list<RoutingServiceData>
     */
    public static function for(ServiceInstance $instance): array
    {
        return array_values(ServiceInstance::query()
            ->current()
            ->where('environment_id', $instance->environment_id)
            ->whereKeyNot($instance->id)
            ->with('service')
            ->get()
            ->filter(static fn (ServiceInstance $other): bool => $other->service->kind->isWeb())
            ->sortBy(static fn (ServiceInstance $other): string => $other->service->name)
            ->map(static fn (ServiceInstance $other): RoutingServiceData => new RoutingServiceData($other->service->public_id, $other->service->name))
            ->all());
    }
}
