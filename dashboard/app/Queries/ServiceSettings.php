<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Canvas\AdvancedServiceData;
use App\Data\Canvas\CapabilityOptionData;
use App\Data\Canvas\DetectedPlanData;
use App\Data\Canvas\DnsRecordData;
use App\Data\Canvas\DomainData;
use App\Data\Canvas\EdgeServerData;
use App\Data\Canvas\PlacementPreviewServerData;
use App\Data\Canvas\PlacementServerOptionData;
use App\Data\Canvas\PlanStatusData;
use App\Data\Canvas\ScalingPreviewData;
use App\Data\Canvas\ServicePlacementData;
use App\Data\Canvas\ServiceSettingsData;
use App\Data\Canvas\ServiceSourceData;
use App\Data\Canvas\StaticRuntimeSettingData;
use App\Data\Canvas\VolumeData;
use App\Data\Canvas\WorkloadData;
use App\Data\ConfigAsCode\ManagedByFileData;
use App\Data\Domains\CertificateData;
use App\Data\Domains\EnvironmentProtectionData;
use App\Data\Domains\RoutingOptionsData;
use App\Data\Forms\NumberRangeData;
use App\Data\Protocol\V1\BuildSummary;
use App\Data\Protocol\V1\NextBuildInfo;
use App\Data\Security\SecurityUpdatesSettingData;
use App\Data\Servers\DeviceData;
use App\Data\Servers\PublicEntryData;
use App\Data\Services\BucketSource;
use App\Data\Services\CronAppData;
use App\Data\Services\DatabaseSource;
use App\Data\Services\DeployLimitsData;
use App\Data\Services\GitSource;
use App\Data\Services\ImageSource;
use App\Data\Services\ScalingSettings;
use App\Data\Services\ServicePlanData;
use App\Data\Specs\DomainSpec;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\Builds\ChosenBuilder;
use App\Enums\DaemonFeature;
use App\Enums\DomainKind;
use App\Enums\EnvironmentKind;
use App\Enums\Security\PatchOutcome;
use App\Enums\ServerRole;
use App\Enums\Servers\PublicEntryStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\ServiceSourceType;
use App\Models\ConfigAsCode\EnvironmentConfigFile;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use App\Models\VolumeMount;
use App\Queries\Api\DeployHooks;
use App\Queries\Backups\LiveVolumeSizes;
use App\Queries\Buckets\BucketStorageView;
use App\Queries\ConfigAsCode\ConfigFileLinks;
use App\Queries\Dns\DnsSetupOffers;
use App\Queries\External\ExternalServiceSettings;
use App\Queries\Metrics\LatestSample;
use App\Queries\Storage\Handovers;
use App\Queries\Storage\ServiceStoragePlan;
use App\Queries\Storage\StorageMoves;
use App\Queries\Storage\Takeovers;
use App\Scheduling\PlacementFailed;
use App\Scheduling\PlacementRequest;
use App\Scheduling\SchedulableServer;
use App\Scheduling\Scheduler;
use App\Services\Deployments\Placer;
use App\Services\Dns\EdgeAddresses;
use App\Services\Variables\ReplicaWarnings;
use App\Services\Volumes\StagedVolumes;
use App\Services\Volumes\VolumeAccessRules;
use App\Support\Ingress\DomainPorts;
use App\Support\Ingress\PathTargets;
use App\Support\Servers\PublicEdges;
use App\Support\Servers\ServerLocations;
use App\Support\Storage\StorageWords;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The Settings tab of a service panel (docs/08 §3.7).
 */
final readonly class ServiceSettings
{
    /** Common second-level suffixes for the zone guess before the first DNS check. */
    private const array SECOND_LEVEL = ['co.uk', 'org.uk', 'me.uk', 'ac.uk', 'com.au', 'net.au', 'org.au', 'co.nz', 'co.jp', 'com.br', 'com.mx', 'co.za', 'com.tr', 'com.cn', 'co.in', 'co.kr', 'com.sg', 'com.ar', 'co.il', 'com.pl'];

    public function __construct(
        private DatabaseEngines $engines,
        private CurrentEnvironmentSpec $currentSpec,
        private Placer $placer,
        private DockerfileGenerationView $dockerfiles,
        private ConfigFileLinks $configLinks,
        private ReplicaWarnings $replicaWarnings,
        private DeployHooks $hooks,
        private BucketStorageView $storage,
        private StorageMoves $storageMoves,
        private PublicEntryOverview $publicEntry,
    ) {}

    /**
     * @param  EnvironmentSpec|null  $current  the instance environment's current spec, when the caller already built it
     */
    public function for(ServiceInstance $instance, User $user, ?EnvironmentSpec $current = null): ServiceSettingsData
    {
        $instance->loadMissing(['service.parent', 'environment.lastAppliedRevision', 'domains', 'volumes.server', 'activeDeployment']);
        $service = $instance->service;
        $environment = $instance->environment;

        $latestPlanned = Deployment::query()
            ->where('service_instance_id', $instance->id)
            ->whereNotNull('plan')
            ->latest('id')
            ->first();
        $plan = $instance->plan;
        $current ??= $this->currentSpec->get($environment);
        $serviceSpec = $current->service($service->public_id);
        $definedKeys = $this->definedKeys($current, $serviceSpec);
        $summary = $plan->summary ?? $latestPlanned?->plan?->summary;
        $detected = $summary instanceof BuildSummary ? DetectedPlanData::fromSummary($summary, $definedKeys, $instance->scaling->replicas) : null;

        // Plan previews don't run the build, so the Next.js adapter's report
        // comes from the latest build that produced one.
        if ($detected instanceof DetectedPlanData && ! $detected->next instanceof NextBuildInfo) {
            $detected->next = $latestPlanned?->plan?->summary?->next;
            $detected->frameworkVersion ??= $detected->next?->nextVersion;
        }

        $nextCacheEligible = $service->kind === ServiceKind::App && NextCacheCandidates::eligibleWith($instance, $latestPlanned?->plan?->summary);
        $applied = $environment->lastAppliedRevision?->spec->service($service->public_id);
        $appliedHosts = $applied === null ? [] : array_keys($applied->domains);
        // The team's approved edges, loaded once: the domains' DNS records and
        // the edge list use the reachable ones (D151), the rate limit's
        // "update these servers" line all of them (D147).
        $approvedEdges = Server::query()
            ->where('team_id', $instance->team_id)
            ->edges()
            ->orderByDesc('is_control_plane')
            ->orderBy('id')
            ->get();
        $teamEdges = $approvedEdges
            ->filter(static fn (Server $server): bool => in_array($server->status, ServerStatus::reachable(), true))
            ->values();
        $records = EdgeAddresses::recordsOf($teamEdges);
        $gate = Gate::forUser($user);
        $dnsSetup = DnsSetupOffers::for($instance->team_id, $user);
        $visible = $instance->domains->filter(static fn (Domain $domain): bool => $domain->kind !== DomainKind::Deployment);
        $hostnames = $visible->pluck('hostname')->all();
        $appsDomain = InstanceSettings::current()->apps_domain;
        /** @var Domain|null $generated */
        $generated = $visible->firstWhere('kind', DomainKind::Generated);
        $cnameTarget = is_string($appsDomain) && $appsDomain !== '' && $generated instanceof Domain && str_ends_with($generated->hostname, '.'.$appsDomain) ? $generated->hostname : null;

        $domains = array_values($visible
            // Custom domains first, then generated ones; by hostname within each.
            ->sortBy(static fn (Domain $domain): string => ($domain->kind === DomainKind::Custom ? '0' : '1').$domain->hostname)
            ->map(static function (Domain $domain) use ($records, $appliedHosts, $gate, $hostnames, $cnameTarget, $dnsSetup): DomainData {
                $custom = $domain->kind === DomainKind::Custom;
                $zone = $custom ? ($domain->verification->zone ?? self::guessZone($domain->hostname)) : null;
                $spec = DomainSpec::fromDomain($domain);

                return new DomainData(
                    id: $domain->public_id,
                    hostname: $domain->hostname,
                    kind: $domain->kind,
                    redirectTo: $domain->redirect_to,
                    certificate: CertificateData::fromDomain($domain),
                    dnsRecords: $custom ? array_map(static fn (array $record): DnsRecordData => new DnsRecordData($record[0], $domain->hostname, $record[1]), $records) : [],
                    staged: ! in_array($domain->hostname, $appliedHosts, true),
                    canDelete: $gate->allows('delete', $domain),
                    verification: $custom ? $domain->verification : null,
                    wwwRedirect: in_array('www.'.$domain->hostname, $hostnames, true),
                    // Pointing at the generated name follows the edges by itself
                    // (docs/05 §5); the UI recommends it, except at a zone apex,
                    // where most DNS hosts allow no CNAME (ALIAS/flattening only).
                    cnameTarget: $custom ? $cnameTarget : null,
                    apex: $custom && $zone === $domain->hostname,
                    canRedirectWww: $custom && $domain->redirect_to === null && ! str_starts_with($domain->hostname, 'www.'),
                    hsts: $custom && $domain->hsts,
                    canSetHsts: $custom && $domain->redirect_to === null,
                    redirect: $domain->redirect,
                    targetPort: $domain->target_port,
                    headers: $spec->headers,
                    allowFrom: $spec->allowFrom,
                    paths: $spec->paths,
                    canRoute: $custom && $domain->redirect_to === null,
                    zone: $zone,
                    dnsProvider: $custom ? $domain->verification?->provider : null,
                    rateLimit: $spec->rateLimit,
                    throughCloudflare: $custom && $domain->verification?->proxy === 'Cloudflare',
                    dnsSetup: $dnsSetup->offer($domain),
                    botCheck: $spec->botCheck,
                );
            })
            ->all());

        $placements = $instance->active_deployment_id === null ? [] : Placement::query()
            ->where('deployment_id', $instance->active_deployment_id)
            ->with('server:id,name')
            ->orderBy('slot')
            ->get()
            ->map(static fn (Placement $placement): WorkloadData => new WorkloadData($placement->workload_id, $placement->server->name, $placement->phase, $placement->container_id, $placement->restart_count))
            ->all();

        return new ServiceSettingsData(
            source: $this->source($instance),
            detected: $detected,
            plan: $plan instanceof ServicePlanData ? PlanStatusData::fromPlan($plan) : null,
            defaultRailpackVersion: config()->string('launchroom.builds.railpack_version'),
            build: $instance->build,
            deploy: $instance->deploy,
            deployLimits: DeployLimitsData::make(),
            scaling: $instance->scaling,
            replicasRange: NumberRangeData::of(ScalingSettings::class, 'replicas'),
            enabled: $instance->enabled,
            domains: $domains,
            privateHost: $service->slug,
            volumes: $this->volumes($instance),
            advanced: new AdvancedServiceData(
                serviceId: $service->public_id,
                instanceId: $instance->public_id,
                environmentId: $environment->public_id,
                networkName: $environment->networkName(),
                imageRepository: $service->kind->isBuilt() ? $service->imageRepository() : null,
                image: $instance->activeDeployment?->image,
                activeDeploymentId: $instance->activeDeployment?->public_id,
                workloads: array_values($placements),
                capabilityOptions: $service->kind->isManaged() ? [] : CapabilityOptionData::options(),
                rootImage: ! $service->kind->isManaged() && ($instance->activeDeployment?->imageFacts()?->startsAsRoot() ?? false),
            ),
            appsDomain: $appsDomain,
            placement: $this->placement($instance),
            edges: $this->edges($teamEdges),
            configFile: $this->configFile($environment, $service),
            dockerfileGeneration: $service->kind === ServiceKind::App ? $this->dockerfiles->panel($instance, $user) : null,
            replicaWarnings: $serviceSpec instanceof ServiceSpec ? $this->replicaWarnings->for($service->project, $current, $serviceSpec, $summary, $nextCacheEligible) : [],
            routing: $this->routing($instance, $environment, $approvedEdges),
            deployHooks: $this->hooks->forInstance($instance, Gate::forUser($user)->allows('manageRobotTokens', $instance->team)),
            cronApp: $service->kind === ServiceKind::Cron && $service->parent !== null
                ? new CronAppData($service->parent->name, $service->parent->public_id, in_array('CRON_SECRET', $definedKeys, true))
                : null,
            securityUpdates: $service->kind === ServiceKind::App ? $this->securityUpdates($instance, $summary) : null,
            // The latest build's word on it (a plan preview runs no build).
            staticRuntime: $service->kind === ServiceKind::App ? StaticRuntimeSettingData::of($latestPlanned?->plan?->summary, $instance->deploy->startCommand) : null,
            storage: $service->kind === ServiceKind::Bucket ? $this->storage->for($instance, $user) : null,
            publicEntry: $this->publicEntry($instance, $user, $teamEdges),
            nextCacheEligible: $nextCacheEligible,
            nextCacheName: $service->kind === ServiceKind::App ? NextCacheCandidates::cacheNameHere($instance) : null,
            external: $service->kind === ServiceKind::External ? resolve(ExternalServiceSettings::class)->for($instance, $user) : null,
            storageMove: $instance->volumes->isNotEmpty() ? $this->storageMoves->latest($instance->id, $user) : null,
            movableInstanceId: $instance->volumes->isNotEmpty() && Gate::forUser($user)->allows('moveData', $instance) ? $instance->public_id : null,
            handover: $instance->volumes->isNotEmpty() ? Handovers::of($instance) : null,
            canMoveServer: $instance->volumes->isNotEmpty() && Handovers::canMove($instance),
            takeovers: $instance->volumes->isNotEmpty() ? Takeovers::on($instance) : [],
        );
    }

    /**
     * Settings → Build → Security updates (D140): the switch, whether the
     * app builds with its own Dockerfile, and what the live build patched.
     */
    private function securityUpdates(ServiceInstance $instance, ?BuildSummary $summary): SecurityUpdatesSettingData
    {
        $applied = 0;

        foreach ($instance->activeDeployment?->securityPatchResults() ?? [] as $result) {
            $applied += $result->status === PatchOutcome::Applied ? 1 : 0;
        }

        return new SecurityUpdatesSettingData(
            enabled: $instance->security_updates,
            dockerfile: $summary?->builder === ChosenBuilder::Dockerfile || $instance->build->builder === 'dockerfile',
            applied: $applied,
        );
    }

    /**
     * What the routing editor offers (D127, D128): ports, path targets and
     * the environment's protection (previews follow their project's).
     */
    /**
     * @param  Collection<int, Server>  $approvedEdges
     */
    private function routing(ServiceInstance $instance, Environment $environment, Collection $approvedEdges): RoutingOptionsData
    {
        $environment->loadMissing('project');
        $preview = $environment->kind === EnvironmentKind::Preview;

        return new RoutingOptionsData(
            ports: DomainPorts::for($instance),
            mainPort: DomainPorts::main($instance),
            services: PathTargets::for($instance),
            protection: $preview ? null : ($environment->protection ?? new EnvironmentProtectionData),
            protectionUrl: $preview ? null : route('projects.settings', ['project' => $environment->project, 'section' => 'environments'], false),
            rateLimitUpdate: array_values($approvedEdges
                ->sortBy('name')
                ->reject(static fn (Server $server): bool => $server->supportsDaemonFeature(DaemonFeature::RateLimit))
                ->map(static fn (Server $server): string => $server->name)
                ->all()),
            botCheckUpdate: array_values($approvedEdges
                ->sortBy('name')
                ->reject(static fn (Server $server): bool => $server->supportsDaemonFeature(DaemonFeature::BotCheck))
                ->map(static fn (Server $server): string => $server->name)
                ->all()),
        );
    }

    /**
     * The zone of a name before its first DNS check found the real one:
     * the last two labels, three under a common second-level suffix
     * (`shop.example.co.uk` → `example.co.uk`).
     */
    private static function guessZone(string $hostname): string
    {
        $labels = explode('.', $hostname);
        $suffix = implode('.', array_slice($labels, -2));
        $take = count($labels) > 2 && in_array($suffix, self::SECOND_LEVEL, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$take));
    }

    /**
     * The volumes now, then the ones removed with the next deploy (docs/14
     * §9.12), each with the path the running deployment uses when a move
     * to another path is staged.
     *
     * @return list<VolumeData>
     */
    private function volumes(ServiceInstance $instance): array
    {
        $applied = StagedVolumes::appliedPaths($instance);
        $removing = StagedVolumes::pendingRemovals($instance)->load('server');
        $volumes = $instance->volumes->concat($removing);
        // Other services that mount them too (shared volumes, D73), by volume id.
        /** @var array<int, list<string>> $sharedWith */
        $sharedWith = [];

        foreach ($volumes->isEmpty() ? [] : VolumeMount::query()->whereIn('volume_id', $volumes->modelKeys())->with('serviceInstance.service:id,name')->orderBy('id')->get() as $mount) {
            $sharedWith[$mount->volume_id][] = $mount->serviceInstance->service->name;
        }

        // The size the server measured last (disk breakdown); `size_bytes` is never written by a report.
        $sizes = LiveVolumeSizes::of($volumes);
        $database = $instance->service->kind === ServiceKind::Database;
        $volumes->loadMissing(['backupDisabledBy', 'storage.servers.server', 'server']);

        return array_values($volumes->map(static fn (Volume $volume): VolumeData => new VolumeData(
            id: $volume->public_id,
            mountPath: $volume->mount_path,
            sizeBytes: $sizes[$volume->public_id] ?? $volume->size_bytes,
            server: $volume->serverNames(),
            dockerName: $volume->dockerName(),
            serverId: $volume->server?->public_id,
            serverDevice: $volume->server instanceof Server ? DeviceData::fromServer($volume->server) : null,
            serverStatus: $volume->server?->status,
            removing: $volume->removed_at !== null,
            deployedMountPath: isset($applied[$volume->public_id]) && $applied[$volume->public_id] !== $volume->mount_path ? $applied[$volume->public_id] : null,
            sharedWith: $sharedWith[$volume->id] ?? [],
            backupEnabled: $volume->backup_enabled,
            backupTurnedOffBy: $volume->backup_enabled ? null : $volume->backupDisabledBy?->name,
            backupTurnedOffAt: $volume->backup_enabled ? null : $volume->backup_disabled_at,
            backupUrl: $database || $volume->removed_at !== null ? null : route('backups.services.volumes.backup', ['serviceInstance' => $instance, 'volume' => $volume->public_id]),
            storageId: $volume->storage?->public_id,
            storageName: $volume->storage?->name,
            storageType: ServiceStoragePlan::type($volume->storage),
            storageProblem: self::storageProblem($volume),
            sharedStorage: $volume->storage?->isShared() === true && $instance->service->kind->ownsVolumes(),
            severalServers: $volume->onSeveralServers(),
            accessRefusal: match (true) {
                $volume->storage?->isShared() !== true => null,
                $volume->onSeveralServers() => VolumeAccessRules::keepRefusal($instance, $volume),
                default => VolumeAccessRules::refusal($instance, $volume),
            },
        ))->all());
    }

    private static function storageProblem(Volume $volume): ?string
    {
        $state = $volume->server_id === null ? null : $volume->storage?->seenBy($volume->server_id)?->state;

        return $state === null ? null : StorageWords::state($state, $volume->storage->name ?? '', $volume->server->name ?? 'its server', $volume->storage->isNetwork());
    }

    /**
     * Shown above the domains when visitors can't reach the team's edges
     * (D151); only for a service with domains.
     *
     * @param  Collection<int, Server>  $teamEdges
     */
    private function publicEntry(ServiceInstance $instance, User $user, Collection $teamEdges): ?PublicEntryData
    {
        // The team's edges are loaded anyway: only a hidden edge or a public
        // entry being set up (an edge too) costs the overview's queries.
        $relevant = $teamEdges->contains(static fn (Server $server): bool => $server->isHiddenFromInternet()
            || in_array($server->public_entry, [PublicEntryStatus::Checking, PublicEntryStatus::Unreachable], true));

        if ($instance->domains->isEmpty() || ! $relevant) {
            return null;
        }

        $entry = $this->publicEntry->forTeam($instance->team, $user);

        return $entry->shows() ? $entry : null;
    }

    /**
     * @param  Collection<int, Server>  $teamEdges
     * @return list<EdgeServerData>
     */
    private function edges(Collection $teamEdges): array
    {
        return array_values(PublicEdges::prefer($teamEdges)
            ->map(static fn (Server $server): EdgeServerData => new EdgeServerData(
                $server->public_id,
                $server->name,
                $server->status,
                DeviceData::fromServer($server),
                cloudflareTrust: $server->supportsDaemonFeature(DaemonFeature::CloudflareTrust),
                rateLimit: $server->supportsDaemonFeature(DaemonFeature::RateLimit),
            ))
            ->all());
    }

    private function placement(ServiceInstance $instance): ServicePlacementData
    {
        $request = $this->placer->request($instance, $instance->scaling, $instance->activeDeployment, $instance->scaling->replicas);
        $views = $this->placer->servers($instance->team_id, $instance->id);
        [$planned, $planError] = $this->plan($views, $request);
        $servers = Server::query()->where('team_id', $instance->team_id)->get()->keyBy('id');
        $usage = $this->usageNow(array_map(static fn (SchedulableServer $view): int => $view->id, $views));
        $replicas = $instance->active_deployment_id === null ? [] : Placement::query()
            ->where('deployment_id', $instance->active_deployment_id)
            ->groupBy('server_id')
            ->selectRaw('server_id, count(*) as replicas')
            ->pluck('replicas', 'server_id')
            ->all();
        $options = [];

        foreach ($views as $view) {
            $server = $servers->get($view->id);

            if (! $server instanceof Server || ! $view->hasRole(ServerRole::Runtime)) {
                continue;
            }

            $reason = Scheduler::rejection($view, $request);
            $available = $server->availableMemory();
            $options[] = new PlacementServerOptionData(
                id: $server->public_id,
                name: $server->name,
                status: $server->status,
                labels: $server->labels,
                platform: $view->platform,
                eligible: $reason === null,
                reason: $reason === '' ? null : $reason,
                replicas: is_numeric($replicas[$view->id] ?? null) ? (int) $replicas[$view->id] : 0,
                planned: $planned[$view->id] ?? 0,
                device: DeviceData::fromServer($server),
                location: ServerLocations::for($server),
                cpus: $view->cpus,
                memoryMb: $view->memoryMb,
                reservedMemoryMb: $view->reservedMemoryMb,
                cpuInUse: isset($usage[$view->id]['cpu']) && $view->cpus !== null ? round($usage[$view->id]['cpu'] / 100 * $view->cpus, 2) : null,
                memoryInUseMb: $usage[$view->id]['memory'] ?? ($available !== null && $view->memoryMb !== null ? max(0, $view->memoryMb - $available[0]) : null),
                freeMemoryMb: Scheduler::freeMemory($view),
                limitCpus: $view->allocatedCpus,
                limitMemoryMb: $view->limitMemoryMb,
                allowPreviews: $server->allow_previews,
                allowProduction: $server->allow_production,
            );
        }

        $pinned = $request->pinnedServerId === null ? null : $servers->get($request->pinnedServerId);

        return new ServicePlacementData(
            servers: $options,
            issue: $instance->placement_issue,
            environmentKind: $instance->environment->kind->value,
            planError: $planError,
            stateful: $request->stateful,
            pinnedServer: $pinned instanceof Server ? $pinned->name : null,
            measuredMemoryMb: $this->placer->measuredMemory([$instance->id])[$instance->id] ?? null,
            replicaMemoryMb: config()->integer('launchroom.scheduling.replica_memory_mb'),
        );
    }

    /**
     * What the scheduler would do with draft scaling settings: nothing is
     * placed, pinned or saved (Settings → Scaling's live preview).
     */
    public function preview(ServiceInstance $instance, ScalingSettings $scaling): ScalingPreviewData
    {
        $instance->loadMissing(['activeDeployment']);
        $request = $this->placer->request($instance, $scaling, $instance->activeDeployment, $scaling->replicas);
        $views = $this->placer->servers($instance->team_id, $instance->id);
        [$planned, $error] = $this->plan($views, $request);
        $ids = Server::query()->where('team_id', $instance->team_id)->pluck('public_id', 'id');
        $servers = [];

        foreach ($views as $view) {
            $publicId = $ids->get($view->id);

            if (! is_string($publicId) || ! $view->hasRole(ServerRole::Runtime)) {
                continue;
            }

            $reason = Scheduler::rejection($view, $request);
            $servers[] = new PlacementPreviewServerData($publicId, $reason === null, $reason === '' ? null : $reason, $planned[$view->id] ?? 0);
        }

        return new ScalingPreviewData($servers, $error);
    }

    /**
     * @param  list<SchedulableServer>  $views
     * @return array{array<int, int>, ?string} replicas per server id, or why it doesn't fit
     */
    private function plan(array $views, PlacementRequest $request): array
    {
        try {
            $plan = Scheduler::place($views, $request);
        } catch (PlacementFailed $failed) {
            return [[], $failed->getMessage()];
        }

        $counts = [];

        foreach ($plan->serverIds as $id) {
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        return [$counts, null];
    }

    /**
     * What each server really uses now: CPU (percent of its cores) and
     * memory from its latest per-minute sample.
     *
     * @param  list<int>  $serverIds
     * @return array<int, array{cpu?: float, memory?: int}>
     */
    private function usageNow(array $serverIds): array
    {
        if ($serverIds === []) {
            return [];
        }

        $usage = [];
        $rows = DB::table('server_metric_samples')
            ->whereIn('server_id', $serverIds)
            ->where('resolution', 1)
            ->where('at', '>=', LatestSample::cutoff(CarbonImmutable::now()))
            ->orderBy('at')
            ->get(['server_id', 'cpu_pct', 'mem_used_mb']);

        foreach ($rows as $row) {
            $id = is_numeric($row->server_id) ? (int) $row->server_id : 0;
            // Later minutes win.
            $usage[$id] = array_filter([
                'cpu' => is_numeric($row->cpu_pct) ? (float) $row->cpu_pct : null,
                'memory' => is_numeric($row->mem_used_mb) ? (int) $row->mem_used_mb : null,
            ], static fn (int|float|null $value): bool => $value !== null);
        }

        return $usage;
    }

    /**
     * Variable keys the service sees in this environment's intent (for
     * "referenced in code but not defined").
     *
     * @return list<string>
     */
    private function definedKeys(EnvironmentSpec $environment, ?ServiceSpec $service): array
    {
        if (! $service instanceof ServiceSpec) {
            return [];
        }

        // Own, shared opt-ins, connections (a worker's app's too) and branch rows.
        $keys = array_map(static fn (VariableSpec $variable): string => $variable->key, $environment->variablesInPrecedence($service));

        return array_values(array_unique($keys));
    }

    private function source(ServiceInstance $instance): ServiceSourceData
    {
        $service = $instance->service;
        $source = $service->source;
        $environmentBranch = $instance->environment->triggers->branch;

        return match (true) {
            $source instanceof GitSource => new ServiceSourceData(
                type: ServiceSourceType::Git,
                repository: $source->fullName,
                rootDirectory: $source->rootDirectory,
                branch: $instance->branch_override ?? $environmentBranch,
                branchOverride: $instance->branch_override,
                environmentBranch: $environmentBranch,
                parentName: $service->parent?->name,
                provider: $source->provider,
            ),
            $source instanceof ImageSource => new ServiceSourceData(type: ServiceSourceType::Image, image: $source->reference),
            $source instanceof DatabaseSource => new ServiceSourceData(
                type: ServiceSourceType::Database,
                engine: $source->engine,
                // This environment's own major version after an upgrade here (D148).
                version: $instance->databaseSource()->version ?? $source->version,
                versions: $this->engines->for($source->engine)->versions(),
            ),
            $source instanceof BucketSource => new ServiceSourceData(
                type: ServiceSourceType::Bucket,
                version: $source->version,
                storageEngine: $source->engine,
                buckets: $source->buckets,
            ),
            default => new ServiceSourceData(type: $source->type()),
        };
    }

    private function configFile(Environment $environment, Service $service): ?ManagedByFileData
    {
        $record = EnvironmentConfigFile::query()->where('environment_id', $environment->id)->first();

        return ManagedByFileData::for($record, $service->public_id, fn (?int $line): ?string => $record instanceof EnvironmentConfigFile
            ? $this->configLinks->url($service->project, $record->repository, $record->commit_sha, $record->path, $line)
            : null);
    }
}
