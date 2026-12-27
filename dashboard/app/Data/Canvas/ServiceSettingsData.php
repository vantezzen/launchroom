<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Api\ServiceDeployHooksData;
use App\Data\Buckets\BucketStorageSettingsData;
use App\Data\ConfigAsCode\ManagedByFileData;
use App\Data\Dockerfiles\DockerfileGenerationPanelData;
use App\Data\Domains\RoutingOptionsData;
use App\Data\External\ExternalSettingsData;
use App\Data\Forms\NumberRangeData;
use App\Data\Moves\HandoverData;
use App\Data\Security\SecurityUpdatesSettingData;
use App\Data\Servers\PublicEntryData;
use App\Data\Services\BuildSettings;
use App\Data\Services\CronAppData;
use App\Data\Services\DeployLimitsData;
use App\Data\Services\DeploySettings;
use App\Data\Services\ScalingSettings;
use App\Data\Storage\StorageMoveData;
use App\Data\Storage\TakeoverData;
use Spatie\LaravelData\Data;

/**
 * Everything the Settings tab of a service panel shows (docs/08 §3.7).
 */
final class ServiceSettingsData extends Data
{
    /**
     * @param  list<DomainData>  $domains
     * @param  list<VolumeData>  $volumes
     * @param  list<EdgeServerData>  $edges
     * @param  list<string>  $replicaWarnings
     */
    public function __construct(
        public ServiceSourceData $source,
        /** Detected build plan: the latest plan preview, else the summary of the latest build. */
        public ?DetectedPlanData $detected,
        /** Plan preview state (app services), null before the first plan. */
        public ?PlanStatusData $plan,
        /** Railpack version launchroom pins when the service doesn't. */
        public string $defaultRailpackVersion,
        public BuildSettings $build,
        public DeploySettings $deploy,
        public DeployLimitsData $deployLimits,
        public ScalingSettings $scaling,
        public NumberRangeData $replicasRange,
        public bool $enabled,
        public array $domains,
        /** Hostname on the environment network (the service slug). */
        public string $privateHost,
        public array $volumes,
        public AdvancedServiceData $advanced,
        /** The platform's apps domain or sslip.io fallback in use, for the DNS hint. */
        public ?string $appsDomain,
        /** Servers against the placement constraints, and any placement issue. */
        public ?ServicePlacementData $placement = null,
        /** Servers that route this service's domains (every edge of the team). */
        public array $edges = [],
        /** Settings that come from launchroom.json (docs/18 §3.5); null: none. */
        public ?ManagedByFileData $configFile = null,
        /** "Generate a Dockerfile" (app services, docs/20 §7). */
        public ?DockerfileGenerationPanelData $dockerfileGeneration = null,
        /** What breaks with more than one replica (file sessions, a scheduler); shown while scaling above one. */
        public array $replicaWarnings = [],
        /** What a domain's routing editor offers (D127, D128). */
        public ?RoutingOptionsData $routing = null,
        /** Settings → Deploy → Deploy hooks (D124); null for services that can't have one. */
        public ?ServiceDeployHooksData $deployHooks = null,
        /** Cron services: their app, for "Request a path" (D139). */
        public ?CronAppData $cronApp = null,
        /** Settings → Build → Security updates (D140); null for services that don't build. */
        public ?SecurityUpdatesSettingData $securityUpdates = null,
        /** Settings → Build: how a static site runs (D149); null when the build isn't one. */
        public ?StaticRuntimeSettingData $staticRuntime = null,
        /** Bucket services: where the files live here and in the other environments (D150). */
        public ?BucketStorageSettingsData $storage = null,
        /** The team's edges are all behind NAT, or a public entry is being set up (D151); null otherwise. */
        public ?PublicEntryData $publicEntry = null,
        /** A Next.js app built with the launchroom adapter gets a shared cache above one replica (D155). */
        public bool $nextCacheEligible = false,
        /** The shared Next.js cache node it has in this environment, by name. */
        public ?string $nextCacheName = null,
        /** External services: Settings → Connection (D159). */
        public ?ExternalSettingsData $external = null,
        /** Its data is moving to another storage, or did lately (D170). */
        public ?StorageMoveData $storageMove = null,
        /** Its instance, for moving its data to another storage; null without the permission or without data. */
        public ?string $movableInstanceId = null,
        /** Moving to another server without a copy, or just arrived there. */
        public ?HandoverData $handover = null,
        /** Its data is on storage that another server uses too. */
        public bool $canMoveServer = false,
        /** @var list<TakeoverData> */
        public array $takeovers = [],
    ) {}
}
