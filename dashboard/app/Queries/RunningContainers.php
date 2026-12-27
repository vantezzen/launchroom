<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\RunningContainerData;
use App\Enums\WorkloadPhase;
use App\Models\Placement;

/**
 * Which service each container belongs to (D169). For the helper script on
 * the main server only, whose user already controls every container there:
 * it reads every team's placements, so no web request may use it.
 */
final readonly class RunningContainers
{
    /**
     * @return list<RunningContainerData>
     */
    public function all(): array
    {
        $rows = Placement::query()
            ->whereIn('phase', [...WorkloadPhase::running(), WorkloadPhase::Draining])
            ->with(['server', 'serviceInstance.service', 'serviceInstance.environment.project'])
            ->orderBy('id')
            ->get();
        $out = [];

        foreach ($rows as $placement) {
            $instance = $placement->serviceInstance;
            $project = $instance->environment->project;
            $out[] = new RunningContainerData(
                container: self::containerName($placement->workload_id),
                project: $project->name,
                environment: $instance->environment->name,
                service: $instance->service->name,
                projectSlug: $project->slug,
                environmentSlug: $instance->environment->slug,
                serviceSlug: $instance->service->slug,
                serverName: $placement->server->name,
                here: $placement->server->is_control_plane,
                engine: $instance->databaseSource()?->engine,
            );
        }

        return $out;
    }

    /**
     * The containers $name means: a container name, a service, or a service
     * with its project (and environment) before it. Names and slugs count,
     * in any case.
     *
     * @return list<RunningContainerData>
     */
    public function matching(string $name): array
    {
        $want = mb_strtolower(trim($name));
        $is = static fn (string $part, string ...$names): bool => in_array($part, array_map(mb_strtolower(...), $names), true);
        $parts = array_map(trim(...), explode('/', $want));

        return array_values(array_filter($this->all(), static fn (RunningContainerData $c): bool => $want !== '' && (
            $is($want, $c->container, $c->service, $c->serviceSlug)
            || (count($parts) === 2 && $is($parts[1], $c->service, $c->serviceSlug) && $is($parts[0], $c->project, $c->projectSlug))
            || (count($parts) === 3 && $is($parts[2], $c->service, $c->serviceSlug) && $is($parts[1], $c->environment, $c->environmentSlug) && $is($parts[0], $c->project, $c->projectSlug))
        )));
    }

    /** names.WorkloadContainer in launchroomd. */
    public static function containerName(string $workloadId): string
    {
        return 'lr-'.strtolower($workloadId);
    }
}
