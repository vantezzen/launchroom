<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\AssetOutput;
use App\Data\Protocol\V1\RouteAssets;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Protocol\V1\StaticSiteStatus;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\ServiceKind;
use App\Enums\StaticSites\StaticSiteState;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Support\Images\RegistryLayout;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The hashed assets of apps that run in containers, served by the edge
 * (D171, docs/05 §4.5). Every edge keeps the files of a service's running
 * and starting deployments, the one before, and those replaced within
 * {@see self::KEEP_DAYS} days, at most RouteAssets::MAX_VERSIONS: a page
 * opened before a deployment still finds its files. The files come from the
 * deployments' images, so a pruned image isn't kept.
 */
final class EdgeAssets
{
    public const int KEEP_DAYS = 7;

    /** A new version doesn't wait longer for its files: the app serves them too. */
    public const int WAIT_SECONDS = 60;

    /** The asset folder's id of a deployment about to roll out, null when only the app can serve it. */
    public static function siteOf(Deployment $deployment, ServiceKind $kind): ?string
    {
        $output = $deployment->plan?->summary?->assets;

        return $output instanceof AssetOutput && $kind === ServiceKind::App && $deployment->image !== null && str_starts_with($deployment->image, RegistryLayout::appsPrefix())
            ? StaticSiteSpec::idFor($deployment->image, $output->root)
            : null;
    }

    /**
     * The deployments whose files the edges keep, by service instance,
     * newest first. One query per render, whatever the team's size.
     *
     * @return array<int, list<Deployment>>
     */
    public function deployments(int $teamId): array
    {
        $kept = [];

        /** @var Collection<int, Collection<int, Deployment>> $instances */
        $instances = Deployment::query()
            ->where('team_id', $teamId)
            ->whereNotNull('asset_site')
            ->whereNull('image_pruned_at')
            ->whereIn('service_instance_id', ServiceInstance::query()->current()->where('team_id', $teamId)->whereNull('stopped_at')->select('id'))
            ->where(static fn (Builder $query) => $query
                ->whereIn('status', DeploymentStatus::values([DeploymentStatus::Active, DeploymentStatus::Ready, DeploymentStatus::RollingOut, DeploymentStatus::HealthChecking, DeploymentStatus::Routing]))
                ->orWhere(static fn (Builder $superseded) => $superseded->where('status', DeploymentStatus::Superseded->value)->whereNotNull('went_live_at')))
            ->with('serviceInstance.service')
            ->orderByRaw('went_live_at desc nulls first')
            ->orderByDesc('id')
            ->get(['id', 'public_id', 'team_id', 'service_instance_id', 'status', 'image', 'asset_site', 'plan', 'went_live_at'])
            ->groupBy('service_instance_id');

        foreach ($instances as $instance => $deployments) {
            $sites = [];
            $replacedAt = null;
            $previous = false;

            foreach ($deployments as $deployment) {
                $superseded = $deployment->status === DeploymentStatus::Superseded;

                if ($superseded && $previous && $replacedAt?->lt(now()->subDays(self::KEEP_DAYS))) {
                    break;
                }

                $previous = $previous || $superseded;
                $replacedAt = $deployment->went_live_at;
                $sites[(string) $deployment->asset_site] ??= $deployment;

                if (count($sites) === RouteAssets::MAX_VERSIONS) {
                    break;
                }
            }

            $kept[$instance] = array_values($sites);
        }

        return $kept;
    }

    /**
     * RouteSpec.assets of a service from its kept deployments: the running
     * or starting version decides the path and headers, and versions built
     * for another path are left out.
     *
     * @param  list<Deployment>  $deployments
     * @param  array<string, true>  $sites  the sites in staticSites
     * @param  int|null  $active  the instance's active deployment
     */
    public function route(array $deployments, array $sites, ?int $active): ?RouteAssets
    {
        // A staged version isn't routed yet.
        $deployments = array_values(array_filter($deployments, static fn (Deployment $deployment): bool => $deployment->status !== DeploymentStatus::Ready && isset($sites[(string) $deployment->asset_site])));
        $newest = $deployments[0] ?? null;
        $output = $newest?->plan?->summary?->assets;

        // Replaced by a version that serves its files itself.
        if (! $output instanceof AssetOutput || ($newest->id !== $active && in_array($newest->status, [DeploymentStatus::Active, DeploymentStatus::Superseded], true))) {
            return null;
        }

        $versions = [];

        foreach ($deployments as $deployment) {
            $assets = $deployment->plan?->summary?->assets;

            if ($assets?->path === $output->path) {
                $versions[] = RouteAssets::version((string) $deployment->asset_site, $assets->version);
            }
        }

        return new RouteAssets($output->path, $versions, $output->headers ?? []);
    }

    /**
     * Whether every online edge has the deployment's files, so its pages can
     * be served next to the previous version's: a request for a new file
     * could otherwise reach an old replica. Failed copies and slow ones
     * (WAIT_SECONDS) don't hold a deployment up.
     */
    public function ready(Deployment $deployment): bool
    {
        $site = $deployment->asset_site;

        if ($site === null || $deployment->hold_traffic) {
            return true;
        }

        $waiting = Server::query()->where('team_id', $deployment->team_id)->edges()->online()->get(['id', 'daemon_features', 'static_sites'])
            ->contains(static function (Server $server) use ($site): bool {
                $status = $server->static_sites?->site($site);

                return $server->supportsDaemonFeature(DaemonFeature::EdgeAssets)
                    && (! $status instanceof StaticSiteStatus || $status->state === StaticSiteState::Pending);
            });

        if (! $waiting) {
            return true;
        }

        $started = DeploymentStep::query()->where('deployment_id', $deployment->id)->where('name', DeploymentStepName::Health->value)->first(['id', 'started_at'])?->started_at;

        return $started !== null && $started->lt(now()->subSeconds(self::WAIT_SECONDS));
    }
}
