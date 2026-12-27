<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\LiveMoment\LiveMomentData;
use App\Data\Services\GitSource;
use App\Data\SitePreviews\SitePreviewData;
use App\Enums\DeploymentStatus;
use App\Enums\DomainKind;
use App\Enums\EnvironmentKind;
use App\Enums\Git\GitProviderKind;
use App\Models\Backups\BackupDestination;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\ServiceInstance;
use App\Models\SitePreview;
use App\Support\Canvas\ServiceGlyph;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * When "Site is live" shows (D166, docs/08 §3.1). A deployment is a live
 * moment when it is a service's first go-live, still live, less than an
 * hour ago, not dismissed, the service has a public address, and one of:
 * it is the project's first site (no service with an address went live in
 * the project before it), the service came from a template, or from an
 * import. Every other go-live gets the "is live" toast. Never in preview
 * environments: their cards show the preview.
 */
final readonly class LiveMoment
{
    /** How long after going live the canvas still shows it. */
    public const int WINDOW_MINUTES = 60;

    public function for(Environment $environment): ?LiveMomentData
    {
        if ($environment->kind === EnvironmentKind::Preview) {
            return null;
        }

        $moments = [];

        foreach ($this->candidates($environment)->get() as $deployment) {
            $host = self::address($deployment->serviceInstance);
            $reason = $host === null ? null : $this->reason($deployment);

            if ($host !== null && $reason !== null) {
                $moments[] = [$deployment, $host, $reason];
            }
        }

        if ($moments === []) {
            return null;
        }

        [$deployment, $host, $reason] = $moments[0];
        $instance = $deployment->serviceInstance;
        $service = $instance->service;
        $project = $environment->project;
        $source = $service->source;
        $started = $deployment->started_at ?? $deployment->queued_at;
        $wentLive = $deployment->went_live_at ?? $deployment->finished_at ?? now();

        return new LiveMomentData(
            deploymentId: $deployment->public_id,
            projectId: $project->public_id,
            projectName: $project->name,
            environmentId: $environment->public_id,
            serviceId: $service->public_id,
            serviceName: $service->name,
            logo: ServiceGlyph::logo($service),
            reason: $reason,
            host: $host,
            wentLiveAt: $wentLive,
            tookSeconds: max(0, (int) $started->diffInSeconds($wentLive)),
            preview: $deployment->sitePreview instanceof SitePreview
                ? SitePreviewData::fromModel($deployment->sitePreview, $project->public_id, $environment->public_id, $deployment->public_id)
                : null,
            previewsOn: InstanceSettings::current()->site_previews,
            alsoLive: array_map(
                static fn (array $moment): string => $moment[0]->serviceInstance->service->name,
                array_slice($moments, 1),
            ),
            hasCustomDomain: Domain::query()
                ->where('service_instance_id', $instance->id)
                ->where('kind', DomainKind::Custom->value)
                ->exists(),
            suggestGit: $source instanceof GitSource && $source->provider === GitProviderKind::Git,
            hasBackupStorage: BackupDestination::query()->where('team_id', $project->team_id)->exists(),
        );
    }

    /**
     * Whether this deployment, which just went live, shows "Site is live"
     * (the deploy toasts stay quiet for it on its canvas).
     */
    public function isMoment(Deployment $deployment): bool
    {
        $deployment->loadMissing(['environment', 'serviceInstance.service']);

        if ($deployment->environment->kind === EnvironmentKind::Preview) {
            return false;
        }

        $first = $this->candidates($deployment->environment)->whereKey($deployment->id)->first();

        return $first instanceof Deployment
            && self::address($first->serviceInstance) !== null
            && $this->reason($first) !== null;
    }

    /**
     * Closes "Site is live" for everything that went live together in
     * this environment. Mutations go through DismissLiveMoment; this only
     * names the rows.
     *
     * @return EloquentBuilder<Deployment>
     */
    public function dismissable(Environment $environment): EloquentBuilder
    {
        return Deployment::query()
            ->where('environment_id', $environment->id)
            ->where('went_live_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->whereNull('live_moment_dismissed_at');
    }

    /**
     * The public address of an instance: the first custom domain, else the
     * generated one; redirects never count. Null: private.
     */
    public static function address(ServiceInstance $instance): ?string
    {
        $host = Domain::query()
            ->where('service_instance_id', $instance->id)
            ->whereIn('kind', [DomainKind::Custom->value, DomainKind::Generated->value])
            ->whereNull('redirect_to')
            ->orderByRaw('case when kind = ? then 0 else 1 end', [DomainKind::Custom->value])
            ->orderBy('id')
            ->value('hostname');

        return is_string($host) ? $host : null;
    }

    /**
     * First go-lives of services in this environment, newest first.
     *
     * @return EloquentBuilder<Deployment>
     */
    private function candidates(Environment $environment): EloquentBuilder
    {
        return $this->dismissable($environment)
            ->where('status', DeploymentStatus::Active->value)
            ->whereHas('serviceInstance', static fn (Builder $instance) => $instance->whereNull('removed_at'))
            ->whereNotExists(static fn (Builder $earlier) => $earlier
                ->selectRaw('1')
                ->from('deployments as earlier')
                ->whereColumn('earlier.service_instance_id', 'deployments.service_instance_id')
                ->whereColumn('earlier.id', '<', 'deployments.id')
                ->whereNotNull('earlier.went_live_at'))
            ->with(['serviceInstance.service', 'sitePreview'])
            ->orderByDesc('went_live_at')
            ->orderByDesc('id');
    }

    /**
     * @return 'project'|'template'|'import'|null
     */
    private function reason(Deployment $deployment): ?string
    {
        $service = $deployment->serviceInstance->service;

        if ($service->imported_from !== null) {
            return 'import';
        }

        if ($service->from_template !== null) {
            return 'template';
        }

        $earlier = Deployment::query()
            ->wentLive()
            // Earlier: went live before it, or in the same second with a lower id.
            ->where(static fn (Builder $earlier) => $earlier
                ->where('went_live_at', '<', $deployment->went_live_at)
                ->orWhere(static fn (Builder $same) => $same
                    ->where('went_live_at', $deployment->went_live_at)
                    ->where('deployments.id', '<', $deployment->id)))
            ->whereHas('serviceInstance', static fn (Builder $instance) => $instance
                ->whereHas('environment', static fn (Builder $environment) => $environment->where('project_id', $service->project_id))
                ->whereExists(static fn (Builder $domain) => $domain
                    ->selectRaw('1')
                    ->from('domains')
                    ->whereColumn('domains.service_instance_id', 'service_instances.id')
                    ->whereIn('domains.kind', [DomainKind::Custom->value, DomainKind::Generated->value])
                    ->whereNull('domains.redirect_to')))
            ->exists();

        return $earlier ? null : 'project';
    }
}
