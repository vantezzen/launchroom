<?php

declare(strict_types=1);

namespace App\Services\Deployments;

use App\Data\Deployments\StaticRuntimeData;
use App\Data\Protocol\V1\StaticOutput;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Specs\ServiceSpec;
use App\Enums\DaemonFeature;
use App\Enums\ServiceKind;
use App\Models\Deployment;
use App\Models\Server;
use App\Support\Images\RegistryLayout;

/**
 * The one place that decides whether a deployment runs as a container or is
 * served by the edge from its build's files (D149, docs/04 §3.3). It is
 * served by the edge when
 *
 * - its service is an app (workers and crons run their parent's image),
 * - its build reported `summary.static` (only builds launchroom planned
 *   itself, with nothing that needs a process; "Run as a container" makes
 *   the build report `staticKept` instead),
 * - the service has no start command of its own (a process is wanted),
 * - its image is an app image in launchroom's registry,
 * - and the team has edges, every one of which announces `edgeStatic`.
 *
 * AdvanceDeployment asks once, when the rollout starts, and records the site
 * on the deployment; promotions and rollbacks carry the plan, so they are
 * decided again by the same rule.
 */
final class StaticRuntime
{
    public function decide(Deployment $deployment, ServiceSpec $spec): StaticRuntimeData
    {
        $output = self::output($deployment, $spec);

        if (! $output instanceof StaticOutput || $deployment->image === null) {
            return new StaticRuntimeData;
        }

        $edges = Server::query()->where('team_id', $deployment->team_id)->edges()->orderBy('name')->get(['id', 'name', 'daemon_features']);

        if ($edges->isEmpty()) {
            return new StaticRuntimeData;
        }

        $outdated = array_values($edges
            ->reject(static fn (Server $server): bool => $server->supportsDaemonFeature(DaemonFeature::EdgeStatic))
            ->map(static fn (Server $server): string => $server->name)
            ->all());

        return $outdated === []
            ? new StaticRuntimeData(StaticSiteSpec::idFor($deployment->image, $output->root))
            : new StaticRuntimeData(outdatedEdges: $outdated);
    }

    /**
     * The static output the edge could serve, before asking the edges: null
     * when the deployment needs its container whatever the edges can do.
     */
    public static function output(Deployment $deployment, ServiceSpec $spec): ?StaticOutput
    {
        $output = $deployment->plan?->summary?->static;

        if (! $output instanceof StaticOutput
            || $spec->kind !== ServiceKind::App
            || $spec->deploy->startCommand !== null
            || $deployment->image === null
            || ! str_starts_with($deployment->image, RegistryLayout::appsPrefix())) {
            return null;
        }

        return $output;
    }
}
