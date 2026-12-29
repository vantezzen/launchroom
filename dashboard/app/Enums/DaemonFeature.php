<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Server;

/**
 * Optional protocol features a launchroomd announces in Report.host.features
 * (docs/03 §10). Decoding is strict on the daemon, so an optional NodeState
 * field is rendered only for servers that announced its feature
 * ({@see Server::supportsDaemonFeature()}). Unknown names are
 * ignored when stored, so newer daemons can announce more.
 */
enum DaemonFeature: string
{
    /** `system.linkProbe` and `Report.host.links` (docs/05 §2.1). */
    case LinkProbe = 'linkProbe';
    /** `WorkloadSpec.shipLogs` (runtime log shipping). */
    case ShipLogs = 'shipLogs';
    /** `WorkloadSpec.walArchive`, `Report.walArchives`, base_backup backups/restores (docs/14 §10). */
    case PointInTime = 'pointInTime';
    /** The `verify_restore` task (docs/14 §10.4). */
    case VerifyRestore = 'verifyRestore';
    /** `WorkloadSpec.stop`: stop signal, timeout, no init (D42). */
    case StopSpec = 'stopSpec';
    /** Console `session` tasks, allowed by the server's local LR_INTERACTIVE_SESSIONS (docs/03 §11). */
    case ConsoleSessions = 'consoleSessions';
    /** Data `session` tasks, likewise. */
    case DataSessions = 'dataSessions';
    /** `system.controlPlane` (the canonical dashboard origin) and `Report.host.controlPlane` (docs/05 §4.1). */
    case ControlPlaneUrl = 'controlPlaneUrl';
    /** Build `repo.provider` gitlab/gitea, ssh clone URLs with `repo.knownHosts`, `sshKey`, `repo.ref` (docs/19 §6). */
    case GitProviders = 'gitProviders';
    /** Build `builder.dockerfile` (inline), plan `inspect` + `TaskCompletion.inspection`, run_once `probe` (docs/20 §6). */
    case GeneratedDockerfile = 'generatedDockerfile';
    /** The `mongodb` and `clickhouse` engines in backup, restore, verify_restore and data session tasks (D47). */
    case MongoClickHouse = 'mongoClickhouse';
    /** `ingress.dns` providers beyond Cloudflare/Hetzner, with per-provider credentials (D47, docs/05 §5). */
    case DnsProviders = 'dnsProviders';
    /** `WorkloadSpec.schedule`: scheduled cron services (docs/04 §1). */
    case CronSchedule = 'cronSchedule';
    /** `RouteSpec.clientAuth` and POST /daemon/v1/client-certificate (mTLS, D50, docs/03 §4.3). */
    case ClientCertificates = 'clientCertificates';
    /** The db_import, volume_import, db_export and volume_export tasks and the transfer chunk endpoints (D55, docs/14 §12). */
    case DataTransfer = 'dataTransfer';
    /** db_import source `remote_file` (a dump downloaded from an https URL), `DbImportSpec.targetDatabase` and `DataImportResult.sourceBytes` (D134, docs/14 §12.3). */
    case ProjectImports = 'projectImports';
    /** NodeState volumes no workload mounts are created too (owner-less), so a moving service's volumes exist before it runs (docs/14 §13.2, D56). */
    case PreparedVolumes = 'preparedVolumes';
    /** `Report.metrics.analytics`: top paths, referrer hosts and client classes per route and 10 minutes (docs/15 §5). */
    case RequestAnalytics = 'requestAnalytics';
    /** `access` tasks of kind ssh and `TaskHeartbeat.access` (D61, docs/03 §12). */
    case RemoteAccessSsh = 'remoteAccessSsh';
    /** `access` tasks of kind database (D61, docs/03 §12). */
    case RemoteAccessDatabase = 'remoteAccessDatabase';
    /** `access` tasks of kind volume: SFTP into one volume through a helper container (D67, docs/03 §12.4). */
    case RemoteAccessVolume = 'remoteAccessVolume';
    /** The `inventory` task (docs/22 §3.2, docs/03 §13.1). */
    case Inventory = 'inventory';
    /** The `inspect_container` task (docs/22 §7.2, docs/03 §13.2). */
    case ContainerInspection = 'containerInspection';
    /** `RouteSpec.waf`, `Report.ingress.waf` and `Report.metrics.waf`: the web firewall (docs/22 §6, docs/03 §13.3–13.4). */
    case Waf = 'waf';
    case WafUninspectedBodies = 'wafUninspectedBodies';
    /** `WorkloadSpec.files`: config files written into the container before it starts (D65, docs/03 §6). */
    case ConfigFiles = 'configFiles';
    /** `RouteSpec.stopped`: the edge answers a stopped service's domains with its "stopped" page (D68). */
    case ServiceStop = 'serviceStop';
    /** `BuilderSpec.phpExtensions` and `BuildSummary.phpExtensions`: database drivers added to PHP builds (docs/04 §3.1). */
    case PhpExtensions = 'phpExtensions';
    /** `NodeState.volumes[].service`: a volume mounted by several services of one environment (D73, docs/03 §8). */
    case SharedVolumes = 'sharedVolumes';
    /** `HealthSpec.host`: the probe sends the primary domain as Host, with X-Forwarded-Proto: https. */
    case ProbeHost = 'probeHost';
    /** `HealthSpec.restartAfter`: restart a serving workload whose health check keeps failing (issue `unresponsive`). */
    case LivenessRestart = 'livenessRestart';
    /** `WorkloadSpec.mounts[].initOwner`: give a new, empty volume to the image's user once. */
    case VolumeInitOwner = 'volumeInitOwner';
    /** `RunOnceSpec.mounts`: release commands see the service's volumes. */
    case ReleaseMounts = 'releaseMounts';
    /** Recovery `session` tasks (a console in a copy of the container without the app), allowed by LR_INTERACTIVE_SESSIONS. */
    case RecoverySessions = 'recoverySessions';
    /** `system.watchdog` and `Report.controlPlane`: the control-plane watchdog and fallback notifications. */
    case Watchdog = 'watchdog';
    /** The `cleanup` task ("Free space now"). */
    case CleanupTask = 'cleanupTask';
    /** The `cert_retry` task ("Retry now" on a certificate). */
    case CertificateRetry = 'certificateRetry';
    /** `NodeState.ingress.trace`, `RouteSpec.service`, `RouteSpec.upstreams[].server`: the `X-Launchroom-Ray` header on every edge response (docs/23). */
    case RequestTrace = 'requestTrace';
    /** run_once `outputLimit` and `RunOnceResult.outputTruncated`: one-off commands (D105). */
    case CommandRuns = 'commandRuns';
    /** `NodeState.hibernation`, the `hibernation` task, phase `hibernating`, `Report.hibernation` and `Report.hibernationEvents` (D115, docs/24). */
    case Hibernation = 'hibernation';
    /** `RouteSpec.redirect`, `.paths`, `.allowFrom` and `.protection.except`: typed routing per domain (D126-D128, docs/05 §5). */
    case RouteRules = 'routeRules';
    /** `WorkloadSpec.schedule.timeoutSeconds`: a scheduled run still going after it is stopped (D131). */
    case CronTimeout = 'cronTimeout';
    /** `BuildInputs.noCache` and `BuilderSpec.target`: rebuild without cache and build one Dockerfile stage (D132). */
    case BuildOptions = 'buildOptions';
    /** `WorkloadSpec.shmSizeMb`, `.tmpfs` and `.user`: shared memory, in-memory folders and the container user (D130). */
    case RuntimeOptions = 'runtimeOptions';
    /** `HealthSpec.port`: the probe connects to another container port than the workload's (D137). */
    case ProbePort = 'probePort';
    /** `WorkloadSpec.publishOnMesh.extra`: a service's private ports published on the mesh too (D137). */
    case MeshExtraPorts = 'meshExtraPorts';
    /** `NodeState.cronRequests`, `WorkloadEvent.request`, the `cron_request` task and `TaskCompletion.cronRequest`: crons that request a path on their app (D139). */
    case CronRequest = 'cronRequest';
    /** BuildInputs.securityPatches, BuildSummary.securityPatches, InventorySource.patches (D140). */
    case SecurityPatches = 'securityPatches';
    /** db_import into the redis and valkey engines (an RDB file, a remote RDB, a redis:// or rediss:// source) and `DataImportResult.keys`/`sourceKeys` (docs/14 §12.3). */
    case RedisImports = 'redisImports';
    /** `DbImportSpec.profile` `supabase`: roles, schema and data of a Supabase project into a Supabase template's database (docs/14 §12.3, D134). */
    case SupabaseImports = 'supabaseImports';
    /** `WorkloadSpec.buckets`: launchroomd creates a Bucket service's buckets and their public-read policy once it runs (D144). */
    case BucketService = 'bucketService';
    /** The `object_copy` task and `TaskCompletion.result.objectCopy`: objects copied into a Bucket service or a Supabase template's storage, and the URL scan (D144). */
    case ObjectCopy = 'objectCopy';
    /** The `host_inspection` task and `TaskCompletion.hostInspection`, announced only while the server's own `.env` allows reading other platforms' containers (`Report.host.runtime.hostInspectionUntil`, D143). */
    case HostInspection = 'hostInspection';
    /** `system.caddy.ingress`, `Report.ingress.mode`/`standby` and `Report.host.runtime.swarm`: the standby edge of a side-by-side install (D141). */
    case IngressStandby = 'ingressStandby';
    /** `db_import` source `same_host`: a database another platform runs on the same server, copied through launchroomd's import relay; announced only while the host switch is on (D142). */
    case ImportRelay = 'importRelay';
    /** `volume_import.foreignVolume`: another platform's volume on the same server, copied read-only while its containers are stopped; announced only while the host switch allows volume reads (D142). */
    case ForeignVolumeCopy = 'foreignVolumeCopy';
    /** `DbImportSpec.parallel`, `DataImportResult.rows`/`jobs` and `RouteSpec.maintenance`: the faster final copy of an import, its measurements and the maintenance page meanwhile (D145). */
    case FinalCopy = 'finalCopy';
    /** `RouteSpec.rateLimit` and `Report.metrics.requests[].rateLimited`/`rateDetected`: rate limits at the edge, announced while the edge's Caddy carries the module (D147). */
    case RateLimit = 'rateLimit';
    /** No protocol field: the edge takes the visitor's address from `CF-Connecting-IP` on connections from Cloudflare's ranges, so allow-lists, rate limits, the firewall and apps see visitors behind Cloudflare (D147). */
    case CloudflareTrust = 'cloudflareTrust';
    /** `db_import` source `workload` and `DataImportResult.databases`/`verified`: every database of the old major version copied into the new one on the same server and checked by exact row counts (D148). */
    case DbUpgrade = 'dbUpgrade';
    /** `NodeState.staticSites`, `RouteSpec.static`, `RoutePath.static` and `Report.staticSites`: static sites served by the edge from the build's files, without a container (D149). */
    case EdgeStatic = 'edgeStatic';
    /** `object_copy` source `workload` and target `s3`: a Bucket service's files copied to or from its external provider (D150). */
    case ObjectCopyBackings = 'objectCopyBackings';
    /** `RouteSpec.botCheck`, `IngressSpec.botCheck`, `Report.metrics.requests[].bot*` and the trace's `bot` tag: managed bot protection at the edge, announced while the edge's Caddy carries the module (D158). */
    case BotCheck = 'botCheck';
    /** `NodeState.bucketMirrors` and `Report.bucketMirrors`: a Bucket service's standby copy on another server, kept in sync by the primary's server (D160). */
    case BucketMirror = 'bucketMirror';
    /** The `meilisearch` engine in backup, restore, verify_restore, db_import and db_export tasks, and `WorkloadSpec.meilisearch`: launchroomd creates the service's API keys once it runs (D161). */
    case Meilisearch = 'meilisearch';
    /** `Report.host.health.hardening`: whether the host's automatic security updates and fail2ban run, read from the host's process list (D164). */
    case HardeningStatus = 'hardeningStatus';
    /** `BuildInputs.cacheScope`: preview and fork builds get mount and registry caches of their own, Dockerfile builds a cache mount namespace (docs/04 §5). */
    case BuildCacheScopes = 'buildCacheScopes';
    /** `BackupDestination.privateNetwork`: restic reaches s3 endpoints only through launchroomd's address check, public addresses unless the destination allows a private network (docs/14 §3). */
    case BackupEndpointCheck = 'backupEndpointCheck';
    /** `Report.metrics.host[].stealPct`/`iowaitPct`: CPU time other guests took and time spent waiting for the disk, apart from `cpuPct` (D168). Without it a server's steal is unknown, not zero. */
    case HostSteal = 'hostSteal';
    /** The `server_test` task and `TaskCompletion.serverTest`: "Test this server" (D168). */
    case ServerTest = 'serverTest';
    /** `Report.metrics.host[].components`: CPU and memory of launchroom's own containers, by part (D169). */
    case SystemUsage = 'systemUsage';
    /** The `db_maintenance` task: table sizes, VACUUM and VACUUM FULL of a managed Postgres (D169). */
    case DbMaintenance = 'dbMaintenance';
    /** The `db_password` task: another password for a managed database while it runs (D180). */
    case DbPassword = 'dbPassword';
    /** Open and allowed connections of managed Postgres, MySQL and MariaDB databases in `WorkloadMetricSample` (D180). */
    case DbConnections = 'dbConnections';
    /** `AccessSpec.viaToken` and `connectionsPerMinute`: more new connections a minute for a database opened by `launchroom run` (D182). */
    case AccessRate = 'accessRate';
    /** `SessionCommand.skipCounts`: the Data tab's table list without waiting for row counts (D169). */
    case SchemaCounts = 'schemaCounts';
    /** The `screenshot` task and `TaskCompletion.screenshot`: site preview pictures, announced on rootful Linux hosts with launchroom's firewall enforced (D166). */
    case Screenshot = 'screenshot';
    /** `NodeState.storages`, `volumes[].storage`, `deleteVolumes[].storage`/`copy` and the storage tasks, announced with Docker 26 or newer and a readable mount table (D170). */
    case Storage = 'storage';
    /** `volumes[].claim`, `goneServers` and `Report.storage.storages[].claims`: servers that share a storage don't start the same data twice (D170). */
    case StorageClaims = 'storageClaims';
    /** `NodeState.storages[]` of kind `nfs`: network storage launchroomd checks, keeps apps away from and lets Docker mount (D170). */
    case NetworkStorage = 'networkStorage';
    /** `VolumeExportSpec.transfer.stream` and `VolumeImportSpec.stream`: files go from one server to another in pieces, through the dashboard (D170, docs/14 §13.5). */
    case StreamTransfer = 'streamTransfer';
    /** `RouteSpec.assets`: an app's hashed files served by the edge, the current and earlier versions' (D171). */
    case EdgeAssets = 'edgeAssets';
}
