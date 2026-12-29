<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The optional NodeState fields only some launchroomd versions accept: the
 * feature a server must announce for each (Report.host.features, docs/03
 * §10) and what the renderer does for servers without it.
 */
enum NodeStateField: string
{
    case LinkProbe = 'system.linkProbe';
    case ControlPlane = 'system.controlPlane';
    case RouteClientAuth = 'routes[].clientAuth';
    case RouteWaf = 'routes[].waf';
    case RouteWafUninspectedBodies = 'routes[].waf.uninspectedBodies';
    case RouteStopped = 'routes[].stopped';
    case PreparedVolume = 'volumes[]';
    case SharedVolume = 'volumes[].service';
    case WorkloadShipLogs = 'workloads[].shipLogs';
    case WorkloadFiles = 'workloads[].files';
    case WorkloadSchedule = 'workloads[].schedule';
    case WorkloadScheduleTimeout = 'workloads[].schedule.timeoutSeconds';
    case WorkloadStop = 'workloads[].stop';
    case WorkloadWalArchive = 'workloads[].walArchive';
    case IngressDnsProvider = 'ingress.dns.provider';
    case SystemWatchdog = 'system.watchdog';
    case HealthHost = 'workloads[].health.host';
    case HealthRestartAfter = 'workloads[].health.restartAfter';
    case MountInitOwner = 'workloads[].mounts[].initOwner';
    case IngressTrace = 'ingress.trace';
    case RouteService = 'routes[].service';
    case RouteUpstreamServer = 'routes[].upstreams[].server';
    case Hibernation = 'hibernation';
    case RouteRedirect = 'routes[].redirect';
    case RoutePaths = 'routes[].paths';
    case RoutePathService = 'routes[].paths[].service';
    case RoutePathUpstreamServer = 'routes[].paths[].upstreams[].server';
    case RouteAllowFrom = 'routes[].allowFrom';
    case ProtectionExcept = 'routes[].protection.except';
    case WorkloadShmSize = 'workloads[].shmSizeMb';
    case WorkloadTmpfs = 'workloads[].tmpfs';
    case WorkloadUser = 'workloads[].user';
    case HealthPort = 'workloads[].health.port';
    case MeshExtraPorts = 'workloads[].publishOnMesh.extra';
    case CronRequests = 'cronRequests';
    case CronRequestTimeout = 'cronRequests[].schedule.timeoutSeconds';
    case WorkloadBuckets = 'workloads[].buckets';
    case CaddyIngress = 'system.caddy.ingress';
    case RouteMaintenance = 'routes[].maintenance';
    case RouteRateLimit = 'routes[].rateLimit';
    case StaticSites = 'staticSites';
    case RouteStatic = 'routes[].static';
    case RouteAssets = 'routes[].assets';
    case RoutePathStatic = 'routes[].paths[].static';
    case RouteBotCheck = 'routes[].botCheck';
    case IngressBotCheck = 'ingress.botCheck';
    case BucketMirrors = 'bucketMirrors';
    case WorkloadMeilisearch = 'workloads[].meilisearch';
    case Storages = 'storages';
    case VolumeStorage = 'volumes[].storage';
    case DeletionStorage = 'deleteVolumes[].storage';
    case DeletionCopy = 'deleteVolumes[].copy';
    case VolumeClaim = 'volumes[].claim';
    case GoneServers = 'goneServers';
    case TakenOver = 'takenOver';
    case StorageHost = 'storages[].host';
    case StoragePort = 'storages[].port';
    case StorageExportPath = 'storages[].exportPath';
    case StorageNfsVersion = 'storages[].nfsVersion';
    case StorageAllowPublic = 'storages[].allowPublic';

    public function feature(): DaemonFeature
    {
        return match ($this) {
            self::LinkProbe => DaemonFeature::LinkProbe,
            self::ControlPlane => DaemonFeature::ControlPlaneUrl,
            self::RouteClientAuth => DaemonFeature::ClientCertificates,
            self::RouteWaf => DaemonFeature::Waf,
            self::RouteWafUninspectedBodies => DaemonFeature::WafUninspectedBodies,
            self::RouteStopped => DaemonFeature::ServiceStop,
            self::PreparedVolume => DaemonFeature::PreparedVolumes,
            self::SharedVolume => DaemonFeature::SharedVolumes,
            self::WorkloadShipLogs => DaemonFeature::ShipLogs,
            self::WorkloadFiles => DaemonFeature::ConfigFiles,
            self::WorkloadSchedule => DaemonFeature::CronSchedule,
            self::WorkloadScheduleTimeout => DaemonFeature::CronTimeout,
            self::WorkloadStop => DaemonFeature::StopSpec,
            self::WorkloadWalArchive => DaemonFeature::PointInTime,
            self::IngressDnsProvider => DaemonFeature::DnsProviders,
            self::SystemWatchdog => DaemonFeature::Watchdog,
            self::HealthHost => DaemonFeature::ProbeHost,
            self::HealthRestartAfter => DaemonFeature::LivenessRestart,
            self::MountInitOwner => DaemonFeature::VolumeInitOwner,
            self::IngressTrace, self::RouteService, self::RouteUpstreamServer => DaemonFeature::RequestTrace,
            self::Hibernation => DaemonFeature::Hibernation,
            self::RouteRedirect, self::RoutePaths, self::RouteAllowFrom, self::ProtectionExcept => DaemonFeature::RouteRules,
            self::RoutePathService, self::RoutePathUpstreamServer => DaemonFeature::RequestTrace,
            self::WorkloadShmSize, self::WorkloadTmpfs, self::WorkloadUser => DaemonFeature::RuntimeOptions,
            self::HealthPort => DaemonFeature::ProbePort,
            self::MeshExtraPorts => DaemonFeature::MeshExtraPorts,
            self::CronRequests => DaemonFeature::CronRequest,
            self::CronRequestTimeout => DaemonFeature::CronTimeout,
            self::WorkloadBuckets => DaemonFeature::BucketService,
            self::CaddyIngress => DaemonFeature::IngressStandby,
            self::RouteMaintenance => DaemonFeature::FinalCopy,
            self::RouteRateLimit => DaemonFeature::RateLimit,
            self::StaticSites, self::RouteStatic, self::RoutePathStatic => DaemonFeature::EdgeStatic,
            self::RouteAssets => DaemonFeature::EdgeAssets,
            self::RouteBotCheck, self::IngressBotCheck => DaemonFeature::BotCheck,
            self::BucketMirrors => DaemonFeature::BucketMirror,
            self::WorkloadMeilisearch => DaemonFeature::Meilisearch,
            self::Storages, self::VolumeStorage, self::DeletionStorage, self::DeletionCopy => DaemonFeature::Storage,
            self::VolumeClaim, self::GoneServers, self::TakenOver => DaemonFeature::StorageClaims,
            self::StorageHost, self::StoragePort, self::StorageExportPath, self::StorageNfsVersion, self::StorageAllowPublic => DaemonFeature::NetworkStorage,
        };
    }

    /**
     * Without the feature: a volume no workload mounts (it waits for a
     * moving service) is left out; a stopped service's domains get no route
     * (they hold their hosts against deployment URLs); a cron runs its
     * command continuously and a cron's runs have no timeout; a
     * database keeps Docker's default stop and doesn't archive WAL; a
     * workload that mounts another service's volume is left out (with its
     * routes); generated domains get no wildcard certificate from a DNS
     * provider the daemon doesn't know; the watchdog is off; the probe
     * sends the container address as Host and never restarts; a new volume
     * keeps Docker's owner; responses carry no request trace; nothing
     * hibernates; a redirect or allow-listed domain gets no route, path
     * rules and protection exceptions are left out (D126-D128); a container
     * keeps Docker's /dev/shm, no in-memory folders and the image's user
     * (D130); a check on another port becomes a TCP check of the service's
     * port, and only the main port is published on the mesh (D137); a
     * request-path cron is never placed on the server (D139); a Bucket
     * service runs without its buckets created (D144); a server in standby
     * is never sent standby, so it listens on 80/443 (D141; the installer
     * only puts servers with the feature in standby); a held app's domains
     * get no maintenance route while Copy latest data runs (D145); a domain's
     * rate limit is left out, so its requests aren't limited (D147: fail open
     * like the firewall, unlike the allow-list); an edge keeps no static
     * site's files, and a route or path that serves one is left out (D149:
     * a deployment only becomes static when every edge has the feature, so
     * this is an edge that joined or was downgraded since); a domain's bot
     * protection and the team's bot check key are left out, so visitors
     * reach the app without the check (D158: fail open like the rate limit);
     * a Bucket service's standby copy is neither run nor synced (D160: only
     * offered when both servers have the feature); a Meilisearch runs
     * without launchroom's API keys, so only its master key works (D161:
     * Add database says to update the server first); a server with data on
     * a storage gets no new version at all, so its running services stay as
     * they are and none starts on an empty volume, and nothing on a storage
     * is deleted (D170); a server that never had claims gets the volume
     * without one, and one that had them gets no new version either (D170); so does a
     * server with data on network storage it no longer can mount, and
     * without data that storage is left out (D170); the app serves its
     * hashed files itself (D171); the firewall inspects the bodies of every
     * address, so it may refuse an error tracker's reports (D190).
     */
    public function downgrade(): FeatureDowngrade
    {
        return match ($this) {
            self::LinkProbe, self::ControlPlane, self::RouteClientAuth, self::RouteWaf, self::RouteWafUninspectedBodies,
            self::WorkloadShipLogs, self::WorkloadFiles, self::SystemWatchdog, self::HealthHost,
            self::HealthRestartAfter, self::MountInitOwner, self::IngressTrace, self::RouteService,
            self::RouteUpstreamServer, self::Hibernation, self::RoutePaths, self::RoutePathService,
            self::RoutePathUpstreamServer, self::ProtectionExcept, self::WorkloadShmSize, self::WorkloadTmpfs,
            self::WorkloadUser, self::MeshExtraPorts, self::WorkloadBuckets, self::RouteRateLimit, self::StaticSites, self::RouteAssets,
            self::RouteBotCheck, self::IngressBotCheck, self::WorkloadMeilisearch, self::Storages,
            self::VolumeClaim, self::GoneServers, self::TakenOver => FeatureDowngrade::DropField,
            self::PreparedVolume, self::RouteStatic, self::RoutePathStatic, self::DeletionStorage, self::DeletionCopy,
            self::StorageHost, self::StoragePort, self::StorageExportPath, self::StorageNfsVersion, self::StorageAllowPublic => FeatureDowngrade::DropItem,
            self::RouteStopped, self::SharedVolume, self::WorkloadSchedule, self::WorkloadScheduleTimeout, self::WorkloadStop,
            self::WorkloadWalArchive, self::IngressDnsProvider, self::RouteRedirect,
            self::RouteAllowFrom, self::HealthPort, self::CronRequests, self::CronRequestTimeout, self::CaddyIngress, self::RouteMaintenance, self::BucketMirrors, self::VolumeStorage => FeatureDowngrade::RenderWithout,
        };
    }
}
