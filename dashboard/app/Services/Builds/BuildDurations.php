<?php

declare(strict_types=1);

namespace App\Services\Builds;

use App\Models\Deployment;
use App\Models\ServiceInstance;

/**
 * How long the next build of a service will probably take: the median of its
 * last successful builds, in all its environments. Stored with the build
 * task (`expected_seconds`), so LeaseTasks can order waiting builds by it
 * without reading any history.
 *
 * `deployments.plan` holds a duration only for builds that succeeded. An
 * image that runs again (restart, rollback, reuse) carries its build's plan
 * along, so each build task counts once.
 */
final class BuildDurations
{
    /**
     * What a build without history is expected to take. Such a build has no
     * cache yet, so it is slower than the service's later ones: the first
     * deployment of a small website took 4 min 18 s on one core (D187),
     * pushes after it 35 to 40 s.
     */
    public const int DEFAULT_SECONDS = 300;

    /** Deployments looked at, newest first: some have no build of their own. */
    private const int DEPLOYMENTS = 20;

    private const int BUILDS = 5;

    /**
     * @return int|null null: the service has no recent successful build
     */
    public function expectedSeconds(int $serviceId): ?int
    {
        $deployments = Deployment::query()
            ->whereIn('service_instance_id', ServiceInstance::query()->select('id')->where('service_id', $serviceId))
            ->whereNotNull('plan')
            ->latest('id')
            ->limit(self::DEPLOYMENTS)
            ->get(['id', 'plan']);

        $builds = [];

        foreach ($deployments as $deployment) {
            $plan = $deployment->plan;

            if ($plan?->task !== null && $plan->durationMs !== null) {
                $builds[$plan->task] ??= $plan->durationMs;
            }
        }

        if ($builds === []) {
            return null;
        }

        $builds = array_slice(array_values($builds), 0, self::BUILDS);
        sort($builds);
        // Of an even number the shorter middle one: the first build of a service is the slow one.
        $median = $builds[intdiv(count($builds) - 1, 2)];

        return min(max(1, (int) ceil($median / 1000)), config()->integer('launchroom.builds.timeout_seconds'));
    }
}
