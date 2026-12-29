package state

import (
	"reflect"
	"slices"
	"strconv"
	"strings"
	"time"
)

// Vocabulary is what the dashboard checks with launchroomd's own values
// instead of copies: named identifier grammars (regex sources as the Go
// validators use them), forbidden mount targets, numeric limits, the
// daemon features and which protocol field or task needs which feature.
// schemagen writes it to protocol/schema/v1/vocabulary.json.
type Vocabulary struct {
	Grammars              map[string]string `json:"grammars"`
	ForbiddenMountTargets []string          `json:"forbiddenMountTargets"`
	// ForbiddenStorageMounts may not hold a storage, nor may anything below them (D170).
	ForbiddenStorageMounts []string `json:"forbiddenStorageMounts"`
	// RefusedStorageAddresses are the ranges no network storage may be in,
	// MeshStorageAddresses those refused only on a server in launchroom's
	// private network, PrivateStorageAddresses the ones that aren't public.
	RefusedStorageAddresses []string       `json:"refusedStorageAddresses"`
	MeshStorageAddresses    []string       `json:"meshStorageAddresses"`
	PrivateStorageAddresses []string       `json:"privateStorageAddresses"`
	Limits                  map[string]int `json:"limits"`
	// IntSets are the allowed values of integer enums the dashboard offers.
	IntSets       map[string][]int         `json:"intSets"`
	Constants     map[string]string        `json:"constants"`
	Features      []DaemonFeature          `json:"features"`
	FieldFeatures map[string]DaemonFeature `json:"fieldFeatures"`
	TaskFeatures  map[string]DaemonFeature `json:"taskFeatures"`
	// ValueFeatures are enum values that need a feature, by enum type.
	ValueFeatures map[string]map[string]DaemonFeature `json:"valueFeatures"`
	// HintCodes are the codes of TaskFailure.hints (FailureHint.code is a
	// slug on the wire, so they are not a schema enum).
	HintCodes []string `json:"hintCodes"`
	// DeniedResponseHeaders are the lowercase response header names a route
	// may not set, plus "x-launchroom-*" for launchroom's own (D127).
	DeniedResponseHeaders []string `json:"deniedResponseHeaders"`
	// CloudflareRanges are Cloudflare's published ranges as pinned in this
	// launchroomd release (D147): the edge trusts CF-Connecting-IP only on
	// connections from them, and the dashboard names a domain resolving
	// into them "Through Cloudflare".
	CloudflareRanges []string `json:"cloudflareRanges"`
}

// ValueFeatures names the feature a server must announce before a document
// may use an enum value, by the enum's Go type.
var ValueFeatures = map[string]map[string]DaemonFeature{
	"GitProvider":      {string(GitLab): FeatureGitProviders, string(Gitea): FeatureGitProviders},
	"DatabaseEngine":   {string(EngineMongoDB): FeatureMongoClickHouse, string(EngineClickHouse): FeatureMongoClickHouse, string(EngineMeilisearch): FeatureMeilisearch},
	"BackupKind":       {string(BackupBaseBackup): FeaturePointInTime},
	"ImportSourceKind": {string(SourceRemoteFile): FeatureProjectImports, string(SourceSameHost): FeatureImportRelay, string(SourceWorkload): FeatureDBUpgrade},
	"ObjectSourceKind": {string(ObjectSourceWorkload): FeatureObjectCopyBackings},
	"ObjectTargetKind": {string(ObjectTargetS3): FeatureObjectCopyBackings},
	"StorageKind":      {string(StorageNFS): FeatureNetworkStorage},
	"DNSProvider": {
		string(DNSRoute53): FeatureDNSProviders, string(DNSDigitalOcean): FeatureDNSProviders, string(DNSPorkbun): FeatureDNSProviders,
		string(DNSDesec): FeatureDNSProviders, string(DNSGandi): FeatureDNSProviders, string(DNSOVH): FeatureDNSProviders,
		string(DNSNetcup): FeatureDNSProviders,
	},
}

// TaskFeatures names the feature a server must announce before it may be
// sent a task: by task type, or "type:kind" for session and access tasks.
var TaskFeatures = map[string]DaemonFeature{
	string(TaskVerifyRestore):                           FeatureVerifyRestore,
	string(TaskDbImport):                                FeatureDataTransfer,
	string(TaskVolumeImport):                            FeatureDataTransfer,
	string(TaskDbExport):                                FeatureDataTransfer,
	string(TaskVolumeExport):                            FeatureDataTransfer,
	string(TaskInventory):                               FeatureInventory,
	string(TaskInspectContainer):                        FeatureContainerInspection,
	string(TaskSession) + ":" + string(SessionConsole):  FeatureConsoleSessions,
	string(TaskSession) + ":" + string(SessionData):     FeatureDataSessions,
	string(TaskAccess) + ":" + string(AccessSSH):        FeatureRemoteAccessSSH,
	string(TaskAccess) + ":" + string(AccessDatabase):   FeatureRemoteAccessDatabase,
	string(TaskAccess) + ":" + string(AccessVolume):     FeatureRemoteAccessVolume,
	string(TaskCleanup):                                 FeatureCleanupTask,
	string(TaskCertRetry):                               FeatureCertificateRetry,
	string(TaskSession) + ":" + string(SessionRecovery): FeatureRecoverySessions,
	string(TaskHibernation):                             FeatureHibernation,
	string(TaskCronRequest):                             FeatureCronRequest,
	string(TaskHostInspection):                          FeatureHostInspection,
	string(TaskObjectCopy):                              FeatureObjectCopy,
	string(TaskServerTest):                              FeatureServerTest,
	string(TaskScreenshot):                              FeatureScreenshot,
	string(TaskDbMaintenance):                           FeatureDBMaintenance,
	string(TaskDbPassword):                              FeatureDBPassword,
	string(TaskStorageSetup):                            FeatureStorage,
	string(TaskVolumeCopy):                              FeatureStorage,
}

// AllFeatures are the features of this protocol version, including those a
// launchroomd announces only when its local policy or host allows them.
var AllFeatures = []DaemonFeature{
	FeatureLinkProbe, FeatureShipLogs, FeaturePointInTime, FeatureVerifyRestore, FeatureStopSpec,
	FeatureConsoleSessions, FeatureDataSessions, FeatureGitProviders, FeatureControlPlaneURL,
	FeatureClientCertificates, FeatureCronSchedule, FeatureGeneratedDockerfile, FeatureConfigFiles,
	FeatureMongoClickHouse, FeatureDNSProviders, FeatureDataTransfer, FeaturePreparedVolumes,
	FeatureRequestAnalytics, FeatureRemoteAccessSSH, FeatureRemoteAccessDatabase, FeatureRemoteAccessVolume,
	FeatureInventory, FeatureContainerInspection, FeatureWaf, FeatureServiceStop, FeaturePhpExtensions,
	FeatureSharedVolumes,
	FeatureProbeHost, FeatureLivenessRestart, FeatureVolumeInitOwner, FeatureReleaseMounts, FeatureRecoverySessions,
	FeatureWatchdog, FeatureCleanupTask, FeatureCertificateRetry, FeatureRequestTrace, FeatureCommandRuns,
	FeatureHibernation, FeatureRouteRules, FeatureCronTimeout,
	FeatureBuildOptions, FeatureRuntimeOptions, FeatureProjectImports, FeatureProbePort, FeatureMeshExtraPorts, FeatureCronRequest,
	FeatureSecurityPatches, FeatureRedisImports, FeatureSupabaseImports, FeatureHostInspection,
	FeatureObjectCopy, FeatureBucketService, FeatureIngressStandby, FeatureImportRelay, FeatureForeignVolumeCopy,
	FeatureFinalCopy, FeatureRateLimit, FeatureCloudflareTrust, FeatureDBUpgrade, FeatureEdgeStatic, FeatureObjectCopyBackings,
	FeatureBotCheck, FeatureBucketMirror, FeatureMeilisearch, FeatureHardeningStatus, FeatureBuildCacheScopes, FeatureBackupEndpointCheck,
	FeatureHostSteal, FeatureServerTest, FeatureScreenshot, FeatureSystemUsage, FeatureDBMaintenance, FeatureSchemaCounts,
	FeatureStorage, FeatureStorageClaims, FeatureStreamTransfer, FeatureNetworkStorage, FeatureEdgeAssets,
	FeatureDBPassword, FeatureAccessRate, FeatureDBConnections, FeatureWafUninspectedBodies,
}

// ProtocolVocabulary returns the vocabulary of this protocol version;
// fieldFeatures come from the `lr:"feature=…"` tags on the documents' fields.
func ProtocolVocabulary() Vocabulary {
	fields := map[string]DaemonFeature{}
	for _, d := range Documents() {
		t := reflect.TypeOf(d.Value).Elem()
		collectFieldFeatures(t, t.Name(), fields, map[reflect.Type]bool{})
	}
	for typ, spec := range SpecTypes() {
		collectFieldFeatures(reflect.TypeOf(spec), "Task("+string(typ)+").spec", fields, map[reflect.Type]bool{})
	}
	features := slices.Clone(AllFeatures)
	slices.Sort(features)
	return Vocabulary{
		Grammars: map[string]string{
			"ulid":                 ulid,
			"publicId":             `^[a-z]{2,4}_` + ulid + `$`,
			"containerPath":        reContainerPath.String(),
			"relPath":              reRelPath.String(),
			"httpPath":             reHTTPPath.String(),
			"envName":              EnvNamePattern,
			"hostName":             reHostName.String(),
			"hostname":             reHostname.String(),
			"slug":                 reSlug.String(),
			"base64":               reBase64.String(),
			"hex64":                reHex64.String(),
			"imageRef":             reImageRef.String(),
			"databaseIdent":        reDatabaseIdent.String(),
			"s3Endpoint":           reS3Endpoint.String(),
			"bucket":               reBucket.String(),
			"region":               reRegion.String(),
			"objectPrefix":         reObjectPrefix.String(),
			"objectBucket":         reObjectBucket.String(),
			"s3Path":               reS3Path.String(),
			"urlPrefix":            reURLPrefix.String(),
			"semver":               reSemver.String(),
			"gitSha":               reGitSHA.String(),
			"cron":                 reCronExpr.String(),
			"timezone":             reTimezone.String(),
			"daemonFeature":        reDaemonFeature.String(),
			"wafPathPrefix":        reWafPathPrefix.String(),
			"wafBodyPath":          reWafBodyPath.String(),
			"forwardAuthUrl":       reForwardAuthURL.String(),
			"snapshotId":           reSnapshotID.String(),
			"walSegment":           reWalSegment.String(),
			"backupTag":            reBackupTag.String(),
			"label":                reHostLabel.String(),
			"sshFingerprint":       reSSHFingerprint.String(),
			"factText":             reFactText.String(),
			"wafLabel":             reWafLabel.String(),
			"joinToken":            reJoinToken.String(),
			"ed25519Key":           reEd25519Key.String(),
			"x25519Key":            reX25519Key.String(),
			"socketId":             reSocketID.String(),
			"teamMirrorRepository": reTeamMirrorRepo.String(),
			"composerPackage":      reComposerPackage.String(),
			"phpExtensionIdent":    rePhpExtensionIdent.String(),
			"email":                reEmail.String(),
			"hibernationKey":       reHibernationKey.String(),
			"schedulerLibrary":     reSchedulerLibrary.String(),
			"routePathPrefix":      reRoutePathPrefix.String(),
			"assetVersion":         reAssetVersion.String(),
			"redirectUrl":          reRedirectURL.String(),
			"accessPrefix":         reAccessPrefix.String(),
			"containerUser":        reContainerUser.String(),
			"stageName":            reStageName.String(),
			"httpHeaderName":       reHTTPHeaderName.String(),
			"patchName":            rePatchName.String(),
			"npmPackage":           reNpmName.String(),
			"patchVersion":         rePatchVersion.String(),
			"foreignObjectName":    reForeignObjectName.String(),
			"filesystemUuid":       reFilesystemUUID.String(),
			"filesystemType":       reFilesystemType.String(),
			"deviceNumber":         reDeviceNumber.String(),
			"nfsHost":              reNFSHost.String(),
			"nfsExportPath":        reNFSExportPath.String(),
		},
		ForbiddenMountTargets:  slices.Clone(forbiddenContainerPaths),
		ForbiddenStorageMounts: slices.Clone(forbiddenStorageMounts),

		RefusedStorageAddresses: slices.Clone(refusedStorageAddresses),
		MeshStorageAddresses:    slices.Clone(meshStorageAddresses),
		PrivateStorageAddresses: slices.Clone(privateStorageAddresses),
		Limits: map[string]int{
			"meshPortMin":                     MeshPortMin,
			"meshPortMax":                     MeshPortMax,
			"registryMeshPort":                RegistryMeshPort,
			"certStorageMeshPort":             CertStorageMeshPort,
			"linkProbeMeshPort":               LinkProbeMeshPort,
			"wafRuleMin":                      WafRuleMin,
			"wafRuleMax":                      WafRuleMax,
			"wafExcludableMin":                WafExcludableMin,
			"wafExcludableMax":                WafExcludableMax,
			"wafExclusions":                   MaxWafExclusions,
			"wafUninspectedBodies":            MaxWafUninspected,
			"listItems":                       maxListItems,
			"argv":                            maxArgv,
			"argLength":                       maxArgLen,
			"envVars":                         maxEnvVars,
			"envValueBytes":                   maxEnvValueLen,
			"messageBytes":                    MaxMessageLen,
			"logLineBytes":                    MaxLogLineLen,
			"meshAllowFrom":                   tagInt(CertStorageMeshSpec{}, "AllowFrom", "maxItems"),
			"routeUpstreams":                  tagInt(RouteSpec{}, "Upstreams", "maxItems"),
			"linkProbePeers":                  tagInt(LinkProbeSpec{}, "Peers", "maxItems"),
			"healthDurationSeconds":           int(MaxHealthDuration / time.Second),
			"restartAfterMinSeconds":          int(MinRestartAfter / time.Second),
			"restartAfterMaxSeconds":          int(MaxRestartAfter / time.Second),
			"stopTimeoutSeconds":              int(MaxStopTimeout / time.Second),
			"certRetryHosts":                  MaxCertRetryHosts,
			"hibernationIdleMinSeconds":       int(MinHibernationIdle / time.Second),
			"hibernationIdleMaxSeconds":       int(MaxHibernationIdle / time.Second),
			"hibernationMaxStage":             MaxHibernationStage,
			"accessConnectionsPerMinute":      AccessConnectionsPerMinute,
			"accessTokenConnectionsPerMinute": MaxAccessConnectionsPerMinute,
			"accessConnections":               MaxAccessConnections,
			"accessRoleConnections":           AccessRoleConnections,
			"hibernationGroups":               MaxHibernationGroups,
			"hibernationMembers":              MaxHibernationMembers,
			"routePaths":                      MaxRoutePaths,
			"routeAllowFrom":                  MaxRouteAllowFrom,
			"routeHeaders":                    MaxRouteHeaders,
			"protectionExceptions":            MaxProtectionExceptions,
			"rateLimitRules":                  MaxRateLimitRules,
			"rateLimitExcept":                 MaxRateLimitExcept,
			"rateLimitRequests":               MaxRateLimitRequests,
			"rateLimitWindowSeconds":          MaxRateLimitWindow,
			"botCheckExcept":                  MaxBotCheckExcept,
			"headerValueBytes":                maxHeaderValue,
			"tmpfsMounts":                     MaxTmpfsMounts,
			"tmpfsSizeMb":                     MaxTmpfsSizeMB,
			"cronRequestHeaders":              MaxCronRequestHeaders,
			"cronRequestHeaderBytes":          MaxCronRequestHeaderValue,
			"securityPatches":                 MaxSecurityPatches,
			"bucketMirrors":                   MaxBucketMirrors,
			"bucketMirrorMinSeconds":          int(MinBucketMirrorInterval / time.Second),
			"bucketMirrorMaxSeconds":          int(MaxBucketMirrorInterval / time.Second),
			"storages":                        MaxStorages,
			"foundStorages":                   MaxFoundStorages,
			"storageFolders":                  MaxStorageFolders,
			"storageMountPathBytes":           maxMountPath,
			"storageMarkerVersion":            StorageMarkerVersion,
			"goneServers":                     MaxGoneServers,
			"takenOver":                       MaxTakenOver,
			"nfsHostBytes":                    maxNFSHost,
			"nfsExportPathBytes":              maxNFSExportPath,
			"claimEpoch":                      MaxClaimEpoch,
		},
		IntSets: map[string][]int{
			"wafInspectBodyKib": tagInts(RouteWaf{}, "InspectBodyKiB", "enum"),
		},
		Constants: map[string]string{
			"registryAddress": RegistryAddress,
			"apiVersion":      APIVersion,
		},
		Features:      features,
		FieldFeatures: fields,
		TaskFeatures:  TaskFeatures,
		ValueFeatures: ValueFeatures,
		HintCodes:     slices.Sorted(slices.Values(hintCodes)),

		DeniedResponseHeaders: deniedResponseHeadersVocabulary(),
		CloudflareRanges:      slices.Clone(CloudflareRanges),
	}
}

// tagInt reads one numeric jsonschema tag option of a field, so a limit the
// schema states is exported without restating it.
func tagInt(v any, field, option string) int {
	values := tagInts(v, field, option)
	if len(values) != 1 {
		panic("state: " + field + " has no single " + option + " tag")
	}
	return values[0]
}

func tagInts(v any, field, option string) []int {
	f, ok := reflect.TypeOf(v).FieldByName(field)
	if !ok {
		panic("state: no field " + field)
	}
	var out []int
	for opt := range strings.SplitSeq(f.Tag.Get("jsonschema"), ",") {
		if raw, ok := strings.CutPrefix(opt, option+"="); ok {
			n, err := strconv.Atoi(raw)
			if err != nil {
				panic("state: " + field + " tag " + opt)
			}
			out = append(out, n)
		}
	}
	return out
}

// collectFieldFeatures walks t's fields; a tagged field is recorded as
// "<Document>.<json path>" ("NodeState.workloads[].schedule"), task spec
// fields as "Task(<type>).spec.<json path>".
func collectFieldFeatures(t reflect.Type, path string, out map[string]DaemonFeature, seen map[reflect.Type]bool) {
	for t.Kind() == reflect.Pointer || t.Kind() == reflect.Slice || t.Kind() == reflect.Array || t.Kind() == reflect.Map {
		if t.Kind() == reflect.Slice || t.Kind() == reflect.Array {
			path += "[]"
		}
		t = t.Elem()
	}
	if t.Kind() != reflect.Struct || seen[t] {
		return
	}
	seen[t] = true
	defer delete(seen, t)
	for i := range t.NumField() {
		f := t.Field(i)
		if !f.IsExported() {
			continue
		}
		name, _, _ := strings.Cut(f.Tag.Get("json"), ",")
		if name == "-" {
			continue
		}
		p := path
		if !f.Anonymous || name != "" {
			if name == "" {
				name = f.Name
			}
			p = path + "." + name
		}
		if feat, ok := strings.CutPrefix(f.Tag.Get("lr"), "feature="); ok {
			out[p] = DaemonFeature(feat)
		}
		collectFieldFeatures(f.Type, p, out, seen)
	}
}
