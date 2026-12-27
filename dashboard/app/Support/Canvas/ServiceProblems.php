<?php

declare(strict_types=1);

namespace App\Support\Canvas;

use App\Data\Canvas\NodeStatusData;
use App\Data\Canvas\ServiceProblemData;
use App\Enums\NodeStatusReason;

/**
 * Turns a failed or warning node status into a sentence and the place that
 * explains it (project cards, "Needs attention", docs/08 §13). Healthy, deploying
 * and idle services are not problems.
 */
final class ServiceProblems
{
    public static function for(string $projectId, string $environmentId, string $serviceId, string $serviceName, NodeStatusData $status): ?ServiceProblemData
    {
        if (! $status->state->isProblem()) {
            return null;
        }

        return new ServiceProblemData(
            serviceId: $serviceId,
            serviceName: $serviceName,
            status: $status,
            sentence: self::sentence($serviceName, $status),
            href: self::href($projectId, $environmentId, $serviceId, $status),
            link: self::link($status),
        );
    }

    /**
     * Most urgent first (stable within a state).
     *
     * @param  list<ServiceProblemData>  $problems
     * @return list<ServiceProblemData>
     */
    public static function sorted(array $problems): array
    {
        usort($problems, static fn (ServiceProblemData $a, ServiceProblemData $b): int => $b->status->state->rank() <=> $a->status->state->rank());

        return $problems;
    }

    public static function sentence(string $service, NodeStatusData $status): string
    {
        return match ($status->reason) {
            NodeStatusReason::Paused => "{$service} is paused: {$status->detail}",
            NodeStatusReason::DeployFailed => "{$service} failed to deploy",
            NodeStatusReason::LastDeployFailed => "The last deploy of {$service} failed",
            NodeStatusReason::Crashed => "{$service} crashed",
            NodeStatusReason::Unhealthy => "{$service} is unhealthy",
            NodeStatusReason::NotRunning => "{$service} is not running",
            NodeStatusReason::ServerDown => "{$service} is down because its server is offline",
            NodeStatusReason::ServerUnreachable => "{$service}'s server isn't reporting",
            NodeStatusReason::WaitingForStorage => "{$service} is waiting for its storage: {$status->cause}",
            NodeStatusReason::Degraded => "{$service} runs with fewer replicas than it should",
            NodeStatusReason::Live, NodeStatusReason::Running => "{$service} runs, but {$status->cause}",
            default => "{$service}: {$status->label}",
        };
    }

    /**
     * "See why" (D118): a failed deployment explains itself on its page;
     * every other problem in the service panel, where the ServiceWhy card
     * says it in a sentence with its fix and the logs after it.
     */
    private static function href(string $projectId, string $environmentId, string $serviceId, NodeStatusData $status): string
    {
        if ($status->reason->isFailedDeploy() && $status->deploymentId !== null) {
            return route('deployments.show', [$projectId, $environmentId, $status->deploymentId], absolute: false);
        }

        if ($status->storageId !== null) {
            return route('storage.show', $status->storageId, absolute: false);
        }

        return route('projects.services.show', [$projectId, $environmentId, $serviceId, 'deployments'], absolute: false);
    }

    private static function link(NodeStatusData $status): string
    {
        return match (true) {
            $status->storageId !== null => 'Open storage',
            $status->reason === NodeStatusReason::Paused => 'Open',
            default => 'See why',
        };
    }
}
