<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\RouteAssets;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The static sites a team's edges keep on disk (D149, NodeState.staticSites):
 * the sites of every static deployment of the team (all projects and
 * environments, previews too) that is live, staged (`ready`) or rolling
 * out, plus the last {@see self::RETAINED} superseded ones per service that
 * went live and whose image is still in the registry, so a rollback serves
 * files the edges already have. Two queries per render, whatever the team's size.
 */
final class StaticSites
{
    /** Superseded static deployments per service whose files stay on the edges. */
    public const int RETAINED = 3;

    /** NodeState.staticSites holds at most this many. */
    public const int MAX_SITES = 1024;

    /**
     * The static deployments whose sites the edges keep, with what routes
     * and the immutable deployment URLs need eager-loaded.
     *
     * @return list<Deployment>
     */
    public function deployments(int $teamId): array
    {
        $with = ['serviceInstance.service', 'serviceInstance.environment.lastAppliedRevision', 'environment.project'];
        $current = ServiceInstance::query()->current()->where('team_id', $teamId)->select('id');

        $kept = Deployment::query()
            ->where('team_id', $teamId)
            ->whereNotNull('static_site')
            ->whereIn('status', DeploymentStatus::values([DeploymentStatus::Active, DeploymentStatus::Ready, DeploymentStatus::RollingOut, DeploymentStatus::HealthChecking, DeploymentStatus::Routing]))
            ->whereIn('service_instance_id', $current)
            ->with($with)
            ->orderBy('id')
            ->get();

        $ranked = Deployment::query()
            ->select('id')
            ->selectRaw('row_number() over (partition by service_instance_id order by went_live_at desc, id desc) as retained_rank')
            ->where('team_id', $teamId)
            ->whereNotNull('static_site')
            ->where('status', DeploymentStatus::Superseded->value)
            ->wentLive()
            ->whereNull('image_pruned_at')
            ->whereIn('service_instance_id', $current);

        $retained = Deployment::query()
            ->whereIn('id', DB::query()->fromSub($ranked, 'ranked')->where('retained_rank', '<=', self::RETAINED)->select('id'))
            ->with($with)
            ->orderBy('id')
            ->get();

        return [...$kept->all(), ...$retained->all()];
    }

    /**
     * The sites a served static deployment falls back to for hashed assets
     * (RouteStatic.fallback): the kept sites of its service's other
     * deployments that went live, newest first. Grouped once per render.
     *
     * @param  list<Deployment>  $deployments
     * @return array<int, list<string>> service instance id => sites, newest first
     */
    public function fallbacks(array $deployments): array
    {
        $live = array_values(array_filter($deployments, static fn (Deployment $deployment): bool => $deployment->went_live_at !== null && $deployment->static_site !== null));
        usort($live, static fn (Deployment $a, Deployment $b): int => [$b->went_live_at?->getTimestamp(), $b->id] <=> [$a->went_live_at?->getTimestamp(), $a->id]);
        $sites = [];

        foreach ($live as $deployment) {
            $sites[$deployment->service_instance_id][] = (string) $deployment->static_site;
        }

        return $sites;
    }

    /**
     * The NodeState entries of $deployments, one per site (a promotion or a
     * rollback of the same image shares it), ordered by id, and of $assets
     * (EdgeAssets). At most MAX_SITES: beyond it the oldest asset versions
     * are left out, whose files the app or nobody serves then.
     *
     * @param  list<Deployment>  $deployments
     * @param  array<int, list<Deployment>>  $assets  by service instance, newest first
     * @return list<StaticSiteSpec>
     */
    public function specs(array $deployments, array $assets = []): array
    {
        $sites = [];
        $wanted = array_map(static fn (Deployment $deployment): array => [$deployment, $deployment->static_site, $deployment->plan?->summary?->static], $deployments);

        for ($age = 0; $age < RouteAssets::MAX_VERSIONS; $age++) {
            foreach ($assets as $versions) {
                if (isset($versions[$age])) {
                    $wanted[] = [$versions[$age], $versions[$age]->asset_site, $versions[$age]->plan?->summary?->assets];
                }
            }
        }

        foreach ($wanted as [$deployment, $site, $output]) {
            if (count($sites) === self::MAX_SITES) {
                break;
            }

            if ($site === null || isset($sites[$site]) || $output === null || $deployment->image === null) {
                continue;
            }

            // launchroomd refuses a site whose id isn't its image and root.
            if (! hash_equals(StaticSiteSpec::idFor($deployment->image, $output->root), $site)) {
                Log::warning('Static site left out: its id is not the one of its image and root', ['deployment' => $deployment->public_id]);

                continue;
            }

            $sites[$site] = new StaticSiteSpec($site, $deployment->image, $output->root, $deployment->serviceInstance->service->public_id);
        }

        ksort($sites);

        return array_values($sites);
    }
}
