<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\AmbassadorSpec;
use App\Data\Protocol\V1\BucketMirrorSpec;
use App\Data\Protocol\V1\CronRequestSpec;
use App\Data\Protocol\V1\HealthSpec;
use App\Data\Protocol\V1\HibernationGroupSpec;
use App\Data\Protocol\V1\ImageFacts;
use App\Data\Protocol\V1\MeshAllowRule;
use App\Data\Protocol\V1\NetworkSpec;
use App\Data\Protocol\V1\NextBuildInfo;
use App\Data\Protocol\V1\RouteSpec;
use App\Data\Protocol\V1\RouteStatic;
use App\Data\Protocol\V1\StaticOutput;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Protocol\V1\StorageSpec;
use App\Data\Protocol\V1\VolumeSpec;
use App\Data\Protocol\V1\WorkloadSpec;
use App\Data\Services\BucketSettings;
use App\Data\Services\BucketSource;
use App\Data\Services\ConfigFile;
use App\Data\Services\CronRequest;
use App\Data\Services\CronRequestHeader;
use App\Data\Services\DatabaseSource;
use App\Data\Services\DeploySettings;
use App\Data\Services\HealthcheckSettings;
use App\Data\Services\ScheduleSettings;
use App\Data\Services\TmpfsMount;
use App\Data\Specs\DomainSpec;
use App\Data\Specs\ServiceSpec;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Drivers\DatabaseEngines\Meilisearch;
use App\Drivers\StorageEngines\StorageEngines;
use App\Enums\DaemonTaskPurpose;
use App\Enums\DaemonTaskType;
use App\Enums\DatabaseEngine;
use App\Enums\DeploymentPurpose;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\DomainKind;
use App\Enums\EnvironmentKind;
use App\Enums\HealthcheckType;
use App\Enums\NodeStateField;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Enums\WorkloadCapability;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\Backups\WalArchive;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Backups\PointInTimeRecovery;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Holds\Holds;
use App\Services\Holds\LatestCopyHolds;
use App\Services\Holds\MoveHolds;
use App\Services\Holds\StorageMoveHolds;
use App\Services\Ingress\EdgeServers;
use App\Services\Moves\HandoverServices;
use App\Services\Previews\PreviewRoutes;
use App\Services\Previews\PreviewUrls;
use App\Services\Security\WafRoutes;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StorageClaims;
use App\Support\Cron\CronGrammar;
use App\Support\Cron\CronRequestRules;
use App\Support\Crypto\CronRequestHeaderSealer;
use App\Support\Crypto\WorkloadEnvSealer;
use App\Support\Deployments\EffectiveDeploy;
use App\Support\Ingress\DomainRoute;
use App\Support\Ingress\RouteId;
use App\Support\Protocol\Limits;
use App\Support\Variables\SystemVariables;
use Closure;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Computes the networks, volumes, workloads and routes of one server's
 * NodeState from its placements (docs/02 §2 step 4).
 *
 * - Workloads come from the deployment's revision (immutable), its image and
 *   its encrypted env snapshot, sealed per (server, workload); build summary
 *   defaults fill unset port/health/start command (EffectiveDeploy).
 * - Routes (edge servers) come from the environment's last applied revision:
 *   domains apply on Deploy without a new deployment. Every edge routes every
 *   service of the team (multi-edge, docs/05 §4): upstreams are this server's
 *   workloads of the active deployment plus draining ones (the daemon prefers
 *   serving ones) and replicas on other servers through their mesh-published
 *   port (MeshLinks; skipped while a replica has none). EdgeRouting
 *   then applies DNS-01 wildcard certificates and HSTS.
 * - Static sites (D149, StaticSites): edges keep the files of the team's
 *   static deployments; a service whose active deployment is static is
 *   routed to its files (`static`, no upstreams) with every domain rule.
 * - Lifecycle (docs/04 §8): how a workload stops (stop timeout for every
 *   kind), the probe's Host and expectation (OD3), the liveness restart
 *   (OD2), capabilities for images that start as root (OD10) and the owner
 *   of a fresh volume for images that don't (G76).
 *
 * Queries are fixed in number (eager loading); no N+1 over placements.
 */
final readonly class NodeStateContent
{
    public function __construct(
        private ProjectKeyring $keyring,
        private DatabaseEngines $engines,
        private StorageEngines $storage,
        private PreviewUrls $previewUrls,
        private EdgeRouting $edgeRouting,
        private MeshLinks $meshLinks,
        private MeshReadiness $meshReadiness,
        private PointInTimeRecovery $pointInTime,
        private WafRoutes $waf,
        private HibernationGroups $hibernation,
        private StaticSites $staticSites,
        private EdgeAssets $edgeAssets,
        private BucketStandbys $standbys,
        private DeclaredStorages $storages,
        private StorageClaims $claims,
    ) {}

    /**
     * @return array{networks: list<NetworkSpec>, volumes: list<VolumeSpec>, storages: list<StorageSpec>, workloads: list<WorkloadSpec>, routes: list<RouteSpec>, ambassadors: list<AmbassadorSpec>, meshAllow: list<MeshAllowRule>, hibernation: list<HibernationGroupSpec>, cronRequests: list<CronRequestSpec>, staticSites: list<StaticSiteSpec>, bucketMirrors: list<BucketMirrorSpec>}
     */
    public function for(Server $server): array
    {
        $placements = Placement::query()
            ->where('server_id', $server->id)
            ->with([
                'deployment.revision',
                'deployment.environment.project',
                'serviceInstance.service',
                'serviceInstance.allVolumes.storage',
                'serviceInstance.environment.lastAppliedRevision',
            ])
            ->orderBy('id')
            ->get();

        $networks = [];
        $volumes = [];
        $workloads = [];
        $cronRequests = [];
        $previews = new PreviewRoutes($this->previewUrls, $server);
        $links = $this->meshLinks->for($server, array_values($placements->all()));
        $held = Holds::instanceIds();
        // Volumes of other services that workloads here mount too (D73).
        $sharedVolumes = $this->sharedVolumes($server, $placements);
        /** @var array<string, string> $sharedOwners volume id => owner service id */
        $sharedOwners = [];

        foreach ($placements as $placement) {
            // A stopped service runs nothing (D68); held ones wait for their hold to end (docs/14 §5.1).
            if (isset($held[$placement->service_instance_id]) || $placement->serviceInstance->stopped_at !== null) {
                continue;
            }

            // Created once, with its mesh port (MeshLinks::for, awaitingPort).
            if (in_array($placement->workload_id, $links['awaitingPort'], true)) {
                continue;
            }

            // A request-path cron runs no container: launchroomd requests its app's path (D139).
            if ($this->requestsPath($placement)) {
                $cron = $this->cronRequest($server, $placement);

                if ($cron instanceof CronRequestSpec) {
                    $cronRequests[] = $cron;
                }

                continue;
            }

            $workload = $this->workload($server, $placement, $previews, $links['publish'][$placement->workload_id] ?? null, $sharedVolumes, $links['publishExtra'][$placement->workload_id] ?? []);

            if (! $workload instanceof WorkloadSpec) {
                continue;
            }

            $workloads[] = $workload;
            $environment = $placement->deployment->environment;
            $networks[$environment->networkId()] ??= NetworkSpec::of($environment);

            // Previews sharing a base database also join the base network.
            foreach ($placement->deployment->revision === null ? [] : $previews->sharedNetworks($placement->deployment->revision->spec) as $shared) {
                $networks[$shared['network']->id] ??= $shared['network'];
            }

            // Declared when a workload here mounts it (a staged removal stays
            // while the deployment that mounts it runs, docs/14 §9.12).
            foreach ($placement->serviceInstance->allVolumes as $volume) {
                if ($volume->isOn($server->id) && in_array($volume->public_id, array_column($workload->mounts ?? [], 'volume'), true)) {
                    $volumes[$volume->public_id] = VolumeSpec::of($volume);
                }
            }

            foreach ($workload->mounts ?? [] as $mount) {
                $volume = $sharedVolumes[$mount['volume']] ?? null;

                if ($volume instanceof Volume && $volume->service_instance_id !== $placement->service_instance_id) {
                    $volumes[$volume->public_id] ??= VolumeSpec::of($volume);
                    $sharedOwners[$volume->public_id] = $volume->serviceInstance->service->public_id;
                }
            }
        }

        // Standby copies of Bucket services kept here (D160): a second
        // workload of the instance on its own copy of the bucket's volume,
        // reachable only from the primary's server over the mesh.
        $served = $workloads;
        $copyAllow = [];

        foreach ($this->standbys->copiesOn($server, $held) as $copy) {
            $placement = $copy['placement'];
            $workload = $this->workload($server, $placement, $previews, $copy['meshPort'], standby: true);

            if (! $workload instanceof WorkloadSpec) {
                continue;
            }

            $workloads[] = $workload;
            $copyAllow[] = $copy['allow'];
            $environment = $placement->deployment->environment;
            $networks[$environment->networkId()] ??= NetworkSpec::of($environment);

            foreach ($placement->serviceInstance->allVolumes as $volume) {
                if (in_array($volume->public_id, array_column($workload->mounts ?? [], 'volume'), true)) {
                    // The copy is on this server's built-in disk, wherever the bucket's own files are (D170).
                    $volumes[$volume->public_id] ??= new VolumeSpec($volume->public_id, $volume->derivedDockerName());
                }
            }
        }

        // A release command mounts the service's volumes (G62): declared here
        // while it waits or runs, also before the service's first workload.
        foreach ($this->releaseVolumes($server) as $volume) {
            $volumes[$volume->public_id] ??= VolumeSpec::of($volume);
        }

        // A volume mounted by workloads of several services names its owner (D73).
        foreach ($sharedOwners as $id => $owner) {
            $volumes[$id] = new VolumeSpec($id, $volumes[$id]->name, $owner, $volumes[$id]->storage);
        }

        // A service moving here is held while its volumes are copied in: they
        // exist before it runs (docs/14 §13.2).
        foreach (MoveHolds::preparedVolumes($server->id) as $volume) {
            $volumes[$volume->public_id] ??= VolumeSpec::of($volume);
        }

        // The other end of such a move reads them here until they are copied (D170).
        foreach (MoveHolds::sourceVolumes($server->id) as $volume) {
            $volumes[$volume->id] ??= $volume;
        }

        // A stopped or held service keeps its data: launchroomd only backs up,
        // restores and copies volumes this state declares (docs/03 §14).
        foreach ($this->deployedVolumes($server, $volumes) as $volume) {
            $volumes[$volume->public_id] ??= VolumeSpec::of($volume);
        }

        // The data of a service that moves to another storage stays declared
        // while the service is held (D170): the copy reads it from there.
        foreach (StorageMoveHolds::declaredVolumes($server->id) as $volume) {
            $volumes[$volume->public_id] ??= VolumeSpec::of($volume);
        }

        // Given up for another server, although the records still name this one (docs/14 §13.8).
        foreach (HandoverServices::withheld($server->id)['volumes'] as $withheld) {
            unset($volumes[$withheld]);
        }

        ksort($volumes);
        $edge = $server->hasRole(ServerRole::Edge);
        // Static deployments whose files the edges keep (D149).
        $static = $edge ? $this->staticSites->deployments($server->team_id) : [];
        // The hashed files of apps in containers (D171).
        $assets = $edge && FeatureGate::accepts($server, NodeStateField::RouteAssets) ? $this->edgeAssets->deployments($server->team_id) : [];
        $sites = $this->staticSites->specs($static, $assets);
        $routes = $edge ? $this->waf->apply($this->edgeRouting->apply($this->routes($server, array_values($placements->all()), $served, $previews, $static, $held, $assets, array_fill_keys(array_column($sites, 'id'), true)), $server), $server) : [];

        return [
            'networks' => array_values($networks),
            'volumes' => $this->claims->on($server, array_values($volumes)),
            'storages' => $this->storages->for($server),
            'workloads' => $workloads,
            'routes' => $routes,
            // Only listeners on networks this state declares (a workload that
            // can't be rendered yet doesn't declare its network).
            'ambassadors' => array_values(array_filter($links['ambassadors'], static fn (AmbassadorSpec $ambassador): bool => isset($networks[$ambassador->network]))),
            'meshAllow' => [...$links['meshAllow'], ...$copyAllow],
            // What may hibernate here (docs/24 §4.1); a standby copy never does.
            'hibernation' => $this->hibernation->for($server, $placements, $served, $routes),
            'cronRequests' => $cronRequests,
            'staticSites' => $sites,
            // Copies this server keeps in sync (D160).
            'bucketMirrors' => $this->standbys->mirrorsFrom($server, $served),
        ];
    }

    /**
     * Volumes on $server of services with a running version that none of
     * their workloads here declared, because they are stopped or held. One
     * added since the last deployment isn't on the server yet.
     *
     * @param  array<string, VolumeSpec>  $declared
     * @return list<Volume>
     */
    private function deployedVolumes(Server $server, array $declared): array
    {
        $volumes = Volume::query()
            ->onServer($server->id)
            ->whereNull('removed_at')
            ->whereNull('pending_at')
            ->whereNotIn('public_id', array_keys($declared))
            ->whereHas('serviceInstance', static fn (Builder $instance) => $instance->whereNull('removed_at')->whereNotNull('active_deployment_id'))
            ->with(['storage', 'serviceInstance.service', 'serviceInstance.activeDeployment.revision'])
            ->orderBy('id')
            ->get();

        // Of several servers only the one that gets its tasks: while another
        // declares it too, a restore would count it as in use.
        return array_values($volumes->filter(static fn (Volume $volume): bool => (! $volume->onSeveralServers() || $volume->taskServer()?->id === $server->id) && isset($volume->serviceInstance->activeDeployment?->revision?->spec->service($volume->serviceInstance->service->public_id)?->volumes[$volume->public_id]))->all());
    }

    private function requestsPath(Placement $placement): bool
    {
        $spec = $placement->deployment->revision?->spec->service($placement->serviceInstance->service->public_id);

        return $spec !== null && $spec->kind === ServiceKind::Cron && $spec->deploy->schedule?->request instanceof CronRequest;
    }

    /**
     * A request-path cron (D139): only its serving placement, only for
     * servers with `cronRequest` (the placer never puts one elsewhere).
     * Header values get the cron's variables (`${CRON_SECRET}`) and are
     * sealed to the server, bound to the cron's workload id; a value that
     * resolves to something launchroomd would refuse leaves the cron out.
     * The Host header is its app's primary domain, as health probes send.
     */
    private function cronRequest(Server $server, Placement $placement): ?CronRequestSpec
    {
        $deployment = $placement->deployment;
        $instance = $placement->serviceInstance;
        $revision = $deployment->revision?->spec;
        $spec = $revision?->service($instance->service->public_id);
        $schedule = $spec?->deploy->schedule;
        $request = $schedule?->request;

        if ($placement->role !== WorkloadRole::Serving || $spec === null || $spec->parentId === null || ! $schedule instanceof ScheduleSettings || ! $request instanceof CronRequest || ! FeatureGate::accepts($server, NodeStateField::CronRequests)) {
            return null;
        }

        $sealed = null;

        if ($request->headers !== []) {
            if ($deployment->env_snapshot === null) {
                return null;
            }

            $env = $this->keyring->decryptSnapshot($deployment->environment->project, $deployment->public_id, $deployment->env_snapshot);
            $headers = [];

            foreach ($request->headers as $header) {
                $value = CronRequestRules::resolve($header->value, $env);

                if ($value === null) {
                    Log::warning('Request-path cron left out: a header value is not a valid header after its variables were filled in', ['workload' => $placement->workload_id, 'header' => $header->name]);

                    return null;
                }

                $headers[$header->name] = $value;
            }

            $sealed = CronRequestHeaderSealer::seal($server->sealing_public_key, $server->public_id, $placement->workload_id, $headers);
        }

        $parent = $revision->service($spec->parentId);

        return new CronRequestSpec(
            id: $placement->workload_id,
            service: $instance->service->public_id,
            environment: $deployment->environment->public_id,
            deployment: $deployment->public_id,
            target: $spec->parentId,
            method: $request->method->value,
            path: $request->path,
            schedule: [
                'cron' => CronGrammar::expand($schedule->cron),
                'timeZone' => $schedule->timeZone,
                ...($schedule->timeoutSeconds !== null && FeatureGate::accepts($server, NodeStateField::CronRequestTimeout) ? ['timeoutSeconds' => $schedule->timeoutSeconds] : []),
            ],
            host: $parent === null ? null : SystemVariables::primaryDomain($parent),
            sealedHeaders: $sealed,
            // Stable per deployment and secret-free: a hash of the env ciphertext and the header names.
            headersFingerprint: $sealed === null ? null : hash('sha256', ($deployment->env_snapshot ?? '').'|'.implode(',', array_map(static fn (CronRequestHeader $header): string => $header->name.'='.hash('sha256', $header->value), $request->headers))),
        );
    }

    /**
     * @param  array<string, Volume>  $shared  volumes of other services, by public id ({@see sharedVolumes})
     * @param  list<array{target: int, port: int}>  $meshExtra  its private ports' mesh ports (D137)
     * @param  bool  $standby  a Bucket service's standby copy (D160, BucketStandbys): it mounts
     *                         the bucket's volumes on this server although they live elsewhere,
     *                         joins its environment network without an alias and is published
     *                         on the mesh only
     */
    private function workload(Server $server, Placement $placement, PreviewRoutes $previews, ?int $meshPort, array $shared = [], array $meshExtra = [], bool $standby = false): ?WorkloadSpec
    {
        $deployment = $placement->deployment;
        $instance = $placement->serviceInstance;
        $spec = $deployment->revision?->spec->service($instance->service->public_id);

        if ($spec === null || $deployment->image === null || $deployment->env_snapshot === null) {
            return null;
        }

        $environment = $deployment->environment;
        $effective = EffectiveDeploy::for($spec, $deployment);
        $env = [...$effective->envDefaults, ...$this->keyring->decryptSnapshot($environment->project, $deployment->public_id, $deployment->env_snapshot)];
        $port = $effective->port;
        $source = $spec->source();

        $mounts = [];
        $owner = $source instanceof DatabaseSource || $source instanceof BucketSource ? null : $this->initOwner($deployment->imageFacts());

        // Mount paths come from the deployment's revision, so a changed path
        // or a removal applies with the next deploy (staged, docs/14 §9.12).
        // A volume the revision doesn't know (added after it) keeps its
        // current path; a removed one it doesn't know is left out. A database
        // mounts exactly what its revision records: during a major upgrade
        // the old and the new version run side by side, each on its own
        // volume, and a volume still pending for the switch is the new
        // version's only (D148).
        foreach ($instance->allVolumes as $volume) {
            $recorded = $spec->volumes[$volume->public_id] ?? null;

            if ((! $volume->isOn($server->id) && ! $standby) || ($recorded === null && ($volume->removed_at !== null || $volume->pending_at !== null || $source instanceof DatabaseSource))) {
                continue;
            }

            // Never two servers on one database or Bucket, whatever the records say (fail closed).
            if ($volume->onSeveralServers() && ($source instanceof DatabaseSource || $source instanceof BucketSource)) {
                Log::warning('Workload left out: its data is for several servers', ['workload' => $placement->workload_id, 'volume' => $volume->public_id, 'server' => $server->public_id]);

                return null;
            }

            $mounts[] = [
                'volume' => $volume->public_id,
                'target' => $recorded->mountPath ?? $volume->mount_path,
                // An image that runs as another user gets a fresh volume it
                // can write to (launchroomd chowns it once while empty).
                ...($owner === null ? [] : ['initOwner' => $owner]),
            ];
        }

        // Volumes of other services (D73), as the revision recorded them. A
        // workload runs only with all of them: one that is missing, belongs
        // to another environment or service, lives on another server, or a
        // server that can't share volumes keeps the workload out (fail
        // closed; placement co-locates them, App\Services\Deployments\Placer).
        foreach ($spec->volumes as $id => $recorded) {
            if ($recorded->sharedFrom === null) {
                continue;
            }

            if ($standby) {
                return null;
            }

            $volume = $shared[(string) $id] ?? null;

            if (! $volume instanceof Volume
                || $volume->serviceInstance->environment_id !== $instance->environment_id
                || $volume->serviceInstance->service->public_id !== $recorded->sharedFrom
                || ! $volume->isOn($server->id)
                || ! FeatureGate::accepts($server, NodeStateField::SharedVolume)) {
                Log::warning('Workload left out: its shared volume is not usable on this server', ['workload' => $placement->workload_id, 'volume' => (string) $id, 'server' => $server->public_id]);

                return null;
            }

            $mounts[] = ['volume' => $volume->public_id, 'target' => $recorded->mountPath];
        }

        // An explicit entrypoint (Compose imports, docs/17) replaces the image's; the start command is its args.
        $argv = $effective->processArgv($source instanceof DatabaseSource ? null : $spec->deploy->entrypoint);
        $wal = $this->walArchive($server, $placement, $source, $mounts, $argv);
        $stop = $this->databaseStop($server, $source, $argv);

        if ($stop !== null && $source instanceof DatabaseSource) {
            $argv['command'] = $this->engines->for($source->engine)->entrypoint();
        }

        $stop ??= $this->processStop($server, $spec, $deployment, $source);

        // Scheduled cron services (docs/04 §1): created, started by launchroomd
        // at every due minute, never restarted.
        $schedule = $spec->kind === ServiceKind::Cron && $spec->deploy->schedule instanceof ScheduleSettings && FeatureGate::accepts($server, NodeStateField::WorkloadSchedule)
            ? [
                'cron' => CronGrammar::expand($spec->deploy->schedule->cron),
                'timeZone' => $spec->deploy->schedule->timeZone,
                // Older servers run without a timeout (D131).
                ...($spec->deploy->schedule->timeoutSeconds !== null && FeatureGate::accepts($server, NodeStateField::WorkloadScheduleTimeout)
                    ? ['timeoutSeconds' => $spec->deploy->schedule->timeoutSeconds]
                    : []),
            ]
            : null;

        if ($schedule !== null) {
            $port = null;
        }

        return new WorkloadSpec(
            id: $placement->workload_id,
            service: $instance->service->public_id,
            environment: $environment->public_id,
            deployment: $deployment->public_id,
            image: $deployment->image,
            sealedEnv: WorkloadEnvSealer::seal($server->sealing_public_key, $server->public_id, $placement->workload_id, $env),
            // Stable per deployment and secret-free: a hash of the ciphertext.
            envFingerprint: hash('sha256', $deployment->env_snapshot),
            cpus: $spec->scaling->cpus,
            memoryMb: $spec->scaling->memoryMb,
            pids: $spec->scaling->pids(),
            networks: $standby
                // Apps on this server never reach the copy by the service's name.
                ? [['network' => $environment->networkId(), 'aliases' => []]]
                : [
                    ['network' => $environment->networkId(), 'aliases' => [$spec->slug]],
                    ...array_map(static fn (array $shared): array => ['network' => $shared['network']->id, 'aliases' => $shared['aliases']], $previews->sharedNetworks($deployment->revision->spec)),
                ],
            role: $placement->role->value,
            command: $argv['command'],
            args: $wal['args'] ?? $argv['args'],
            port: $port,
            health: $port === null ? null : $this->health($server, $effective->healthcheck, $spec, $source, $port),
            capabilities: match (true) {
                $source instanceof DatabaseSource => $this->engines->for($source->engine)->capabilities(),
                $source instanceof BucketSource => $this->storage->for($source->engine)->capabilities(),
                default => $this->appCapabilities($spec->deploy->capabilities, $deployment),
            },
            mounts: $mounts === [] ? null : $mounts,
            restart: $schedule !== null ? 'no' : 'unless-stopped',
            drainUntil: $placement->role === WorkloadRole::Draining && $placement->drain_until !== null
                ? $placement->drain_until->toImmutable()->utc()->format('Y-m-d\TH:i:s\Z')
                : null,
            publishOnMesh: $port === null ? null : $meshPort,
            shipLogs: ! $standby && $environment->retainsRuntimeLogs(),
            walArchive: $wal['spec'] ?? null,
            walArchiveFingerprint: $wal['fingerprint'] ?? null,
            stop: $stop,
            schedule: $schedule,
            files: $this->files($spec->deploy->files, $source),
            // D130; FeatureGate drops them for servers without runtimeOptions.
            shmSizeMb: $spec->deploy->shmSizeMb,
            tmpfs: $source instanceof DatabaseSource || $spec->deploy->tmpfs === [] ? null : array_map(static fn (TmpfsMount $tmpfs): array => ['target' => $tmpfs->target, 'sizeMb' => $tmpfs->sizeMb], $spec->deploy->tmpfs),
            user: $source instanceof DatabaseSource ? null : $spec->deploy->user,
            publishOnMeshExtra: $standby || $port === null || $meshPort === null || $meshExtra === [] ? null : $meshExtra,
            buckets: $source instanceof BucketSource ? $this->buckets($source) : null,
            meilisearch: $source instanceof DatabaseSource && $source->engine === DatabaseEngine::Meilisearch ? [
                'port' => $this->engines->for($source->engine)->port(),
                'masterKeyEnv' => 'MEILI_MASTER_KEY',
                'keys' => Meilisearch::keys(),
            ] : null,
        );
    }

    /**
     * A Bucket service's buckets (D144): launchroomd creates them through
     * the S3 API on the container's own address with the root keys from its
     * sealed env. Without buckets nothing is rendered.
     *
     * @return array{port: int, accessKeyEnv: string, secretKeyEnv: string, region: string, buckets: list<array{name: string, public?: bool}>}|null
     */
    private function buckets(BucketSource $source): ?array
    {
        if ($source->buckets === []) {
            return null;
        }

        $driver = $this->storage->for($source->engine);

        return [
            'port' => $driver->port(),
            'accessKeyEnv' => $driver->accessKeyEnv(),
            'secretKeyEnv' => $driver->secretKeyEnv(),
            'region' => $driver->region(),
            'buckets' => array_map(static fn (BucketSettings $bucket): array => ['name' => $bucket->name, ...($bucket->public ? ['public' => true] : [])], $source->buckets),
        ];
    }

    /**
     * Config files (D65); managed databases have none.
     *
     * @param  list<ConfigFile>  $files
     * @return list<array{path: string, content: string}>|null
     */
    private function files(array $files, mixed $source): ?array
    {
        if ($files === [] || $source instanceof DatabaseSource) {
            return null;
        }

        return array_map(static fn (ConfigFile $file): array => ['path' => $file->path, 'content' => $file->content], $files);
    }

    /**
     * Managed databases stop with their engine's shutdown signal, a 60 s
     * timeout and no init process (D42): the init runs without CAP_KILL and
     * can't signal a server that dropped to its own user, so Docker would
     * stop it uncleanly. Only with the image's entrypoint (which execs the
     * server as PID 1; or the driver's, when the image's starts an init) and
     * for daemons that announced the feature.
     *
     * @param  array{command: list<string>|null, args: list<string>|null}  $argv
     * @return array{signal: string, timeout: string, noInit: bool}|null
     */
    private function databaseStop(Server $server, mixed $source, array $argv): ?array
    {
        if (! $source instanceof DatabaseSource || $argv['command'] !== null
            || ! FeatureGate::accepts($server, NodeStateField::WorkloadStop)) {
            return null;
        }

        $driver = $this->engines->for($source->engine);

        return ['signal' => $driver->stopSignal(), 'timeout' => $driver->stopTimeout(), 'noInit' => true];
    }

    /**
     * Every other service stops with its stop signal and timeout (G30): the
     * service's setting, else the build's hint, else 30 s for workers and
     * crons. A web service without a setting keeps
     * launchroomd's default (10 s, nothing rendered, so its container
     * isn't recreated). Init stays on: it forwards the signal.
     *
     * @return array{signal: string, timeout: string}|null
     */
    private function processStop(Server $server, ServiceSpec $spec, Deployment $deployment, mixed $source): ?array
    {
        if ($source instanceof DatabaseSource || ! FeatureGate::accepts($server, NodeStateField::WorkloadStop)) {
            return null;
        }

        $deploy = $spec->deploy;
        $timeout = $deploy->stopTimeout($spec->kind, $this->stopHint($spec, $deployment));

        if ($spec->kind->isWeb() && $deploy->stopTimeoutSeconds === null && $deploy->stopSignal === null && $timeout === DeploySettings::STOP_TIMEOUT_WEB) {
            return null;
        }

        return ['signal' => $deploy->stopSignal ?? 'SIGTERM', 'timeout' => "{$timeout}s"];
    }

    /**
     * The build's stop timeout for a worker or cron that runs one of its
     * suggested processes (protocol ProcessSuggestion.stopTimeout: a
     * Laravel queue worker or Celery needs 60 s to finish a job). A Next.js
     * app finishes work it started in after() before it exits, so it gets
     * STOP_TIMEOUT_NEXT; from adapter 0.4.0 on, so an update of launchroom
     * recreates no running container.
     */
    private function stopHint(ServiceSpec $spec, Deployment $deployment): ?int
    {
        if (! $spec->kind->requiresParent()) {
            $next = $deployment->plan?->summary?->next;

            return $next instanceof NextBuildInfo && version_compare($next->adapterVersion, '0.4.0', '>=') ? DeploySettings::STOP_TIMEOUT_NEXT : null;
        }

        foreach ($deployment->plan->summary->processes ?? [] as $process) {
            if ($process->name === $spec->slug && $process->stopTimeout !== null) {
                $seconds = $this->seconds($process->stopTimeout);

                return $seconds === null ? null : max(1, min(Limits::STOP_TIMEOUT_SECONDS, $seconds));
            }
        }

        return null;
    }

    /**
     * The probe (docs/04 §8):
     * - http probes send the service's primary domain as Host (with
     *   X-Forwarded-Proto: https), so host allow-lists (Django, Rails)
     *   accept it as they accept visitors (OD3);
     * - the implicit `/` accepts any answer below 500, so an app without a
     *   root route deploys; explicit and preset paths keep 2xx-3xx (OD3);
     * - a replica whose check keeps failing is restarted after the
     *   service's restart time, never a database's (OD2).
     *
     * Servers without the features drop `host` and `restartAfter` (FeatureGate).
     */
    private function health(Server $server, HealthcheckSettings $settings, ServiceSpec $spec, mixed $source, int $port): ?HealthSpec
    {
        // A check on another port (D137): servers without probePort check
        // that the service's own port accepts connections instead.
        if ($settings->port !== null && $settings->port !== $port && ! FeatureGate::accepts($server, NodeStateField::HealthPort)) {
            $settings = new HealthcheckSettings(HealthcheckType::Tcp, '/', '2xx-3xx', $settings->startPeriodSeconds, $settings->intervalSeconds, $settings->timeoutSeconds, $settings->failureThreshold, $settings->restartAfterSeconds);
        } elseif ($settings->port === $port) {
            $settings = HealthcheckSettings::from([...$settings->toArray(), 'port' => null]);
        }

        $health = HealthSpec::fromSettings($settings);

        if (! $health instanceof HealthSpec) {
            return null;
        }

        $http = $health->type === 'http';
        $restartAfter = $source instanceof DatabaseSource ? null : $settings->restartAfter();

        return new HealthSpec(
            $health->type,
            $health->startPeriod,
            $health->interval,
            $health->timeout,
            $health->failureThreshold,
            $health->path,
            $http && $settings->implicitPath() ? '2xx-4xx' : $health->expectStatus,
            $http ? SystemVariables::primaryDomain($spec) : null,
            $restartAfter === null ? null : "{$restartAfter}s",
            $health->port,
        );
    }

    /**
     * The owner a fresh volume gets (G76): the image's user when it is a
     * numeric non-root uid (`1000` or `1000:1000`; a user name can't be
     * resolved here, so it gets none). Unknown facts: none.
     *
     * @return array{uid: int, gid: int}|null
     */
    private function initOwner(?ImageFacts $facts): ?array
    {
        if (! $facts instanceof ImageFacts || $facts->startsAsRoot() || preg_match('/^(\d{1,10})(?::(\d{1,10}))?$/D', (string) $facts->user, $m) !== 1) {
            return null;
        }

        $uid = (int) $m[1];
        $gid = isset($m[2]) ? (int) $m[2] : $uid;

        return $uid > 0 && $uid <= 2_147_483_647 && $gid <= 2_147_483_647 ? ['uid' => $uid, 'gid' => $gid] : null;
    }

    /**
     * Volumes the release commands pinned to this server mount (G62,
     * RunOnceSpec.mounts): their service's own volumes, on this server.
     *
     * @return list<Volume>
     */
    private function releaseVolumes(Server $server): array
    {
        $ids = [];

        $tasks = DaemonTask::query()
            ->where('server_id', $server->id)
            ->where('type', DaemonTaskType::RunOnce->value)
            // Release commands and one-off commands (D105) mount the service's volumes.
            ->whereIn('purpose', [DaemonTaskPurpose::Release->value, DaemonTaskPurpose::CommandRun->value])
            ->open()
            ->get(['id', 'spec']);

        foreach ($tasks as $task) {
            $mounts = $task->spec->mounts ?? null;

            foreach (is_array($mounts) ? $mounts : [] as $mount) {
                if (is_object($mount) && is_string($mount->volume ?? null)) {
                    $ids[$mount->volume] = true;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        return array_values(Volume::query()
            ->where('team_id', $server->team_id)
            ->onServer($server->id)
            ->whereIn('public_id', array_keys($ids))
            ->with('storage')
            ->orderBy('id')
            ->get()
            ->all());
    }

    private function seconds(string $duration): ?int
    {
        if (preg_match('/^(\d{1,6})(ms|s|m|h)$/D', $duration, $m) !== 1) {
            return null;
        }

        return (int) ceil((int) $m[1] * match ($m[2]) {
            'ms' => 0.001,
            's' => 1,
            'm' => 60,
            default => 3600,
        });
    }

    /**
     * Point-in-time recovery (docs/14 §10.2): a serving Postgres workload
     * with an enabled WAL archive archives into its volume (args) and
     * launchroomd ships from there (walArchive). Only for daemons that
     * announced the feature and when the archive directory is in a mount.
     *
     * @param  list<array{volume: string, target: string}>  $mounts
     * @param  array{command: list<string>|null, args: list<string>|null}  $argv
     * @return array{args: list<string>, spec: array<string, mixed>, fingerprint: string}|null
     */
    private function walArchive(Server $server, Placement $placement, mixed $source, array $mounts, array $argv): ?array
    {
        if (! $source instanceof DatabaseSource || $placement->role !== WorkloadRole::Serving || $argv['command'] !== null
            || ! FeatureGate::accepts($server, NodeStateField::WorkloadWalArchive)) {
            return null;
        }

        // The new major version of an upgrade archives only once it serves (D148).
        if ($placement->deployment->purpose === DeploymentPurpose::DatabaseUpgrade && $placement->deployment_id !== $placement->serviceInstance->active_deployment_id) {
            return null;
        }

        $archive = $this->pointInTime->enabledFor($placement->serviceInstance);

        if (! $archive instanceof WalArchive) {
            return null;
        }

        $mountPath = $this->pointInTime->mountPath($source->version);
        $args = $this->pointInTime->archivingArgs($argv['args'], $source->version);

        if ($args === null || ! in_array($mountPath, array_column($mounts, 'target'), true)) {
            return null;
        }

        return ['args' => $args, ...$this->pointInTime->walArchiveSpec($archive, $server, $placement->workload_id, $source->version)];
    }

    /**
     * Every edge routes every service of the team (docs/05 §4, multi-edge):
     * replicas on this server are workload upstreams; replicas on other
     * servers are mesh upstreams through their mesh-published port
     * (App\Actions\Mesh\AllocateMeshPorts allocates it); replicas
     * on servers without a mesh address are skipped. Only launchroomd on a
     * replica's own server knows from one second to the next whether it
     * answers, so of the others only those that do are upstreams (D199). When
     * none does, all stay: the route must not disappear while launchroomd
     * there restarts and hasn't looked at its containers yet.
     * `prefer_local` when every edge of the team runs a replica (each edge
     * then serves from its own; DNS spreads the clients).
     *
     * A service whose active deployment is static (D149) is routed to its
     * files instead, also while its previous containers drain; a held one
     * isn't routed (its maintenance route applies).
     *
     * @param  list<Placement>  $placements  this server's placements
     * @param  list<WorkloadSpec>  $workloads
     * @param  list<Deployment>  $static  the team's static deployments the edges keep (StaticSites)
     * @param  array<int, true>  $held  held instance ids
     * @param  array<int, list<Deployment>>  $assets  deployments whose hashed files the edges keep, by instance (EdgeAssets)
     * @param  array<string, true>  $sites  the sites this state lists
     * @return list<RouteSpec>
     */
    private function routes(Server $server, array $placements, array $workloads, PreviewRoutes $previews, array $static = [], array $held = [], array $assets = [], array $sites = []): array
    {
        $rendered = array_flip(array_map(static fn (WorkloadSpec $workload): string => $workload->id, $workloads));
        $edges = EdgeServers::ids($server->team_id);

        /** @var array<int, array{instance: ServiceInstance, environment: Environment, spec: ServiceSpec, upstreams: list<array{workload: string, port: int}|array{address: string, server?: string}>, local: bool, remote: bool, servers: array<int, true>, static?: RouteStatic}> $byInstance */
        $byInstance = [];
        $skipped = [];

        $remote = $this->remotePlacements($server);

        foreach ([...$placements, ...$this->answering($placements, $remote, 'service_instance_id')] as $placement) {
            $instance = $placement->serviceInstance;
            $routed = $placement->role === WorkloadRole::Draining || $placement->deployment_id === $instance->active_deployment_id
                || $this->rollingHealthy($placement);
            $spec = $instance->environment->lastAppliedRevision?->spec->service($instance->service->public_id);
            $port = $spec === null ? null : EffectiveDeploy::for($spec, $placement->deployment)->port;

            if (! $routed || $spec === null || $port === null) {
                continue;
            }

            $local = $placement->server_id === $server->id;

            // Its containers stop: the maintenance page or the stopped service's page answers.
            if (! $local && (isset($held[$instance->id]) || $instance->stopped_at !== null)) {
                continue;
            }

            $address = $local ? null : MeshLinks::upstreamAddress($placement);

            if ($local ? ! isset($rendered[$placement->workload_id]) : $address === null) {
                if (! $local) {
                    $skipped[] = $placement->workload_id;
                }

                continue;
            }

            $byInstance[$instance->id] ??= ['instance' => $instance, 'environment' => $instance->environment, 'spec' => $spec, 'upstreams' => [], 'local' => false, 'remote' => false, 'servers' => []];
            // `server` names the replica's server in the request trace (docs/23 §5).
            $byInstance[$instance->id]['upstreams'][] = $local ? ['workload' => $placement->workload_id, 'port' => $port] : ['address' => (string) $address, 'server' => $placement->server->public_id];
            $byInstance[$instance->id][$local ? 'local' : 'remote'] = true;
            $byInstance[$instance->id]['servers'][$placement->server_id] = true;
        }

        $this->warnSkipped($server, $skipped);

        $liveStatic = [];
        // Earlier sites keep serving their hashed assets (RouteStatic.fallback).
        $fallbacks = $this->staticSites->fallbacks($static);

        foreach ($static as $deployment) {
            $instance = $deployment->serviceInstance;
            $output = $deployment->staticOutput();
            $live = $deployment->id === $instance->active_deployment_id;

            // A stopped service serves nothing (D68), a held one its maintenance page.
            if (! $output instanceof StaticOutput || ($deployment->status !== DeploymentStatus::Ready && ! $live) || $instance->stopped_at !== null || isset($held[$instance->id])) {
                continue;
            }

            $serving = new RouteStatic((string) $deployment->static_site, $output->spa, $output->base)->withFallback($fallbacks[$instance->id] ?? []);
            // The immutable deployment URL of a live or staged static deployment.
            $liveStatic[] = ['deployment' => $deployment, 'static' => $serving];
            $spec = $instance->environment->lastAppliedRevision?->spec->service($instance->service->public_id);

            if (! $live || $spec === null) {
                continue;
            }

            // Draining containers of the previous version get no more requests.
            $byInstance[$instance->id] = ['instance' => $instance, 'environment' => $instance->environment, 'spec' => $spec, 'upstreams' => [], 'local' => false, 'remote' => false, 'servers' => [], 'static' => $serving];
        }

        $routes = [];
        // One feature (routeRules) gates every typed routing field (D126-D128).
        $rules = FeatureGate::accepts($server, NodeStateField::RouteRedirect);
        $targets = $this->pathTargets($byInstance);

        foreach ($byInstance as $entry) {
            ['instance' => $instance, 'environment' => $environment, 'spec' => $spec, 'upstreams' => $upstreams, 'local' => $hasLocal, 'remote' => $hasRemote, 'servers' => $servers] = $entry;
            $preferLocal = $hasLocal && $hasRemote && array_diff($edges, array_keys($servers)) === [];

            // Previews are protected (docs/06 §5); unprotectable ones aren't routed.
            $protection = $previews->protectionFor($environment);

            if ($protection === false) {
                continue;
            }

            foreach ($this->routeGroups($spec) as [$canonical, $hosts]) {
                $route = DomainRoute::withRules(DomainRoute::serving(
                    RouteId::forDomain($canonical->id),
                    $canonical->hostname,
                    $hosts,
                    onDemand: $canonical->kind === DomainKind::Custom,
                    indexed: $environment->kind === EnvironmentKind::Production,
                    upstreams: $upstreams,
                    protection: $protection,
                    loadBalancing: $preferLocal ? 'prefer_local' : null,
                    service: $instance->public_id,
                    static: $entry['static'] ?? null,
                    assets: $this->edgeAssets->route($assets[$instance->id] ?? [], $sites, $instance->active_deployment_id),
                ), $canonical, $targets($environment), $rules);

                if ($route instanceof RouteSpec) {
                    $routes[$canonical->hostname] = $route;
                }
            }
        }

        // Stopped services (D68): their domains answer with the edge's
        // "stopped" page instead of "no app at this address", also while a
        // Start brings them back (until the new version is routed).
        if (FeatureGate::accepts($server, NodeStateField::RouteStopped)) {
            foreach ($this->stoppedInstances($server, array_keys($byInstance)) as $instance) {
                $spec = $instance->environment->lastAppliedRevision?->spec->service($instance->service->public_id);
                $protection = $previews->protectionFor($instance->environment);

                if ($spec === null || $protection === false) {
                    continue;
                }

                foreach ($this->routeGroups($spec) as [$canonical, $hosts]) {
                    $route = isset($routes[$canonical->hostname]) ? null : DomainRoute::withRules(DomainRoute::stopped(
                        RouteId::forDomain($canonical->id),
                        $canonical->hostname,
                        $hosts,
                        onDemand: $canonical->kind === DomainKind::Custom,
                        indexed: $instance->environment->kind === EnvironmentKind::Production,
                        service: $instance->public_id,
                    ), $canonical, [], $rules);

                    if ($route instanceof RouteSpec) {
                        $routes[$canonical->hostname] = $route;
                    }
                }
            }
        }

        // Apps held while Copy latest data replaces their database (D145)
        // or while their database is upgraded (D148): their domains that
        // already point here answer with the edge's
        // maintenance page until the copy ended, instead of "no app at this
        // address". A domain still at the old platform gets nothing here.
        if (FeatureGate::accepts($server, NodeStateField::RouteMaintenance)) {
            foreach ($this->maintenanceInstances($server, array_keys($byInstance)) as $instance) {
                $spec = $instance->environment->lastAppliedRevision?->spec->service($instance->service->public_id);
                $protection = $previews->protectionFor($instance->environment);

                if ($spec === null || $protection === false) {
                    continue;
                }

                $live = LatestCopyHolds::liveDomains($instance);

                foreach ($this->routeGroups($spec) as [$canonical, $hosts]) {
                    $route = isset($routes[$canonical->hostname]) || ! isset($live[$canonical->id]) ? null : DomainRoute::withRules(DomainRoute::maintenance(
                        RouteId::forDomain($canonical->id),
                        $canonical->hostname,
                        $hosts,
                        onDemand: $canonical->kind === DomainKind::Custom,
                        indexed: $instance->environment->kind === EnvironmentKind::Production,
                        service: $instance->public_id,
                    ), $canonical, [], $rules);

                    if ($route instanceof RouteSpec) {
                        $routes[$canonical->hostname] = $route;
                    }
                }
            }
        }

        // Immutable per-deployment URLs (docs/05 §5); a domain wins a clash.
        $taken = [];

        foreach ($routes as $route) {
            foreach ($route->hosts as $host) {
                $taken[$host] = true;
            }
        }

        $deploymentRoutes = [...$previews->deploymentRoutes($placements, $rendered, $this->answering($placements, $remote, 'deployment_id'), MeshLinks::upstreamAddress(...)), ...$previews->staticDeploymentRoutes($liveStatic)];

        foreach ($deploymentRoutes as $host => $route) {
            if (! isset($taken[$host])) {
                $routes[$host] = $route;
            }
        }

        ksort($routes);

        return array_values($routes);
    }

    /**
     * Where a domain's path rules can send requests (D127): the web
     * services of the same environment by `svc_` id, with their routed
     * upstreams on this edge (none yet: the edge answers 503 for the
     * prefix), or the files of a static one (D149). Memoized per
     * environment for one render.
     *
     * @param  array<int, array{instance: ServiceInstance, environment: Environment, spec: ServiceSpec, upstreams: list<array{workload: string, port: int}|array{address: string, server?: string}>, local: bool, remote: bool, servers: array<int, true>, static?: RouteStatic}>  $byInstance
     * @return Closure(Environment): array<string, array{instance: string, upstreams: list<array{workload: string, port: int}|array{address: string, server?: string}>, static?: RouteStatic}>
     */
    private function pathTargets(array $byInstance): Closure
    {
        $routed = [];

        foreach ($byInstance as $entry) {
            $instance = $entry['instance'];
            $routed[$instance->environment_id][$instance->service->public_id] = [
                'instance' => $instance->public_id,
                'upstreams' => $entry['upstreams'],
                ...(isset($entry['static']) ? ['static' => $entry['static']] : []),
            ];
        }

        $memo = [];

        return static function (Environment $environment) use ($routed, &$memo): array {
            if (isset($memo[$environment->id])) {
                return $memo[$environment->id];
            }

            $targets = [];

            foreach ($environment->lastAppliedRevision->spec->services ?? [] as $serviceId => $service) {
                if ($service->kind->isWeb()) {
                    $targets[(string) $serviceId] = $routed[$environment->id][(string) $serviceId] ?? ['instance' => $service->instanceId, 'upstreams' => []];
                }
            }

            return $memo[$environment->id] = $targets;
        };
    }

    /**
     * The team's stopped instances (D68), and the ones a Start is bringing
     * back that have no routed replica yet ($routed: instances with one).
     *
     * @param  list<int>  $routed
     * @return list<ServiceInstance>
     */
    private function stoppedInstances(Server $server, array $routed): array
    {
        return array_values(ServiceInstance::query()
            ->current()
            ->where('team_id', $server->team_id)
            ->whereNotIn('id', $routed)
            ->where(static fn (Builder $query) => $query
                ->whereNotNull('stopped_at')
                ->orWhereIn('id', Deployment::query()->select('service_instance_id')
                    ->where('trigger', DeploymentTrigger::Start->value)
                    ->unfinished()))
            ->with(['service', 'environment.lastAppliedRevision'])
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * The team's held instances that show the maintenance page
     * ({@see Holds::behindMaintenancePage}), without a routed replica
     * ($routed: instances with one).
     *
     * @param  list<int>  $routed
     * @return list<ServiceInstance>
     */
    private function maintenanceInstances(Server $server, array $routed): array
    {
        $held = Holds::behindMaintenancePage();

        if ($held === []) {
            return [];
        }

        return array_values(ServiceInstance::query()
            ->current()
            ->whereKey($held)
            ->where('team_id', $server->team_id)
            ->whereNotIn('id', $routed)
            ->with(['service', 'environment.lastAppliedRevision'])
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * Placements of the team on other servers that routes may need (active
     * deployment or draining; staged `ready` ones for their immutable URLs),
     * with what routes() and deploymentRoutes() need eager-loaded.
     *
     * @return list<Placement>
     */
    private function remotePlacements(Server $server): array
    {
        return array_values(Placement::query()
            ->where('team_id', $server->team_id)
            ->where('server_id', '!=', $server->id)
            // Never a revoked server's replicas (its mesh address isn't trusted anymore).
            ->whereIn('server_id', Server::query()->select('id')->approved())
            ->whereNotIn('phase', [WorkloadPhase::Removed->value, WorkloadPhase::Hibernating->value])
            ->whereNot(static fn (Builder $query) => $query->where('role', WorkloadRole::Draining->value)->whereIn('phase', [WorkloadPhase::Exited->value, WorkloadPhase::Failed->value]))
            ->where(static fn (Builder $query) => $query
                ->where('role', WorkloadRole::Draining->value)
                ->orWhereIn('deployment_id', ServiceInstance::query()->select('active_deployment_id')->whereNotNull('active_deployment_id'))
                ->orWhere(static fn (Builder $rolling) => $rolling
                    ->where('phase', WorkloadPhase::Healthy->value)
                    ->whereIn('deployment_id', Deployment::query()->select('id')->where('status', DeploymentStatus::HealthChecking->value)->where('hold_traffic', false)))
                ->orWhereIn('deployment_id', Deployment::query()->select('id')->where('status', DeploymentStatus::Ready->value)))
            ->with(['server', 'deployment.revision', 'deployment.environment.project', 'serviceInstance.service', 'serviceInstance.environment.lastAppliedRevision'])
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * The replicas on other servers without those that don't answer, where
     * another replica of the same instance or deployment does (on any server).
     *
     * @param  list<Placement>  $placements  this server's
     * @param  list<Placement>  $remote
     * @param  'service_instance_id'|'deployment_id'  $group
     * @return list<Placement>
     */
    private function answering(array $placements, array $remote, string $group): array
    {
        $answered = [];

        foreach ([...$placements, ...$remote] as $placement) {
            if ($this->answers($placement) && ($placement->deployment_id === $placement->serviceInstance->active_deployment_id || $this->rollingHealthy($placement))) {
                $answered[$placement->{$group}] = true;
            }
        }

        return array_values(array_filter($remote, fn (Placement $placement): bool => $this->answers($placement) || ! isset($answered[$placement->{$group}])));
    }

    /**
     * Takes requests, as last reported: neither draining (its container goes
     * away on its own server's clock, not on this edge's) nor failing.
     */
    private function answers(Placement $placement): bool
    {
        return $placement->role === WorkloadRole::Serving && in_array($placement->phase, WorkloadPhase::serving(), true);
    }

    /**
     * A healthy replica of a deployment still health-checking (and not
     * staged) already receives traffic next to the old version: rolling
     * updates (AdvanceDeployment, max-surge 1) shift traffic replica by
     * replica.
     */
    private function rollingHealthy(Placement $placement): bool
    {
        return $placement->phase === WorkloadPhase::Healthy
            && $placement->deployment->status === DeploymentStatus::HealthChecking
            && ! $placement->deployment->hold_traffic
            && $this->meshReadiness->ready($placement)
            && $this->edgeAssets->ready($placement->deployment);
    }

    /**
     * Replicas on other servers without a mesh address (mesh off, or the
     * server hasn't joined yet) or mesh-published port can't be reached from
     * this edge. Logged once per hour per set.
     *
     * @param  list<string>  $workloads
     */
    private function warnSkipped(Server $server, array $workloads): void
    {
        if ($workloads === []) {
            return;
        }

        sort($workloads);

        if (Cache::add('launchroom:edge-skipped:'.$server->id.':'.hash('xxh128', implode(',', $workloads)), true, 3600)) {
            Log::warning('Edge routes skip replicas on other servers: no mesh address or mesh-published port yet (docs/05 §3).', [
                'server' => $server->public_id,
                'workloads' => $workloads,
            ]);
        }
    }

    /**
     * Groups a service's domains into routes: a domain whose redirect target
     * is another domain of the service joins that route (www ↔ apex).
     *
     * @return list<array{DomainSpec, list<string>}>
     */
    private function routeGroups(ServiceSpec $spec): array
    {
        $groups = [];

        foreach ($spec->domains as $domain) {
            if ($domain->redirectTo === null || ! isset($spec->domains[$domain->redirectTo])) {
                $groups[$domain->hostname] = [$domain, [$domain->hostname]];
            }
        }

        foreach ($spec->domains as $domain) {
            if ($domain->redirectTo !== null && isset($groups[$domain->redirectTo])) {
                $groups[$domain->redirectTo][1][] = $domain->hostname;
            }
        }

        return array_values($groups);
    }

    /**
     * Capabilities of an app workload: the service's own (within the
     * allow-list) plus what its build needs at runtime. An image that starts
     * as root (empty user, root or 0) gets the whole allow-list (OD10):
     * stock images like nginx chown their directories and switch to their
     * own user at start, which fails with every capability dropped.
     * no-new-privileges stays, and Docker's other defaults (KILL, NET_RAW,
     * MKNOD, SETFCAP, …) stay dropped.
     *
     * @param  list<string>  $requested
     * @return list<string>|null
     */
    private function appCapabilities(array $requested, Deployment $deployment): ?array
    {
        $capabilities = array_values(array_intersect($requested, WorkloadCapability::values()));
        $capabilities = array_values(array_unique([
            ...$capabilities,
            ...$deployment->plan?->runtimeCapabilities() ?? [],
            ...($deployment->imageFacts()?->startsAsRoot() ?? false) ? WorkloadCapability::values() : [],
        ]));

        return $capabilities === [] ? null : $capabilities;
    }

    /**
     * The volumes of other services that the placements' revisions mount
     * (shared volumes, D73), by public id, with their owner. Same team only.
     *
     * @param  Collection<int, Placement>  $placements
     * @return array<string, Volume>
     */
    private function sharedVolumes(Server $server, Collection $placements): array
    {
        $ids = [];

        foreach ($placements as $placement) {
            $spec = $placement->deployment->revision?->spec->service($placement->serviceInstance->service->public_id);

            foreach ($spec instanceof ServiceSpec ? $spec->volumes : [] as $id => $volume) {
                if ($volume->sharedFrom !== null) {
                    $ids[(string) $id] = true;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        /** @var array<string, Volume> $volumes */
        $volumes = Volume::query()
            ->where('team_id', $server->team_id)
            ->whereIn('public_id', array_keys($ids))
            ->with(['serviceInstance.service', 'storage'])
            ->get()
            ->keyBy('public_id')
            ->all();

        return $volumes;
    }
}
