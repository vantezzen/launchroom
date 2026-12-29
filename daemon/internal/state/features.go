package state

import (
	"regexp"
)

// ---- Daemon features (capability gating) ----
//
// Decoding is strict on both sides, so a launchroomd that does not know an
// optional NodeState field refuses the whole document. Every daemon version
// therefore lists the optional protocol features it understands in
// Report.host.features, and the dashboard renders an optional field only
// for servers that listed its feature (docs/03 §10).

// DaemonFeature names an optional protocol feature (lowerCamel, ≤ 32 bytes).
// The grammar is open so newer daemons can announce features older
// dashboards ignore.
type DaemonFeature string

// Features of this protocol version.
const (
	// FeatureLinkProbe: system.linkProbe and Report.host.links (docs/05 §2.1).
	FeatureLinkProbe DaemonFeature = "linkProbe"
	// FeatureShipLogs: WorkloadSpec.shipLogs (runtime log shipping).
	FeatureShipLogs DaemonFeature = "shipLogs"
	// FeaturePointInTime: WorkloadSpec.walArchive, Report.walArchives, the
	// base_backup backup/restore kind (point-in-time recovery, docs/14 §10).
	FeaturePointInTime DaemonFeature = "pointInTime"
	// FeatureVerifyRestore: the verify_restore task (docs/14 §10.4).
	FeatureVerifyRestore DaemonFeature = "verifyRestore"
	// FeatureStopSpec: WorkloadSpec.stop (stop signal, timeout, no init; D42).
	FeatureStopSpec DaemonFeature = "stopSpec"
	// FeatureConsoleSessions / FeatureDataSessions: "session" tasks of that
	// kind (docs/03 §11); announced only when the local policy
	// (LR_INTERACTIVE_SESSIONS) allows the kind.
	FeatureConsoleSessions DaemonFeature = "consoleSessions"
	FeatureDataSessions    DaemonFeature = "dataSessions"
	// FeatureGitProviders: repo.provider gitlab/gitea, ssh:// clone URLs with
	// repo.knownHosts and BuildInputs.sshKey, and repo.ref (docs/19 §6).
	FeatureGitProviders DaemonFeature = "gitProviders"
	// FeatureControlPlaneURL: system.controlPlane and Report.host.controlPlane
	// (the dashboard's canonical origin, docs/03 §4.2).
	FeatureControlPlaneURL DaemonFeature = "controlPlaneUrl"
	// FeatureClientCertificates: routes[].clientAuth, the client-certificate
	// endpoint and ingress secret purpose client_auth (mTLS, D50, docs/03 §4.3).
	FeatureClientCertificates DaemonFeature = "clientCertificates"
	// FeatureCronSchedule: WorkloadSpec.schedule (scheduled cron services).
	FeatureCronSchedule DaemonFeature = "cronSchedule"
	// FeatureGeneratedDockerfile: BuilderSpec.dockerfile (inline Dockerfile),
	// PlanSpec.inspect with TaskCompletion.inspection, and RunOnceSpec.probe
	// with RunOnceResult.probe (docs/20 §6, D48).
	FeatureGeneratedDockerfile DaemonFeature = "generatedDockerfile"
	// FeatureConfigFiles: WorkloadSpec.files (config files written into the
	// container before it starts).
	FeatureConfigFiles DaemonFeature = "configFiles"
)

// FeatureMongoClickHouse announces the mongodb and clickhouse engines in backup,
// restore, verify_restore and data session tasks (D47).
const FeatureMongoClickHouse DaemonFeature = "mongoClickhouse"

// FeatureDNSProviders announces ingress.dns providers beyond cloudflare/hetzner
// (route53, digitalocean, porkbun, desec, gandi, ovh, netcup) with their
// per-provider credential names (D47, docs/05 §5).
const FeatureDNSProviders DaemonFeature = "dnsProviders"

// FeatureDataTransfer announces the db_import, volume_import, db_export and
// volume_export tasks and the transfer chunk endpoints (D55, docs/14 §12);
// announced only when the local LR_DATA_TRANSFERS allows them.
const FeatureDataTransfer DaemonFeature = "dataTransfer"

// FeatureProjectImports announces db_import's remote_file source (a dump
// file downloaded from an https URL), DbImportSpec.targetDatabase and
// DataImportResult.sourceBytes (D134, docs/14 §12.3); announced together
// with dataTransfer.
const FeatureProjectImports DaemonFeature = "projectImports"

// FeatureRedisImports announces db_import into the redis and valkey engines
// (an RDB file, a remote RDB file or a redis:// / rediss:// source copied
// by replication or key by key) and DataImportResult.keys/sourceKeys
// (docs/14 §12.3); announced together with dataTransfer.
const FeatureRedisImports DaemonFeature = "redisImports"

// FeatureSupabaseImports announces DbImportSpec.profile "supabase": a
// Supabase project's roles, schema and data restored from a connection URL
// into the Supabase template's Postgres (D134, docs/14 §12.3); announced
// together with dataTransfer.
const FeatureSupabaseImports DaemonFeature = "supabaseImports"

// FeaturePreparedVolumes announces that NodeState volumes no workload mounts
// are created too (without an owner), so a service moving here from another
// server can have its volumes copied in before it runs (docs/14 §13.2, D56).
// Older daemons only create volumes a workload mounts.
const FeaturePreparedVolumes DaemonFeature = "preparedVolumes"

// FeatureRequestAnalytics announces Report.metrics.analytics: top paths,
// referrer hosts and client classes per route and 10 minutes (docs/15 §5).
// Older edges report request counts only.
const FeatureRequestAnalytics DaemonFeature = "requestAnalytics"

// FeatureRemoteAccessSSH / FeatureRemoteAccessDatabase announce "access"
// tasks of that kind and TaskHeartbeat.access (docs/03 §12, D61); announced
// only when the local policy allows the kind on a host that can publish it.
const (
	FeatureRemoteAccessSSH      DaemonFeature = "remoteAccessSsh"
	FeatureRemoteAccessDatabase DaemonFeature = "remoteAccessDatabase"
	// FeatureRemoteAccessVolume: "Connect with SFTP" into a volume (D67).
	FeatureRemoteAccessVolume DaemonFeature = "remoteAccessVolume"
)

// Security center features (docs/22, docs/03 §13). The waf feature is
// announced only when the pinned Caddy has the firewall module.
const (
	// FeatureInventory: the "inventory" task.
	FeatureInventory DaemonFeature = "inventory"
	// FeatureContainerInspection: the "inspect_container" task.
	FeatureContainerInspection DaemonFeature = "containerInspection"
	// FeatureWaf: RouteSpec.waf, IngressStatus.waf and ReportMetrics.waf.
	FeatureWaf DaemonFeature = "waf"
	// FeatureWafUninspectedBodies: RouteSpec.waf.uninspectedBodies (D190).
	FeatureWafUninspectedBodies DaemonFeature = "wafUninspectedBodies"
)

// FeatureRequestTrace announces NodeState.ingress.trace, RouteSpec.service
// and RouteSpec.upstreams[].server: the edge writes an encrypted
// X-Launchroom-Ray header on every response (docs/23). Announced only while
// the running Caddy image carries the trace module (image label
// io.vantezzen.launchroom.trace=1 or 2).
const FeatureRequestTrace DaemonFeature = "requestTrace"

// FeatureServiceStop announces RouteSpec.stopped: the edge answers a stopped
// service's domains with its "stopped" page (D68).
const FeatureServiceStop DaemonFeature = "serviceStop"

// FeaturePhpExtensions announces BuilderSpec.phpExtensions and
// BuildSummary.phpExtensions: PHP database drivers added to Railpack builds
// (docs/04 §3.1). Older daemons refuse the field (strict decoding).
const FeaturePhpExtensions DaemonFeature = "phpExtensions"

// FeatureSharedVolumes announces NodeState.volumes[].service: a volume
// mounted by workloads of several services of one environment (D73, docs/03
// §8). Older daemons refuse the field (strict decoding).
const FeatureSharedVolumes DaemonFeature = "sharedVolumes"

// Operations features (runtime visibility, self-recovery, control-plane
// care). All but recoverySessions are announced unconditionally (the
// watchdog's local opt-out is LR_WATCHDOG; it then renders nothing).
const (
	// FeatureProbeHost: HealthSpec.host (the probe's Host header plus
	// X-Forwarded-Proto: https).
	FeatureProbeHost DaemonFeature = "probeHost"
	// FeatureLivenessRestart: HealthSpec.restartAfter (restart a serving
	// workload whose probe keeps failing; issue "unresponsive").
	FeatureLivenessRestart DaemonFeature = "livenessRestart"
	// FeatureVolumeInitOwner: workloads[].mounts[].initOwner.
	FeatureVolumeInitOwner DaemonFeature = "volumeInitOwner"
	// FeatureReleaseMounts: RunOnceSpec.mounts.
	FeatureReleaseMounts DaemonFeature = "releaseMounts"
	// FeatureRecoverySessions: "session" tasks of kind recovery; announced
	// only when the local policy (LR_INTERACTIVE_SESSIONS) allows the kind.
	FeatureRecoverySessions DaemonFeature = "recoverySessions"
	// FeatureWatchdog: system.watchdog and Report.controlPlane.
	FeatureWatchdog DaemonFeature = "watchdog"
	// FeatureCleanupTask: the "cleanup" task.
	FeatureCleanupTask DaemonFeature = "cleanupTask"
	// FeatureCertificateRetry: the "cert_retry" task.
	FeatureCertificateRetry DaemonFeature = "certificateRetry"
)

// FeatureCommandRuns announces one-off commands (D105):
// RunOnceSpec.outputLimit, RunOnceResult.outputTruncated.
const FeatureCommandRuns DaemonFeature = "commandRuns"

// FeatureCronTimeout announces WorkloadSpec.schedule.timeoutSeconds: a
// scheduled run still going after it is stopped (D131).
const FeatureCronTimeout DaemonFeature = "cronTimeout"

// FeatureBuildOptions announces BuilderSpec.target (the Dockerfile stage to
// build) and BuildInputs.noCache (rebuild without cache) (D132).
const FeatureBuildOptions DaemonFeature = "buildOptions"

// FeatureRuntimeOptions announces WorkloadSpec.shmSizeMb, tmpfs and user
// (D130), bounded by the policy floor.
const FeatureRuntimeOptions DaemonFeature = "runtimeOptions"

// FeatureProbePort announces HealthSpec.port: the probe connects to another
// container port than the workload's (D137).
const FeatureProbePort DaemonFeature = "probePort"

// FeatureMeshExtraPorts announces WorkloadSpec.publishOnMesh.extra: more
// container ports of a workload published on the mesh IP (D137).
const FeatureMeshExtraPorts DaemonFeature = "meshExtraPorts"

// FeatureMeilisearch announces the meilisearch engine in backup, restore,
// verify_restore, db_import and db_export tasks and WorkloadSpec.meilisearch:
// launchroomd creates a Meilisearch service's API keys once it runs (D161).
const FeatureMeilisearch DaemonFeature = "meilisearch"

// FeatureHardeningStatus announces HostHealth.hardening: whether the
// host's automatic security updates and fail2ban run (D164). A server
// without it shows "unknown" with a hint to update.
const FeatureHardeningStatus DaemonFeature = "hardeningStatus"

// FeatureBuildCacheScopes announces BuildInputs.cacheScope: preview and
// fork builds get mount caches and a registry cache of their own, and
// Dockerfile builds namespace their cache mounts (BUILD-1/2, docs/04 §5).
const FeatureBuildCacheScopes DaemonFeature = "buildCacheScopes"

// FeatureBackupEndpointCheck announces BackupDestination.privateNetwork:
// restic reaches an s3 endpoint only through launchroomd's address check
// (public addresses unless the destination allows a private network;
// docs/14 §3). Older daemons refuse the field (strict decoding).
const FeatureBackupEndpointCheck DaemonFeature = "backupEndpointCheck"

// FeatureHostSteal announces Report.metrics.host[].stealPct and iowaitPct:
// the CPU time other guests took from this server and the time spent
// waiting for the disk, apart from cpuPct (D168).
const FeatureHostSteal DaemonFeature = "hostSteal"

// FeatureServerTest announces the server_test task: a bounded CPU and disk
// measurement on request ("Test this server", D168).
const FeatureServerTest DaemonFeature = "serverTest"

// FeatureSystemUsage announces Report.metrics.host[].components: CPU and
// memory of launchroom's own containers, by part (D169).
const FeatureSystemUsage DaemonFeature = "systemUsage"

// FeatureDBMaintenance announces the db_maintenance task: table sizes,
// VACUUM and VACUUM FULL of a managed Postgres (D169).
const FeatureDBMaintenance DaemonFeature = "dbMaintenance"

// FeatureDBPassword announces the db_password task: a managed database's
// password is changed while it runs (D180).
const FeatureDBPassword DaemonFeature = "dbPassword"

// FeatureDBConnections announces the connection counts of managed Postgres,
// MySQL and MariaDB databases in Report.metrics.workloads (D180).
const FeatureDBConnections DaemonFeature = "dbConnections"

// FeatureAccessRate announces AccessSpec.viaToken and connectionsPerMinute:
// a database opened by `launchroom run` takes more new connections a minute,
// and reports them counted per address (D182).
const FeatureAccessRate DaemonFeature = "accessRate"

// FeatureSchemaCounts announces SessionCommand.skipCounts: the table list of a
// data session comes back without waiting for row counts, which a second
// command fetches (D169).
const FeatureSchemaCounts DaemonFeature = "schemaCounts"

// FeatureStorageClaims announces NodeState.volumes[].claim and goneServers:
// on a storage several servers can reach, every server keeps its own file
// with its folders and claims next to the marker (D170, docs/03 §14).
// Announced only together with "storage".
const FeatureStorageClaims DaemonFeature = "storageClaims"

// FeatureStreamTransfer announces volume copies that pass through the
// dashboard in a window: volume_export's transfer.stream, volume_import's
// stream and the transfer endpoints they use (D170, docs/14 §12). Announced
// only together with "storage" and dataTransfer.
const FeatureStreamTransfer DaemonFeature = "streamTransfer"

// SupportedFeatures is what this launchroomd announces in every report;
// conditional features (sessions, access, data transfer, waf) are added by
// the components that check their local policy or capability.
var SupportedFeatures = []DaemonFeature{FeatureDNSProviders, FeatureLinkProbe, FeatureShipLogs, FeaturePointInTime, FeatureVerifyRestore, FeatureStopSpec, FeatureGitProviders, FeatureControlPlaneURL, FeatureCronSchedule, FeatureGeneratedDockerfile, FeatureClientCertificates, FeatureMongoClickHouse, FeaturePreparedVolumes, FeatureRequestAnalytics, FeatureContainerInspection, FeatureInventory, FeatureConfigFiles, FeatureServiceStop, FeaturePhpExtensions, FeatureSharedVolumes, FeatureProbeHost, FeatureLivenessRestart, FeatureVolumeInitOwner, FeatureReleaseMounts, FeatureCleanupTask, FeatureCertificateRetry, FeatureWatchdog, FeatureCommandRuns, FeatureRouteRules, FeatureCronTimeout, FeatureBuildOptions, FeatureRuntimeOptions, FeatureProbePort, FeatureMeshExtraPorts, FeatureCronRequest, FeatureSecurityPatches, FeatureBucketService, FeatureIngressStandby, FeatureFinalCopy, FeatureMeilisearch, FeatureHardeningStatus, FeatureBuildCacheScopes, FeatureBackupEndpointCheck, FeatureHostSteal, FeatureServerTest, FeatureSystemUsage, FeatureDBMaintenance, FeatureSchemaCounts, FeatureDBPassword, FeatureDBConnections, FeatureAccessRate}

// maxFeatures bounds Report.host.features (raised from 64 in D147: 58
// features by then, and every release adds some).
const maxFeatures = 128

var reDaemonFeature = regexp.MustCompile(`^[a-z][A-Za-z0-9]{0,31}$`)

// ProtocolSchema implements SchemaDescriber.
func (DaemonFeature) ProtocolSchema() ScalarSchema { return strSchema(reDaemonFeature, 0) }

// Validate checks the grammar.
func (v DaemonFeature) Validate() error {
	return checkPattern("daemon feature", string(v), reDaemonFeature, 0)
}

func validateFeatures(e *errs, p string, fs []DaemonFeature) {
	checkCount(e, p, len(fs), 0, maxFeatures)
	for i, f := range fs {
		e.check(idx(p, i), f)
	}
	unique(e, p, fs)
}
