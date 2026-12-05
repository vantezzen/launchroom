<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Deployments\MemoryUsageData;
use App\Data\Deployments\MemoryUserData;
use App\Data\Hibernation\HibernationRecommendationData;
use App\Enums\WorkloadRole;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\Deployments\Placer;
use App\Services\Hibernation\HibernationEligibility;
use App\Services\Hibernation\HibernationRecommendation;
use App\Support\Links;

/**
 * What uses the memory on a server where a new version didn't fit (D118,
 * the failure card): the services serving there, biggest first by their
 * highest use in the last hour, with a link to each and to its Hibernation
 * settings when hibernation is a good fit for it (D115). Scoped to the
 * server's team.
 */
final readonly class ServerMemoryUsers
{
    /** How many services the card lists. */
    private const int SHOWN = 3;

    public function __construct(
        private Placer $placer,
        private HibernationEligibility $eligibility,
        private HibernationRecommendation $recommendation,
    ) {}

    public function on(Server $server, int $needMb, int $freeMb): MemoryUsageData
    {
        $instanceIds = Placement::query()
            ->where('team_id', $server->team_id)
            ->where('server_id', $server->id)
            ->where('role', WorkloadRole::Serving->value)
            ->distinct()
            ->pluck('service_instance_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all();

        $used = $this->placer->measuredMemory(array_values($instanceIds), hours: 1);
        arsort($used);
        $top = array_slice($used, 0, self::SHOWN, true);

        $instances = ServiceInstance::query()
            ->where('team_id', $server->team_id)
            ->whereKey(array_keys($top))
            ->with(['service', 'environment.project', 'environment.lastAppliedRevision', 'activeDeployment.revision'])
            ->get()
            ->keyBy('id');

        $users = [];

        foreach ($top as $id => $mb) {
            $instance = $instances->get($id);

            if (! $instance instanceof ServiceInstance) {
                continue;
            }

            $users[] = new MemoryUserData(
                name: $instance->service->name,
                projectName: $instance->environment->project->name,
                environmentName: $instance->environment->name,
                memoryMb: $mb,
                href: Links::service($instance),
                hibernateHref: $this->recommendation->for($instance, $this->eligibility->forInstance($instance)) instanceof HibernationRecommendationData
                    ? Links::serviceSettings($instance, 'hibernation')
                    : null,
            );
        }

        return new MemoryUsageData(
            serverId: $server->public_id,
            serverName: $server->name,
            serverHref: Links::server($server),
            needMb: $needMb,
            freeMb: max(0, $freeMb),
            users: $users,
            more: max(0, count($instanceIds) - count($users)),
        );
    }
}
