<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\LiveMoment\LiveMomentData;
use App\Data\Services\GitSource;
use App\Data\SitePreviews\SitePreviewData;
use App\Enums\DeploymentStatus;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\EnvironmentKind;
use App\Enums\Git\GitProviderKind;
use App\Models\Backups\BackupDestination;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\ServiceInstance;
use App\Models\SitePreview;
use App\Services\Templates\TemplateCatalog;
use App\Support\Canvas\ServiceGlyph;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * When "Site is live" shows (D166, docs/08 §3.1). A deployment is a live
 * moment when it is a service's first go-live, still live, less than an
 * hour ago, not dismissed, the service has a public address, and one of:
 * it is the project's first site (no service with an address was live in
 * the project when it first deployed), the service came from a template, or from an
 * import. Every other go-live gets the "is live" toast. Never in preview
 * environments: their cards show the preview.
 */
final readonly class LiveMoment
{
    /** How long after going live the canvas still shows it. */
    public const int WINDOW_MINUTES = 60;

    public function __construct(private TemplateCatalog $templates) {}

    public function for(Environment $environment): ?LiveMomentData
    {
        if ($environment->kind === EnvironmentKind::Preview) {
            return null;
        }

        $moments = [];

        foreach ($this->candidates($environment)->get() as $deployment) {
            $host = self::address($deployment->serviceInstance);
            $reason = $host === null ? null : $this->reason($deployment->serviceInstance);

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
            reachable: self::address($instance, reachable: true) !== null,
            firstStep: $service->from_template === null ? null : $this->templates->firstStep($service->from_template, $project->team),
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
            && $this->reason($first->serviceInstance) !== null;
    }

    /**
     * What closing the card in this environment closes: everything that went
     * live together, and the deployments that failed (FirstDeployment).
     * Mutations go through DismissLiveMoment; this only names the rows.
     *
     * @return EloquentBuilder<Deployment>
     */
    public function dismissable(Environment $environment): EloquentBuilder
    {
        return $this->open($environment)->where(static fn (Builder $query) => $query
            ->where('went_live_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->orWhere(static fn (Builder $failed) => $failed
                ->where('status', DeploymentStatus::Failed->value)
                ->where('finished_at', '>=', now()->subHours(FirstDeployment::FAILED_HOURS))));
    }

    /**
     * @return EloquentBuilder<Deployment>
     */
    private function open(Environment $environment): EloquentBuilder
    {
        return Deployment::query()
            ->where('environment_id', $environment->id)
            ->whereNull('live_moment_dismissed_at');
    }

    /**
     * The public address of an instance: the first custom domain whose DNS
     * reaches the servers, else the generated one, else (unless $reachable)
     * a custom domain still waiting for its record. Redirects never count.
     * Null: private, or nothing to visit yet.
     */
    public static function address(ServiceInstance $instance, bool $reachable = false): ?string
    {
        $domains = Domain::query()
            ->where('service_instance_id', $instance->id)
            ->whereIn('kind', [DomainKind::Custom->value, DomainKind::Generated->value])
            ->whereNull('redirect_to')
            ->whereNull('redirect')
            ->orderByRaw('case when kind = ? then 0 else 1 end', [DomainKind::Custom->value])
            ->orderBy('id')
            ->get();
        $visitable = $domains->first(static fn (Domain $domain): bool => $domain->kind === DomainKind::Generated
            || in_array($domain->verification?->status, [DnsCheckStatus::Ok, DnsCheckStatus::Proxied], true));

        return $visitable->hostname ?? ($reachable ? null : $domains->first()?->hostname);
    }

    /**
     * First go-lives of services in this environment, newest first.
     *
     * @return EloquentBuilder<Deployment>
     */
    private function candidates(Environment $environment): EloquentBuilder
    {
        return $this->open($environment)
            ->where('went_live_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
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
     * Why a service's first go-live is a moment: a template or an import
     * brought it, or its project had no live site when it first deployed
     * (so services that start together share the moment).
     *
     * @return 'project'|'template'|'import'|null
     */
    public function reason(ServiceInstance $instance): ?string
    {
        $service = $instance->service;

        if ($service->imported_from !== null) {
            return 'import';
        }

        if ($service->from_template !== null) {
            return 'template';
        }

        $hadSite = Deployment::query()
            ->wentLive()
            ->where('service_instance_id', '!=', $instance->id)
            ->where('went_live_at', '<=', Deployment::query()->selectRaw('min(queued_at)')->where('service_instance_id', $instance->id))
            ->whereHas('serviceInstance', static fn (Builder $instance) => $instance
                ->whereHas('environment', static fn (Builder $environment) => $environment->where('project_id', $service->project_id))
                ->whereExists(static fn (Builder $domain) => $domain
                    ->selectRaw('1')
                    ->from('domains')
                    ->whereColumn('domains.service_instance_id', 'service_instances.id')
                    ->whereIn('domains.kind', [DomainKind::Custom->value, DomainKind::Generated->value])
                    ->whereNull('domains.redirect_to')))
            ->exists();

        return $hadSite ? null : 'project';
    }
}
