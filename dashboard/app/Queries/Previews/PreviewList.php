<?php

declare(strict_types=1);

namespace App\Queries\Previews;

use App\Data\Previews\PreviewData;
use App\Data\Previews\PreviewDatabaseData;
use App\Data\Previews\PreviewHibernationData;
use App\Data\Previews\PreviewLinkData;
use App\Data\Previews\PreviewRuleData;
use App\Data\Previews\PreviewUrlData;
use App\Data\Previews\ShareLinkData;
use App\Data\SitePreviews\SitePreviewData;
use App\Enums\DeploymentStatus;
use App\Enums\Hibernation\HibernationOutcome;
use App\Enums\PreviewStrategy;
use App\Models\Deployment;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Previews\Preview;
use App\Models\Previews\PreviewSettings;
use App\Models\Previews\PreviewShareLink;
use App\Models\Project;
use App\Models\ServiceInstance;
use App\Models\SitePreview;
use App\Services\Previews\PreviewAccess;
use App\Services\Previews\PreviewGate;
use App\Support\Variables\SystemVariables;

/**
 * The previews list of a project (docs/08): open previews first, then the
 * most recent closed ones. A fixed number of queries.
 */
final readonly class PreviewList
{
    public function __construct(
        private PreviewAccess $access,
        private PreviewGate $gate,
    ) {}

    /** The project's preview rule, for the sentence under the page title. */
    public function rule(Project $project): PreviewRuleData
    {
        $settings = PreviewSettings::forProject($project);

        return new PreviewRuleData(
            baseEnvironment: $this->gate->baseEnvironment($project, $settings)?->name,
            branches: $settings->targetBranchPatterns(),
            requiredLabel: $settings->required_label !== null && $settings->required_label !== '' ? $settings->required_label : null,
            expiryDays: $settings->expiry_days,
        );
    }

    /**
     * @return list<PreviewData>
     */
    public function for(Project $project, bool $withShareUrls): array
    {
        $settings = PreviewSettings::forProject($project);
        $previews = Preview::query()
            ->where('project_id', $project->id)
            ->with(['environment.lastAppliedRevision', 'environment.baseEnvironment', 'approver', 'shareLinks.creator', 'installation.app', 'gitConnection'])
            ->orderByRaw("case when status in ('closed', 'expired') then 1 else 0 end")
            ->orderByDesc('pr_number')
            ->limit(100)
            ->get();

        $environmentIds = $previews->pluck('environment_id')->filter()->values()->all();
        $deployments = Deployment::query()
            ->whereIn('environment_id', $environmentIds)
            ->currentPerInstance()
            ->orderByDesc('id')
            ->get(['id', 'public_id', 'environment_id', 'service_instance_id', 'status'])
            ->groupBy('environment_id');
        $instances = ServiceInstance::query()
            ->whereIn('environment_id', $environmentIds)
            ->with(['service', 'previewCloneSource.environment', 'previewCloneSource.service'])
            ->get()
            ->groupBy('environment_id');

        $sitePreviews = SitePreview::query()
            ->whereIn('deployment_id', $deployments->flatten()->pluck('id')->all())
            ->get()
            ->keyBy('deployment_id');

        $groups = HibernationGroup::query()
            ->whereIn('environment_id', $environmentIds)
            ->whereNull('service_instance_id')
            ->get()
            ->keyBy('environment_id');
        $list = [];

        foreach ($previews as $preview) {
            $environment = $preview->environment;
            $spec = $environment?->lastAppliedRevision?->spec;
            $urls = [];

            foreach ($spec->services ?? [] as $service) {
                $domain = $service->enabled && $service->kind->isWeb() ? SystemVariables::primaryDomain($service) : null;

                if ($domain !== null) {
                    $urls[] = new PreviewUrlData($service->name, 'https://'.$domain);
                }
            }

            $databases = [];

            foreach ($environment === null ? [] : ($instances[$environment->id] ?? []) as $instance) {
                /** @var ServiceInstance $instance */
                if (! $instance->service->kind->isStateful() || $instance->preview_strategy === null) {
                    continue;
                }

                $state = $preview->data->databases[$instance->service->public_id] ?? null;
                $source = match ($instance->preview_strategy) {
                    PreviewStrategy::Clone => $instance->previewCloneSource === null ? null : $instance->previewCloneSource->environment->name.' / '.$instance->previewCloneSource->service->name,
                    PreviewStrategy::Share => $environment?->baseEnvironment?->name,
                    PreviewStrategy::NewEmpty => null,
                };
                $databases[] = new PreviewDatabaseData(
                    $instance->service->name,
                    $instance->preview_strategy,
                    $state?->state,
                    $state?->message,
                    $source,
                    $state?->downgradedFrom,
                    $state?->downgradeReason,
                );
            }

            $current = $environment === null ? collect() : ($deployments[$environment->id] ?? collect());
            $statuses = $current->pluck('status');
            $failedDeployment = null;

            foreach ($current as $deployment) {
                if ($deployment instanceof Deployment && $deployment->status === DeploymentStatus::Failed) {
                    $failedDeployment = $deployment->public_id;

                    break;
                }
            }

            $group = $environment === null ? null : $groups->get($environment->id);
            $sitePreview = null;

            foreach ($current as $deployment) {
                if (! $deployment instanceof Deployment) {
                    continue;
                }

                $row = $sitePreviews->get($deployment->id);

                if ($row instanceof SitePreview && $environment !== null && ($sitePreview === null || 'https://'.$row->host === ($urls[0]->url ?? null))) {
                    $sitePreview = SitePreviewData::fromModel($row, $project->public_id, $environment->public_id, $deployment->public_id);
                }
            }

            $list[] = new PreviewData(
                id: $preview->public_id,
                number: $preview->pr_number,
                title: $preview->title,
                author: $preview->author_login,
                repository: $preview->repository_name,
                pullRequestUrl: $preview->pullRequestUrl(),
                headRef: $preview->head_ref,
                baseRef: $preview->base_ref,
                headSha: substr($preview->head_sha, 0, 7),
                headCommit: $preview->head_sha,
                isFork: $preview->is_fork,
                status: $preview->status,
                statusReason: $preview->status_reason,
                environmentId: $environment?->public_id,
                health: match (true) {
                    $environment === null => 'none',
                    $statuses->contains(DeploymentStatus::Failed) => 'failed',
                    $statuses->isNotEmpty() && $statuses->every(static fn (DeploymentStatus $status): bool => $status === DeploymentStatus::Active) => 'live',
                    $statuses->isEmpty() => 'stopped',
                    default => 'building',
                },
                urls: $urls,
                databases: $databases,
                secretsWithheld: $environment !== null && $environment->secrets_withheld,
                approvedBy: $preview->approved_at === null ? null : ($preview->approver->name ?? 'a maintainer on GitHub'),
                expiresAt: $environment !== null && $settings->expiry_days > 0 ? $preview->expiresAt($settings->expiry_days)->toIso8601String() : null,
                lastActivityAt: $preview->last_activity_at->toIso8601String(),
                shareLinks: array_values($preview->shareLinks
                    ->sortByDesc('id')
                    ->map(fn (PreviewShareLink $link): ShareLinkData => new ShareLinkData(
                        $link->public_id,
                        $link->label,
                        $link->expires_at->toIso8601String(),
                        $link->isUsable(),
                        $link->last_used_at?->toIso8601String(),
                        $link->creator?->name,
                        $withShareUrls && $link->isUsable() && $environment !== null && $urls !== []
                            ? $urls[0]->url.'/?'.PreviewAccess::TOKEN_PARAMETER.'='.$this->access->shareToken($link, $environment)
                            : null,
                    ))
                    ->values()
                    ->all()),
                protected: $settings->protection,
                failedDeploymentId: $failedDeployment,
                hibernation: $group instanceof HibernationGroup ? new PreviewHibernationData(
                    state: $group->state,
                    since: $group->since->toIso8601ZuluString(),
                    freedMb: $group->state->isAsleep() ? $group->freed_mb : 0,
                    refused: $group->last_wake?->outcome === HibernationOutcome::Refused && $group->state->isAsleep(),
                    wakeUrl: route('hibernation.environments.wake', ['project' => $project->public_id, 'environment' => $environment->public_id], false),
                ) : null,
                sitePreview: $sitePreview,
            );
        }

        return $list;
    }

    /**
     * Open preview environments for the environment switcher.
     *
     * @return list<PreviewLinkData>
     */
    public function links(Project $project): array
    {
        return array_values(Preview::query()
            ->where('project_id', $project->id)
            ->whereNotNull('environment_id')
            ->with('environment:id,public_id')
            ->orderByDesc('pr_number')
            ->limit(50)
            ->get()
            ->filter(static fn (Preview $preview): bool => $preview->environment !== null)
            ->map(static fn (Preview $preview): PreviewLinkData => new PreviewLinkData((string) $preview->environment?->public_id, $preview->pr_number, $preview->title, $preview->status))
            ->all());
    }
}
