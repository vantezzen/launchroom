<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Buckets\BucketStorageData;
use App\Data\Canvas\CanvasEdgeData;
use App\Data\Canvas\CanvasNodeData;
use App\Data\Canvas\CanvasPositionData;
use App\Data\Canvas\CanvasVolumeData;
use App\Data\Canvas\CanvasVolumeMountData;
use App\Data\Canvas\ExternalNodeData;
use App\Data\Canvas\ServiceCapabilitiesData;
use App\Data\Services\ExternalSource;
use App\Data\Specs\ChangeItem;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\StagedChanges;
use App\Enums\AnalyticsView;
use App\Enums\Backups\VerificationStatus;
use App\Enums\CanvasEdgeType;
use App\Enums\CertStatus;
use App\Enums\ChangeEffect;
use App\Enums\DomainKind;
use App\Enums\NodeStatusReason;
use App\Enums\ServiceKind;
use App\Exceptions\UnresolvedReferences;
use App\Models\Backups\BackupVerification;
use App\Models\CanvasLayout;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Security\SecurityFinding;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Models\VolumeMount;
use App\Queries\Backups\BackupStatuses;
use App\Queries\Backups\LiveVolumeSizes;
use App\Queries\Canvas\FirstDeployProgress;
use App\Services\Variables\SpecVariableResolver;
use App\Support\Canvas\ServiceGlyph;
use App\Support\Changes\ChangeTally;
use App\Support\Changes\SpecDiff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The canvas of one environment: a node per service instance (including
 * staged removals), connection edges, process edges of workers/crons, staged
 * markers from the diff against the last applied revision, and positions.
 */
final readonly class CanvasGraph
{
    public function __construct(
        private CurrentEnvironmentSpec $currentSpec,
        private BackupStatuses $backups,
        private OpenAlerts $alerts,
        private SpecVariableResolver $resolver,
        private FirstDeployProgress $firstDeploys,
    ) {}

    /**
     * @param  EnvironmentSpec|null  $current  this environment's current spec, when the caller already built it
     * @return array{nodes: list<CanvasNodeData>, edges: list<CanvasEdgeData>, volumes: list<CanvasVolumeData>}
     */
    public function for(Environment $environment, ?EnvironmentSpec $current = null): array
    {
        $environment->loadMissing(['project', 'lastAppliedRevision', 'canvasLayout']);

        $instances = ServiceInstance::query()
            ->where('environment_id', $environment->id)
            ->with(['service.parent', 'domains', 'volumes.storage', 'activeDeployment'])
            ->orderBy('id')
            ->get();
        // Only Buckets can have a standby copy (D160): no query for environments without one.
        $instances->filter(static fn (ServiceInstance $instance): bool => $instance->service->kind === ServiceKind::Bucket)
            ->load(['bucketStandby.server', 'bucketStandby.failedOverFrom']);

        $latest = ServiceStatusIndex::latestDeployments($instances);
        $placements = ServiceStatusIndex::activePlacements($instances);
        $statuses = ServiceStatusIndex::statuses($instances, $latest, $placements);
        $current ??= $this->currentSpec->get($environment);
        $changes = SpecDiff::between($environment->lastAppliedRevision?->spec, $current);
        $positions = $environment->canvasLayout instanceof CanvasLayout ? $environment->canvasLayout->positions : [];
        $backups = $this->backups->forEnvironment($environment);
        $alerts = $this->alerts->forEnvironment($environment->team_id, $environment->id);
        $broken = $changes->items === [] ? [] : $this->brokenReferences($environment, $current);
        $security = $this->securityUpdates($environment, $instances);
        $restoreTests = $this->restoreTests($environment, $instances);
        $firstDeploys = $this->firstDeploys->for($instances, $latest);

        $nodes = [];
        $present = [];
        /** @var array<int, list<int>> $processes app service id => its workers and crons */
        $processes = [];

        foreach ($instances as $instance) {
            $service = $instance->service;
            $deployment = $latest[$instance->id] ?? null;
            $framework = ServiceGlyph::framework($instance, $deployment);
            $workloads = $placements[$instance->id] ?? [];
            $position = $positions[$service->public_id] ?? null;
            $domain = self::primaryDomain($instance);

            if ($instance->removed_at === null) {
                $present[$service->id] = $service->public_id;

                if ($service->kind->requiresParent() && $service->parent_service_id !== null) {
                    $processes[$service->parent_service_id][] = $service->id;
                }
            }

            $nodes[] = new CanvasNodeData(
                id: $service->public_id,
                instanceId: $instance->public_id,
                name: $service->name,
                slug: $service->slug,
                kind: $service->kind,
                capabilities: ServiceCapabilitiesData::of($service->kind),
                logo: ServiceGlyph::forInstance($instance, $deployment),
                subtitle: ServiceGlyph::subtitle($service, $framework, $instance->database_version),
                status: $statuses[$instance->id],
                domain: $domain,
                privateAddress: $instance->deploy->port === null || $instance->storage_provider !== null ? null : ($service->kind->isWeb() ? 'http://' : '').$service->slug.':'.$instance->deploy->port,
                replicas: $instance->scaling->replicas,
                volume: $instance->volumes->first()?->mount_path,
                // Volumes of other services are nodes of their own and say it there.
                disk: $service->kind === ServiceKind::Database ? $instance->volumes->first()?->storage?->name : null,
                server: $this->servers($workloads),
                staged: $this->stagedEffect($changes, $service->public_id),
                removed: $instance->removed_at !== null,
                enabled: $instance->enabled,
                parentId: $service->parent?->public_id,
                position: is_array($position) ? new CanvasPositionData((float) $position['x'], (float) $position['y']) : null,
                // Files at a provider are the provider's to keep (D150): no backup line.
                backup: $instance->removed_at === null && $instance->storage_provider === null ? ($backups[$service->public_id] ?? null) : null,
                placementIssue: $instance->placement_issue,
                openAlerts: $instance->removed_at === null ? ($alerts[$instance->id] ?? []) : [],
                analyticsView: AnalyticsView::forService($domain !== null),
                stagedSummary: ChangeTally::summary(array_values(array_filter($changes->items, static fn (ChangeItem $item): bool => $item->serviceId === $service->public_id))),
                schedule: $instance->deploy->schedule?->cron,
                request: $instance->deploy->schedule?->request?->label(),
                brokenReferences: $instance->removed_at === null ? ($broken[$service->slug] ?? 0) : 0,
                securityUpdates: $security[$instance->id]['count'] ?? 0,
                securityFinding: $security[$instance->id]['finding'] ?? null,
                restoreTestedAt: $restoreTests[$instance->id] ?? null,
                firstDeploy: $firstDeploys[$instance->id] ?? null,
                servedByEdge: $instance->activeDeployment?->static_site !== null,
                storage: $service->kind === ServiceKind::Bucket ? BucketStorageData::of($instance->storage_provider)->withCopy($instance->bucketStandby) : null,
                external: $service->source instanceof ExternalSource ? ExternalNodeData::of($service->source, $instance->external_check) : null,
            );
        }

        return [
            'nodes' => $nodes,
            'edges' => [...$this->processEdges($nodes), ...$this->connectionEdges($environment, $present, $changes, $processes, $this->absent($nodes))],
            'volumes' => $this->volumes($environment, $instances, $changes, $positions),
        ];
    }

    /**
     * External services without values here (D159): their edges inject nothing.
     *
     * @param  list<CanvasNodeData>  $nodes
     * @return array<string, true> service public id => true
     */
    private function absent(array $nodes): array
    {
        $absent = [];

        foreach ($nodes as $node) {
            if (in_array($node->status->reason, [NodeStatusReason::ExternalMissing, NodeStatusReason::ExternalLeftOut], true)) {
                $absent[$node->id] = true;
            }
        }

        return $absent;
    }

    /**
     * The address a service is shown with (header, node, ⌘K, project card):
     * the first custom domain that serves, else the generated one. A custom
     * domain still waiting for DNS or its certificate shows only in Domains,
     * so the address people click always works (D119).
     */
    public static function primaryDomain(ServiceInstance $instance): ?string
    {
        /** @var Domain|null $custom */
        $custom = $instance->domains->where('kind', DomainKind::Custom)->whereNull('redirect_to')->filter(self::serves(...))->sortBy('id')->first();
        /** @var Domain|null $generated */
        $generated = $instance->domains->where('kind', DomainKind::Generated)->sortBy('id')->first();

        return $custom->hostname ?? $generated?->hostname;
    }

    /** A custom domain serves once an edge holds a certificate for it (DNS points at launchroom and HTTPS works). */
    public static function serves(Domain $domain): bool
    {
        return $domain->cert_status === CertStatus::Issued;
    }

    /**
     * Broken references per service slug (docs/06 §3.1): what Apply would
     * refuse, shown on the node before anyone presses it. Only staged
     * changes can break a reference (every applied revision resolved), so
     * callers skip this without them.
     *
     * @return array<string, int> service slug => count
     */
    private function brokenReferences(Environment $environment, EnvironmentSpec $spec): array
    {
        try {
            $this->resolver->resolveAll($environment->project, $spec);
        } catch (UnresolvedReferences $e) {
            $counts = [];

            foreach ($e->errors as $error) {
                $counts[$error->scope] = ($counts[$error->scope] ?? 0) + 1;
            }

            return $counts;
        }

        return [];
    }

    /**
     * Open "Action needed" findings per instance: the node's "5 security
     * updates" chip (design-system §3.3), and the finding when there is one.
     *
     * @param  Collection<int, ServiceInstance>  $instances
     * @return array<int, array{count: int, finding: string|null}> instance id => findings
     */
    private function securityUpdates(Environment $environment, Collection $instances): array
    {
        $rows = SecurityFinding::query()
            ->where('team_id', $environment->team_id)
            ->whereIn('service_instance_id', $instances->modelKeys())
            ->actionNeeded()
            ->groupBy('service_instance_id')
            ->selectRaw('service_instance_id, count(*) as findings, min(public_id) as finding')
            ->get();
        $out = [];

        foreach ($rows as $row) {
            $count = is_numeric($findings = $row->getAttribute('findings')) ? (int) $findings : 0;
            $finding = $row->getAttribute('finding');
            $out[$row->service_instance_id] = [
                'count' => $count,
                'finding' => $count === 1 && is_string($finding) ? $finding : null,
            ];
        }

        return $out;
    }

    /**
     * When each instance's backups were last proven restorable (a passed
     * test restore, docs/14 §10.4): "restore tested" on the node.
     *
     * @param  Collection<int, ServiceInstance>  $instances
     * @return array<int, CarbonImmutable> instance id => finished at
     */
    private function restoreTests(Environment $environment, Collection $instances): array
    {
        $backedUp = $instances->filter(static fn (ServiceInstance $instance): bool => $instance->service->kind === ServiceKind::Database || $instance->volumes->isNotEmpty());

        if ($backedUp->isEmpty()) {
            return [];
        }

        $times = BackupVerification::query()
            ->where('team_id', $environment->team_id)
            ->whereIn('service_instance_id', $backedUp->modelKeys())
            ->where('status', VerificationStatus::Passed->value)
            ->groupBy('service_instance_id')
            ->selectRaw('service_instance_id, max(finished_at) as tested_at')
            ->pluck('tested_at', 'service_instance_id')
            ->all();
        $out = [];

        foreach ($times as $instanceId => $time) {
            if (is_string($time) || $time instanceof \DateTimeInterface) {
                $out[(int) $instanceId] = CarbonImmutable::parse($time);
            }
        }

        return $out;
    }

    /**
     * @param  list<Placement>  $workloads
     */
    private function servers(array $workloads): ?string
    {
        $names = array_values(array_unique(array_map(static fn (Placement $placement): string => $placement->server->name, $workloads)));

        return $names === [] ? null : implode(', ', $names);
    }

    private function stagedEffect(StagedChanges $changes, string $serviceId): ?ChangeEffect
    {
        $effect = $changes->services[$serviceId] ?? null;

        if ($effect instanceof ChangeEffect && $effect !== ChangeEffect::None) {
            return $effect;
        }

        $touched = array_any($changes->items, static fn (ChangeItem $item): bool => $item->serviceId === $serviceId);

        return $touched ? ChangeEffect::None : null;
    }

    /**
     * @param  list<CanvasNodeData>  $nodes
     * @return list<CanvasEdgeData>
     */
    private function processEdges(array $nodes): array
    {
        $ids = array_flip(array_map(static fn (CanvasNodeData $node): string => $node->id, $nodes));
        $edges = [];

        foreach ($nodes as $node) {
            if ($node->parentId !== null && isset($ids[$node->parentId])) {
                $edges[] = new CanvasEdgeData('process-'.$node->id, CanvasEdgeType::Process, $node->parentId, $node->id);
            }
        }

        return $edges;
    }

    /**
     * Connection edges, plus an `inherited` edge from each worker or cron of
     * a connected app to what the app connects to: the process gets the
     * app's connection variables (unless it has its own edge there).
     *
     * @param  array<int, string>  $present  service id => public id of non-removed instances
     * @param  array<int, list<int>>  $processes  app service id => its workers and crons
     * @param  array<string, true>  $absent  external services without values here (D159)
     * @return list<CanvasEdgeData>
     */
    private function connectionEdges(Environment $environment, array $present, StagedChanges $changes, array $processes = [], array $absent = []): array
    {
        $connections = Connection::query()
            ->where('project_id', $environment->project_id)
            ->whereIn('from_service_id', array_keys($present))
            ->whereIn('to_service_id', array_keys($present))
            ->orderBy('id')
            ->get();

        $edges = [];
        $direct = [];
        /** @var array<int, array<string, true>> $ownKeys service id => keys its own connections inject */
        $ownKeys = [];

        foreach ($connections as $connection) {
            $direct[$connection->from_service_id.'>'.$connection->to_service_id] = true;

            foreach ($connection->injected as $key) {
                $ownKeys[$connection->from_service_id][$key] = true;
            }
        }

        foreach ($connections as $connection) {
            $staged = $changes->itemsUnder(['connections.'.$connection->public_id]) !== [];
            $edges[] = new CanvasEdgeData(
                id: $connection->public_id,
                type: CanvasEdgeType::Connection,
                source: $present[$connection->from_service_id],
                target: $present[$connection->to_service_id],
                variables: $connection->injected,
                mode: $connection->mode,
                style: $connection->style,
                staged: $staged,
                absent: isset($absent[$present[$connection->to_service_id]]),
            );

            foreach ($processes[$connection->from_service_id] ?? [] as $process) {
                // Keys the process's own connections inject are theirs (docs/06 §3.2).
                $variables = array_values(array_filter($connection->injected, static fn (string $key): bool => ! isset($ownKeys[$process][$key])));

                if ($variables === [] || $process === $connection->to_service_id || isset($direct[$process.'>'.$connection->to_service_id])) {
                    continue;
                }

                $edges[] = new CanvasEdgeData(
                    id: 'inherited-'.$connection->public_id.'-'.$present[$process],
                    type: CanvasEdgeType::Inherited,
                    source: $present[$process],
                    target: $present[$connection->to_service_id],
                    variables: $variables,
                    mode: $connection->mode,
                    style: $connection->style,
                    staged: $staged,
                    via: $present[$connection->from_service_id],
                    absent: isset($absent[$present[$connection->to_service_id]]),
                );
            }
        }

        return $edges;
    }

    /**
     * App volumes as their own nodes (D73), each with the services that
     * mount it: the owner, the services sharing it now, and ones detached
     * since the last deploy (still mounted until it runs).
     *
     * @param  Collection<int, ServiceInstance>  $instances
     * @param  array<string, array{x: float|int, y: float|int}>  $positions
     * @return list<CanvasVolumeData>
     */
    private function volumes(Environment $environment, Collection $instances, StagedChanges $changes, array $positions): array
    {
        $apps = $instances->filter(static fn (ServiceInstance $instance): bool => $instance->service->kind->ownsVolumes());

        if ($apps->isEmpty()) {
            return [];
        }

        $byId = $instances->keyBy('id');
        $applied = $environment->lastAppliedRevision?->spec;
        $volumes = Volume::query()
            ->whereIn('service_instance_id', $apps->modelKeys())
            ->with(['server:id,name', 'storage:id,name', 'mounts'])
            ->orderBy('id')
            ->get();
        // The size its server measured last (disk breakdown); `size_bytes` is only a fallback.
        $sizes = LiveVolumeSizes::of($volumes);
        $out = [];

        foreach ($volumes as $volume) {
            $owner = $byId->get($volume->service_instance_id);

            if (! $owner instanceof ServiceInstance) {
                continue;
            }

            $ownerId = $owner->service->public_id;
            $mounts = [new CanvasVolumeMountData($ownerId, $volume->mount_path, owner: true)];
            $current = [];

            foreach ($volume->mounts->sortBy('id') as $mount) {
                /** @var VolumeMount $mount */
                $borrower = $byId->get($mount->service_instance_id);

                if (! $borrower instanceof ServiceInstance) {
                    continue;
                }

                $serviceId = $borrower->service->public_id;
                $current[$serviceId] = true;
                $mounts[] = new CanvasVolumeMountData(
                    serviceId: $serviceId,
                    mountPath: $mount->mount_path,
                    owner: false,
                    staged: $changes->itemsUnder(["services.{$serviceId}.volumes.{$volume->public_id}"]) !== [],
                );
            }

            // Detached, but the running deployment still mounts it.
            foreach ($applied instanceof EnvironmentSpec ? $applied->services : [] as $serviceId => $spec) {
                /** @var ServiceSpec $spec */
                $recorded = $spec->volumes[$volume->public_id] ?? null;

                if ($recorded !== null && $recorded->sharedFrom !== null && ! isset($current[(string) $serviceId]) && $instances->contains(static fn (ServiceInstance $instance): bool => $instance->service->public_id === (string) $serviceId)) {
                    $mounts[] = new CanvasVolumeMountData((string) $serviceId, $recorded->mountPath, owner: false, removing: true);
                }
            }

            $position = $positions[$volume->public_id] ?? null;
            $out[] = new CanvasVolumeData(
                id: $volume->public_id,
                ownerId: $ownerId,
                mountPath: $volume->mount_path,
                sizeBytes: $sizes[$volume->public_id] ?? $volume->size_bytes,
                server: $volume->serverNames(),
                storage: $volume->storage?->name,
                staged: ! $volume->isPlaced(),
                removing: $volume->removed_at !== null,
                mounts: $mounts,
                position: $position === null ? null : new CanvasPositionData((float) $position['x'], (float) $position['y']),
            );
        }

        return $out;
    }
}
