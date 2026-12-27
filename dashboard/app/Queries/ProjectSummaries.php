<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Canvas\CanvasThumbnailData;
use App\Data\Canvas\CanvasThumbnailEdgeData;
use App\Data\Canvas\CanvasThumbnailNodeData;
use App\Data\Canvas\DeployDayData;
use App\Data\Canvas\EnvironmentSummaryData;
use App\Data\Canvas\NodeStatusData;
use App\Data\Canvas\ProjectLastDeploymentData;
use App\Data\Canvas\ProjectSummaryData;
use App\Data\Canvas\ServiceProblemData;
use App\Data\SitePreviews\SitePreviewData;
use App\Enums\DeploymentStatus;
use App\Enums\DomainKind;
use App\Enums\EnvironmentKind;
use App\Enums\NodeStatusReason;
use App\Models\CanvasLayout;
use App\Models\Connection;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Project;
use App\Models\ServiceInstance;
use App\Models\SitePreview;
use App\Models\Team;
use App\Queries\Hibernation\HibernationSummary;
use App\Services\Git\AvatarOrigins;
use App\Support\Canvas\NodeStatus;
use App\Support\Canvas\ServiceGlyph;
use App\Support\Canvas\ServiceProblems;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The projects list of a team: per persistent environment, the number of
 * services and their aggregate status (previews are listed elsewhere), plus
 * what the project card shows (direction.md §5.2): palette slot, primary
 * domain, last deployment, 14-day deploy bars and a mini canvas of
 * production. A fixed number of queries regardless of the project count.
 * Most recent activity first (the newest deployment or project change),
 * then by name (docs/08 §13); what's broken is listed in "Needs attention".
 */
final readonly class ProjectSummaries
{
    public function __construct(private RequestAnalytics $analytics = new RequestAnalytics) {}

    public const int DEPLOY_DAYS = 14;

    public const int THUMBNAIL_NODES = 24;

    /** Canvas node size in px (resources/js/features/canvas/auto-layout.ts). */
    private const float NODE_WIDTH = 264;

    private const float NODE_HEIGHT = 132;

    /**
     * @return list<ProjectSummaryData>
     */
    public function for(Team $team): array
    {
        $projects = Project::query()
            ->where('team_id', $team->id)
            ->with(['environments' => fn ($query) => $query->where('kind', '!=', EnvironmentKind::Preview->value)->inDisplayOrder()])
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $instances = ServiceInstance::query()
            ->whereIn('environment_id', $projects->flatMap(fn (Project $project) => $project->environments->modelKeys()))
            ->whereNull('removed_at')
            ->with(['service', 'activeDeployment'])
            ->orderBy('id')
            ->get();

        $latest = ServiceStatusIndex::latestDeployments($instances);
        $serviceStatuses = ServiceStatusIndex::statuses($instances, $latest);
        $byEnvironment = $instances->groupBy('environment_id');

        /** @var array<int, Environment> $production project id => production environment */
        $production = [];

        foreach ($projects as $project) {
            $env = $project->environments->firstWhere('kind', EnvironmentKind::Production);

            if ($env instanceof Environment) {
                $production[$project->id] = $env;
            }
        }

        /** @var array<int, list<ServiceInstance>> $grouped environment id => instances */
        $grouped = [];

        foreach ($instances as $instance) {
            $grouped[$instance->environment_id][] = $instance;
        }

        $projectIds = array_values(array_map(intval(...), $projects->modelKeys()));
        $domains = $this->primaryDomains($production, $grouped);
        $lastDeployments = $this->lastDeployments($projectIds);
        $deploys = $this->deployDays($projectIds);
        $thumbnails = $this->thumbnails($production, $grouped);
        $requests = $this->requests($production, $grouped);
        $alerts = (new OpenAlerts)->forProjects($team->id, $projectIds);
        $freed = HibernationSummary::freedByEnvironment(array_map(intval(...), array_keys($grouped)));
        $previews = $this->sitePreviews($projects, $production, $grouped, $domains);

        $summaries = array_values($projects->map(static function (Project $project) use ($byEnvironment, $latest, $serviceStatuses, $domains, $lastDeployments, $deploys, $thumbnails, $requests, $alerts, $freed, $previews): ProjectSummaryData {
            $logos = [];
            $updated = $project->updated_at;

            $environments = array_values($project->environments->map(static function (Environment $environment) use ($project, $byEnvironment, $latest, $serviceStatuses, $freed, &$logos, &$updated): EnvironmentSummaryData {
                $statuses = [];
                $problems = [];

                foreach ($byEnvironment->get($environment->id, []) as $instance) {
                    /** @var ServiceInstance $instance */
                    $status = $serviceStatuses[$instance->id];
                    $statuses[] = $status;
                    $problem = ServiceProblems::for($project->public_id, $environment->public_id, $instance->service->public_id, $instance->service->name, $status);

                    if ($problem instanceof ServiceProblemData) {
                        $problems[] = $problem;
                    }

                    $logos[$instance->service->public_id] ??= ServiceGlyph::forInstance($instance, $latest[$instance->id] ?? null);
                    $deployedAt = ($latest[$instance->id] ?? null)?->queued_at;

                    if ($deployedAt !== null && ($updated === null || $deployedAt->greaterThan($updated))) {
                        $updated = $deployedAt;
                    }
                }

                return new EnvironmentSummaryData(
                    $environment->public_id,
                    $environment->name,
                    $environment->kind,
                    count($statuses),
                    NodeStatus::aggregate($statuses),
                    ServiceProblems::sorted($problems),
                    hibernating: count(array_filter($statuses, static fn (NodeStatusData $status): bool => $status->reason === NodeStatusReason::Hibernating)),
                    freedMb: $freed[$environment->id] ?? 0,
                );
            })->all());

            return new ProjectSummaryData(
                $project->public_id,
                $project->name,
                $project->slug,
                $environments,
                array_slice(array_values($logos), 0, 5),
                $updated,
                colorSlot: $project->color_slot,
                primaryDomain: $domains[$project->id] ?? null,
                lastDeployment: $lastDeployments[$project->id] ?? null,
                deploys: $deploys[$project->id] ?? self::emptyDays(),
                canvas: $thumbnails[$project->id] ?? null,
                iconUrl: $project->iconUrl(),
                requests: $requests[$project->id] ?? null,
                openAlerts: $alerts[$project->id] ?? [],
                preview: $previews[$project->id] ?? null,
            );
        })->all());

        // Recent activity first (stable: by name among equals).
        usort($summaries, static fn (ProjectSummaryData $a, ProjectSummaryData $b): int => ($b->updatedAt?->getTimestamp() ?? 0) <=> ($a->updatedAt?->getTimestamp() ?? 0));

        return $summaries;
    }

    /**
     * Production requests per hour of the last 24 hours (docs/15 §5.4),
     * only for projects that had traffic.
     *
     * @param  array<int, Environment>  $production
     * @param  array<int, list<ServiceInstance>>  $byEnvironment
     * @return array<int, list<int>> project id => 24 counts
     */
    private function requests(array $production, array $byEnvironment): array
    {
        $projectOf = [];

        foreach ($production as $projectId => $environment) {
            foreach ($byEnvironment[$environment->id] ?? [] as $instance) {
                $projectOf[$instance->id] = $projectId;
            }
        }

        $out = [];

        foreach ($this->analytics->lastDay(array_keys($projectOf)) as $instanceId => $hours) {
            $projectId = $projectOf[$instanceId] ?? null;

            if ($projectId === null) {
                continue;
            }

            $sum = $out[$projectId] ?? array_fill(0, 24, 0);

            foreach ($hours as $i => $count) {
                $sum[$i] = ($sum[$i] ?? 0) + $count;
            }

            $out[$projectId] = $sum;
        }

        return array_map(array_values(...), array_filter($out, static fn (array $hours): bool => array_sum($hours) > 0));
    }

    /**
     * @param  array<int, Environment>  $production
     * @param  array<int, list<ServiceInstance>>  $byEnvironment
     * @return array<int, string> project id => hostname
     */
    private function primaryDomains(array $production, array $byEnvironment): array
    {
        $projectOf = [];

        foreach ($production as $projectId => $environment) {
            foreach ($byEnvironment[$environment->id] ?? [] as $instance) {
                $projectOf[$instance->id] = $projectId;
            }
        }

        if ($projectOf === []) {
            return [];
        }

        $custom = [];
        $generated = [];

        $rows = Domain::query()
            ->whereIn('service_instance_id', array_keys($projectOf))
            ->whereIn('kind', [DomainKind::Custom->value, DomainKind::Generated->value])
            ->whereNull('redirect_to')
            ->orderBy('id')
            ->get(['id', 'service_instance_id', 'hostname', 'kind', 'cert_status']);

        foreach ($rows as $domain) {
            $projectId = $projectOf[$domain->service_instance_id];

            if ($domain->kind === DomainKind::Custom) {
                // Pending custom domains stay in Domains (CanvasGraph::primaryDomain).
                if (! CanvasGraph::serves($domain)) {
                    continue;
                }

                $custom[$projectId] ??= $domain->hostname;
            } else {
                $generated[$projectId] ??= $domain->hostname;
            }
        }

        return $custom + $generated;
    }

    /**
     * The site preview of each project's production (D166): the newest one
     * of the address the card shows, else the newest of any production
     * service. Older deployments' previews stand in while a new one is
     * taken.
     *
     * @param  Collection<int, Project>  $projects
     * @param  array<int, Environment>  $production
     * @param  array<int, list<ServiceInstance>>  $byEnvironment
     * @param  array<int, string>  $domains  project id => primary hostname
     * @return array<int, SitePreviewData>
     */
    private function sitePreviews(Collection $projects, array $production, array $byEnvironment, array $domains): array
    {
        $projectOf = [];

        foreach ($production as $projectId => $environment) {
            foreach ($byEnvironment[$environment->id] ?? [] as $instance) {
                $projectOf[$instance->id] = $projectId;
            }
        }

        if ($projectOf === []) {
            return [];
        }

        $rows = SitePreview::query()
            ->whereIn('deployment_id', Deployment::query()->select('id')->whereIn('service_instance_id', array_keys($projectOf)))
            ->with('deployment:id,public_id,service_instance_id')
            ->orderByDesc('deployment_id')
            ->limit(count($projectOf) * 4)
            ->get();

        /** @var array<int, SitePreview> $chosen */
        $chosen = [];

        foreach ($rows as $row) {
            $projectId = $projectOf[$row->deployment->service_instance_id];
            $primary = $domains[$projectId] ?? null;
            $current = $chosen[$projectId] ?? null;

            if (! $current instanceof SitePreview || ($row->host === $primary && $current->host !== $primary)) {
                $chosen[$projectId] = $row;
            }
        }

        $byId = $projects->keyBy('id');
        $result = [];

        foreach ($chosen as $projectId => $row) {
            $project = $byId->get($projectId);

            if ($project instanceof Project) {
                $result[$projectId] = SitePreviewData::fromModel($row, $project->public_id, $production[$projectId]->public_id, $row->deployment->public_id);
            }
        }

        return $result;
    }

    /**
     * The newest deployment per project, in any environment.
     *
     * @param  list<int>  $projectIds
     * @return array<int, ProjectLastDeploymentData>
     */
    private function lastDeployments(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $rows = Deployment::query()
            ->selectRaw('distinct on (environments.project_id) deployments.*, environments.project_id as summary_project_id, environments.public_id as summary_environment_id')
            ->join('environments', 'environments.id', '=', 'deployments.environment_id')
            ->whereIn('environments.project_id', $projectIds)
            ->orderBy('environments.project_id')
            ->orderByDesc('deployments.id')
            ->with('serviceInstance.service:id,name')
            ->get();

        $out = [];

        foreach ($rows as $deployment) {
            $projectId = $deployment->getAttribute('summary_project_id');
            $environmentId = $deployment->getAttribute('summary_environment_id');

            if (! is_numeric($projectId) || ! is_string($environmentId)) {
                continue;
            }

            $out[(int) $projectId] = new ProjectLastDeploymentData(
                id: $deployment->public_id,
                environmentId: $environmentId,
                serviceName: $deployment->serviceInstance->service->name,
                status: $deployment->status,
                message: $deployment->commit_message === null ? null : mb_substr(strtok($deployment->commit_message, "\n") ?: '', 0, 200),
                author: $deployment->commit_author,
                sha: $deployment->commit_sha === null ? null : substr($deployment->commit_sha, 0, 7),
                createdAt: $deployment->queued_at,
                authorAvatarUrl: AvatarOrigins::allowed($deployment->commit_author_avatar_url),
            );
        }

        return $out;
    }

    /**
     * Deployments per day (UTC) of the last 14 days, failures counted
     * separately. Cancelled deployments and ones superseded before they
     * started never ran, so they don't count.
     *
     * @param  list<int>  $projectIds
     * @return array<int, list<DeployDayData>>
     */
    private function deployDays(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $from = CarbonImmutable::now('UTC')->startOfDay()->subDays(self::DEPLOY_DAYS - 1);

        $rows = Deployment::query()->counted()->toBase()
            ->join('environments', 'environments.id', '=', 'deployments.environment_id')
            ->whereIn('environments.project_id', $projectIds)
            ->where('deployments.queued_at', '>=', $from)
            ->groupBy('environments.project_id', DB::raw('date(deployments.queued_at)'))
            ->selectRaw('environments.project_id as project_id, date(deployments.queued_at) as day, count(*) as total, count(*) filter (where deployments.status = ?) as failed', [DeploymentStatus::Failed->value])
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            /** @var object{project_id: int|string, day: string, total: int|string, failed: int|string} $row */
            $counts[(int) $row->project_id][substr($row->day, 0, 10)] = [(int) $row->total, (int) $row->failed];
        }

        $out = [];

        foreach ($counts as $projectId => $days) {
            $out[$projectId] = self::emptyDays($days);
        }

        return $out;
    }

    /**
     * @param  array<string, array{int, int}>  $counts  Y-m-d => [total, failed]
     * @return list<DeployDayData>
     */
    private static function emptyDays(array $counts = []): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $days = [];

        for ($i = self::DEPLOY_DAYS - 1; $i >= 0; $i--) {
            $date = $today->subDays($i)->format('Y-m-d');
            [$total, $failed] = $counts[$date] ?? [0, 0];
            $days[] = new DeployDayData($date, $total, $failed);
        }

        return $days;
    }

    /**
     * @param  array<int, Environment>  $production
     * @param  array<int, list<ServiceInstance>>  $byEnvironment
     * @return array<int, CanvasThumbnailData>
     */
    private function thumbnails(array $production, array $byEnvironment): array
    {
        if ($production === []) {
            return [];
        }

        $layouts = CanvasLayout::query()
            ->whereIn('environment_id', array_map(static fn (Environment $env): int => $env->id, $production))
            ->pluck('positions', 'environment_id')
            ->all();

        /** @var array<int, list<Connection>> $connections */
        $connections = [];

        foreach (Connection::query()->whereIn('project_id', array_keys($production))->orderBy('id')->get(['project_id', 'from_service_id', 'to_service_id']) as $connection) {
            $connections[$connection->project_id][] = $connection;
        }

        $out = [];

        foreach ($production as $projectId => $environment) {
            $instances = array_slice($byEnvironment[$environment->id] ?? [], 0, self::THUMBNAIL_NODES);

            if ($instances === []) {
                continue;
            }

            $positions = $layouts[$environment->id] ?? [];
            $positions = is_string($positions) ? json_decode($positions, true) : $positions;

            $out[$projectId] = $this->thumbnail($instances, is_array($positions) ? $positions : [], $connections[$projectId] ?? []);
        }

        return $out;
    }

    /**
     * @param  non-empty-list<ServiceInstance>  $instances
     * @param  array<array-key, mixed>  $positions  service public id => {x, y}
     * @param  list<Connection>  $connections
     */
    private function thumbnail(array $instances, array $positions, array $connections): CanvasThumbnailData
    {
        /** @var non-empty-list<array{float, float}> $points */
        $points = [];
        $positioned = true;
        $fallback = 0;

        foreach ($instances as $instance) {
            $position = $positions[$instance->service->public_id] ?? null;

            if (is_array($position) && is_numeric($position['x'] ?? null) && is_numeric($position['y'] ?? null)) {
                $points[] = [(float) $position['x'], (float) $position['y']];

                continue;
            }

            // Never placed by hand: a simple grid (the canvas lays these out itself).
            $positioned = false;
            $points[] = [($fallback % 4) * self::NODE_WIDTH * 1.4, intdiv($fallback, 4) * self::NODE_HEIGHT * 1.6];
            $fallback++;
        }

        $minX = min(array_column($points, 0));
        $minY = min(array_column($points, 1));
        $width = max(array_column($points, 0)) - $minX + self::NODE_WIDTH;
        $height = max(array_column($points, 1)) - $minY + self::NODE_HEIGHT;

        $nodes = [];
        $byService = [];

        foreach ($instances as $i => $instance) {
            [$x, $y] = $points[$i];
            $service = $instance->service;
            $byService[$service->id] = $service->public_id;
            $nodes[] = new CanvasThumbnailNodeData(
                id: $service->public_id,
                kind: $service->kind,
                logo: ServiceGlyph::forInstance($instance),
                x: round(($x - $minX + self::NODE_WIDTH / 2) / $width, 4),
                y: round(($y - $minY + self::NODE_HEIGHT / 2) / $height, 4),
                name: $service->name,
            );
        }

        $edges = [];

        foreach ($instances as $instance) {
            $parent = $instance->service->parent_service_id;

            if ($parent !== null && isset($byService[$parent])) {
                $edges[] = new CanvasThumbnailEdgeData($byService[$parent], $instance->service->public_id, 'process');
            }
        }

        foreach ($connections as $connection) {
            if (isset($byService[$connection->from_service_id], $byService[$connection->to_service_id])) {
                $edges[] = new CanvasThumbnailEdgeData($byService[$connection->from_service_id], $byService[$connection->to_service_id], 'connection');
            }
        }

        return new CanvasThumbnailData($nodes, $edges, round($width / $height, 4), $positioned);
    }
}
