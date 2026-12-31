declare namespace App {
namespace Broadcasting {
export type BroadcastEvent = 'canvas.changed' | 'service.status' | 'deployment.updated' | 'logs.appended' | 'server.metrics' | 'service.activity' | 'security.changed' | 'backups.changed' | 'import.changed' | 'storage.updated' | 'storage.move_updated';
export type Channel = 'environments' | 'deployments' | 'servers' | 'security' | 'backups' | 'imports' | 'storage' | 'members' | 'daemon' | 'session';
export type ServiceActivityTopic = 'sessions' | 'remote_access' | 'backups' | 'imports' | 'commands' | 'upgrades' | 'passwords' | 'storage_moves';
}
namespace Data {
namespace Account {
export type PasskeyData = {
id: number,
name: string,
authenticator: string | null,
addedAgo: string | null,
lastUsedAgo: string | null,
otherAddress: string | null,
};
}
namespace Activity {
export type ActivityEntryData = {
id: string,
kind: string,
at: string,
actor: string | null,
title: string,
detail: string | null,
environmentId: string | null,
environmentName: string | null,
href: string | null,
projectId: string | null,
projectName: string | null,
status: string | null,
sha: string | null,
severity: string | null,
topic: string | null,
};
export type ActivityFiltersData = {
project: string | null,
kind: string | null,
person: string | null,
state: string | null,
limit: number,
};
export type ActivityOpenAlertsData = {
total: number,
entries: App.Data.Activity.ActivityEntryData[],
};
export type ActivityPersonData = {
id: string,
name: string,
};
export type ProjectActivityFilterData = {
kind: string | null,
person: string | null,
state: string | null,
limit: number,
};
}
namespace Alerts {
export type AlertChannelData = {
id: string,
kind: App.Enums.Alerts.AlertChannelKind,
name: string,
hint: string | null,
recipients: string[],
enabled: boolean,
minSeverity: App.Enums.Alerts.AlertSeverity,
lastDeliveryAt: string | null,
lastDeliveryOk: boolean | null,
lastError: string | null,
canManage: boolean,
fallback: boolean,
allowPrivateHosts: boolean,
events: App.Enums.Alerts.AlertDeliveryEvent[],
};
export type AlertChannelInput = {
kind: App.Enums.Alerts.AlertChannelKind,
name: string | null,
recipients: string[] | null,
secretUrl: string | null,
minSeverity: App.Enums.Alerts.AlertSeverity,
sendTest: boolean,
};
export type AlertChannelUpdateInput = {
name: string | null,
enabled: boolean | null,
minSeverity: App.Enums.Alerts.AlertSeverity | null,
recipients: string[] | null,
secretUrl: string | null,
rotateSecret: boolean,
fallback: boolean | null,
allowPrivateHosts: boolean | null,
events: string[] | null,
};
export type AlertRuleData = {
rule: App.Enums.Alerts.AlertRule,
label: string,
description: string,
group: string,
enabled: boolean,
threshold: number | null,
thresholdMin: number | null,
thresholdMax: number | null,
thresholdUnit: string | null,
duration: number | null,
durationMin: number | null,
durationMax: number | null,
lastFiredAt: string | null,
lastFiredTitle: string | null,
recommended: boolean,
critical: boolean,
thresholdDefault: number | null,
durationDefault: number | null,
forInstanceOwner: boolean,
};
export type AlertRuleInput = {
rule: App.Enums.Alerts.AlertRule,
enabled: boolean,
threshold: number | null,
duration: number | null,
};
export type AlertRulesInput = {
rules: App.Data.Alerts.AlertRuleInput[],
};
export type AlertSummaryData = {
id: string,
rule: App.Enums.Alerts.AlertRule,
severity: App.Enums.Alerts.AlertSeverity,
status: App.Enums.Alerts.AlertStatus,
title: string,
summary: string,
href: string | null,
openedAt: string,
resolvedAt: string | null,
};
export type OpenAlertData = {
id: string,
rule: App.Enums.Alerts.AlertRule,
severity: App.Enums.Alerts.AlertSeverity,
label: string,
title: string,
href: string | null,
openedAt: string,
kind: App.Enums.Alerts.AlertKind | null,
backupKind: App.Enums.Backups.BackupAlertKind | null,
value: number | null,
};
export type OutageCoverageData = {
serverName: string,
outsideServerName: string | null,
fallbackEmailAvailable: boolean,
monitorUrl: string,
publicAddress: boolean,
};
}
namespace Analytics {
export type AnalyticsAgentsData = {
browsers: number,
bots: number,
other: number,
};
export type AnalyticsData = {
range: string,
bucketSeconds: number,
timestamps: string[],
status2xx: number[],
status3xx: number[],
status4xx: number[],
status5xx: number[],
statusOther: number[],
totals: App.Data.Analytics.AnalyticsTotalsData,
servers: App.Data.Analytics.AnalyticsSplitData[],
services: App.Data.Analytics.AnalyticsSplitData[],
paths: App.Data.Analytics.AnalyticsPathData[],
pathRequests: number,
referrers: App.Data.Analytics.AnalyticsReferrerData[],
referrerRequests: number,
agents: App.Data.Analytics.AnalyticsAgentsData | null,
serversWithoutPaths: string[],
blocked: number[],
deploys: App.Data.Metrics.DeployMarkerData[],
};
export type AnalyticsPathData = {
path: string,
requests: number,
status4xx: number,
status5xx: number,
blocked: number,
};
export type AnalyticsProjectData = {
id: string,
name: string,
colorSlot: number,
environmentId: string | null,
requests: number,
previousRequests: number | null,
errorRatePct: number | null,
clientErrorPct: number | null,
requestsSeries: number[],
blocked: number,
serverErrorSeries: number[],
clientErrorSeries: number[],
iconUrl: string | null,
};
export type AnalyticsQueryData = {
range: App.Enums.AnalyticsRange,
environment: string | null,
service: string | null,
};
export type AnalyticsReferrerData = {
host: string,
requests: number,
};
export type AnalyticsSplitData = {
id: string,
name: string,
requests: number,
errorRatePct: number | null,
requestsSeries: number[],
removed: boolean,
};
export type AnalyticsTeamPathData = {
projectId: string,
projectName: string,
path: string,
requests: number,
status4xx: number,
status5xx: number,
blocked: number,
};
export type AnalyticsTotalsData = {
requests: number,
status2xx: number,
status3xx: number,
status4xx: number,
status5xx: number,
errorRatePct: number | null,
previousRequests: number | null,
previousErrorRatePct: number | null,
blocked: number,
previousBlocked: number | null,
};
export type TeamAnalyticsData = {
range: string,
bucketSeconds: number,
timestamps: string[],
totals: App.Data.Analytics.AnalyticsTotalsData,
projects: App.Data.Analytics.AnalyticsProjectData[],
servers: App.Data.Analytics.AnalyticsSplitData[],
paths: App.Data.Analytics.AnalyticsTeamPathData[],
pathRequests: number,
};
export type TrafficBlockerData = {
serviceId: string,
name: string,
logo: string,
projectId: string,
projectName: string,
environmentId: string,
environmentName: string,
status: App.Data.Canvas.NodeStatusData,
};
export type TrafficReadinessData = {
reason: App.Enums.TrafficReadinessReason,
address: string | null,
publicServices: string[],
notServing: App.Data.Analytics.TrafficBlockerData[],
moreNotServing: number,
};
}
namespace Api {
export type AnalyticsQuery = {
range: App.Enums.AnalyticsRange,
};
export type ApiAbilityOptionData = {
value: App.Enums.ApiAbility,
label: string,
description: string,
available: boolean,
default: boolean,
locked: boolean,
chosenByName: boolean,
};
export type ApiCommitData = {
sha: string,
shortSha: string,
message: string | null,
author: string | null,
ref: string | null,
};
export type ApiFailureData = {
class: App.Enums.DeploymentFailureClass | null,
message: string | null,
title: string | null,
hint: string | null,
};
export type ApiFailureExplanationData = {
key: string,
title: string,
cause: string,
fix: string,
answer: string | null,
};
export type ApiFailureFixData = {
code: App.Enums.FailureFixAction,
label: string,
oneClick: boolean,
command: string | null,
dashboardUrl: string,
port: number | null,
seconds: number | null,
server: string | null,
variable: string | null,
};
export type ApiFailureFixResultData = {
outcome: App.Enums.FailureFixOutcome,
message: string,
deployment: App.Data.Api.DeploymentResource | null,
};
export type ApiFailureHintData = {
code: string,
message: string,
};
export type ApiFailureReportData = {
deploymentId: string,
class: App.Enums.DeploymentFailureClass,
title: string,
message: string | null,
hint: string,
explanation: App.Data.Api.ApiFailureExplanationData | null,
hints: App.Data.Api.ApiFailureHintData[],
failingStep: App.Enums.DeploymentStepName | null,
excerpt: App.Data.Api.ApiLogExcerptLineData[],
errorLine: number | null,
fixes: App.Data.Api.ApiFailureFixData[],
servingCommit: string | null,
dashboardUrl: string,
};
export type ApiLogExcerptLineData = {
number: number,
stream: string,
text: string,
error: boolean,
};
export type ApiReplicaHintData = {
title: string,
detail: string,
replicas: number,
since: string,
};
export type ApiTeamData = {
id: string,
name: string,
role: App.Enums.TeamRole | null,
};
export type ApiTeamOptionData = {
id: string,
name: string,
role: App.Enums.TeamRole,
current: boolean,
abilities: App.Data.Api.ApiAbilityOptionData[],
};
export type ApiTokenData = {
id: string,
name: string,
hint: string | null,
abilities: App.Enums.ApiAbility[],
fullAccess: boolean,
client: App.Enums.ApiTokenClient,
teamId: string,
teamName: string,
expiresAt: string | null,
lastUsedAt: string | null,
lastUsedIp: string | null,
createdAt: string,
};
export type ApiTokenScopeData = {
projectId: string,
projectName: string,
serviceId: string | null,
serviceName: string | null,
};
export type ApiTraceData = {
receivedAt: string,
requestId: string,
method: string | null,
path: string | null,
protocol: string | null,
status: number,
upstreamStatus: number | null,
origin: App.Enums.Traces.TraceOrigin,
failure: App.Enums.Traces.TraceFailure | null,
edgeTimeUs: number | null,
upstreamTimeUs: number | null,
attempts: number | null,
firewall: App.Data.Traces.TraceFirewallData | null,
edge: App.Data.Api.ApiTraceServerData,
upstreamServer: App.Data.Api.ApiTraceServerData | null,
sameServer: boolean,
host: string | null,
service: App.Data.Security.SecurityServiceRefData | null,
dashboard: boolean,
endsAt: App.Enums.Traces.TraceStop,
summary: string,
logsFrom: number | null,
logsTo: number | null,
dashboardUrl: string,
bot: App.Enums.Traces.TraceBot | null,
};
export type ApiTraceServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
};
export type ApiUserData = {
name: string,
email: string,
};
export type AppUpdateResource = {
serviceId: string,
serviceName: string,
projectId: string,
projectName: string,
environmentId: string,
environmentName: string,
production: boolean,
status: App.Enums.AppUpdates.UpdateCheckStatus,
reason: string | null,
running: string | null,
moving: boolean,
runningPublishedAt: string | null,
image: string | null,
candidates: App.Data.AppUpdates.UpdateCandidateData[],
recommended: App.Data.AppUpdates.UpdateCandidateData | null,
major: App.Data.AppUpdates.UpdateCandidateData | null,
releaseNotesUrl: string | null,
checkedAt: string | null,
run: App.Data.AppUpdates.AppUpdateRunData | null,
canUpdate: boolean,
blocker: string | null,
backups: string[],
keepsData: boolean,
backupStorage: boolean,
autoUpdate: App.Enums.AppUpdates.AutoUpdateMode,
dashboardUrl: string,
};
export type ApplyFailureFixInput = {
port: number | null,
seconds: number | null,
};
export type ApproveSignInInput = {
team: string,
abilities: string[],
expiresInDays: number,
fullAccess: boolean,
};
export type ClaimCliTokenInput = {
deviceCode: string,
};
export type CliLoginRequestData = {
userCode: string,
status: App.Enums.CliLoginStatus,
expired: boolean,
clientName: string,
hostname: string | null,
version: string | null,
ip: string | null,
createdAt: string,
expiresAt: string,
fromAnotherAddress: boolean,
};
export type CliSessionData = {
deviceCode: string,
userCode: string,
verificationUrl: string,
verificationUrlComplete: string,
expiresIn: number,
interval: number,
};
export type CliTokenData = {
token: string,
expiresAt: string,
team: App.Data.Api.ApiTeamData,
abilities: App.Enums.ApiAbility[],
fullAccess: boolean,
user: App.Data.Api.ApiUserData,
};
export type ConfigContentInput = {
content: string,
};
export type CreateApiTokenInput = {
name: string,
expiresInDays: number,
abilities: string[],
fullAccess: boolean,
};
export type CreateDeployHookInput = {
name: string,
target: string,
};
export type CreateDeploymentInput = {
service: string,
ref: string | null,
sha: string | null,
redeploy: boolean,
noCache: boolean,
};
export type CreateDomainInput = {
hostname: string,
redirectTo: string | null,
};
export type CreateRobotTokenInput = {
name: string,
expiresInDays: number,
abilities: string[],
project: string | null,
service: string | null,
fullAccess: boolean,
};
export type CreateVariableInput = {
key: string,
value: string,
type: App.Enums.VariableType,
targets?: App.Data.Variables.VariableTargetData[],
};
export type CreatedApiTokenData = {
token: App.Data.Api.ApiTokenData,
plainText: string,
};
export type CreatedDeployHookData = {
hook: App.Data.Api.DeployHookData,
url: string,
};
export type CreatedRobotTokenData = {
token: App.Data.Api.RobotTokenData,
plainText: string,
};
export type CronRequestRunResource = {
task: string,
run: App.Data.Services.CronRunData | null,
};
export type DatabaseAccessResource = {
id: string,
status: App.Enums.TaskBackedAccessStatus,
engine: App.Enums.DatabaseEngine | null,
addresses: string[],
port: number | null,
database: string | null,
username: string,
password: string | null,
certificatePem: string | null,
allowWrites: boolean,
allowFrom: string[],
connectionsPerMinute: number,
connectionLimit: number,
expiresAt: string,
endReason: string | null,
};
export type DecodeTraceInput = {
value: string,
};
export type DeployEnvironmentInput = {
message: string | null,
stage: boolean,
};
export type DeployEnvironmentResultData = {
revision: number,
deployments: App.Data.Api.DeploymentResource[],
};
export type DeployHookCallData = {
deployment: string,
status: App.Enums.DeploymentStatus,
};
export type DeployHookData = {
id: string,
name: string,
hint: string,
projectName: string,
environmentName: string,
serviceName: string,
createdBy: string | null,
lastUsedAt: string | null,
lastUsedIp: string | null,
createdAt: string,
};
export type DeployHookTargetData = {
id: string,
projectName: string,
environmentName: string,
serviceName: string,
};
export type DeploymentResource = {
id: string,
environmentId: string,
serviceId: string,
serviceName: string,
status: App.Enums.DeploymentStatus,
finished: boolean,
trigger: App.Enums.DeploymentTrigger,
commit: App.Data.Api.ApiCommitData | null,
failure: App.Data.Api.ApiFailureData | null,
queuedAt: string,
startedAt: string | null,
finishedAt: string | null,
dashboardUrl: string,
checks: App.Data.Deployments.DeploymentChecksData | null,
};
export type DomainResource = {
id: string,
hostname: string,
kind: App.Enums.DomainKind,
redirectTo: string | null,
certStatus: App.Enums.CertStatus | null,
certExpiresAt: string | null,
hsts: boolean,
};
export type EnvQuery = {
secrets: boolean,
};
export type EnvironmentRefData = {
id: string,
name: string,
slug: string,
kind: App.Enums.EnvironmentKind,
};
export type EnvironmentResource = {
id: string,
projectId: string,
name: string,
slug: string,
kind: App.Enums.EnvironmentKind,
revision: number | null,
autoDeployPaused: boolean,
dashboardUrl: string,
};
export type ExportConfigQuery = {
revision: number | null,
};
export type InventoryComponentResource = {
ecosystem: string,
name: string,
version: string,
purl: string | null,
kind: string,
scope: string,
presence: string,
direct: boolean,
};
export type InventoryQuery = {
q: string,
};
export type ListAppUpdatesQuery = {
project: string | null,
};
export type ListDeploymentsQuery = {
service: string | null,
limit: number,
cursor: string | null,
};
export type ListFindingsQuery = {
level: App.Enums.Security.FindingLevel | null,
status: string,
project: string | null,
service: string | null,
limit: number,
cursor: string | null,
};
export type ListPreviewsQuery = {
pr: number | null,
open: boolean,
};
export type LogCursorQuery = {
after: number,
};
export type MeData = {
token: App.Data.Api.ApiTokenData,
user: App.Data.Api.ApiUserData,
team: App.Data.Api.ApiTeamData,
scope: App.Data.Api.ApiTokenScopeData | null,
};
export type OpenDatabaseAccessInput = {
allowWrites: boolean,
durationMinutes: number,
};
export type PreviewResource = {
id: string,
number: number,
title: string,
author: string,
repository: string,
pullRequestUrl: string | null,
headRef: string,
baseRef: string,
headSha: string,
isFork: boolean,
status: App.Enums.Previews.PreviewStatus,
statusReason: string | null,
health: App.Enums.Previews.PreviewHealth,
environmentId: string | null,
urls: App.Data.Previews.PreviewUrlData[],
deployments: App.Data.Api.DeploymentResource[],
expiresAt: string | null,
dashboardUrl: string,
};
export type ProjectResource = {
id: string,
name: string,
slug: string,
createdAt: string,
environments: App.Data.Api.EnvironmentRefData[],
dashboardUrl: string,
};
export type RedeployInput = {
noCache: boolean,
};
export type ResolvedEnvData = {
variables: Record<string, string>,
withheld: string[],
revision: number | null,
withheldReason: App.Enums.WithheldReason | null,
};
export type RobotScopeOptionData = {
id: string,
name: string,
services: App.Data.Api.RobotScopeServiceData[],
};
export type RobotScopeServiceData = {
id: string,
name: string,
};
export type RobotTokenData = {
id: string,
name: string,
hint: string | null,
abilities: App.Enums.ApiAbility[],
fullAccess: boolean,
projectId: string | null,
projectName: string | null,
serviceId: string | null,
serviceName: string | null,
createdBy: string | null,
expiresAt: string | null,
lastUsedAt: string | null,
lastUsedIp: string | null,
createdAt: string,
};
export type ServerResource = {
id: string,
name: string,
status: App.Enums.ServerStatus,
roles: App.Enums.ServerRole[],
isControlPlane: boolean,
publicIpv4: string | null,
publicIpv6: string | null,
meshIp: string | null,
daemonVersion: string | null,
lastSeenAt: string | null,
labels: Record<string, string>,
};
export type ServiceActionInput = {
processes: boolean,
};
export type ServiceActionResultData = {
service: App.Data.Api.ServiceResource,
deployments: App.Data.Api.DeploymentResource[],
};
export type ServiceDeployHooksData = {
hooks: App.Data.Api.DeployHookData[],
target: App.Data.Api.DeployHookTargetData | null,
unavailable: string | null,
canManage: boolean,
};
export type ServiceInventoryResource = {
id: string,
image: string,
platform: string,
status: string,
source: string,
distro: Record<string, string> | null,
scannedAt: string | null,
truncated: boolean,
notes: string[],
error: string | null,
components: App.Data.Api.InventoryComponentResource[],
};
export type ServiceResource = {
id: string,
environmentId: string,
name: string,
slug: string,
kind: App.Enums.ServiceKind,
status: string,
activeDeployment: App.Data.Api.DeploymentResource | null,
latestDeployment: App.Data.Api.DeploymentResource | null,
urls: string[],
dashboardUrl: string,
volumes: App.Data.Transfers.TransferVolumeData[],
stoppedAt: string | null,
replicaHint: App.Data.Api.ApiReplicaHintData | null,
};
export type StartCliSessionInput = {
clientName: string,
hostname: string | null,
version: string | null,
};
export type UpdateVariableInput = {
key?: string,
value?: string,
type?: App.Enums.VariableType,
};
export type VariableResource = {
id: string,
key: string,
type: App.Enums.VariableType,
value: string | null,
targets: App.Data.Variables.VariableTargetData[],
connection: boolean,
editable: boolean,
};
export type VariableValueData = {
key: string,
value: string,
};
export type WafSummaryResource = {
range: string,
blocked: number,
detected: number,
categories: App.Data.Security.WafCategoryCountData[],
services: App.Data.Security.WafServiceCountData[],
};
namespace Events {
export type CommandEndEvent = {
status: App.Enums.Commands.CommandRunStatus,
exitCode: number | null,
error: string | null,
};
export type CommandLinesEvent = {
lines: App.Data.Commands.CommandOutputLineData[],
cursor: number,
};
export type CommandStatusEvent = {
status: App.Enums.Commands.CommandRunStatus,
finished: boolean,
};
export type DeploymentEndEvent = {
status: App.Enums.DeploymentStatus,
};
export type DeploymentLinesEvent = {
lines: App.Data.Deployments.LogLineData[],
cursor: number,
};
export type DeploymentStatusEvent = {
status: App.Enums.DeploymentStatus,
finished: boolean,
};
export type EnvironmentLinesEvent = {
entries: App.Data.Logs.LogEntryData[],
cursor: number,
};
export type StreamReconnectEvent = {
cursor: number,
};
}
namespace Imports {
export type ImportCutoverResource = {
run: string,
domains: App.Data.Imports.Pages.ImportCutoverDomainData[],
databases: App.Data.Imports.Pages.ImportCopyLatestData[],
lowerTtlHint: boolean,
hints: App.Data.Imports.Pages.ImportCutoverHintData[],
};
export type ImportDiscoveryData = {
phase: App.Enums.Imports.DiscoveryPhase | null,
done: number,
total: number | null,
resumeAt: string | null,
failure: App.Enums.Imports.SourceFailureReason | null,
missingScopes: App.Data.Imports.MissingScope[],
reconnect: boolean,
};
export type ImportInventoryDatabaseData = {
ref: string,
name: string,
engine: App.Enums.Imports.SourceDatabaseEngine,
version: string | null,
databases: string[],
sizeBytes: number | null,
reachable: boolean,
unlock: App.Enums.Imports.DataUnlock | null,
hasBackups: boolean,
};
export type ImportInventoryEnvironmentData = {
ref: string,
name: string,
production: boolean,
ephemeral: boolean,
services: App.Data.Api.Imports.ImportInventoryServiceData[],
databases: App.Data.Api.Imports.ImportInventoryDatabaseData[],
sharedVariables: App.Data.Api.Imports.ImportInventoryVariableData[],
};
export type ImportInventoryProjectData = {
ref: string,
name: string,
chosen: boolean,
environments: App.Data.Api.Imports.ImportInventoryEnvironmentData[],
};
export type ImportInventoryResource = {
source: App.Enums.Imports.ImportSourceKind,
account: string,
readAt: string,
projects: App.Data.Api.Imports.ImportInventoryProjectData[],
warnings: string[],
};
export type ImportInventoryServiceData = {
ref: string,
name: string,
kind: App.Enums.Imports.SourceServiceKind,
repository: string | null,
branch: string | null,
image: string | null,
schedule: string | null,
replicas: number | null,
domains: string[],
variables: App.Data.Api.Imports.ImportInventoryVariableData[],
unsupported: string[],
};
export type ImportInventoryVariableData = {
key: string,
readable: boolean,
secret: boolean,
reference: boolean,
preview: boolean,
};
export type ImportPlanDataItemData = {
key: string,
project: string,
service: string,
source: string,
path: App.Enums.Imports.DataPath,
sourceDatabase: string | null,
targetDatabase: string | null,
unlock: App.Enums.Imports.DataUnlock | null,
expectedBytes: number | null,
question: string | null,
environment: string | null,
};
export type ImportPlanEnvironmentData = {
key: string,
project: string,
name: string,
source: string,
notes: string[],
};
export type ImportPlanProjectData = {
key: string,
name: string,
sourceProjects: string[],
joinedBecause: string | null,
services: App.Data.Api.Imports.ImportPlanServiceData[],
notes: string[],
fits: boolean,
serverName: string | null,
memoryMb: number,
diskMb: number,
problems: string[],
};
export type ImportPlanResource = {
run: string,
status: App.Enums.Imports.ImportRunStatus,
canStart: boolean,
startBlocked: string | null,
stats: App.Data.Imports.Pages.ImportPlanStatsData,
choices: App.Data.Imports.ImportChoices,
projects: App.Data.Api.Imports.ImportPlanProjectData[],
environments: App.Data.Api.Imports.ImportPlanEnvironmentData[],
items: App.Data.Imports.PlannedService[],
data: App.Data.Api.Imports.ImportPlanDataItemData[],
domains: App.Data.Imports.PlannedDomainItem[],
questions: App.Data.Imports.NeedsYouQuestion[],
warnings: string[],
servers: App.Data.Imports.ImportServerData[],
repositories: App.Data.Imports.Pages.ImportRepositoryData[],
};
export type ImportPlanServiceData = {
key: string,
name: string,
kind: App.Enums.ServiceKind,
parent: string | null,
notes: string[],
};
export type ImportRunResource = {
id: string,
status: App.Enums.Imports.ImportRunStatus,
finished: boolean,
sourceKind: App.Enums.Imports.ImportSourceKind,
sourceLabel: string,
account: string | null,
source: App.Data.Imports.Pages.ImportSourceData | null,
createdAt: string,
startedAt: string | null,
finishedAt: string | null,
error: string | null,
url: string,
discovery: App.Data.Api.Imports.ImportDiscoveryData | null,
progress: App.Data.Imports.Pages.ImportRunProgressData | null,
projects: App.Data.Imports.Pages.ImportRunProjectData[],
questions: App.Data.Imports.NeedsYouQuestion[],
done: App.Data.Imports.Pages.ImportDoneData | null,
};
}
}
namespace AppUpdates {
export type AppUpdateRunData = {
id: string,
status: App.Enums.AppUpdates.AppUpdateStatus,
automatic: boolean,
kind: App.Enums.AppUpdates.UpdateKind,
fromVersion: string,
toVersion: string,
actor: string | null,
deploymentId: string | null,
deploymentHref: string | null,
message: string | null,
backupNote: string | null,
backingUp: string[],
startedAt: string,
finishedAt: string | null,
watchUntil: string | null,
};
export type AutoUpdateData = {
mode: App.Enums.AppUpdates.AutoUpdateMode,
window: App.Data.AppUpdates.UpdateWindowData | null,
};
export type ServiceUpdateData = {
serviceId: string,
serviceName: string,
logo: string,
projectId: string,
projectName: string,
environmentId: string,
environmentName: string,
production: boolean,
status: App.Enums.AppUpdates.UpdateCheckStatus,
reason: string | null,
running: string | null,
moving: boolean,
standsOut: boolean,
runningPublishedAt: string | null,
image: string | null,
candidates: App.Data.AppUpdates.UpdateCandidateData[],
recommended: App.Data.AppUpdates.UpdateCandidateData | null,
major: App.Data.AppUpdates.UpdateCandidateData | null,
releaseNotesUrl: string | null,
checkedAt: string | null,
run: App.Data.AppUpdates.AppUpdateRunData | null,
checkable: boolean,
canUpdate: boolean,
blocker: string | null,
backups: string[],
keepsData: boolean,
backupStorage: boolean,
watchMinutes: number,
autoUpdate: App.Enums.AppUpdates.AutoUpdateMode,
window: App.Data.AppUpdates.UpdateWindowData | null,
autoBlocker: string | null,
};
export type StartAppUpdateData = {
tag: string,
releaseNotesRead: boolean,
};
export type UpdateCandidateData = {
kind: App.Enums.AppUpdates.UpdateKind,
tag: string,
version: string,
digest: string | null,
publishedAt: string | null,
firstSeenAt: string,
curatedBy: string | null,
};
export type UpdateWindowData = {
days: number[],
start: string,
hours: number,
timezone: string,
};
}
namespace Attention {
export type AttentionItemData = {
key: string,
kind: string,
state: App.Enums.StatusTone,
title: string,
context: string | null,
detail: string | null,
at: string | null,
href: string,
action: string,
};
export type AttentionSummaryData = {
items: App.Data.Attention.AttentionItemData[],
more: number,
};
}
namespace Audit {
export type AuditActor = {
type: App.Enums.ActorType,
id: number | null,
ip: string | null,
userAgent: string | null,
token: string | null,
};
export type AuditChainVerification = {
valid: boolean,
checked: number,
firstInvalidId: number | null,
problem: App.Enums.Audit.AuditChainProblem | null,
message: string | null,
checkpointId: number | null,
checkpoints: number,
verifiedUpTo: string | null,
lastEventId: number | null,
incremental: boolean,
};
export type AuditEntryData = {
action: App.Enums.AuditAction,
actor: App.Data.Audit.AuditActor,
teamId: number | null,
subjectType: string | null,
subjectId: string | null,
meta: Record<string, string | number | boolean | null | string[]>,
};
export type AuditSinkInput = {
kind: App.Enums.Audit.AuditSinkKind,
name: string | null,
host: string | null,
port: number | null,
caCertificate: string | null,
secretUrl: string | null,
endpoint: string | null,
bucket: string | null,
region: string | null,
prefix: string | null,
accessKeyId: string | null,
secretAccessKey: string | null,
retentionDays: number | null,
lockMode: string | null,
allowPrivateNetwork: boolean,
};
export type AuditSinkUpdateInput = {
name: string | null,
enabled: boolean | null,
rotateSecret: boolean,
};
}
namespace Backups {
export type BackupActionData = {
url: string | null,
disabled: App.Data.Backups.BackupDisabledReasonData | null,
};
export type BackupAttentionData = {
id: string,
name: string,
};
export type BackupBatchProgressData = {
id: string,
startedAt: string,
finishedAt: string | null,
total: number,
succeeded: number,
failed: number,
running: number,
queued: number,
refused: {
name: string,
message: string,
}[],
failures: {
itemId: string,
name: string,
error: string | null,
}[],
};
export type BackupDayData = {
date: string,
status: string,
};
export type BackupDestinationData = {
id: string,
name: string,
scope: App.Enums.Backups.DestinationScope,
endpoint: string,
bucket: string,
region: string | null,
prefix: string,
allowPrivateNetwork: boolean,
isDefault: boolean,
status: App.Enums.Backups.DestinationStatus,
lastCheckedAt: string | null,
lastError: string | null,
scheduleCount: number,
canManage: boolean,
errorKind: App.Enums.Backups.DestinationErrorKind | null,
usage: App.Data.Backups.DestinationUsageData | null,
updateUrl: string | null,
testUrl: string | null,
removeUrl: string | null,
runCount: number,
sharedWithLaunchroom: boolean,
repositoryPasswordUrl: string | null,
};
export type BackupDestinationInput = {
name: string,
endpoint: string,
bucket: string,
region: string | null,
prefix: string,
accessKeyId: string | null,
secretAccessKey: string | null,
repositoryPassword: string | null,
allowPrivateNetwork: boolean,
makeDefault: boolean,
protectLaunchroom: boolean,
};
export type BackupDisabledReasonData = {
code: App.Enums.Backups.BackupBlocker,
message: string,
fixLabel: string | null,
fixHref: string | null,
};
export type BackupEverythingData = {
action: App.Data.Backups.BackupActionData,
batch: App.Data.Backups.BackupBatchProgressData | null,
};
export type BackupGroupData = {
key: string,
kind: 'launchroom' | 'project',
projectId: string | null,
name: string,
items: App.Data.Backups.BackupItemData[],
};
export type BackupItemData = {
id: string,
kind: App.Enums.Backups.BackupItemKind,
name: string,
serviceName: string | null,
mountPath: string | null,
engine: string | null,
engineVersion: string | null,
projectName: string | null,
environmentName: string | null,
environmentKind: App.Enums.EnvironmentKind | null,
serviceInstanceId: string | null,
volumeId: string | null,
state: App.Enums.Backups.BackupItemState,
lastSucceededAt: string | null,
lastSizeBytes: number | null,
liveSizeBytes: number | null,
nextRunAt: string | null,
lastError: string | null,
days: App.Data.Backups.BackupDayData[],
schedule: App.Data.Backups.BackupItemScheduleData | null,
run: App.Data.Backups.BackupRunProgressData | null,
backUp: App.Data.Backups.BackupActionData,
volumeBackup: App.Data.Backups.BackupVolumeSwitchData | null,
restoreHref: string | null,
historyHref: string | null,
storageRemoved: boolean,
storage: string | null,
};
export type BackupItemScheduleData = {
id: string,
cron: string,
cronDescription: string | null,
retentionSummary: string,
enabled: boolean,
sharedWithVolumes: number,
updateUrl: string | null,
detail: App.Data.Backups.BackupScheduleData | null,
};
export type BackupLiveData = {
channel: string,
event: string,
pollMs: number | null,
};
export type BackupRunData = {
id: string,
reason: App.Enums.Backups.BackupReason,
status: App.Enums.Backups.BackupRunStatus,
snapshotId: string | null,
shortSnapshotId: string | null,
sizeBytes: number | null,
server: string | null,
error: string | null,
createdAt: string | null,
startedAt: string | null,
finishedAt: string | null,
subject: App.Enums.Backups.BackupSubject,
durationMs: number | null,
};
export type BackupRunProgressData = {
runId: string,
state: 'queued' | 'running',
phase: App.Enums.Backups.BackupRunPhase,
waitingFor: string | null,
waitingBehind: string | null,
bytesDone: number | null,
bytesExpected: number | null,
expectedIsEstimate: boolean,
percent: number | null,
queuedAt: string | null,
startedAt: string | null,
elapsedMs: number | null,
usualDurationMs: number | null,
reason: App.Enums.Backups.BackupReason,
};
export type BackupScheduleData = {
id: string,
subject: App.Enums.Backups.BackupSubject,
label: string,
projectName: string | null,
environmentName: string | null,
serviceId: string | null,
destinationId: string,
destinationName: string,
cron: string,
retention: App.Data.Backups.RetentionData,
retentionLimits: App.Data.Backups.RetentionLimitsData,
retentionSummary: string,
enabled: boolean,
nextRunAt: string | null,
health: App.Data.Backups.ServiceBackupStatusData,
canManage: boolean,
cronDescription: string | null,
href: string | null,
};
export type BackupScheduleInput = {
cron: string | null,
retention: App.Data.Backups.RetentionData | null,
enabled: boolean,
destination: string | null,
};
export type BackupStorageData = {
destinations: App.Data.Backups.BackupDestinationData[],
removed: App.Data.Backups.RemovedDestinationData[],
canManage: boolean,
add: App.Data.Backups.BackupActionData,
canProtectLaunchroom: boolean,
};
export type BackupTrendPointData = {
id: string,
subject: App.Enums.Backups.BackupSubject,
status: App.Enums.Backups.BackupRunStatus,
at: string,
sizeBytes: number | null,
durationMs: number | null,
};
export type BackupVerificationCheckData = {
name: string,
passed: boolean,
detail: string | null,
};
export type BackupVerificationData = {
id: string,
status: App.Enums.Backups.VerificationStatus,
subject: App.Enums.Backups.BackupSubject,
shortSnapshotId: string,
snapshotTakenAt: string | null,
checks: App.Data.Backups.BackupVerificationCheckData[],
tables: number | null,
rows: number | null,
files: number | null,
bytes: number | null,
restoredTo: string | null,
durationMs: number | null,
error: string | null,
createdAt: string | null,
finishedAt: string | null,
details: string | null,
};
export type BackupVolumeData = {
id: string,
mountPath: string,
consistency: App.Enums.Backups.VolumeConsistency,
server: string | null,
updateUrl: string,
backupEnabled: boolean,
turnedOffBy: string | null,
turnedOffAt: string | null,
backupUrl: string | null,
liveSizeBytes: number | null,
lastSizeBytes: number | null,
lastSucceededAt: string | null,
looksLikeCache: boolean,
storage: string | null,
severalServers: boolean,
};
export type BackupVolumeSwitchData = {
enabled: boolean,
url: string | null,
looksLikeCache: boolean,
};
export type BackupsPageData = {
teamId: string,
summary: App.Data.Backups.BackupsSummaryData,
groups: App.Data.Backups.BackupGroupData[],
notBackedUp: App.Data.Backups.NotBackedUpItemData[],
storage: App.Data.Backups.BackupStorageData,
launchroom: App.Data.Backups.LaunchroomBackupData | null,
everything: App.Data.Backups.BackupEverythingData,
live: App.Data.Backups.BackupLiveData,
};
export type BackupsSummaryData = {
state: App.Enums.Backups.BackupsSummaryState,
total: number,
ok: number,
running: number,
queued: number,
waiting: number,
failed: number,
overdue: number,
attention: App.Data.Backups.BackupAttentionData[],
lastSucceededAt: string | null,
nextRunAt: string | null,
};
export type CopyDestinationData = {
from: string,
repositoryPassword: string | null,
};
export type DeletionRequestData = {
id: string,
subjectType: string,
subjectName: string,
status: App.Enums.Backups.DeletionRequestStatus,
error: string | null,
runs: {
service: string,
volume: string | null,
status: string,
error: string | null,
}[],
createdAt: string | null,
canRetry: boolean,
canSkip: boolean,
urls: {
retry: string,
skip: string,
},
};
export type DestinationUsageData = {
destinationId: string,
lastBackupAt: string | null,
databaseBytes: number,
volumeBytes: number,
controlPlaneBytes: number,
};
export type LaunchroomBackupData = {
isOwner: boolean,
item: App.Data.Backups.BackupItemData,
destination: App.Data.Backups.BackupDestinationData | null,
copiedFrom: string | null,
setup: App.Data.Backups.BackupActionData,
runs: App.Data.Backups.BackupRunData[],
recoveryKit: App.Data.Backups.RecoveryKitData | null,
};
export type NotBackedUpItemData = {
id: string,
kind: 'database' | 'volume' | 'service' | 'environment',
name: string,
serviceName: string | null,
projectName: string | null,
environmentName: string | null,
reason: App.Enums.Backups.NotBackedUpReason,
turnedOffBy: string | null,
turnedOffAt: string | null,
turnOn: App.Data.Backups.BackupActionData | null,
schedule: App.Data.Backups.BackupScheduleData | null,
href: string | null,
};
export type PointInTimeData = {
supported: boolean,
enabled: boolean,
keepDays: number,
state: App.Enums.Backups.WalArchiveState | null,
lastArchivedAt: string | null,
pendingSegments: number,
message: string | null,
windowStart: string | null,
windowEnd: string | null,
nextBaseBackupAt: string | null,
canConfigure: boolean,
serverReady: boolean,
updateUrl: string,
};
export type PointInTimeSettingsData = {
enabled: boolean,
keepDays: number,
};
export type RecoveryKitData = {
step: App.Enums.Backups.RecoveryKitStep,
destinationConfigured: boolean,
passphraseSet: boolean,
passphraseSetAt: string | null,
kitDownloadedAt: string | null,
kitConfirmedAt: string | null,
needsAttention: boolean,
passphraseUrl: string,
downloadUrl: string,
confirm: App.Data.Backups.BackupActionData,
resetReason: 'passphrase_changed' | 'storage_changed' | null,
};
export type RecoveryKitStatusData = {
destinationConfigured: boolean,
passphraseSet: boolean,
passphraseSetAt: string | null,
kitDownloadedAt: string | null,
kitConfirmedAt: string | null,
needsAttention: boolean,
};
export type RecoveryPassphraseData = {
passphrase: string,
};
export type RemovedDestinationData = {
id: string,
name: string,
endpoint: string,
bucket: string,
prefix: string,
removedAt: string | null,
runs: number,
lastBackupAt: string | null,
passwordKept: boolean,
repositoryPasswordUrl: string | null,
};
export type RestoreDayData = {
date: string,
points: App.Data.Backups.SnapshotData[],
};
export type RestorePlanData = {
bytes: number | null,
estimatedFromBytes: number | null,
server: string | null,
device: App.Data.Servers.DeviceData | null,
places: App.Data.Storage.StorageChoiceData[],
suggested: string | null,
current: string | null,
anyServer: boolean,
lost: string | null,
refusal: string | null,
warnings: string[],
needsConfirmation: boolean,
canAddStorage: boolean,
};
export type RestorePlanQuery = {
mode: App.Enums.Backups.RestoreMode,
snapshot: string | null,
pointInTime: boolean,
at: string | null,
};
export type RestoreRunData = {
id: string,
mode: App.Enums.Backups.RestoreMode,
status: App.Enums.Backups.RestoreRunStatus,
shortSnapshotId: string,
targetServiceId: string | null,
targetServiceName: string | null,
error: string | null,
createdAt: string | null,
finishedAt: string | null,
swapUrl: string | null,
pointInTime: boolean,
requestedTime: string | null,
restoredTo: string | null,
details: string | null,
};
export type RestoreSnapshotData = {
mode: App.Enums.Backups.RestoreMode,
snapshot: string | null,
confirmation: string | null,
pointInTime: boolean,
at: string | null,
storage: string | null,
confirmed: boolean,
};
export type RetentionData = {
keepLast: number,
keepHourly: number,
keepDaily: number,
keepWeekly: number,
keepMonthly: number,
keepWithinHours: number,
};
export type RetentionLimitsData = {
keepHourly: App.Data.Forms.NumberRangeData,
keepDaily: App.Data.Forms.NumberRangeData,
keepWeekly: App.Data.Forms.NumberRangeData,
keepMonthly: App.Data.Forms.NumberRangeData,
};
export type ServiceBackupStatusData = {
status: App.Enums.Backups.BackupHealth,
lastSuccessfulAt: string | null,
nextRunAt: string | null,
lastError: string | null,
};
export type ServiceBackupsData = {
serviceInstanceId: string,
serviceName: string,
confirmationText: string,
subject: App.Enums.Backups.BackupSubject | null,
engine: string | null,
supported: boolean,
restoreSupported: boolean,
destinationName: string | null,
schedule: App.Data.Backups.BackupScheduleData | null,
status: App.Data.Backups.ServiceBackupStatusData,
snapshots: App.Data.Backups.SnapshotData[],
listingStatus: App.Enums.Backups.SnapshotListingStatus | null,
listingFetchedAt: string | null,
listingError: string | null,
runs: App.Data.Backups.BackupRunData[],
restores: App.Data.Backups.RestoreRunData[],
canBackup: boolean,
canRestoreAsNew: boolean,
canRestoreInPlace: boolean,
urls: {
backup: string,
refresh: string,
restore: string,
self: string,
verify: string,
},
volumes: App.Data.Backups.BackupVolumeData[],
canConfigure: boolean,
deletion: App.Data.Backups.DeletionRequestData | null,
pointInTime: App.Data.Backups.PointInTimeData | null,
verification: App.Data.Backups.BackupVerificationData | null,
canVerify: boolean,
trend: App.Data.Backups.BackupTrendPointData[],
inFlight: App.Data.Backups.BackupRunProgressData[],
backUp: App.Data.Backups.BackupActionData | null,
timeline: App.Data.Backups.RestoreDayData[],
inPlaceTakesSafetyCopy: boolean,
unsupportedReason: string | null,
detailsMatter: boolean,
};
export type SnapshotData = {
id: string,
shortId: string,
time: string,
sizeBytes: number | null,
reason: string | null,
source: App.Enums.Backups.SnapshotSource,
volumeId: string | null,
mountPath: string | null,
details: string | null,
};
export type SwapRestoreData = {
confirmation: string,
};
export type VolumeBackupSettingsData = {
consistency: App.Enums.Backups.VolumeConsistency,
};
export type VolumeBackupToggleData = {
enabled: boolean,
};
}
namespace Blueprints {
export type BlueprintBuild = {
context: string,
dockerfile: string | null,
target: string | null,
repository: string | null,
branch: string | null,
builder: string | null,
installCommand: string | null,
buildCommand: string | null,
};
export type BlueprintConnection = {
to: string,
style: App.Enums.ConnectionStyle,
};
export type BlueprintDatabase = {
engine: App.Enums.DatabaseEngine,
version: string,
flavour: App.Enums.DatabaseFlavour | null,
};
export type BlueprintDomain = {
hostname: string,
redirectTo: string | null,
www: boolean,
headers: Record<string, string>,
};
export type BlueprintEdgeData = {
from: string,
to: string,
type: 'connection' | 'process',
};
export type BlueprintFirewallException = {
rule: number | null,
path: string,
};
export type BlueprintFirewallPreviewData = {
rule: number | null,
path: string,
message: string,
};
export type BlueprintNote = {
kind: App.Enums.BlueprintNoteKind,
message: string,
field: string | null,
line: number | null,
};
export type BlueprintOrigin = {
source: App.Enums.Imports.ImportSourceKind,
project: string,
ref: string,
scope: string | null,
};
export type BlueprintPreviewData = {
services: App.Data.Blueprints.BlueprintServicePreviewData[],
edges: App.Data.Blueprints.BlueprintEdgeData[],
cpus: number,
memoryMb: number,
volumes: number,
sharedVariables: number,
};
export type BlueprintScaling = {
replicas: number | null,
cpus: number | null,
memoryMb: number | null,
};
export type BlueprintService = {
key: string,
name: string,
kind: App.Enums.ServiceKind,
logo: string | null,
image: string | null,
build: App.Data.Blueprints.BlueprintBuild | null,
database: App.Data.Blueprints.BlueprintDatabase | null,
parent: string | null,
port: number | null,
public: boolean,
domain: string | null,
entrypoint: string[] | null,
startCommand: string[] | null,
healthcheck: App.Data.Services.HealthcheckSettings | null,
scaling: App.Data.Blueprints.BlueprintScaling | null,
capabilities: string[],
volumes: string[],
variables: App.Data.Blueprints.BlueprintVariable[],
connections: App.Data.Blueprints.BlueprintConnection[],
notes: App.Data.Blueprints.BlueprintNote[],
files: App.Data.Services.ConfigFile[],
provides: App.Data.Blueprints.BlueprintVariable[],
backupConsistency: App.Enums.Backups.VolumeConsistency | null,
stopTimeoutSeconds: number | null,
stopSignal: string | null,
shmSizeMb: number | null,
tmpfs: App.Data.Services.TmpfsMount[],
user: string | null,
releaseCommand: string[] | null,
schedule: App.Data.Services.ScheduleSettings | null,
domains: App.Data.Blueprints.BlueprintDomain[],
origin: App.Data.Blueprints.BlueprintOrigin | null,
privatePorts: number[],
firewallExceptions: App.Data.Blueprints.BlueprintFirewallException[],
buckets: App.Data.Services.BucketSettings[],
external: App.Data.Services.ExternalSource | null,
};
export type BlueprintServicePreviewData = {
key: string,
name: string,
kind: App.Enums.ServiceKind,
logo: string,
subtitle: string,
group: 'public' | 'internal' | 'data',
port: number | null,
public: boolean,
replicas: number,
cpus: number,
memoryMb: number,
volumes: number,
variables: App.Data.Blueprints.BlueprintVariablePreviewData[],
notes: App.Data.Blueprints.BlueprintNote[],
choice: App.Data.Blueprints.ServiceChoiceData | null,
privatePorts: number[],
firewallExceptions: App.Data.Blueprints.BlueprintFirewallPreviewData[],
};
export type BlueprintVariable = {
key: string,
value: string,
secret: boolean,
previews: boolean,
};
export type BlueprintVariablePreviewData = {
key: string,
secret: boolean,
generated: boolean,
reference: boolean,
};
export type ComposeImportData = {
source: string,
compose: string | null,
repository: string | null,
branch: string | null,
envFile: string | null,
files: Record<string, string>,
databases: Record<string, string>,
convertBindMounts: boolean,
name: string | null,
deploy: boolean,
};
export type ComposeInputData = {
name: string,
status: 'provided' | 'generated' | 'missing',
required: boolean,
secret: boolean,
message: string | null,
};
export type ComposePreviewData = {
preview: App.Data.Blueprints.BlueprintPreviewData | null,
notes: App.Data.Blueprints.BlueprintNote[],
inputs: App.Data.Blueprints.ComposeInputData[],
missingFiles: string[],
skipped: App.Data.Blueprints.SkippedServiceData[],
suggestedName: string | null,
path: string | null,
error: string | null,
errorLine: number | null,
};
export type ProjectBlueprint = {
name: string,
services: App.Data.Blueprints.BlueprintService[],
sharedVariables: App.Data.Blueprints.BlueprintVariable[],
version: number,
};
export type ServiceChoiceData = {
service: string,
engine: App.Enums.DatabaseEngine | null,
managed: boolean | null,
bindMounts: number,
engineLabel: string | null,
};
export type SkippedServiceData = {
name: string,
reason: string,
line: number | null,
needsRepository: boolean,
};
}
namespace Broadcasts {
export type BackupsChangedData = {
teamId: string,
scope: string,
};
export type CanvasChangedData = {
serviceId: string | null,
};
export type DeploymentUpdatedData = {
deploymentId: string,
environmentId: string,
serviceId: string,
status: App.Enums.DeploymentStatus,
statusChanged: boolean,
projectId: string | null,
serviceName: string | null,
commitSha: string | null,
url: string | null,
liveMoment: boolean,
};
export type ImportChangedData = {
teamId: string,
runId: string,
status: App.Enums.Imports.ImportRunStatus,
notice: string | null,
};
export type LogsAppendedData = object;
export type SecurityChangedData = {
teamId: string,
};
export type ServerMetricsData = {
serverId: string,
at: string,
};
export type ServiceActivityData = {
serviceId: string,
topic: App.Broadcasting.ServiceActivityTopic,
};
export type ServiceStatusChangedData = {
serviceIds: string[],
};
export type StorageMoveUpdatedData = {
teamId: string,
moveId: string,
};
export type StorageUpdatedData = {
teamId: string,
storageId: string | null,
};
}
namespace Buckets {
export type BucketBackingData = {
provider: App.Enums.Buckets.StorageProvider,
label: string,
logo: string,
endpoint: string,
region: string,
pathStyle: boolean,
buckets: App.Data.Buckets.RemoteBucketData[],
status: App.Enums.Buckets.BucketBackingStatus,
accessKeyHint: string | null,
checkedAt: string | null,
previewsInherit: boolean,
copyFiles: boolean,
copiesDone: number | null,
copiesTotal: number | null,
progress: string | null,
copied: App.Data.Buckets.CopyTotalsData | null,
error: string | null,
};
export type BucketCopyServerData = {
id: string,
name: string,
eligible: boolean,
reason: string | null,
needMb: number | null,
freeMb: number | null,
};
export type BucketCopySettingsData = {
copy: App.Data.Buckets.BucketCopyStatusData | null,
unavailable: string | null,
servers: App.Data.Buckets.BucketCopyServerData[],
primary: string | null,
primaryOnline: boolean,
primaryLastSeenAt: string | null,
sizeMb: number | null,
canManage: boolean,
};
export type BucketCopyStatusData = {
server: string,
serverOnline: boolean,
status: App.Enums.Buckets.BucketStandbyStatus,
lastSyncedAt: string | null,
lastPassAt: string | null,
objects: number,
bytes: number,
objectsBehind: number,
bytesBehind: number,
pendingDeletes: number,
guardSince: string | null,
approvedDeletes: number | null,
error: string | null,
errorSince: string | null,
failedOverAt: string | null,
failedOverFrom: string | null,
createdAt: string,
};
export type BucketCopyUsedData = {
from: string,
to: string,
lastSyncedAt: string | null,
offlineSince: string | null,
objectsBehind: number,
bytesBehind: number,
};
export type BucketStorageData = {
provider: App.Enums.Buckets.StorageProvider | null,
label: string,
logo: string | null,
};
export type BucketStorageSettingsData = {
environmentKind: App.Enums.EnvironmentKind,
environmentName: string,
storage: App.Data.Buckets.BucketStorageData,
backing: App.Data.Buckets.BucketBackingData | null,
buckets: string[],
others: App.Data.Buckets.EnvironmentStorageData[],
hasFilesHere: boolean,
domain: string | null,
canManage: boolean,
canAllowPrivateNetwork: boolean,
previewsLocked: boolean,
copy: App.Data.Buckets.BucketCopySettingsData | null,
};
export type CopyTotalsData = {
objects: number,
bytes: number,
copied: number,
present: number,
};
export type EnvironmentStorageData = {
name: string,
kind: App.Enums.EnvironmentKind,
storage: App.Data.Buckets.BucketStorageData,
};
export type ExternalStorageInput = {
provider: App.Enums.Buckets.StorageProvider,
endpoint: string,
region: string,
pathStyle: boolean,
accessKeyId: string,
secretAccessKey: string,
buckets: App.Data.Buckets.RemoteBucketInput[],
copyFiles: boolean,
allowPrivateNetwork: boolean,
};
export type KeepBucketCopyInput = {
server: string,
};
export type MoveStorageHereInput = {
copyFiles: boolean,
};
export type RemoteBucketData = {
name: string,
remote: string,
};
export type RemoteBucketInput = {
name: string,
remote: string,
};
export type UpdateExternalStorageInput = {
accessKeyId: string | null,
secretAccessKey: string | null,
previewsInherit: boolean | null,
};
}
namespace Canvas {
export type AddDomainData = {
hostname: string,
redirectTo: string | null,
withWww: boolean,
redirect: App.Data.Domains.DomainRedirectData | null,
};
export type AddServiceData = {
name: string,
kind: App.Enums.ServiceKind,
repository: string | null,
branch: string | null,
rootDirectory: string | null,
image: string | null,
port: number | null,
engine: App.Enums.DatabaseEngine | null,
version: string | null,
flavour: App.Enums.DatabaseFlavour | null,
parentServiceId: string | null,
startCommand: string[] | null,
position: App.Data.Canvas.CanvasPositionData | null,
connectTo: string[] | null,
buckets: App.Data.Services.BucketSettings[] | null,
preset: string | null,
keys: App.Data.Services.ExternalKey[] | null,
values: Record<string, string | null> | null,
storage: string | null,
schedule: App.Data.Services.ScheduleSettings | null,
};
export type AdvancedServiceData = {
serviceId: string,
instanceId: string,
environmentId: string,
networkName: string,
imageRepository: string | null,
image: string | null,
activeDeploymentId: string | null,
workloads: App.Data.Canvas.WorkloadData[],
capabilityOptions: App.Data.Canvas.CapabilityOptionData[],
rootImage: boolean,
};
export type CanvasEdgeData = {
id: string,
type: App.Enums.CanvasEdgeType,
source: string,
target: string,
variables: string[],
mode: App.Enums.ConnectionMode | null,
style: App.Enums.ConnectionStyle | null,
staged: boolean,
via: string | null,
absent: boolean,
};
export type CanvasLayoutData = {
positions: Record<string, App.Data.Canvas.CanvasPositionData>,
};
export type CanvasNodeData = {
id: string,
instanceId: string,
name: string,
slug: string,
kind: App.Enums.ServiceKind,
capabilities: App.Data.Canvas.ServiceCapabilitiesData,
logo: string,
subtitle: string,
status: App.Data.Canvas.NodeStatusData,
domain: string | null,
privateAddress: string | null,
replicas: number,
volume: string | null,
disk: string | null,
server: string | null,
staged: App.Enums.ChangeEffect | null,
removed: boolean,
enabled: boolean,
parentId: string | null,
position: App.Data.Canvas.CanvasPositionData | null,
backup: App.Data.Backups.ServiceBackupStatusData | null,
placementIssue: App.Data.Canvas.PlacementIssueData | null,
openAlerts: App.Data.Alerts.OpenAlertData[],
analyticsView: App.Enums.AnalyticsView,
stagedSummary: string | null,
schedule: string | null,
request: string | null,
brokenReferences: number,
securityUpdates: number,
securityFinding: string | null,
restoreTestedAt: string | null,
firstDeploy: App.Data.Canvas.FirstDeployData | null,
servedByEdge: boolean,
storage: App.Data.Buckets.BucketStorageData | null,
external: App.Data.Canvas.ExternalNodeData | null,
};
export type CanvasPositionData = {
x: number,
y: number,
};
export type CanvasThumbnailData = {
nodes: App.Data.Canvas.CanvasThumbnailNodeData[],
edges: App.Data.Canvas.CanvasThumbnailEdgeData[],
aspectRatio: number,
positioned: boolean,
};
export type CanvasThumbnailEdgeData = {
source: string,
target: string,
type: string,
};
export type CanvasThumbnailNodeData = {
id: string,
kind: App.Enums.ServiceKind,
logo: string,
x: number,
y: number,
name: string | null,
};
export type CanvasVolumeData = {
id: string,
ownerId: string,
mountPath: string,
sizeBytes: number | null,
server: string | null,
storage: string | null,
staged: boolean,
removing: boolean,
mounts: App.Data.Canvas.CanvasVolumeMountData[],
position: App.Data.Canvas.CanvasPositionData | null,
};
export type CanvasVolumeMountData = {
serviceId: string,
mountPath: string,
owner: boolean,
staged: boolean,
removing: boolean,
};
export type CapabilityOptionData = {
name: string,
label: string,
description: string,
};
export type CommonVariableData = {
key: string,
value: string | null,
hasDefault: boolean,
};
export type ConnectionPreviewData = {
mode: App.Enums.ConnectionMode,
style: App.Enums.ConnectionStyle,
styles: App.Enums.ConnectionStyle[],
modes: App.Enums.ConnectionMode[],
variables: App.Data.Canvas.ConnectionVariableData[],
error: string | null,
};
export type ConnectionVariableData = {
key: string,
value: string,
};
export type CreateConnectionData = {
from: string,
to: string,
mode: App.Enums.ConnectionMode,
style: App.Enums.ConnectionStyle,
};
export type DatabaseEngineOptionData = {
engine: App.Enums.DatabaseEngine,
label: string,
versions: string[],
defaultVersion: string,
tagline: string,
provides: string[],
category: App.Drivers.DatabaseEngines.DatabaseEngineCategory,
flavours: App.Data.Canvas.DatabaseFlavourOptionData[],
connectionKeys: Record<string, string[]>,
};
export type DatabaseFlavourOptionData = {
flavour: App.Enums.DatabaseFlavour,
label: string,
tagline: string,
versions: string[],
unavailable: string | null,
};
export type DeployDayData = {
date: string,
total: number,
failed: number,
};
export type DetectedPlanData = {
builder: App.Enums.Builds.ChosenBuilder | null,
builderReason: App.Enums.Builds.BuilderReason | null,
framework: string | null,
frameworkVersion: string | null,
provider: string | null,
packageManager: string | null,
runtime: string | null,
runtimeSource: string | null,
packages: App.Data.Protocol.V1.ResolvedPackage[],
installCommand: string | null,
buildCommand: string | null,
startCommand: string | null,
port: number | null,
healthPath: string | null,
releaseCommand: string | null,
railpackVersion: string | null,
presets: App.Data.Protocol.V1.AppliedPreset[],
buildVariables: string[],
runtimeVariableCount: number,
envReferences: string[],
generatedSecrets: string[],
warnings: string[],
planJson: Record<string, any> | null,
next: App.Data.Protocol.V1.NextBuildInfo | null,
phpExtensions: string[],
envAliases: string[],
requiredSecrets: App.Data.Protocol.V1.RequiredSecret[],
missingSecrets: string[],
volumeSuggestions: App.Data.Protocol.V1.VolumeSuggestion[],
sqliteWarning: string | null,
unsetVariables: App.Data.Canvas.UnsetVariablesData | null,
};
export type DnsRecordData = {
type: string,
name: string,
value: string,
};
export type DomainData = {
id: string,
hostname: string,
kind: App.Enums.DomainKind,
redirectTo: string | null,
certificate: App.Data.Domains.CertificateData | null,
dnsRecords: App.Data.Canvas.DnsRecordData[],
staged: boolean,
canDelete: boolean,
verification: App.Data.Domains.DnsCheckData | null,
wwwRedirect: boolean,
cnameTarget: string | null,
apex: boolean,
canRedirectWww: boolean,
hsts: boolean,
canSetHsts: boolean,
redirect: App.Data.Domains.DomainRedirectData | null,
targetPort: number | null,
headers: App.Data.Domains.DomainHeaderData[],
allowFrom: string[],
paths: App.Data.Domains.DomainPathData[],
canRoute: boolean,
zone: string | null,
dnsProvider: App.Enums.Domains.DnsProvider | null,
rateLimit: App.Data.Domains.DomainRateLimitData | null,
throughCloudflare: boolean,
dnsSetup: App.Enums.Dns.DnsSetupOffer | null,
botCheck: App.Data.Domains.DomainBotCheckData | null,
};
export type EdgeServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
device: App.Data.Servers.DeviceData | null,
cloudflareTrust: boolean,
rateLimit: boolean,
};
export type EnvironmentData = {
id: string,
name: string,
slug: string,
kind: App.Enums.EnvironmentKind,
branch: string | null,
tagPattern: string | null,
autoDeployPaused: boolean,
keepsRuntimeLogs: boolean,
runtimeLogDays: number | null,
};
export type EnvironmentHealthData = {
status: App.Data.Canvas.NodeStatusData,
deploying: boolean,
deployFailed: boolean,
};
export type EnvironmentLiveStatusData = {
environmentId: string,
version: number,
health: App.Data.Canvas.EnvironmentHealthData,
services: App.Data.Canvas.ServiceLiveStatusData[],
};
export type EnvironmentStatusData = {
environmentId: string,
status: App.Data.Canvas.NodeStatusData,
};
export type EnvironmentSummaryData = {
id: string,
name: string,
kind: App.Enums.EnvironmentKind,
services: number,
status: App.Data.Canvas.NodeStatusData,
problems: App.Data.Canvas.ServiceProblemData[],
hibernating: number,
freedMb: number,
};
export type ExternalNodeData = {
preset: string,
label: string,
logo: string,
};
export type FirstDeployData = {
deploymentId: string,
steps: App.Data.Instance.FirstAppStepData[],
startedAt: string | null,
lastLine: string | null,
};
export type NodeStatusData = {
state: App.Enums.StatusTone,
reason: App.Enums.NodeStatusReason,
label: string,
since: string | null,
deploymentId: string | null,
detail: string | null,
cause: string | null,
remedy: App.Enums.ServiceRemedy | null,
storageId: string | null,
};
export type PlacementIssueData = {
kind: App.Enums.PlacementIssueKind,
message: string,
serverId: string | null,
since: string,
rescue: App.Data.Storage.DataRescueData | null,
};
export type PlacementPreviewServerData = {
id: string,
eligible: boolean,
reason: string | null,
planned: number,
};
export type PlacementServerOptionData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
labels: Record<string, string>,
platform: string | null,
eligible: boolean,
reason: string | null,
replicas: number,
planned: number,
device: App.Data.Servers.DeviceData | null,
location: App.Data.Servers.LocationData | null,
cpus: number | null,
memoryMb: number | null,
reservedMemoryMb: number,
cpuInUse: number | null,
memoryInUseMb: number | null,
freeMemoryMb: number | null,
limitCpus: number,
limitMemoryMb: number,
allowPreviews: boolean,
allowProduction: boolean,
};
export type PlanPreviewData = {
status: App.Enums.PlanPreviewStatus,
plan: App.Data.Canvas.DetectedPlanData | null,
message: string | null,
suggestions: App.Data.Projects.PlanSuggestionsData | null,
detail: string | null,
};
export type PlanStatusData = {
status: App.Enums.ServicePlanStatus,
commitSha: string | null,
branch: string | null,
finishedAt: string | null,
error: string | null,
};
export type ProjectAbilitiesData = {
manage: boolean,
connect: boolean,
deploy: boolean,
console: boolean,
moveData: boolean,
};
export type ProjectData = {
id: string,
name: string,
slug: string,
colorSlot: number,
iconUrl: string | null,
};
export type ProjectLastDeploymentData = {
id: string,
environmentId: string,
serviceName: string,
status: App.Enums.DeploymentStatus,
message: string | null,
author: string | null,
sha: string | null,
createdAt: string,
authorAvatarUrl: string | null,
};
export type ProjectLinkData = {
id: string,
name: string,
iconUrl: string | null,
environmentId: string | null,
};
export type ProjectShellPropsData = {
project: App.Data.Canvas.ProjectData,
environment: App.Data.Canvas.EnvironmentData | null,
environments: App.Data.Canvas.EnvironmentData[],
projects: App.Data.Canvas.ProjectLinkData[],
abilities: App.Data.Canvas.ProjectAbilitiesData,
edgeOverview: App.Data.Ingress.EdgeOverviewData,
projectStatuses?: App.Data.Canvas.ProjectStatusData[],
environmentStatuses?: App.Data.Canvas.EnvironmentStatusData[],
liveStatus?: App.Data.Canvas.EnvironmentLiveStatusData | null,
};
export type ProjectStatusData = {
projectId: string,
status: App.Data.Canvas.NodeStatusData,
};
export type ProjectSummaryData = {
id: string,
name: string,
slug: string,
environments: App.Data.Canvas.EnvironmentSummaryData[],
logos: string[],
updatedAt: string | null,
colorSlot: number,
primaryDomain: string | null,
lastDeployment: App.Data.Canvas.ProjectLastDeploymentData | null,
deploys: App.Data.Canvas.DeployDayData[],
canvas: App.Data.Canvas.CanvasThumbnailData | null,
iconUrl: string | null,
requests: number[] | null,
openAlerts: App.Data.Alerts.OpenAlertData[],
preview: App.Data.SitePreviews.SitePreviewData | null,
};
export type RenameProjectData = {
name: string,
};
export type ScalingPreviewData = {
servers: App.Data.Canvas.PlacementPreviewServerData[],
error: string | null,
};
export type ServiceCapabilitiesData = {
web: boolean,
built: boolean,
stateful: boolean,
listens: boolean,
ownsVolumes: boolean,
canMountSharedVolume: boolean,
deploysNewVersions: boolean,
};
export type ServiceControlsData = {
canControl: boolean,
running: boolean,
stopped: boolean,
stoppedAt: string | null,
stoppedBy: string | null,
versioned: boolean,
staged: boolean,
deploying: boolean,
processes: number,
dependents: number,
hibernation: App.Data.Hibernation.HibernationControlsData | null,
stopWaits: string | null,
};
export type ServiceLiveStatusData = {
serviceId: string,
name: string,
logo: string,
status: App.Data.Canvas.NodeStatusData,
problem: App.Data.Canvas.ServiceProblemData | null,
canUndo: boolean,
};
export type ServiceOriginData = {
kind: string,
label: string,
href: string | null,
branch: string | null,
host: string | null,
};
export type ServicePanelData = {
serviceId: string,
tab: App.Enums.ServicePanelTab,
settings: App.Data.Canvas.ServiceSettingsData | null,
canUpdate: boolean,
canDelete: boolean,
canConsole: boolean,
canData: boolean,
canCommands: boolean,
section: App.Enums.ServiceSettingsSection | null,
actionNeeded: number,
actionNeededFinding: string | null,
controls: App.Data.Canvas.ServiceControlsData | null,
origin: App.Data.Canvas.ServiceOriginData | null,
runtime: App.Data.Canvas.ServiceRuntimeFactsData | null,
cronRuns: App.Data.Services.CronRunData[],
update: App.Data.AppUpdates.ServiceUpdateData | null,
replicaHint: App.Data.Scaling.ReplicaHintData | null,
};
export type ServicePlacementData = {
servers: App.Data.Canvas.PlacementServerOptionData[],
issue: App.Data.Canvas.PlacementIssueData | null,
environmentKind: string,
planError: string | null,
stateful: boolean,
pinnedServer: string | null,
measuredMemoryMb: number | null,
replicaMemoryMb: number,
};
export type ServiceProblemData = {
serviceId: string,
serviceName: string,
status: App.Data.Canvas.NodeStatusData,
sentence: string,
href: string,
link: string,
};
export type ServiceRuntimeFactsData = {
restarts: number,
restartText: string | null,
lastExit: string | null,
lastExitAt: string | null,
lastExitWhere: string | null,
advice: string | null,
finding: App.Data.Deployments.RuntimeFindingData | null,
recentCrashes: string | null,
};
export type ServiceSettingsData = {
source: App.Data.Canvas.ServiceSourceData,
detected: App.Data.Canvas.DetectedPlanData | null,
plan: App.Data.Canvas.PlanStatusData | null,
defaultRailpackVersion: string,
build: App.Data.Services.BuildSettings,
deploy: App.Data.Services.DeploySettings,
deployLimits: App.Data.Services.DeployLimitsData,
scaling: App.Data.Services.ScalingSettings,
replicasRange: App.Data.Forms.NumberRangeData,
enabled: boolean,
domains: App.Data.Canvas.DomainData[],
privateHost: string,
volumes: App.Data.Canvas.VolumeData[],
advanced: App.Data.Canvas.AdvancedServiceData,
appsDomain: string | null,
placement: App.Data.Canvas.ServicePlacementData | null,
edges: App.Data.Canvas.EdgeServerData[],
configFile: App.Data.ConfigAsCode.ManagedByFileData | null,
dockerfileGeneration: App.Data.Dockerfiles.DockerfileGenerationPanelData | null,
replicaWarnings: string[],
routing: App.Data.Domains.RoutingOptionsData | null,
deployHooks: App.Data.Api.ServiceDeployHooksData | null,
cronApp: App.Data.Services.CronAppData | null,
securityUpdates: App.Data.Security.SecurityUpdatesSettingData | null,
staticRuntime: App.Data.Canvas.StaticRuntimeSettingData | null,
storage: App.Data.Buckets.BucketStorageSettingsData | null,
publicEntry: App.Data.Servers.PublicEntryData | null,
nextCacheEligible: boolean,
nextCacheName: string | null,
external: App.Data.External.ExternalSettingsData | null,
storageMove: App.Data.Storage.StorageMoveData | null,
movableInstanceId: string | null,
handover: App.Data.Moves.HandoverData | null,
canMoveServer: boolean,
takeovers: App.Data.Storage.TakeoverData[],
};
export type ServiceSourceData = {
type: App.Enums.ServiceSourceType,
repository: string | null,
rootDirectory: string | null,
branch: string | null,
branchOverride: string | null,
environmentBranch: string | null,
image: string | null,
engine: App.Enums.DatabaseEngine | null,
version: string | null,
versions: string[],
parentName: string | null,
provider: App.Enums.Git.GitProviderKind | null,
storageEngine: App.Enums.StorageEngine | null,
buckets: App.Data.Services.BucketSettings[],
};
export type StaticRuntimeSettingData = {
servedByEdge: boolean,
line: string,
switchable: boolean,
};
export type UnsetVariablesData = {
total: number,
defaults: number,
defaultsKnown: boolean,
common: App.Data.Canvas.CommonVariableData[],
withoutDefault: string[],
withDefault: string[],
};
export type VolumeAttachPreviewData = {
problem: string | null,
notices: string[],
suggestedPath: string,
};
export type VolumeData = {
id: string,
mountPath: string,
sizeBytes: number | null,
server: string | null,
dockerName: string,
serverId: string | null,
serverDevice: App.Data.Servers.DeviceData | null,
serverStatus: App.Enums.ServerStatus | null,
removing: boolean,
deployedMountPath: string | null,
sharedWith: string[],
backupEnabled: boolean,
backupTurnedOffBy: string | null,
backupTurnedOffAt: string | null,
backupUrl: string | null,
storageId: string | null,
storageName: string | null,
storageType: App.Enums.Storage.StorageType,
storageProblem: string | null,
sharedStorage: boolean,
severalServers: boolean,
accessRefusal: string | null,
};
export type WorkloadData = {
id: string,
server: string,
phase: App.Enums.WorkloadPhase,
containerId: string | null,
restartCount: number,
};
}
namespace CommandPalette {
export type PaletteData = {
projects: App.Data.CommandPalette.PaletteItemData[],
environments: App.Data.CommandPalette.PaletteItemData[],
services: App.Data.CommandPalette.PaletteItemData[],
deployments: App.Data.CommandPalette.PaletteItemData[],
servers: App.Data.CommandPalette.PaletteItemData[],
canDeploy: boolean,
canWriteVariables: boolean,
canData: boolean,
canManageProjects: boolean,
};
export type PaletteItemData = {
kind: string,
id: string,
label: string,
detail: string | null,
projectId: string | null,
environmentId: string | null,
status: string | null,
iconUrl: string | null,
nodeStatus: App.Data.Canvas.NodeStatusData | null,
domain: string | null,
logo: string | null,
serviceKind: App.Enums.ServiceKind | null,
analyticsView: App.Enums.AnalyticsView | null,
rollbackTo: string | null,
};
}
namespace Commands {
export type CommandCatalogueData = {
framework: string | null,
commands: App.Data.Commands.CommandData[],
awaitingBuild: boolean,
};
export type CommandData = {
name: string,
label: string,
description: string | null,
argv: string[],
danger: boolean,
source: App.Enums.Commands.CommandSource,
};
export type CommandOutputLineData = {
number: number,
time: string,
stream: string,
text: string,
};
export type CommandOutputPageData = {
lines: App.Data.Commands.CommandOutputLineData[],
cursor: number,
hasMore: boolean,
};
export type CommandRunData = {
id: string,
status: App.Enums.Commands.CommandRunStatus,
finished: boolean,
argv: string[],
name: string | null,
exitCode: number | null,
error: string | null,
timeoutSeconds: number,
outputTruncated: boolean,
service: string,
environment: string,
deployment: string | null,
server: string | null,
ranBy: string | null,
viaApi: boolean,
cancelledBy: string | null,
createdAt: string,
startedAt: string | null,
finishedAt: string | null,
durationMs: number | null,
};
export type CommandsTabData = {
catalogue: App.Data.Commands.CommandCatalogueData,
runs: App.Data.Commands.CommandRunData[],
moreRuns: string | null,
blocked: string | null,
environment: string,
production: boolean,
defaultTimeout: number,
timeouts: number[],
};
export type ListCommandRunsQuery = {
limit: number,
cursor: string | null,
};
export type StartCommandRunInput = {
argv: string[] | null,
name: string | null,
timeoutSeconds: number | null,
scheduled: boolean | null,
};
}
namespace ConfigAsCode {
export type ConfigCheckData = {
valid: boolean,
errors: App.Data.ConfigAsCode.ConfigFileProblemData[],
warnings: App.Data.ConfigAsCode.ConfigFileProblemData[],
ignored: App.Data.ConfigAsCode.ConfigFileProblemData[],
changes: App.Data.Specs.ChangeItem[],
};
export type ConfigExcerptLineData = {
number: number,
text: string,
};
export type ConfigExportData = {
path: string,
content: string,
revision: number | null,
};
export type ConfigFileEnvironmentData = {
id: string,
name: string,
kind: App.Enums.EnvironmentKind,
status: App.Enums.ConfigAsCode.ConfigFileStatus | null,
commitSha: string | null,
checkedAt: string | null,
managedServices: number,
managedSettings: number,
errors: App.Data.ConfigAsCode.ConfigFileProblemData[],
warnings: App.Data.ConfigAsCode.ConfigFileProblemData[],
ignored: App.Data.ConfigAsCode.ConfigFileProblemData[],
fileUrl: string | null,
downloadUrl: string,
canSync: boolean,
};
export type ConfigFilePageData = {
settings: App.Data.ConfigAsCode.ConfigFileSettingsData,
repositories: App.Data.ConfigAsCode.ConfigRepositoryOptionData[],
repository: string | null,
environments: App.Data.ConfigAsCode.ConfigFileEnvironmentData[],
schemaUrl: string,
canUpdate: boolean,
};
export type ConfigFileProblemData = {
message: string,
line: number | null,
column: number | null,
path: string | null,
hint: string | null,
excerpt: App.Data.ConfigAsCode.ConfigExcerptLineData[],
href: string | null,
};
export type ConfigFileSettingsData = {
enabled: boolean,
path: string,
repositoryId: number | null,
};
export type ConfigRepositoryOptionData = {
id: number,
fullName: string,
};
export type DeploymentConfigErrorsData = {
path: string,
commitSha: string | null,
repository: string | null,
errors: App.Data.ConfigAsCode.ConfigFileProblemData[],
};
export type ManagedByFileData = {
path: string,
repository: string | null,
commitSha: string | null,
status: App.Enums.ConfigAsCode.ConfigFileStatus,
editUrl: string | null,
fields: string[],
variables: string[],
domains: string[],
};
export type ManagedConfigData = {
services: Record<string, App.Data.ConfigAsCode.ManagedServiceData>,
};
export type ManagedServiceData = {
slug: string,
line: number,
fields: string[],
variables: string[],
domains: string[],
};
export type StagedConfigFileData = {
path: string,
commitSha: string | null,
status: App.Enums.ConfigAsCode.ConfigFileStatus,
waiting: boolean,
managedPaths: string[],
};
}
namespace Daemon {
export type ClientCertificateRequest = {
apiVersion: string,
kind: string,
publicKey: string,
};
}
namespace Databases {
export type ContinueDatabasePasswordInput = {
putBack: boolean,
};
export type DatabaseMaintenanceData = {
engineLabel: string,
serverName: string,
unavailable: string | null,
awake: boolean,
measuring: boolean,
measureError: string | null,
measuredAt: string | null,
databaseBytes: number | null,
freeBytes: number | null,
diskBytes: number | null,
tableCount: number,
tables: App.Data.Databases.DatabaseTableData[],
run: App.Data.Databases.DatabaseMaintenanceRunData | null,
};
export type DatabaseMaintenanceRunData = {
id: string,
status: App.Enums.DaemonTaskStatus,
action: App.Enums.Databases.MaintenanceAction,
table: string | null,
startedAt: string | null,
finishedAt: string | null,
cancelling: boolean,
beforeBytes: number | null,
afterBytes: number | null,
message: string | null,
};
export type DatabasePasswordData = {
serviceName: string,
environmentName: string,
engineLabel: string,
key: string,
mode: App.Enums.Databases.PasswordChangeMode,
keepsRoot: boolean,
unavailable: string | null,
restarts: App.Data.Databases.PasswordServiceData[],
pasted: App.Data.Databases.PastedPasswordData[],
openAccesses: number,
run: App.Data.Databases.DatabasePasswordRunData | null,
};
export type DatabasePasswordRunData = {
id: string,
status: App.Enums.Databases.DatabasePasswordStatus,
restoring: boolean,
services: App.Data.Databases.PasswordServiceData[],
error: string | null,
actorName: string | null,
startedAt: string | null,
finishedAt: string | null,
canPutBack: boolean,
};
export type DatabaseTableData = {
schema: string,
name: string,
totalBytes: number,
indexBytes: number,
liveRows: number,
deadRows: number,
reclaimableBytes: number | null,
fullNeedsBytes: number,
fits: boolean | null,
vacuumedAt: string | null,
};
export type DatabaseUpgradeData = {
engine: string,
current: string,
targets: string[],
refusal: string | null,
canManage: boolean,
slug: string,
serviceName: string,
environmentName: string,
sizeBytes: number | null,
estimateSeconds: number | null,
dependents: string[],
backupDestination: boolean,
flavour: string | null,
retentionDays: number,
run: App.Data.Databases.DatabaseUpgradeRunData | null,
};
export type DatabaseUpgradeRunData = {
id: string,
status: App.Enums.Databases.DatabaseUpgradeStatus,
from: string,
to: string,
steps: App.Data.Databases.DatabaseUpgradeStepData[],
error: string | null,
tables: number | null,
rows: number | null,
databases: number | null,
durationSeconds: number | null,
warnings: string[],
safetyNote: string | null,
startedAt: string | null,
finishedAt: string | null,
retainUntil: string | null,
canCancel: boolean,
canRollBack: boolean,
canKeep: boolean,
};
export type DatabaseUpgradeStepData = {
key: 'backup' | 'start' | 'hold' | 'copy' | 'switch' | 'restart',
label: string,
state: App.Enums.Transfers.CopyStepState,
detail: string | null,
};
export type PasswordServiceData = {
id: string,
name: string,
environmentName: string | null,
state: App.Enums.Databases.PasswordRestartState,
};
export type PastedPasswordData = {
id: string,
key: string,
serviceName: string | null,
projectName: string,
};
export type RollBackDatabaseUpgradeInput = {
confirmation: string,
};
export type StartDatabaseMaintenanceInput = {
action: App.Enums.Databases.MaintenanceAction,
schema: string | null,
table: string | null,
};
export type StartDatabaseUpgradeInput = {
version: string,
confirmation: string,
};
}
namespace Deployments {
export type BuildHistoryEntryData = {
id: string,
status: App.Enums.DeploymentStatus,
buildDurationMs: number | null,
durationSeconds: number,
finishedAt: string,
};
export type BuildServerData = {
id: string,
name: string,
device: App.Data.Servers.DeviceData,
};
export type CommitNotDeployed = {
message: string,
};
export type ContainerExitData = {
at: string,
code: number | null,
oomKilled: boolean,
output: {
time: string,
stream: string,
text: string,
}[],
signal: number | null,
byLaunchroom: boolean,
failure: App.Enums.WorkloadFailureCode | null,
message: string | null,
};
export type DeploymentChecksData = {
state: App.Enums.CheckGateState,
since: string,
deadline: string,
checks: App.Data.Git.CommitCheckData[],
skippedBy: string | null,
problem: string | null,
checkedAt: string | null,
};
export type DeploymentCommit = {
sha: string | null,
ref: string | null,
message: string | null,
author: string | null,
authorAvatarUrl: string | null,
};
export type DeploymentDetailData = {
deployment: App.Data.Deployments.DeploymentSummaryData,
projectName: string,
revision: number | null,
steps: App.Data.Deployments.DeploymentStepData[],
failure: App.Data.Deployments.DeploymentFailureData | null,
config: App.Data.Deployments.ResolvedConfigEntryData[],
env: App.Data.Deployments.EnvSnapshotEntryData[],
canRedeploy: boolean,
canCancel: boolean,
canPromote: boolean,
failureExplanation: App.Data.Deployments.FailureExplanationData | null,
buildHistory: App.Data.Deployments.BuildHistoryEntryData[],
logo: string,
builtOn: string | null,
serving: App.Data.Deployments.DeploymentRefData | null,
previous: App.Data.Deployments.DeploymentRefData | null,
compareUrl: string | null,
configErrors: App.Data.ConfigAsCode.DeploymentConfigErrorsData | null,
buildServer: App.Data.Deployments.BuildServerData | null,
servers: App.Data.Deployments.DeploymentServerData[],
supersededBy: App.Data.Deployments.DeploymentRefData | null,
expectsRelease: boolean,
newer: App.Data.Deployments.DeploymentRefData | null,
older: App.Data.Deployments.DeploymentRefData | null,
checks: App.Data.Deployments.DeploymentChecksData | null,
canSkipChecks: boolean,
securityPatches: App.Data.Deployments.DeploymentSecurityPatchData[],
servedByEdge: App.Data.Deployments.StaticFilesData | null,
undo: App.Data.Deployments.SettingsUndoData | null,
missingParts: string[],
};
export type DeploymentFailureData = {
class: App.Enums.DeploymentFailureClass,
title: string,
message: string | null,
hint: string,
docs: string | null,
};
export type DeploymentImpactData = {
liveAt: string,
minutesAfter: number,
replaced: boolean,
before: App.Data.Deployments.DeploymentImpactWindowData | null,
after: App.Data.Deployments.DeploymentImpactWindowData,
bucketSeconds: number,
timestamps: string[],
requestsPerSecond: (number| null)[],
errorRatePct: (number| null)[],
thresholdPct: number,
worse: boolean,
rollbackTo: App.Data.Deployments.DeploymentSummaryData | null,
};
export type DeploymentImpactWindowData = {
requests: number,
requestsPerSecond: number,
errorRatePct: number | null,
p95Ms: number | null,
};
export type DeploymentListFilterData = {
environment: string | null,
service: string | null,
status: App.Enums.DeploymentFilter | null,
};
export type DeploymentPlanData = {
task: string | null,
platform: string | null,
durationMs: number | null,
summary: App.Data.Protocol.V1.BuildSummary | null,
attestations: string[] | null,
reusedFrom: string | null,
};
export type DeploymentRefData = {
id: string,
commitSha: string | null,
commitMessage: string | null,
status: App.Enums.DeploymentStatus,
queuedAt: string,
finishedAt: string | null,
title: string | null,
trigger: App.Enums.DeploymentTrigger,
};
export type DeploymentReplicaData = {
number: number,
state: string,
label: string,
restarts: number,
};
export type DeploymentSecurityPatchData = {
name: string,
ecosystem: string,
runtime: boolean,
from: string,
fixed: string,
to: string | null,
status: App.Enums.Security.PatchOutcome | null,
reason: App.Enums.Security.PatchSkipReason | null,
source: string | null,
sentence: string,
rebuild: boolean,
};
export type DeploymentServerData = {
id: string,
name: string,
device: App.Data.Servers.DeviceData,
status: App.Enums.ServerStatus,
replicas: App.Data.Deployments.DeploymentReplicaData[],
};
export type DeploymentStatsData = {
weekTotal: number,
weekFailed: number,
medianDurationSeconds: number | null,
services: App.Data.Deployments.ServiceDeploymentStatsData[],
};
export type DeploymentStepData = {
name: App.Enums.DeploymentStepName,
status: App.Enums.DeploymentStepStatus,
startedAt: string | null,
finishedAt: string | null,
message: string | null,
};
export type DeploymentSummaryData = {
id: string,
status: App.Enums.DeploymentStatus,
statusLabel: string,
trigger: App.Enums.DeploymentTrigger,
projectId: string,
serviceId: string,
serviceName: string,
serviceSlug: string,
environmentId: string,
environmentName: string,
gitRef: string | null,
commitSha: string | null,
commitMessage: string | null,
commitAuthor: string | null,
actorName: string | null,
failureClass: App.Enums.DeploymentFailureClass | null,
failureSummary: string | null,
isActive: boolean,
urls: string[],
queuedAt: string,
startedAt: string | null,
finishedAt: string | null,
durationSeconds: number | null,
rollbackOfId: string | null,
canRollback: boolean,
commitAuthorAvatarUrl: string | null,
stopped: App.Data.Deployments.ServiceStoppedData | null,
rollbackReason: string | null,
probationUntil: string | null,
title: string | null,
rolledBackBecause: string | null,
preview: App.Data.SitePreviews.SitePreviewData | null,
note: string | null,
canCompare: boolean,
};
export type EnvSnapshotEntryData = {
name: string,
hash: string,
};
export type FailureExplanationData = {
key: string,
title: string,
cause: string,
fix: string,
action: App.Enums.FailureFixAction | null,
params: Record<string, string | number>,
answer: string | null,
docs: string | null,
secrets: App.Data.Protocol.V1.RequiredSecret[],
memory: App.Data.Deployments.MemoryUsageData | null,
};
export type FailureFixData = {
action: App.Enums.FailureFixAction,
port: number | null,
seconds: number | null,
server: string | null,
directory: string | null,
};
export type LogLineData = {
number: number,
time: string,
stream: string,
text: string,
section: string,
step: string | null,
};
export type LogPageData = {
lines: App.Data.Deployments.LogLineData[],
cursor: number,
hasMore: boolean,
};
export type MemoryUsageData = {
serverId: string,
serverName: string,
serverHref: string,
needMb: number,
freeMb: number,
users: App.Data.Deployments.MemoryUserData[],
more: number,
};
export type MemoryUserData = {
name: string,
projectName: string,
environmentName: string,
memoryMb: number,
href: string,
hibernateHref: string | null,
};
export type ProbeProgressData = {
attempts: number | null,
failures: number | null,
lastError: string | null,
checkedAt: string | null,
portHint: App.Enums.PortHint | null,
listening: number[],
hint: App.Enums.ProbeHint | null,
body: string | null,
};
export type ProvideSecretsData = {
values: Record<string, string>,
};
export type PullProgressData = {
stage: string,
downloaded: number,
total: number,
updatedAt: string | null,
};
export type RecentDeploymentData = {
deployment: App.Data.Deployments.DeploymentSummaryData,
projectName: string,
};
export type ResolvedConfigEntryData = {
group: string,
key: string,
value: string,
};
export type RollbackPreviewData = {
items: App.Data.Specs.ChangeItem[],
secrets: string[],
pausesAutoDeploy: boolean,
};
export type RuntimeFindingData = {
key: string,
title: string,
cause: string,
fix: string,
line: string,
at: string,
};
export type ServiceDeploymentCurrentData = {
id: string,
steps: App.Data.Deployments.DeploymentStepData[],
expectsRelease: boolean,
};
export type ServiceDeploymentStatsData = {
serviceId: string,
environmentId: string,
medianDurationSeconds: number | null,
weekTotal: number,
weekFailed: number,
};
export type ServiceDeploymentsData = {
active: App.Data.Deployments.DeploymentSummaryData | null,
deployments: App.Data.Deployments.DeploymentSummaryData[],
current: App.Data.Deployments.ServiceDeploymentCurrentData | null,
canDeploy: boolean,
};
export type ServiceStoppedData = {
at: string,
by: string | null,
};
export type SettingsUndoData = {
items: App.Data.Deployments.SettingsUndoItemData[],
kept: string[],
stagesOnly: boolean,
changesOtherEnvironments: boolean,
};
export type SettingsUndoItemData = {
path: string,
label: string,
};
export type StaticFilesData = {
files: number | null,
bytes: number | null,
};
export type StaticRuntimeData = {
site: string | null,
outdatedEdges: string[],
};
export type WorkloadIssueData = {
kind: App.Enums.WorkloadIssueKind,
since: string,
port: number | null,
listening: number[],
exitCode: number | null,
oomKilled: boolean,
restarts: number | null,
};
}
namespace Dns {
export type DnsConnectionData = {
id: string,
provider: App.Enums.DnsProvider,
zones: string[],
verifiedAt: string | null,
lastError: string | null,
createdAt: string | null,
};
export type DnsConnectionInput = {
token: string | null,
useCertificateToken: boolean,
};
export type DnsHostPlanData = {
hostname: string,
domainId: string,
zone: string | null,
changes: App.Data.Dns.DnsRecordChangeData[],
untouched: string[],
refusal: string | null,
note: string | null,
zoneId: string | null,
};
export type DnsProviderRecordData = {
id: string,
type: string,
name: string,
content: string,
proxied: boolean,
locked: boolean,
comment: string | null,
};
export type DnsRecordChangeData = {
change: App.Enums.Dns.DnsRecordChange,
type: string,
name: string,
from: string | null,
to: string | null,
proxied: boolean,
recordId: string | null,
};
export type DnsSettingsPageData = {
cloudflare: App.Data.Dns.DnsConnectionData | null,
canManage: boolean,
tokenUrl: string,
certificateTokenAvailable: boolean,
};
export type DnsSetupInput = {
domains: string[],
proxied: boolean | null,
fingerprint: string | null,
};
export type DnsSetupPlanData = {
provider: App.Enums.DnsProvider,
hosts: App.Data.Dns.DnsHostPlanData[],
proxied: boolean,
changeCount: number,
fingerprint: string,
};
export type DnsZoneData = {
id: string,
name: string,
active: boolean,
};
}
namespace Dockerfiles {
export type AiProviderSettingsData = {
enabled: boolean,
provider: string,
providerLabel: string,
model: string,
defaultModel: string,
suggestedModels: string[],
hasKey: boolean,
keyLast4: string | null,
keySetAt: string | null,
stub: boolean,
canManage: boolean,
};
export type DockerfileAttemptData = {
n: number,
outcome: string | null,
message: string | null,
lint: {
line: number,
message: string,
}[],
};
export type DockerfileAttemptRecordData = {
n: number,
startedAt: string | null,
dockerfile: string | null,
port: number | null,
startCommand: string | null,
explanation: string | null,
confidence: string | null,
inputTokens: number | null,
outputTokens: number | null,
lint: {
line: number,
message: string,
}[],
buildTask: string | null,
buildMs: number | null,
runTask: string | null,
startedAfterMs: number | null,
httpStatus: number | null,
outcome: string | null,
message: string | null,
log: string | null,
};
export type DockerfileDetectedData = {
provider: string | null,
framework: string | null,
packageManager: string | null,
runtime: string | null,
installCommand: string | null,
buildCommand: string | null,
startCommand: string | null,
port: number | null,
error: string | null,
healthPath: string | null,
};
export type DockerfileFileSentData = {
path: string,
bytes: number,
truncated: boolean,
};
export type DockerfileGenerationData = {
id: string,
status: App.Enums.Dockerfiles.DockerfileGenerationStatus,
trigger: App.Enums.Dockerfiles.DockerfileGenerationTrigger,
model: string,
attempt: number,
maxAttempts: number,
commitSha: string | null,
branch: string | null,
dockerfile: string | null,
previousDockerfile: string | null,
port: number | null,
startCommand: string | null,
explanation: string | null,
confidence: App.Enums.Dockerfiles.DockerfileConfidence | null,
error: string | null,
attempts: App.Data.Dockerfiles.DockerfileAttemptData[],
filesSent: App.Data.Dockerfiles.DockerfileFileSentData[],
filesListed: number,
inputTokens: number,
outputTokens: number,
costUsd: number | null,
buildMs: number | null,
startedAfterMs: number | null,
createdAt: string,
finishedAt: string | null,
acceptedAt: string | null,
inUse: boolean,
pullRequestUrl: string | null,
canUse: boolean,
canCancel: boolean,
canOpenPullRequest: boolean,
pullRequestProvider: string | null,
repositoryPath: string,
};
export type DockerfileGenerationPanelData = {
available: boolean,
reason: string | null,
model: string,
providerLabel: string,
canStart: boolean,
canEnable: boolean,
planFailed: boolean,
latest: App.Data.Dockerfiles.DockerfileGenerationData | null,
};
export type RepositoryContextData = {
tree: string[],
treeTruncated: boolean,
files: {
path: string,
content: string,
truncated: boolean,
}[],
};
export type StartDockerfileGenerationData = {
trigger: App.Enums.Dockerfiles.DockerfileGenerationTrigger,
};
export type TeamDockerfileGenerationData = {
enabled: boolean,
};
export type UpdateAiProviderData = {
enabled?: boolean,
model?: string,
apiKey?: string | null,
removeKey: boolean,
};
}
namespace Domains {
export type AppsDomainSetupData = {
domain: string | null,
addresses: string[],
freeWildcard: string | null,
dashboardHost: string,
verified: boolean | null,
};
export type CertificateData = {
status: App.Enums.CertStatus,
issuer: string | null,
notBefore: string | null,
expiresAt: string | null,
wildcard: boolean,
error: string | null,
errorAt: string | null,
checkedAt: string | null,
warning: string | null,
failureKind: App.Enums.CertFailureKind | null,
retryAfter: string | null,
problem: string | null,
};
export type DnsCheckData = {
status: App.Enums.Domains.DnsCheckStatus,
hostname: string,
addresses: string[],
expected: string[],
cname: string | null,
message: string,
checkedAt: string,
proxy: string | null,
reachedOverHttp: boolean,
zone: string | null,
provider: App.Enums.Domains.DnsProvider | null,
nextCheckAt: string | null,
};
export type DomainBotCheckData = {
mode: App.Enums.Domains.BotCheckMode,
except: string[],
};
export type DomainHeaderData = {
name: string,
value: string | null,
};
export type DomainPathData = {
prefix: string,
service: string,
strip: boolean,
};
export type DomainRateLimitData = {
mode: App.Enums.Domains.RateLimitMode,
rules: App.Data.Domains.DomainRateLimitRuleData[],
except: string[],
};
export type DomainRateLimitRuleData = {
requests: number,
windowSeconds: number,
prefix: string | null,
};
export type DomainRedirectData = {
url: string,
status: number,
keepPath: boolean,
};
export type DomainRoutingData = {
targetPort: number | null,
headers: App.Data.Domains.DomainHeaderData[],
allowFrom: string[],
paths: App.Data.Domains.DomainPathData[],
redirect: App.Data.Domains.DomainRedirectData | null,
rateLimit: App.Data.Domains.DomainRateLimitData | null,
botCheck: App.Data.Domains.DomainBotCheckData | null,
};
export type EnvironmentProtectionData = {
enabled: boolean,
exceptions: string[],
};
export type RoutingLimitsData = {
headers: number,
paths: number,
allowFrom: number,
exceptions: number,
rateLimitRules: number,
rateLimitExcept: number,
rateLimitRequests: number,
botCheckExcept: number,
};
export type RoutingOptionsData = {
ports: number[],
mainPort: number | null,
services: App.Data.Domains.RoutingServiceData[],
protection: App.Data.Domains.EnvironmentProtectionData | null,
protectionUrl: string | null,
limits: App.Data.Domains.RoutingLimitsData,
rateLimitUpdate: string[],
botCheckUpdate: string[],
};
export type RoutingServiceData = {
id: string,
name: string,
};
export type UpdateDomainData = {
hsts: boolean | null,
wwwRedirect: boolean | null,
};
}
namespace Environments {
export type CopyEnvironmentOptions = {
secrets: boolean,
variables: boolean,
serviceIds: string[] | null,
recordBase: boolean,
};
export type CreateEnvironmentData = {
name: string,
baseEnvironmentId: string | null,
triggers: App.Data.Environments.EnvironmentTriggers | null,
};
export type DeleteEnvironmentData = {
confirmName: string,
skipFinalBackup: boolean,
};
export type EnvironmentSettingsData = {
id: string,
name: string,
slug: string,
kind: App.Enums.EnvironmentKind,
triggers: App.Data.Environments.EnvironmentTriggers,
autoDeployPaused: boolean,
baseName: string | null,
services: number,
revision: number | null,
lastDeployedAt: string | null,
canUpdate: boolean,
canDelete: boolean,
servicesWithBackups: number,
backupInFlight: boolean,
pendingDeletion: App.Data.Backups.DeletionRequestData | null,
canSkipFinalBackup: boolean,
protection: App.Data.Domains.EnvironmentProtectionData | null,
canProtect: boolean,
};
export type EnvironmentTriggers = {
branch: string | null,
tagPattern: string | null,
pullRequests: boolean,
waitForChecks: boolean,
checksTimeoutMinutes: number,
};
export type SecretsPolicyData = {
productionSecretsMustDiffer: boolean,
};
export type UpdateEnvironmentData = {
name?: string,
triggers?: App.Data.Environments.EnvironmentTriggers,
};
}
namespace Errors {
export type ErrorPageData = {
status: number,
kind: App.Enums.Http.ErrorPageKind,
path: string,
missing: App.Enums.Http.MissingResource | null,
suggestions: App.Data.Errors.ErrorSuggestionData[],
reference: string | null,
retryAfter: number | null,
reloadTo: string | null,
instanceOwnerOnly: boolean,
};
export type ErrorSuggestionData = {
label: string,
href: string,
detail: string | null,
};
}
namespace External {
export type ExternalCheckData = {
state: App.Enums.External.ExternalCheckState,
message: string,
checkedAt: string,
host: string | null,
};
export type ExternalChoiceData = {
value: string,
label: string,
};
export type ExternalFieldData = {
key: string,
label: string,
secret: boolean,
required: boolean,
placeholder: string | null,
hint: string | null,
choices: App.Data.External.ExternalChoiceData[],
};
export type ExternalFieldValueData = {
field: App.Data.External.ExternalFieldData,
value: string | null,
set: boolean,
};
export type ExternalPresetOptionData = {
preset: string,
label: string,
logo: string,
defaultName: string,
group: string,
groupLabel: string,
checkable: boolean,
fields: App.Data.External.ExternalFieldData[],
keywords: string[],
};
export type ExternalPreviewsInput = {
previews: App.Enums.External.ExternalPreviewValues,
};
export type ExternalSettingsData = {
preset: string,
label: string,
logo: string,
checkable: boolean,
provider: boolean,
fields: App.Data.External.ExternalFieldValueData[],
configured: boolean,
check: App.Data.External.ExternalCheckData | null,
styles: App.Data.External.ExternalStyleData[],
connectedTo: string[],
previews: App.Enums.External.ExternalPreviewValues,
previewSource: string | null,
productionLocked: boolean,
canManage: boolean,
isPreview: boolean,
};
export type ExternalStyleData = {
style: App.Enums.ConnectionStyle,
keys: string[],
};
export type ExternalSuggestionData = {
id: string,
preset: string,
label: string,
logo: string,
category: string,
serviceName: string,
services: App.Data.External.ExternalSuggestionServiceData[],
environments: string[],
incomplete: string[],
};
export type ExternalSuggestionInput = {
suggestion: string,
};
export type ExternalSuggestionServiceData = {
id: string,
name: string,
logo: string,
keys: string[],
};
export type ExternalValuesInput = {
values: Record<string, string | null>,
};
}
namespace Forms {
export type NumberRangeData = {
min: number,
max: number,
};
}
namespace Git {
export type AddGitServerData = {
url: string,
allowPrivateNetwork: boolean,
};
export type CommitCheckData = {
name: string,
state: App.Enums.Git.CommitCheckState,
url: string | null,
};
export type CommitData = {
sha: string,
message: string,
authorName: string | null,
authorEmail: string | null,
authorLogin: string | null,
authorAvatarUrl: string | null,
};
export type ConfirmHostKeysData = {
fingerprints: string[],
};
export type ConnectGitProviderData = {
provider: string,
baseUrl: string,
method: string,
clientId: string | null,
clientSecret: string | null,
token: string | null,
allowPrivateNetwork: boolean,
};
export type DeploymentStatusReport = {
teamId: number,
installationId: number,
repositoryId: number,
deploymentKey: string,
serviceName: string,
environmentName: string,
productionEnvironment: boolean,
transientEnvironment: boolean,
commitSha: string,
state: App.Enums.Git.DeploymentReportState,
deploymentUrl: string,
environmentUrl: string | null,
description: string | null,
pullRequestNumber: number | null,
deploymentApi: boolean,
provider: string,
};
export type GitBranchData = {
name: string,
sha: string,
protected: boolean,
isDefault: boolean,
};
export type GitConnectionData = {
id: string,
provider: App.Enums.Git.GitProviderKind,
serverKind: string,
serverLabel: string,
name: string,
host: string,
url: string,
accountLogin: string | null,
authMethod: App.Enums.Git.GitAuthMethod,
status: App.Enums.Git.GitConnectionStatus,
statusReason: string | null,
webhooksHealthy: boolean,
lastWebhookAt: string | null,
repositoriesCount: number,
hostKeys: App.Data.Git.HostKeyData[],
hostKeysConfirmed: boolean,
deployKey: string | null,
webhookUrl: string | null,
allowPrivateNetwork: boolean,
canManage: boolean,
};
export type GitHubAppData = {
id: string,
name: string,
slug: string,
ownerLogin: string | null,
htmlUrl: string,
installUrl: string,
webUrl: string,
isEnterprise: boolean,
createdAt: string | null,
webhook: App.Data.Git.WebhookHealthData,
installations: App.Data.Git.GitHubInstallationData[],
canManage: boolean,
};
export type GitHubInstallationData = {
id: string,
accountLogin: string,
accountType: string,
repositorySelection: App.Enums.Git.RepositorySelection,
repositoryCount: number,
suspended: boolean,
syncedAt: string | null,
settingsUrl: string,
};
export type GitRepositoryData = {
id: string,
installationId: string,
githubRepoId: number,
fullName: string,
defaultBranch: string | null,
private: boolean,
archived: boolean,
pushedAt: string | null,
provider: App.Enums.Git.GitProviderKind,
serverKind: string,
connectionName: string | null,
};
export type HostKeyData = {
type: string,
fingerprint: string,
};
export type ManifestRedirectData = {
action: string,
manifest: string,
};
export type PlanPreviewInputData = {
repository: string,
branch: string,
rootDirectory: string | null,
retry: boolean,
};
export type PublicRepositoryData = {
url: string,
fullName: string,
name: string,
host: string,
provider: string,
defaultBranch: string | null,
branches: string[],
branch: string | null,
template: string | null,
problem: string | null,
repository: App.Data.Git.GitRepositoryData | null,
private: boolean,
pushes: string,
via: string | null,
access: string | null,
};
export type PublicRepositoryUrlData = {
url: string,
};
export type RepositoryBranchData = {
repository: string,
branch: string,
};
export type StartManifestData = {
organization: string | null,
githubUrl: string | null,
};
export type TrackedRef = {
installationId: number,
repositoryId: number,
ref: string,
provider: App.Enums.Git.GitProviderKind,
};
export type WebhookHealthData = {
health: App.Enums.Git.WebhookHealth,
lastReceivedAt: string | null,
lastEvent: string | null,
lastStatus: App.Enums.Git.WebhookDeliveryStatus | null,
missedAt: string | null,
};
}
namespace Hibernation {
export type EnvironmentHibernationData = {
projectEnabled: boolean,
idleMinutes: number,
mode: App.Enums.Hibernation.HibernationMode,
off: boolean,
reason: App.Data.Hibernation.HibernationReasonData | null,
status: App.Data.Hibernation.HibernationStatusData | null,
canManage: boolean,
canOperate: boolean,
updateUrl: string,
wakeUrl: string,
hibernateUrl: string,
projectSettingsUrl: string,
};
export type EnvironmentHibernationInput = {
off: boolean,
};
export type HibernatingServiceData = {
name: string,
project: string,
environment: string,
since: string,
freedMb: number,
href: string,
};
export type HibernationCheckData = {
kind: string,
ok: boolean | null,
text: string,
reason: App.Data.Hibernation.HibernationReasonData | null,
};
export type HibernationControlsData = {
state: App.Enums.Hibernation.HibernationState,
hibernateBlocked: string | null,
wakeUrl: string,
hibernateUrl: string,
preview: boolean,
};
export type HibernationEligibilityData = {
offered: boolean,
general: App.Data.Hibernation.HibernationReasonData | null,
startMs: number | null,
scheduler: App.Data.Hibernation.SchedulerCheckData | null,
modes: App.Data.Hibernation.HibernationModeOptionData[],
warnings: string[],
monitorHint: string | null,
checks: App.Data.Hibernation.HibernationCheckData[],
};
export type HibernationModeOptionData = {
mode: App.Enums.Hibernation.HibernationMode,
available: boolean,
reason: string | null,
note: string | null,
};
export type HibernationReasonData = {
code: App.Enums.Hibernation.HibernationBlocker,
text: string,
fix: App.Enums.Hibernation.HibernationFix | null,
};
export type HibernationRecommendationData = {
text: string,
requests: number,
freedMb: number,
};
export type HibernationSpanData = {
from: string,
to: string,
asleep: boolean,
};
export type HibernationStatusData = {
state: App.Enums.Hibernation.HibernationState,
since: string,
partial: boolean,
server: string,
freedMb: number,
hibernatesAt: string | null,
lastActivityAt: string | null,
hold: App.Enums.Hibernation.HibernationHold | null,
holdText: string | null,
lastWake: App.Data.Hibernation.HibernationWakeData | null,
refusedNeedMb: number | null,
refusedAvailableMb: number | null,
history: App.Data.Hibernation.HibernationSpanData[],
wakesToday: number,
averageReadyMs: number | null,
};
export type HibernationTaskInput = {
force: boolean,
};
export type HibernationWakeData = {
at: string,
trigger: App.Enums.Hibernation.HibernationTrigger,
outcome: App.Enums.Hibernation.HibernationOutcome | null,
readyMs: number | null,
};
export type SchedulerCheckData = {
libraries: App.Data.Protocol.V1.SchedulerFact[],
text: string,
acknowledged: boolean,
acknowledgedBy: string | null,
};
export type ServerHibernationData = {
freedMb: number,
services: App.Data.Hibernation.HibernatingServiceData[],
recommendation: string | null,
recommendationHref: string | null,
};
export type ServiceHibernationData = {
mode: App.Enums.Hibernation.HibernationMode,
idleMinutes: number,
idleOptions: number[],
eligibility: App.Data.Hibernation.HibernationEligibilityData,
recommendation: App.Data.Hibernation.HibernationRecommendationData | null,
status: App.Data.Hibernation.HibernationStatusData | null,
paused: string | null,
canManage: boolean,
canOperate: boolean,
updateUrl: string,
dismissUrl: string,
wakeUrl: string,
hibernateUrl: string,
preview: App.Data.Hibernation.EnvironmentHibernationData | null,
};
export type SetHibernationData = {
mode: App.Enums.Hibernation.HibernationMode,
idleMinutes: number,
acknowledgeSchedulers: boolean,
};
}
namespace Imports {
export type DataAccess = {
url: string | null,
public: boolean,
unlock: App.Enums.Imports.DataUnlock | null,
backups: App.Data.Imports.SourceBackupFile[],
allowList: string[] | null,
};
export type DiscoveryCheckpoint = {
state: Record<string, any>,
done: number,
total: number | null,
};
export type ImportChoices = {
everything: boolean,
projects: string[],
leaveOut: string[],
importAgain: string[],
names: Record<string, string>,
answers: App.Data.Imports.NeedsYouAnswer[],
};
export type ImportItemState = {
services: Record<string, number>,
environmentId: number | null,
deployments: number[],
deployAttempt: number | null,
prepared: number[],
serverId: number | null,
task: string | null,
sourceBytes: number | null,
importedTables: number | null,
targetTables: number | null,
importedKeys: number | null,
targetKeys: number | null,
firstCopyMs: number | null,
firstCopyBytes: number | null,
firstCopyRows: number | null,
firstCopyKeys: number | null,
firstCopyJobs: number | null,
copiedAt: string | null,
copyAgain: boolean,
databaseInstanceId: number | null,
holdingSince: string | null,
question: string | null,
waitingSince: string | null,
transferId: number | null,
login: string | null,
objects: number | null,
presentObjects: number | null,
copiedObjects: number | null,
failedObjects: number | null,
urlColumns: {
table: string,
column: string,
rows: number,
capped: boolean,
}[] | null,
};
export type ImportPlan = {
projects: App.Data.Imports.PlannedProject[],
services: App.Data.Imports.PlannedService[],
data: App.Data.Imports.PlannedDataItem[],
volumes: App.Data.Imports.PlannedVolumeItem[],
domains: App.Data.Imports.PlannedDomainItem[],
links: App.Data.Imports.InferredLink[],
questions: App.Data.Imports.NeedsYouQuestion[],
warnings: string[],
environments: App.Data.Imports.PlannedEnvironment[],
buckets: App.Data.Imports.PlannedBucketItem[],
};
export type ImportServerData = {
id: string,
name: string,
freeMemoryMb: number | null,
freeDiskMb: number | null,
platform: string | null,
publicIp: string | null,
importRelay: boolean,
foreignVolumeCopy: boolean,
};
export type InferredLink = {
from: string,
to: string,
kind: App.Enums.Imports.LinkKind,
evidence: string,
variable: string | null,
database: string | null,
};
export type MissingScope = {
scope: string,
reason: string,
};
export type NeedsYouAnswer = {
questionId: string,
choice: App.Enums.Imports.NeedsYouChoice,
valueRef: string | null,
text: string | null,
serverId: string | null,
repositoryId: string | null,
};
export type NeedsYouQuestion = {
id: string,
type: App.Enums.Imports.NeedsYouType,
wait: App.Enums.Imports.NeedsYouWait,
subject: string,
title: string,
choices: App.Enums.Imports.NeedsYouChoice[],
project: string | null,
detail: string | null,
answer: App.Data.Imports.NeedsYouAnswer | null,
variable: string | null,
service: string | null,
suggestion: string | null,
servers: App.Data.Imports.ImportServerData[],
unlock: App.Enums.Imports.DataUnlock | null,
registry: string | null,
mountPath: string | null,
volume: string | null,
extension: string | null,
command: string | null,
repository: string | null,
default: App.Enums.Imports.NeedsYouChoice | null,
};
export type PlanFit = {
memoryMb: number,
diskMb: number,
platform: string | null,
serverId: string | null,
serverName: string | null,
fits: boolean,
problems: string[],
};
export type PlannedBucketItem = {
key: string,
project: string,
source: string,
name: string,
from: App.Data.Imports.SourceBucket,
kind: App.Enums.Imports.SourceBucketKind,
service: string,
targetBucket: string,
question: string | null,
database: string | null,
dataItem: string | null,
objects: number | null,
expectedBytes: number | null,
publicUrl: string | null,
public: boolean,
publicVia: string | null,
atProvider: boolean,
};
export type PlannedDataItem = {
key: string,
project: string,
service: string,
source: string,
dumpEngine: string,
path: App.Enums.Imports.DataPath,
sourceDatabase: string | null,
targetDatabase: string | null,
urlRef: string | null,
backup: App.Data.Imports.SourceBackupFile | null,
unlock: App.Enums.Imports.DataUnlock | null,
expectedBytes: number | null,
question: string | null,
environment: string | null,
profile: string | null,
sameHost: App.Data.Imports.SameHostTarget | null,
};
export type PlannedDomainItem = {
key: string,
project: string,
service: string,
hostname: string,
source: string,
dnsAtSource: boolean,
redirectTo: string | null,
headers: Record<string, string>,
sourceRecords: string[],
};
export type PlannedEnvironment = {
key: string,
project: string,
name: string,
source: string,
literals: App.Data.Imports.PlannedLiteral[],
notes: App.Data.Blueprints.BlueprintNote[],
};
export type PlannedLiteral = {
service: string | null,
kind: string,
name: string,
valueRef: string,
previews: boolean,
};
export type PlannedProject = {
key: string,
name: string,
blueprint: App.Data.Blueprints.ProjectBlueprint,
sourceProjects: string[],
fit: App.Data.Imports.PlanFit,
literals: App.Data.Imports.PlannedLiteral[],
joinedBecause: string | null,
notes: App.Data.Blueprints.BlueprintNote[],
};
export type PlannedService = {
ref: string,
name: string,
sourceProject: string,
status: App.Enums.Imports.PlannedServiceStatus,
database: boolean,
project: string | null,
key: string | null,
reason: string | null,
};
export type PlannedVolumeItem = {
key: string,
project: string,
service: string,
source: string,
mountPath: string,
question: string,
expectedBytes: number | null,
foreignVolume: string | null,
server: string | null,
};
export type SameHostTarget = {
server: string,
name: string,
port: number,
};
export type SourceAccount = {
name: string,
scope: string | null,
scopes: string[],
missing: App.Data.Imports.MissingScope[],
};
export type SourceBackupFile = {
objectKey: string,
storage: App.Data.Imports.SourceBackupStorage,
sizeBytes: number | null,
takenAt: string | null,
database: string | null,
};
export type SourceBackupStorage = {
endpoint: string,
bucket: string,
accessKey: string,
secretKey: string,
region: string | null,
pathStyle: boolean,
};
export type SourceBucket = {
ref: string,
name: string,
kind: App.Enums.Imports.SourceBucketKind,
endpoint: string | null,
path: string | null,
region: string | null,
bucket: string | null,
prefix: string | null,
pathStyle: boolean,
accessKey: string | null,
secretKey: string | null,
sessionToken: string | null,
public: boolean,
publicUrl: string | null,
urlPrefixes: string[],
objects: number | null,
sizeBytes: number | null,
usedBy: string[],
};
export type SourceBuild = {
builder: App.Enums.Imports.SourceBuilder,
dockerfile: string | null,
target: string | null,
installCommand: string | null,
buildCommand: string | null,
};
export type SourceCompose = {
file: string,
path: string | null,
};
export type SourceDatabase = {
ref: string,
name: string,
engine: App.Enums.Imports.SourceDatabaseEngine,
version: string | null,
image: string | null,
flavour: string | null,
hostnames: string[],
databases: string[],
users: App.Data.Imports.SourceDatabaseUser[],
access: App.Data.Imports.DataAccess,
sizeBytes: number | null,
persistent: boolean,
unsupported: App.Data.Imports.SourceUnsupported[],
};
export type SourceDatabaseUser = {
name: string,
password: string | null,
};
export type SourceDomain = {
hostname: string,
generated: boolean,
redirectTo: string | null,
www: boolean,
path: string | null,
port: number | null,
dnsAtSource: boolean,
composeService: string | null,
headers: Record<string, string>,
sourceRecords: string[],
};
export type SourceEnvironment = {
ref: string,
name: string,
isProduction: boolean,
services: App.Data.Imports.SourceService[],
databases: App.Data.Imports.SourceDatabase[],
sharedVariables: App.Data.Imports.SourceVariable[],
ephemeral: boolean,
buckets: App.Data.Imports.SourceBucket[],
};
export type SourceGit = {
provider: string,
repository: string,
branch: string | null,
rootDirectory: string,
};
export type SourceImage = {
reference: string,
private: boolean,
};
export type SourceInventory = {
source: App.Enums.Imports.ImportSourceKind,
account: string,
readAt: string,
projects: App.Data.Imports.SourceProject[],
sourceHosts: string[],
warnings: string[],
};
export type SourceProject = {
ref: string,
name: string,
environments: App.Data.Imports.SourceEnvironment[],
};
export type SourceSchedule = {
name: string,
command: string,
cron: string | null,
timeZone: string,
shell: string,
timeoutSeconds: number | null,
enabled: boolean,
composeService: string | null,
request: App.Data.Services.CronRequest | null,
};
export type SourceService = {
ref: string,
name: string,
kind: App.Enums.Imports.SourceServiceKind,
git: App.Data.Imports.SourceGit | null,
image: App.Data.Imports.SourceImage | null,
build: App.Data.Imports.SourceBuild | null,
compose: App.Data.Imports.SourceCompose | null,
start: string | null,
release: string | null,
port: number | null,
healthPath: string | null,
replicas: number | null,
schedule: string | null,
timeZone: string,
tasks: App.Data.Imports.SourceSchedule[],
volumes: App.Data.Imports.SourceVolume[],
domains: App.Data.Imports.SourceDomain[],
variables: App.Data.Imports.SourceVariable[],
hostnames: string[],
dependsOn: string[],
unsupported: App.Data.Imports.SourceUnsupported[],
template: App.Data.Imports.SourceTemplate | null,
};
export type SourceTemplate = {
id: string,
variables: App.Data.Imports.SourceTemplateVariable[],
database: string | null,
data: App.Data.Imports.DataAccess | null,
profile: string | null,
dataBytes: number | null,
dataVersion: string | null,
notes: string[],
};
export type SourceTemplateVariable = {
service: string,
variable: App.Data.Imports.SourceVariable,
expression: string | null,
};
export type SourceUnsupported = {
kind: App.Enums.Imports.UnsupportedFeature,
detail: string,
};
export type SourceVariable = {
key: string,
value: string | null,
readable: boolean,
secret: boolean,
template: string | null,
references: App.Data.Imports.SourceVariableReference[],
preview: boolean,
};
export type SourceVariableReference = {
placeholder: string,
part: App.Enums.Imports.ReferencePart,
key: string,
target: string | null,
shared: boolean,
};
export type SourceVolume = {
name: string,
mountPath: string,
kind: App.Enums.Imports.SourceVolumeKind,
content: string | null,
sizeBytes: number | null,
};
namespace Inputs {
export type AnswerImportQuestionData = {
questionId: string,
choice: App.Enums.Imports.NeedsYouChoice,
value: string | null,
text: string | null,
serverId: string | null,
repositoryId: string | null,
};
export type ConnectDockerHostData = {
server: string,
};
export type ConnectImportSourceData = {
kind: App.Enums.Imports.ImportSourceKind,
token: string,
baseUrl: string | null,
allowPrivateNetwork: boolean,
keep: boolean,
scope: string | null,
code: string | null,
};
export type CopyLatestDataInput = {
sourceStopped: boolean,
};
export type ReconnectImportSourceData = {
token: string,
code: string | null,
};
export type SaveImportChoicesData = {
everything: boolean,
projects: string[] | null,
leaveOut: string[] | null,
importAgain: string[] | null,
names: Record<string, string> | null,
};
export type SkipImportItemData = {
confirmed: boolean,
};
export type UpdateImportSourceData = {
keep: boolean,
};
}
namespace Pages {
export type ImportCopyLatestData = {
itemId: string,
label: string,
running: boolean,
copiedAt: string | null,
canRun: boolean,
blocked: string | null,
estimate: string | null,
consequence: string,
};
export type ImportCountsData = {
projects: number,
apps: number,
databases: number,
domains: number,
environments: number,
};
export type ImportCutoverDomainData = {
itemId: string,
hostname: string,
project: string,
service: string,
serviceHref: string | null,
launchroomUrl: string | null,
state: App.Enums.Imports.CutoverState,
dnsAtSource: boolean,
records: App.Data.Canvas.DnsRecordData[],
check: App.Data.Domains.DnsCheckData | null,
sourceRecords: string[],
domainId: string | null,
dnsSetup: App.Enums.Dns.DnsSetupOffer | null,
};
export type ImportCutoverHintData = {
text: string,
commands: string[],
};
export type ImportCutoverPageData = {
run: App.Data.Imports.Pages.ImportRunHeaderData,
domains: App.Data.Imports.Pages.ImportCutoverDomainData[],
databases: App.Data.Imports.Pages.ImportCopyLatestData[],
lowerTtlHint: boolean,
hints: App.Data.Imports.Pages.ImportCutoverHintData[],
};
export type ImportDiscoverPageData = {
run: App.Data.Imports.Pages.ImportRunHeaderData,
phase: App.Enums.Imports.DiscoveryPhase | null,
done: number,
total: number | null,
resumeAt: string | null,
failure: App.Enums.Imports.SourceFailureReason | null,
error: string | null,
missingScopes: App.Data.Imports.MissingScope[],
reconnect: boolean,
option: App.Data.Imports.Pages.ImportSourceOptionData,
};
export type ImportDockerHostData = {
id: string,
name: string,
online: boolean,
allowedUntil: string | null,
command: string,
controlPlane: boolean,
};
export type ImportDoneData = {
tone: App.Enums.StatusTone,
title: string,
rows: App.Data.Imports.Pages.ImportDoneRowData[],
staysAtSource: string[],
domainsToSwitch: number,
tokenDeleted: boolean,
revokeHint: string,
urlMap: App.Data.Imports.Pages.ImportUrlMapData[],
};
export type ImportDoneRowData = {
tone: App.Enums.StatusTone,
title: string,
detail: string | null,
href: string | null,
};
export type ImportNewPageData = {
teamId: string,
options: App.Data.Imports.Pages.ImportSourceOptionData[],
selected: App.Enums.Imports.ImportSourceKind | null,
sources: App.Data.Imports.Pages.ImportSourceData[],
canAllowPrivateNetwork: boolean,
hasServer: boolean,
dockerHosts: App.Data.Imports.Pages.ImportDockerHostData[],
};
export type ImportPlanPageData = {
run: App.Data.Imports.Pages.ImportRunHeaderData,
step: App.Enums.Imports.ImportPlanStep,
counts: App.Data.Imports.Pages.ImportCountsData,
projects: App.Data.Imports.Pages.ImportSourceProjectData[],
warnings: string[],
plan: App.Data.Imports.ImportPlan,
choices: App.Data.Imports.ImportChoices,
stats: App.Data.Imports.Pages.ImportPlanStatsData,
canStart: boolean,
startBlocked: string | null,
servers: App.Data.Imports.ImportServerData[],
previews: Record<string, App.Data.Blueprints.BlueprintPreviewData>,
repositories: App.Data.Imports.Pages.ImportRepositoryData[],
};
export type ImportPlanStatsData = {
projects: number,
environments: number,
apps: number,
databases: number,
crons: number,
volumes: number,
domains: number,
expectedBytes: number,
unchanged: number,
imported: number,
};
export type ImportRepositoryData = {
id: string,
name: string,
};
export type ImportRunHeaderData = {
id: string,
status: App.Enums.Imports.ImportRunStatus,
sourceKind: App.Enums.Imports.ImportSourceKind,
sourceLabel: string,
account: string | null,
source: App.Data.Imports.Pages.ImportSourceData | null,
canUpdate: boolean,
canCancel: boolean,
createdAt: string,
startedAt: string | null,
finishedAt: string | null,
error: string | null,
};
export type ImportRunItemData = {
id: string,
kind: App.Enums.Imports.ImportItemKind,
key: string,
label: string,
detail: string | null,
step: App.Enums.Imports.ImportItemStep,
steps: App.Enums.Imports.ImportItemStep[],
status: App.Enums.Imports.ImportItemStatus,
failedStep: App.Enums.Imports.ImportItemStep | null,
message: string | null,
expectedBytes: number | null,
copiedBytes: number | null,
attempts: number,
startedAt: string | null,
finishedAt: string | null,
href: string | null,
question: string | null,
resumeAt: string | null,
canRetry: boolean,
canSkip: boolean,
skipWarning: string | null,
canCopyLatest: boolean,
canUpload: boolean,
};
export type ImportRunPageData = {
run: App.Data.Imports.Pages.ImportRunHeaderData,
progress: App.Data.Imports.Pages.ImportRunProgressData,
projects: App.Data.Imports.Pages.ImportRunProjectData[],
questions: App.Data.Imports.NeedsYouQuestion[],
servers: App.Data.Imports.ImportServerData[],
done: App.Data.Imports.Pages.ImportDoneData | null,
};
export type ImportRunProgressData = {
projectsTotal: number,
projectsReady: number,
bytesExpected: number,
bytesCopied: number,
issues: number,
resumedAt: string | null,
};
export type ImportRunProjectData = {
key: string,
name: string,
projectId: string | null,
href: string | null,
project: App.Data.Imports.Pages.ImportRunItemData,
environments: App.Data.Imports.Pages.ImportRunItemData[],
databases: App.Data.Imports.Pages.ImportRunItemData[],
volumes: App.Data.Imports.Pages.ImportRunItemData[],
domains: App.Data.Imports.Pages.ImportRunItemData[],
buckets: App.Data.Imports.Pages.ImportRunItemData[],
};
export type ImportRunSummaryData = {
id: string,
status: App.Enums.Imports.ImportRunStatus,
finished: boolean,
sourceKind: App.Enums.Imports.ImportSourceKind,
sourceLabel: string,
projectsTotal: number,
projectsReady: number,
createdAt: string,
startedAt: string | null,
finishedAt: string | null,
href: string,
};
export type ImportSidebarData = {
id: string,
status: App.Enums.Imports.ImportRunStatus,
label: string,
projectsReady: number,
projectsTotal: number,
href: string,
};
export type ImportSourceData = {
id: string,
kind: App.Enums.Imports.ImportSourceKind,
label: string,
account: string | null,
baseUrl: string | null,
keep: boolean,
connected: boolean,
allowPrivateNetwork: boolean,
verifiedAt: string | null,
lastError: string | null,
};
export type ImportSourceEnvironmentData = {
ref: string,
name: string,
production: boolean,
persistent: boolean,
preview: boolean,
};
export type ImportSourceItemData = {
ref: string,
name: string,
kind: string,
engine: App.Enums.Imports.SourceDatabaseEngine | null,
status: App.Enums.Imports.PlannedServiceStatus,
reason: string | null,
project: string | null,
variables: number,
unknownValues: number,
domains: number,
template: string | null,
};
export type ImportSourceOptionData = {
kind: App.Enums.Imports.ImportSourceKind,
label: string,
group: App.Enums.Imports.ImportSourceGroup,
available: boolean,
summary: string,
needsBaseUrl: boolean,
baseUrlPlaceholder: string | null,
tokenLabel: string,
tokenWhere: string,
scopes: string[],
readOnly: string,
prerequisite: string | null,
tokenNote: string | null,
tokenCommand: string | null,
scopeLabel: string | null,
scopeHint: string | null,
scopePlaceholder: string | null,
docs: string,
codeLabel: string | null,
codeHint: string | null,
};
export type ImportSourceProjectData = {
ref: string,
name: string,
chosen: boolean,
environments: App.Data.Imports.Pages.ImportSourceEnvironmentData[],
items: App.Data.Imports.Pages.ImportSourceItemData[],
};
export type ImportUrlColumnData = {
table: string,
column: string,
rows: number,
capped: boolean,
};
export type ImportUrlMapData = {
bucket: string,
from: string[],
to: string | null,
hint: string | null,
columns: App.Data.Imports.Pages.ImportUrlColumnData[],
scanned: boolean,
};
export type ImportsIndexPageData = {
teamId: string,
runs: App.Data.Imports.Pages.ImportRunSummaryData[],
sources: App.Data.Imports.Pages.ImportSourceData[],
};
}
}
namespace Inertia {
export type AuthData = {
user: App.Data.Inertia.AuthUserData | null,
};
export type AuthUserData = {
name: string,
email: string,
emailVerified: boolean,
isInstanceOwner: boolean,
};
export type InstanceMoveData = {
frozen: boolean,
checklist: boolean,
};
export type SharedPropsData = {
name: string,
auth: App.Data.Inertia.AuthData,
docsUrl: string,
sidebarOpen: boolean,
teams: App.Data.Teams.TeamContextData | null,
version: string | null,
releasesUrl: string | null,
recoveryKit: App.Data.Backups.RecoveryKitStatusData | null,
recoveryMode: boolean,
instanceMove: App.Data.Inertia.InstanceMoveData | null,
realtime: App.Data.Instance.RealtimeConfigData | null,
onboardingProgress: App.Data.Instance.OnboardingProgressData | null,
controlPlaneLoad: App.Data.Servers.ControlPlaneLoadData | null,
securityActionNeeded: number,
openAlertCount: number,
storageAttention: number,
fleet: App.Data.Servers.FleetStatusData | null,
updateAvailable: boolean,
import: App.Data.Imports.Pages.ImportSidebarData | null,
};
export type ToastData = {
type: App.Enums.ToastType,
message: string,
};
}
namespace Ingress {
export type CertStorageReportData = {
state: string,
mirrored: number,
message: string | null,
};
export type DnsCredentialFieldData = {
key: string,
label: string,
secret: boolean,
pattern: string | null,
options: Record<string, string> | null,
};
export type DnsProviderCheckData = {
ok: boolean,
message: string,
zone: string | null,
checkedAt: string,
};
export type DnsProviderInput = {
provider: App.Enums.DnsProvider,
token: string | null,
credentials: Record<string, string | null>,
};
export type DnsProviderOptionData = {
value: App.Enums.DnsProvider,
label: string,
help: string,
fields: App.Data.Ingress.DnsCredentialFieldData[],
};
export type EdgeIngressStatusData = {
id: string,
name: string,
publicIpv4: string | null,
state: string | null,
routes: number | null,
storage: string | null,
mirrored: number | null,
message: string | null,
reportedAt: string | null,
controlPlane: boolean,
shared: boolean,
publicIpv6: string | null,
problemTitle: string | null,
problemDetail: string | null,
output: string | null,
failingSince: string | null,
};
export type EdgeOverviewData = {
edges: number,
singlePointOfFailure: boolean,
servers: number,
singleServer: boolean,
degradedStorage: string[],
guideUrl: string,
};
export type IngressReportData = {
state: string,
routes: number,
storage: App.Data.Ingress.CertStorageReportData | null,
message: string | null,
reason: App.Enums.IngressFailureReason | null,
port: number | null,
process: string | null,
output: string[],
failingSince: string | null,
dashboardCertificate: App.Data.Instance.DashboardCertificateData | null,
dashboardHost: string | null,
mode: string | null,
standbyPorts: App.Data.Ingress.StandbyPortData[] | null,
};
export type IngressSettingsData = {
appsDomain: string | null,
dnsProvider: App.Enums.DnsProvider | null,
providers: App.Data.Ingress.DnsProviderOptionData[],
hasToken: boolean,
storedFields: Record<string, string | null>,
verification: App.Data.Ingress.DnsProviderCheckData | null,
modulesAvailable: boolean,
wildcardActive: boolean,
storageConfigured: boolean,
storageAddress: string | null,
edges: App.Data.Ingress.EdgeIngressStatusData[],
overview: App.Data.Ingress.EdgeOverviewData,
};
export type SharedEdgeData = {
shared: boolean,
};
export type StandbyPortData = {
port: number,
free: boolean,
process: string | null,
};
}
namespace Instance {
export type AppsDomainData = {
appsDomain: string | null,
};
export type ChooseVolumeDataInput = {
doubt: string | null,
};
export type ConfirmAppsDomainData = {
anyway: boolean,
};
export type CreateOwnerData = {
token: string,
name: string,
email: string,
password: string,
};
export type DashboardCertificateData = {
state: App.Enums.CertStatus,
issuer: string | null,
notAfter: string | null,
lastError: string | null,
reportedAt: string | null,
};
export type DashboardDomainChangeData = {
hostname: string,
url: string,
status: string,
steps: App.Data.Instance.DashboardDomainStepData[],
dns: App.Data.Domains.DnsCheckData | null,
probe: App.Data.Instance.DashboardProbeData | null,
certificate: App.Data.Instance.DashboardCertificateData | null,
impact: App.Data.Instance.DashboardSwitchImpactData,
checkedAt: string | null,
readyAt: string | null,
createdAt: string | null,
};
export type DashboardDomainSettingsData = {
current: App.Data.Instance.DashboardOriginData,
routable: boolean,
records: App.Data.Canvas.DnsRecordData[],
change: App.Data.Instance.DashboardDomainChangeData | null,
activeHostname: string | null,
switchBackTo: string | null,
activeSince: string | null,
legacy: App.Data.Instance.DashboardLegacyOriginData[],
servers: App.Data.Instance.DashboardServerUrlData[],
meshLoginUrl: string | null,
githubApps: App.Data.Instance.DashboardGitHubAppData[],
githubUrls: {
webhook: string,
callback: string,
setup: string,
homepage: string,
},
transitionDays: number,
resetCommand: string,
};
export type DashboardDomainStepData = {
key: string,
state: string,
detail: string | null,
};
export type DashboardGitHubAppData = {
name: string,
team: string,
appUrl: string,
hasWebhook: boolean,
};
export type DashboardLegacyOriginData = {
url: string,
host: string,
since: string,
until: string,
inTransition: boolean,
isInstallUrl: boolean,
};
export type DashboardOriginData = {
url: string,
host: string,
https: boolean,
ip: boolean,
switched: boolean,
installUrl: string,
switchedAt: string | null,
};
export type DashboardProbeData = {
ok: boolean,
message: string,
via: string | null,
checkedAt: string,
};
export type DashboardServerUrlData = {
id: string,
name: string,
state: string,
url: string | null,
message: string | null,
current: boolean,
};
export type DashboardSwitchImpactData = {
rpId: string | null,
keepsPasskeys: boolean,
passkeysAffected: number,
yourPasskeysAffected: number,
};
export type DomainConfirmationData = {
domain: string,
verified: boolean | null,
at: string,
};
export type FirstAppData = {
state: 'deploying' | 'live',
projectId: string,
projectName: string,
environmentId: string,
serviceId: string,
serviceName: string,
logo: string,
hostname: string | null,
liveSince: string | null,
deploymentId: string | null,
startedAt: string | null,
steps: App.Data.Instance.FirstAppStepData[],
suggestGit: boolean,
seen: boolean,
};
export type FirstAppStepData = {
label: string,
status: 'pending' | 'running' | 'succeeded' | 'failed' | 'skipped',
startedAt: string | null,
finishedAt: string | null,
};
export type LegacyOriginEntryData = {
url: string,
since: string,
until: string,
};
export type OnboardingAlertsData = {
channels: App.Data.Alerts.AlertChannelData[],
canManage: boolean,
mailConfigured: boolean,
canSetUpEmail: boolean,
mailProviders: App.Data.Mail.MailProviderData[],
defaultEmail: string,
outage: App.Data.Alerts.OutageCoverageData | null,
};
export type OnboardingData = {
steps: App.Data.Instance.OnboardingStepData[],
progress: App.Data.Instance.OnboardingProgressData,
server: App.Data.Servers.ServerData | null,
serverAddress: string | null,
githubConnected: boolean,
githubAppName: string | null,
appsDomain: string | null,
edgeAddresses: string[],
freeWildcard: string | null,
dashboardHost: string,
teamBackupsConfigured: boolean,
recoveryKit: App.Data.Backups.RecoveryKitStatusData,
projectCount: number,
canCreateProject: boolean,
githubInstallUrl: string | null,
githubAccount: string | null,
githubRepositories: number,
gitConnection: string | null,
gitProvider: App.Enums.Git.GitProviderKind | null,
canConnectGitHub: boolean,
recommendTwoFactor: boolean,
appsDomainVerified: boolean | null,
smallServerHint: App.Data.Servers.SmallServerHintData | null,
firstApp: App.Data.Instance.FirstAppData | null,
whatsNext: App.Data.Instance.OnboardingNextData,
scope: App.Enums.Instance.OnboardingScope,
serverReadiness: App.Data.Projects.ServerReadinessData | null,
downServers: App.Data.Servers.ServerData[],
downServerCount: number,
besideProxy: boolean,
dnsProvider: boolean,
alerts: App.Data.Instance.OnboardingAlertsData,
updates: App.Data.Updates.UpdatePreferencesData | null,
canManageBackups: boolean,
backupDestinationName: string | null,
sitePreview: App.Data.SitePreviews.SitePreviewData | null,
};
export type OnboardingNextData = {
customDomain: boolean,
invite: boolean,
};
export type OnboardingProgressData = {
done: number,
skipped: number,
total: number,
settled: boolean,
complete: boolean,
dismissed: boolean,
};
export type OnboardingStateData = {
dismissedAt: string | null,
skipped: string[],
twoFactorDismissed: number[],
smallServerHintDismissed: number[],
domainConfirmed: App.Data.Instance.DomainConfirmationData | null,
firstAppSeenAt: string | null,
teams: App.Data.Instance.TeamOnboardingStateData[],
manualUpdates: boolean,
};
export type OnboardingStepData = {
id: App.Enums.Instance.OnboardingStep,
status: App.Enums.Instance.OnboardingStepStatus,
skippable: boolean,
};
export type RealtimeConfigData = {
key: string,
host: string | null,
port: number | null,
scheme: string | null,
member: string | null,
};
export type RecoveryChecklistData = {
active: boolean,
startedAt: string | null,
previous: App.Data.Servers.ReplaceableServerData | null,
current: App.Data.Servers.ReplaceableServerData | null,
plan: App.Data.Servers.ReplacementPlanItemData[],
replacement: App.Data.Servers.ServerReplacementData | null,
dashboardHost: string | null,
checks: App.Data.Moves.CutoverChecksData,
openSteps: string[],
doubts: App.Data.Instance.VolumeDoubtData[],
};
export type RecoveryStateData = {
startedAt: string,
previousControlPlaneServerId: number | null,
replacementId: number | null,
};
export type ReplacePreviousControlPlaneData = {
places: Record<string, string>,
confirmed: boolean,
};
export type StartDashboardDomainData = {
hostname: string,
};
export type TeamOnboardingStateData = {
teamId: number,
skipped: string[],
dismissedAt: string | null,
firstAppSeenAt: string | null,
};
export type UpdateOnboardingData = {
dismissed: boolean | null,
skip: string | null,
unskip: string | null,
manualUpdates: boolean | null,
};
export type VolumeDoubtData = {
volume: string,
name: string,
logo: string,
mountPath: string,
places: App.Data.Instance.VolumeDoubtPlaceData[],
};
export type VolumeDoubtPlaceData = {
id: string | null,
name: string,
server: string,
type: App.Enums.Storage.StorageType,
device: App.Data.Servers.DeviceData | null,
bytes: number | null,
lastChangedAt: string | null,
};
export type WildcardCheckData = {
domain: string,
};
namespace System {
export type SystemCheckData = {
id: string,
title: string,
status: App.Enums.Instance.SystemCheckStatus,
summary: string,
detail: string[],
fix: string | null,
};
export type SystemEventData = {
at: string,
text: string,
failed: boolean,
};
export type SystemFailedJobData = {
job: string,
count: number,
lastFailedAt: string,
};
export type SystemHealthData = {
checkedAt: string,
checks: App.Data.Instance.System.SystemCheckData[],
services: App.Data.Instance.System.SystemServiceData[] | null,
servicesCheckedAt: string | null,
ready: boolean | null,
events: App.Data.Instance.System.SystemEventData[],
workers: string | null,
queues: App.Data.Instance.System.SystemQueueData[] | null,
failedJobs: App.Data.Instance.System.SystemFailedJobData[] | null,
schedulerBeatAt: string | null,
staleLocks: string[],
diskFreeMb: number | null,
diskTotalMb: number | null,
registryMb: number | null,
databaseBytes: number | null,
cacheBytes: number | null,
backupStatus: string,
backupLastSuccessAt: string | null,
backupNextRunAt: string | null,
certificateHost: string | null,
certificateExpiresAt: string | null,
version: string,
serverVersion: string | null,
databaseVersion: string | null,
cacheVersion: string | null,
horizonUrl: string | null,
};
export type SystemQueueData = {
name: string,
label: string,
waiting: number,
waitSeconds: number,
workers: number,
};
export type SystemServiceData = {
name: string,
label: string,
state: string,
startedAt: string | null,
restarts: number,
oomKilled: boolean,
};
}
}
namespace LiveMoment {
export type FirstDeploymentData = {
state: 'deploying' | 'failed',
projectId: string,
environmentId: string,
serviceId: string,
serviceName: string,
deploymentId: string,
steps: App.Data.Instance.FirstAppStepData[],
startedAt: string | null,
finishedAt: string | null,
lastLine: string | null,
host: string | null,
services: App.Data.LiveMoment.FirstDeploymentServiceData[],
canCancel: boolean,
failure: App.Data.Deployments.DeploymentDetailData | null,
failureLogs: App.Data.Deployments.LogPageData | null,
};
export type FirstDeploymentServiceData = {
id: string,
name: string,
logo: string,
deploymentId: string,
state: 'deploying' | 'live' | 'failed',
step: string | null,
};
export type LiveMomentData = {
deploymentId: string,
projectId: string,
projectName: string,
environmentId: string,
serviceId: string,
serviceName: string,
logo: string,
reason: 'project' | 'template' | 'import',
host: string,
wentLiveAt: string,
tookSeconds: number | null,
preview: App.Data.SitePreviews.SitePreviewData | null,
previewsOn: boolean,
alsoLive: string[],
hasCustomDomain: boolean,
suggestGit: boolean,
hasBackupStorage: boolean,
reachable: boolean,
firstStep: App.Data.Templates.TemplateFirstStepData | null,
};
}
namespace Logs {
export type EnvironmentLogRetentionData = {
id: string,
name: string,
kind: App.Enums.EnvironmentKind,
enabled: boolean,
days: number,
maxMb: number,
storedBytes: number,
oldestAt: string | null,
canUpdate: boolean,
};
export type LogBucketData = {
start: number,
end: number,
total: number,
errors: number,
};
export type LogDownloadData = {
format: string,
};
export type LogEntryData = {
id: string,
time: string,
level: App.Enums.LogLineLevel,
source: App.Enums.LogLineSource,
service: string,
serviceId: string | null,
replica: string | null,
server: string | null,
deployment: string | null,
deploymentId: string | null,
stream: App.Enums.LogStream,
message: string,
environment: string | null,
project: string | null,
serverId: string | null,
webServer: boolean,
healthCheck: boolean,
};
export type LogExplorerPageData = {
entries: App.Data.Logs.LogEntryData[],
markers: App.Data.Metrics.DeployMarkerData[],
from: string,
to: string,
cursor: number,
truncated: boolean,
tailing: number,
buckets: App.Data.Logs.LogBucketData[],
matches: number,
hiddenHealthChecks: number,
};
export type LogQueryData = {
range: App.Enums.LogRange,
source: string,
service: string | null,
after: number,
q: string | null,
from: number | null,
to: number | null,
healthChecks: boolean,
};
export type LogTailData = {
service: string | null,
};
export type LogTailStartedData = {
following: number,
renewAfterSeconds: number,
notes: string[],
};
export type RuntimeLogRetentionData = {
enabled: boolean,
days: number,
maxMb: number,
};
}
namespace Mail {
export type EnvironmentMailData = {
mailer: string,
server: string | null,
fromAddress: string,
};
export type MailProviderData = {
id: App.Enums.Mail.MailProvider,
name: string,
logo: string,
usesApi: boolean,
fields: App.Data.External.ExternalFieldData[],
};
export type MailSettingsData = {
provider: App.Enums.Mail.MailProvider,
providerName: string,
logo: string,
values: Record<string, string>,
fromAddress: string,
fromName: string,
lastCheck: App.Data.External.ExternalCheckData | null,
updatedAt: string | null,
};
export type SaveMailSettingsData = {
provider: App.Enums.Mail.MailProvider,
values: Record<string, string | null>,
fromAddress: string,
fromName: string,
};
}
namespace Metrics {
export type ConnectionUsageData = {
used: (number| null)[],
peak: number | null,
current: number | null,
limit: number | null,
updateServer: string | null,
};
export type DeployMarkerData = {
deploymentId: string,
serviceId: string,
at: string,
status: string,
serviceName: string | null,
sha: string | null,
href: string | null,
};
export type EnvironmentTotalsData = {
requests: App.Data.Metrics.RequestSeriesData | null,
cpuCores: (number| null)[],
memMb: (number| null)[],
cpuAvg: number | null,
memAvg: number | null,
previousCpuAvg: number | null,
previousMemAvg: number | null,
};
export type FleetCapacityData = {
servers: number,
cpuCores: number,
cpuUsedCores: number,
cpuPct: number | null,
memUsedMb: number,
memTotalMb: number,
memPct: number | null,
diskUsedMb: number,
diskTotalMb: number,
diskPct: number | null,
};
export type FleetMetricsData = {
range: App.Enums.MetricRange,
bucketSeconds: number,
timestamps: string[],
servers: App.Data.Metrics.ServerUsageData[],
totals: App.Data.Metrics.FleetTotalsData,
};
export type FleetTotalsData = {
cpuPct: (number| null)[],
memPct: (number| null)[],
diskPct: (number| null)[],
current: App.Data.Metrics.FleetCapacityData | null,
};
export type HostSeriesData = {
cpuPct: (number| null)[],
memUsedMb: (number| null)[],
memPct: (number| null)[],
diskUsedMb: (number| null)[],
diskPct: (number| null)[],
netRxBps: (number| null)[],
netTxBps: (number| null)[],
load1: (number| null)[],
stealPct: (number| null)[],
iowaitPct: (number| null)[],
};
export type HostUsageNowData = {
at: string,
cpuPct: number | null,
memUsedMb: number | null,
memTotalMb: number | null,
memPct: number | null,
diskUsedMb: number | null,
diskTotalMb: number | null,
diskPct: number | null,
netRxBps: number | null,
netTxBps: number | null,
load1: number | null,
buildCpuCores: number | null,
stealPct: number | null,
components: App.Data.Metrics.SystemComponentUsageData[] | null,
};
export type MetricsQueryData = {
range: App.Enums.MetricRange,
environment: string | null,
service: string | null,
};
export type MetricsServiceData = {
id: string,
name: string,
slug: string,
logo: string,
};
export type ProjectMetricsData = {
projectId: string,
environmentId: string,
range: App.Enums.MetricRange,
bucketSeconds: number,
timestamps: string[],
services: App.Data.Metrics.ServiceUsageSeriesData[],
deploys: App.Data.Metrics.DeployMarkerData[],
totals: App.Data.Metrics.EnvironmentTotalsData | null,
};
export type ProjectUsageData = {
projectId: string | null,
name: string,
colorSlot: number | null,
memMb: number,
cpuCores: number,
memShare: number | null,
};
export type ReplicaUsageSeriesData = {
replica: number,
cpuCores: (number| null)[],
memMb: (number| null)[],
};
export type RequestSeriesData = {
requestsPerSecond: (number| null)[],
errorRatePct: (number| null)[],
p50Ms: (number| null)[],
p95Ms: (number| null)[],
bytesOutPerSecond: (number| null)[],
totals: App.Data.Metrics.RequestTotalsData,
previous: App.Data.Metrics.RequestTotalsData | null,
};
export type RequestTotalsData = {
requests: number,
status2xx: number,
status3xx: number,
status4xx: number,
status5xx: number,
bytesIn: number,
bytesOut: number,
requestsPerSecond: number,
errorRatePct: number | null,
p50Ms: number | null,
p95Ms: number | null,
};
export type ServerMetricsData = {
serverId: string,
range: App.Enums.MetricRange,
bucketSeconds: number,
timestamps: string[],
host: App.Data.Metrics.HostSeriesData,
current: App.Data.Metrics.HostUsageNowData | null,
usedBy: App.Data.Metrics.ProjectUsageData[],
services: App.Data.Metrics.ServiceUsageSeriesData[],
deploys: App.Data.Metrics.DeployMarkerData[],
traffic: App.Data.Metrics.RequestSeriesData | null,
};
export type ServerUsageData = {
serverId: string,
cpuPct: (number| null)[],
memPct: (number| null)[],
current: App.Data.Metrics.HostUsageNowData | null,
usedBy: App.Data.Metrics.ProjectUsageData[],
};
export type ServiceUsageSeriesData = {
serviceId: string,
serviceName: string,
environmentId: string,
environmentName: string,
projectId: string,
projectName: string,
colorSlot: number,
cpuCores: (number| null)[],
memMb: (number| null)[],
currentCpuCores: number | null,
currentMemMb: number | null,
replicas: App.Data.Metrics.ReplicaUsageSeriesData[],
requests: App.Data.Metrics.RequestSeriesData | null,
connections: App.Data.Metrics.ConnectionUsageData | null,
};
export type SystemComponentUsageData = {
component: App.Enums.SystemComponent,
label: string,
detail: string,
cpuCores: number | null,
memMb: number | null,
};
}
namespace Moves {
export type AbortHandoverData = {
reason: string | null,
};
export type ApproveMoveData = {
code: string,
};
export type ClaimMoveData = {
move: string,
secret: string,
publicKey: string,
hostname: string,
arch: string,
version: string | null,
serverId: string | null,
serverProof: string | null,
};
export type CompleteHandoverData = {
url: string,
};
export type ControlPlaneMoveData = {
id: string,
status: App.Enums.Moves.ControlPlaneMoveStatus,
code: string | null,
receiverHostname: string | null,
receiverArch: string | null,
receiverAddress: string | null,
receiverSeenAt: string | null,
receiverWaiting: boolean,
source: App.Data.Moves.MoveServerData | null,
target: App.Data.Moves.MoveServerData | null,
error: string | null,
tokenExpiresAt: string | null,
frozenAt: string | null,
handedOverAt: string | null,
newUrl: string | null,
dumpSize: string | null,
};
export type CutoverChecksData = {
expectedAddresses: string[],
dns: App.Data.Moves.CutoverDnsRowData[],
servers: App.Data.Moves.CutoverServerData[],
images: App.Data.Moves.CutoverImagesData | null,
dnsOk: boolean,
imagesOk: boolean,
serversOk: boolean,
};
export type CutoverDnsRowData = {
label: string,
host: string,
check: App.Data.Domains.DnsCheckData | null,
};
export type CutoverImagesData = {
checked: number,
unknown: number,
missing: App.Data.Moves.CutoverMissingImageData[],
};
export type CutoverMachineData = {
name: string,
addresses: string[],
device: App.Data.Servers.DeviceData | null,
};
export type CutoverMissingImageData = {
service: string,
deployment: string,
commit: string,
};
export type CutoverServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
lastSeenAt: string | null,
reconnected: boolean,
};
export type DnsSwitchData = {
newUrl: string | null,
addresses: App.Data.Moves.DnsSwitchValueData[],
oldAddresses: string[],
records: App.Data.Moves.DnsSwitchRecordData[],
reachBeforeDns: App.Data.Moves.DnsSwitchTunnelData | null,
checked: boolean,
pointed: number,
total: number,
};
export type DnsSwitchEntryData = {
kind: string,
name: string,
addresses: string[],
remove: string[],
usedBy: string | null,
};
export type DnsSwitchRecordData = {
kind: string,
label: string,
name: string,
values: App.Data.Moves.DnsSwitchValueData[],
remove: string[],
usedBy: string | null,
check: App.Data.Domains.DnsCheckData | null,
};
export type DnsSwitchSnapshotData = {
takenAt: string,
addresses: string[],
oldAddresses: string[],
records: App.Data.Moves.DnsSwitchEntryData[],
};
export type DnsSwitchTunnelData = {
command: string,
url: string,
};
export type DnsSwitchValueData = {
type: string,
value: string,
};
export type HandoverData = {
id: string,
scope: App.Enums.Moves.ServerMoveScope,
status: App.Enums.Moves.ServerMoveStatus,
phase: App.Enums.Moves.HandoverPhase,
storage: string,
source: string,
target: string,
sourceDevice: App.Data.Servers.DeviceData,
targetDevice: App.Data.Servers.DeviceData,
backupFirst: boolean,
items: App.Data.Moves.ServerMoveItemData[],
error: string | null,
canRetry: boolean,
canCancel: boolean,
canClose: boolean,
asksOff: boolean,
waitsForSource: boolean,
sourceOff: boolean,
createdAt: string | null,
finishedAt: string | null,
};
export type HandoverDatabaseData = {
chunks: number,
chunkBytes: number,
sizeBytes: number,
digests: string[],
digest: string,
};
export type HandoverKeysData = {
bytes: number,
sha256: string,
};
export type HandoverManifestData = {
kind: string,
move: string,
createdAt: string,
appUrl: string,
canonicalUrl: string | null,
database: App.Data.Moves.HandoverDatabaseData,
sealedKey: string,
keys: App.Data.Moves.HandoverKeysData,
};
export type HandoverPlanData = {
storage: string,
from: string,
target: string | null,
targets: App.Data.Moves.HandoverTargetData[],
services: App.Data.Moves.HandoverServiceData[],
blockers: string[],
canBackUpFirst: boolean,
asksOff: boolean,
offWarning: string | null,
};
export type HandoverPlanQuery = {
target: string | null,
};
export type HandoverServiceData = {
id: string,
name: string,
logo: string,
scope: string,
note: string | null,
lastBackupAt: string | null,
};
export type HandoverTargetData = {
id: string,
name: string,
reason: string | null,
device: App.Data.Servers.DeviceData,
};
export type MoveBlockerData = {
service: string,
project: string,
environment: string,
server: string,
reason: string,
message: string,
href: string | null,
};
export type MoveChecklistData = {
startedAt: string | null,
previousUrl: string | null,
url: string,
previous: App.Data.Moves.CutoverMachineData | null,
current: App.Data.Moves.CutoverMachineData | null,
checks: App.Data.Moves.CutoverChecksData,
needsRecoveryKit: boolean,
openSteps: string[],
dnsSwitch: App.Data.Moves.DnsSwitchData | null,
};
export type MoveChecklistStateData = {
startedAt: string,
moveId: string | null,
previousServerId: number | null,
previousUrl: string | null,
newServerId: number | null,
};
export type MoveDnsRecordData = {
kind: string,
host: string,
addresses: string[],
remove: string[],
check: App.Data.Domains.DnsCheckData | null,
};
export type MovePlaceData = {
volume: string,
to: string,
bytes: number | null,
fromStorage: number | null,
fromName: string | null,
};
export type MovePlanData = {
source: App.Data.Moves.MoveServerData,
target: App.Data.Moves.MoveServerData | null,
items: App.Data.Moves.MovePlanItemData[],
blockers: string[],
warnings: string[],
dns: App.Data.Moves.MoveDnsRecordData[],
platformFrom: string | null,
platformTo: string | null,
addsEdge: boolean,
downtimeSeconds: number | null,
copyBytes: number | null,
canBackUpFirst: boolean,
leftOut: App.Data.Moves.MovePlanItemData[],
unknownImages: string[],
checkAgain: boolean,
};
export type MovePlanItemData = {
instanceId: string,
service: string,
name: string,
kind: App.Enums.Moves.MoveItemKind,
engine: string | null,
expectedBytes: number | null,
downtimeSeconds: number | null,
rebuild: boolean,
stops: string[],
note: string | null,
volumes: string[],
};
export type MovePreflightCheckData = {
key: string,
label: string,
status: string,
message: string,
href: string | null,
hrefLabel: string | null,
};
export type MoveReceiverData = {
hostname: string | null,
arch: string | null,
version: string | null,
address: string | null,
};
export type MoveServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
roles: App.Enums.ServerRole[],
isControlPlane: boolean,
platform: string | null,
addresses: string[],
diskFreeMb: number | null,
device: App.Enums.DeviceKind,
};
export type MoveTransferData = {
volume: string | null,
backup: string | null,
export: string | null,
import: string | null,
};
export type MoveWorkloadsData = {
backupFirst: boolean,
places: Record<string, string>,
confirmed: boolean,
acceptImages: boolean,
};
export type RetireMovedServerData = {
confirmation: string,
};
export type ServerMoveData = {
id: string,
status: App.Enums.Moves.ServerMoveStatus,
source: App.Data.Moves.MoveServerData,
target: App.Data.Moves.MoveServerData,
controlPlane: boolean,
edgeAdded: boolean,
backupFirst: boolean,
items: App.Data.Moves.ServerMoveItemData[],
done: number,
failed: number,
error: string | null,
createdAt: string | null,
readyAt: string | null,
finishedAt: string | null,
};
export type ServerMoveItemData = {
id: string,
instanceId: string,
name: string,
service: string,
scope: string,
kind: App.Enums.Moves.MoveItemKind,
status: App.Enums.Moves.MoveItemStatus,
failedStep: string | null,
message: string | null,
expectedBytes: number | null,
copiedBytes: number | null,
attempts: number,
stoppedAt: string | null,
startedAt: string | null,
finishedAt: string | null,
canRetry: boolean,
canStop: boolean,
processes: string[],
href: string | null,
stream: boolean,
checking: boolean,
loadingImage: boolean,
};
export type ServerMoveOptionsData = {
backupFirst: boolean,
acceptImages: boolean,
bring: string[],
};
export type ServerMoveTargetData = {
target: string | null,
later: string[],
};
export type StartHandoverData = {
confirmation: string,
};
export type StartServerMoveData = {
target: string,
confirmation: string,
backupFirst: boolean,
places: Record<string, string>,
confirmed: boolean,
acceptImages: boolean,
};
export type StartStorageServerMoveData = {
target: string,
confirmation: string | null,
backupFirst: boolean,
sourceOff: boolean,
};
export type StartedMovePlanData = {
platformFrom: string | null,
platformTo: string | null,
downtimeSeconds: number | null,
copyBytes: number | null,
warnings: string[],
dns: {
kind: string,
host: string,
addresses: string[],
remove: string[],
}[],
};
}
namespace OAuth {
export type AppSignInData = {
name: string,
publishedBy: string | null,
returnsToHost: string | null,
returnsToScheme: string | null,
returnsToThisComputer: boolean,
suggestedAbilities: App.Enums.ApiAbility[],
requestedAbilities: App.Enums.ApiAbility[],
};
export type ExchangeCodeInput = {
grantType: string,
code: string,
clientId: string,
codeVerifier: string,
redirectUri: string | null,
resource: string | null,
};
export type RegisterClientInput = {
redirectUris: string[],
clientName: string | null,
};
export type RevokeTokenInput = {
token: string,
};
}
namespace Previews {
export type ApprovePreviewInput = {
headSha: string,
};
export type CloneCandidateData = {
id: string,
service: string,
environment: string,
production: boolean,
sizeBytes: number | null,
backedUpAt: string | null,
allowed: boolean,
reason: string | null,
};
export type PreviewCanvasData = {
id: string,
number: number,
title: string,
headRef: string,
baseName: string,
status: App.Enums.Previews.PreviewStatus,
health: string,
statusReason: string | null,
secretsWithheld: boolean,
expiresAt: string | null,
edgeBadges: App.Data.Previews.PreviewEdgeBadgeData[],
};
export type PreviewClosingData = {
to: App.Enums.Previews.PreviewStatus,
reason: string,
};
export type PreviewData = {
id: string,
number: number,
title: string,
author: string,
repository: string,
pullRequestUrl: string | null,
headRef: string,
baseRef: string,
headSha: string,
headCommit: string,
isFork: boolean,
status: App.Enums.Previews.PreviewStatus,
statusReason: string | null,
environmentId: string | null,
health: string,
urls: App.Data.Previews.PreviewUrlData[],
databases: App.Data.Previews.PreviewDatabaseData[],
secretsWithheld: boolean,
approvedBy: string | null,
expiresAt: string | null,
lastActivityAt: string,
shareLinks: App.Data.Previews.ShareLinkData[],
protected: boolean,
failedDeploymentId: string | null,
hibernation: App.Data.Previews.PreviewHibernationData | null,
sitePreview: App.Data.SitePreviews.SitePreviewData | null,
};
export type PreviewDatabaseData = {
service: string,
strategy: App.Enums.PreviewStrategy,
state: string | null,
message: string | null,
source: string | null,
downgradedFrom: App.Enums.PreviewStrategy | null,
downgradeReason: string | null,
};
export type PreviewDatabaseStateData = {
strategy: App.Enums.PreviewStrategy | null,
state: unknown | null,
message: string | null,
restoreRun: string | null,
source: string | null,
snapshot: string | null,
sizeBytes: number | null,
task: string | null,
downgradedFrom: App.Enums.PreviewStrategy | null,
downgradeReason: unknown | null,
};
export type PreviewEdgeBadgeData = {
serviceId: string,
serviceName: string,
label: string,
tone: string,
};
export type PreviewHibernationData = {
state: App.Enums.Hibernation.HibernationState,
since: string,
freedMb: number,
refused: boolean,
wakeUrl: string,
};
export type PreviewLinkData = {
environmentId: string,
number: number,
title: string,
status: App.Enums.Previews.PreviewStatus,
};
export type PreviewRuleData = {
baseEnvironment: string | null,
branches: string[],
requiredLabel: string | null,
expiryDays: number,
};
export type PreviewServiceData = {
serviceId: string,
name: string,
engine: string,
strategy: App.Enums.PreviewStrategy,
cloneSourceId: string | null,
sanitizeCommand: string[] | null,
candidates: App.Data.Previews.CloneCandidateData[],
};
export type PreviewSettingsData = {
enabled: boolean,
baseEnvironmentId: string | null,
effectiveBaseId: string | null,
targetBranches: string | null,
requiredLabel: string | null,
maxConcurrent: number,
maxConcurrentRange: App.Data.Forms.NumberRangeData,
expiryDays: number,
expiryDaysRange: App.Data.Forms.NumberRangeData,
forkPolicy: App.Enums.Previews.ForkPolicy,
protection: boolean,
protectionExceptions: string[],
allowProductionClone: boolean,
hasBypassSecret: boolean,
bypassHeader: string,
cloneLimitMb: number,
baseOptions: App.Data.Canvas.EnvironmentData[],
services: App.Data.Previews.PreviewServiceData[],
canManage: boolean,
canAllowProductionClone: boolean,
hibernation: boolean,
hibernationIdleMinutes: number,
hibernationMode: App.Enums.Hibernation.HibernationMode,
hibernationIdleOptions: number[],
pullRequestProvider: App.Enums.Git.GitProviderKind | null,
};
export type PreviewSettingsInput = {
enabled: boolean,
baseEnvironmentId: string | null,
targetBranches: string | null,
requiredLabel: string | null,
maxConcurrent: number,
expiryDays: number,
forkPolicy: App.Enums.Previews.ForkPolicy,
protection: boolean,
allowProductionClone: boolean,
hibernation?: boolean,
hibernationIdleMinutes?: number,
hibernationMode?: App.Enums.Hibernation.HibernationMode,
protectionExceptions?: string[],
};
export type PreviewStateData = {
databases: Record<string, App.Data.Previews.PreviewDatabaseStateData>,
configSha: string | null,
configError: string | null,
deployedSha: string | null,
pendingClose: App.Data.Previews.PreviewClosingData | null,
};
export type PreviewStrategyInput = {
strategy: App.Enums.PreviewStrategy,
cloneSourceId: string | null,
sanitizeCommand: string[] | null,
};
export type PreviewUrlData = {
service: string,
url: string,
};
export type PullRequestData = {
provider: App.Enums.Git.GitProviderKind,
installationId: number | null,
repositoryId: number,
repositoryName: string,
action: App.Enums.Git.PullRequestAction,
number: number,
title: string,
headSha: string,
headRef: string,
baseRef: string,
isFork: boolean,
authorLogin: string,
authorPermission: string | null,
merged: boolean,
labels: string[],
changedFiles: string[] | null,
label: string | null,
senderLogin: string | null,
senderPermission: string | null,
};
export type ShareLinkData = {
id: string,
label: string | null,
expiresAt: string,
usable: boolean,
lastUsedAt: string | null,
createdBy: string | null,
url: string | null,
};
export type ShareLinkInput = {
label: string | null,
days: number,
};
}
namespace Projects {
export type AddressPredictionData = {
hostnames: (string| null)[],
};
export type AddressPredictionInput = {
name: string,
services: string[],
};
export type CreateProjectData = {
name: string,
};
export type DeleteProjectData = {
confirmName: string,
skipFinalBackup: boolean,
};
export type ImageInspectionData = {
image: string,
canonical: string,
registry: string,
registryLabel: string,
status: 'found' | 'not_found' | 'needs_sign_in' | 'unavailable',
name: string,
ports: number[],
port: number | null,
private: boolean,
message: string | null,
};
export type ImportAppData = {
name: string,
rootDirectory: string | null,
port: number | null,
framework: string | null,
processes: App.Data.Projects.ImportProcessData[],
variables: App.Data.Projects.ImportVariableData[],
externals: string[],
installCommand: string | null,
buildCommand: string | null,
startCommand: string[] | null,
};
export type ImportDatabaseData = {
engine: App.Enums.DatabaseEngine,
name: string,
connectTo: (string| null)[],
};
export type ImportImageData = {
name: string,
image: string,
serviceName: string,
port: number | null,
deploy: boolean,
startCommand: string[] | null,
variables: App.Data.Projects.ImportVariableData[],
databases: App.Data.Projects.ImportDatabaseData[],
folders: string[],
};
export type ImportProcessData = {
name: string,
command: string[],
kind: App.Enums.ServiceKind,
schedule: App.Data.Services.ScheduleSettings | null,
};
export type ImportRepositoryData = {
name: string,
repository: string,
branch: string,
apps: App.Data.Projects.ImportAppData[],
databases: App.Data.Projects.ImportDatabaseData[],
deploy: boolean,
deployOnPush: boolean,
previews: boolean,
};
export type ImportVariableData = {
key: string,
value: string | null,
secret: boolean,
};
export type InspectedAppData = {
rootDirectory: string,
name: string,
runtime: string,
selected: boolean,
envExample: string | null,
envKeys: string[],
externals: App.Data.Projects.InspectedExternalData[],
};
export type InspectedExternalData = {
preset: string,
label: string,
logo: string,
keys: string[],
};
export type PlanSuggestionsData = {
processes: App.Data.Projects.SuggestedProcessData[],
databases: App.Data.Projects.SuggestedDatabaseData[],
};
export type ProjectDeletionData = {
servicesWithBackups: number,
inFlight: boolean,
services: number,
environments: number,
pending: App.Data.Backups.DeletionRequestData | null,
canSkipFinalBackup: boolean,
};
export type ProjectIconData = {
mode: App.Enums.ProjectIconMode,
url: string | null,
source: string | null,
checkedAt: string | null,
};
export type ProjectSettingsData = {
productionSecretsMustDiffer: boolean,
configFile: App.Data.ConfigAsCode.ConfigFileSettingsData,
dismissedExternalSuggestions: string[],
};
export type RepositoryInspectionData = {
repository: string,
branch: string,
apps: App.Data.Projects.InspectedAppData[],
databases: App.Data.Projects.SuggestedDatabaseData[],
complete: boolean,
};
export type ResetProjectIconData = {
mode: App.Enums.ProjectIconMode,
};
export type ServerReadinessData = {
hasServer: boolean,
waitingForApproval: number,
canAddServer: boolean,
};
export type SuggestedDatabaseData = {
engine: App.Enums.DatabaseEngine,
reason: string,
apps: string[],
fallback: boolean,
};
export type SuggestedProcessData = {
name: string,
command: string[],
};
export type TeamWelcomeData = {
teamName: string,
line: string,
canCreateProject: boolean,
projectName: string | null,
projectHref: string | null,
};
}
namespace Promotions {
export type PinnedImageData = {
deployment: string,
commitSha: string,
gitRef: string | null,
};
export type PromoteChangesData = {
from: string,
to: string,
items: App.Data.Promotions.PromoteItemInput[],
images: string[],
deploy: boolean,
};
export type PromoteItemInput = {
path: string,
value: string | null,
copyValue: boolean,
};
export type PromotionComparisonData = {
from: App.Data.Promotions.PromotionEnvironmentData,
to: App.Data.Promotions.PromotionEnvironmentData,
environments: App.Data.Promotions.PromotionEnvironmentData[],
baseDescription: string,
hasBase: boolean,
items: App.Data.Promotions.PromotionItem[],
services: App.Data.Promotions.PromotionServiceData[],
images: App.Data.Promotions.PromotionImageData[],
offered: number,
secretsMustDiffer: boolean,
canPromote: boolean,
targetHasStagedChanges: boolean,
rolledBack: string[],
};
export type PromotionEntry = {
type: App.Enums.PromotionEntryType,
fingerprint: string,
label: string,
promotion: App.Enums.PromotionClass,
effect: App.Enums.ChangeEffect,
serviceId: string | null,
key: string | null,
display: string | null,
secret: boolean,
generated: boolean,
generator: string | null,
valueFingerprint: string | null,
holdsData: boolean,
dependsOn: string[],
};
export type PromotionEnvironmentCardData = {
id: string,
name: string,
kind: App.Enums.EnvironmentKind,
revision: number | null,
deployedAt: string | null,
services: number,
live: number,
};
export type PromotionEnvironmentData = {
id: string,
name: string,
kind: App.Enums.EnvironmentKind,
};
export type PromotionImageData = {
serviceId: string,
name: string,
deploymentId: string,
commitSha: string | null,
sameInputs: boolean,
differences: string[],
commitMessage: string | null,
targetCommitSha: string | null,
targetCommitMessage: string | null,
compareUrl: string | null,
};
export type PromotionItem = {
path: string,
type: App.Enums.PromotionEntryType,
kind: App.Enums.ChangeKind,
promotion: App.Enums.PromotionClass,
effect: App.Enums.ChangeEffect,
label: string,
serviceId: string | null,
key: string | null,
before: string | null,
after: string | null,
base: string | null,
conflict: boolean,
selectable: boolean,
selected: boolean,
secret: boolean,
needsValue: boolean,
acceptsValue: boolean,
canCopyValue: boolean,
copyBlockedReason: string | null,
warning: string | null,
note: string | null,
dependsOn: string[],
};
export type PromotionServiceData = {
id: string,
name: string,
slug: string,
kind: App.Enums.ServiceKind,
};
export type PromotionSnapshot = {
entries: Record<string, App.Data.Promotions.PromotionEntry>,
};
}
namespace Protocol {
namespace V1 {
export type AccessResult = {
endReason: App.Enums.RemoteAccess.RemoteAccessEndReason,
connections: number,
authFailures: number,
bytesIn: number,
bytesOut: number,
startedAt?: string,
events?: {
at: string,
type: string,
remote?: string,
method?: string,
channel?: string,
count?: number,
}[],
failure: App.Enums.Sessions.StartFailure | null,
};
export type AccessStatus = {
port: number,
activeConnections: number,
hostKey?: {
type: string,
sha256: string,
publicKey: string,
} | null,
certificate?: {
sha256: string,
pem: string,
} | null,
database?: string,
connectionLimit?: number,
privateAddresses?: string[],
behindNat?: boolean,
lastActivityAt?: string,
events?: {
at: string,
type: string,
remote?: string,
method?: string,
channel?: string,
count?: number,
}[],
dropped?: number,
owner?: {
uid: number,
gid: number,
} | null,
};
export type AmbassadorSpec = {
network: string,
alias: string,
port: number,
upstreams: string[],
};
export type AppliedPreset = {
name: string,
version: number,
decisions: App.Data.Protocol.V1.PresetDecision[],
scope: string | null,
};
export type AssetOutput = {
root: string,
path: string,
version: string | null,
headers: Record<string, string> | null,
};
export type BackupResult = {
snapshotId: string,
sizeBytes: number,
durationMs: number,
addedBytes?: number,
liveBytes?: number | null,
fileDetails?: App.Data.Protocol.V1.FileDetails | null,
};
export type BackupSnapshotsResult = {
snapshots: App.Data.Protocol.V1.SnapshotInfo[],
truncated?: boolean,
};
export type BroadcastAuth = {
auth: string,
};
export type BroadcastAuthRequest = {
apiVersion: string,
kind: string,
socketId: string,
channel: string,
};
export type BucketMirrorSpec = {
id: string,
workload: string,
target: string,
targetServer: string,
interval: string,
reclaim: boolean,
approvedDeletes: number | null,
};
export type BucketMirrorStatus = {
id: string,
state: App.Enums.Buckets.BucketMirrorState,
lastPassAt: string | null,
lastSyncedAt: string | null,
objects: number,
bytes: number,
objectsBehind: number,
bytesBehind: number,
pendingDeletes: number,
guard: boolean,
reclaimedAt: string | null,
reclaimed: number,
error: string | null,
errorSince: string | null,
};
export type BuildResult = {
image: string,
durationMs: number,
summary: App.Data.Protocol.V1.BuildSummary | null,
secretsHash: string | null,
attestations: string[] | null,
};
export type BuildSummary = {
builder: App.Enums.Builds.ChosenBuilder,
builderReason: App.Enums.Builds.BuilderReason,
dockerfilePath: string | null,
railpackVersion: string | null,
provider: string | null,
framework: string | null,
packageManager: string | null,
packages: App.Data.Protocol.V1.ResolvedPackage[] | null,
installCommand: string | null,
buildCommand: string | null,
startCommand: string | null,
port: number | null,
presets: App.Data.Protocol.V1.AppliedPreset[] | null,
runtimeEnv: Record<string, string> | null,
processes: App.Data.Protocol.V1.ProcessSuggestion[] | null,
releaseCommand: string[] | null,
healthPath: string | null,
generatedSecrets: App.Data.Protocol.V1.GeneratedSecret[] | null,
buildEnv: string[] | null,
envReferences: string[] | null,
warnings: App.Data.Protocol.V1.BuildWarning[] | null,
plan: Record<string, any> | null,
phpExtensions: App.Data.Protocol.V1.PhpExtension[] | null,
next: App.Data.Protocol.V1.NextBuildInfo | null,
envAliases: App.Data.Protocol.V1.EnvAlias[] | null,
requiredSecrets: App.Data.Protocol.V1.RequiredSecret[] | null,
volumeSuggestions: App.Data.Protocol.V1.VolumeSuggestion[] | null,
workspace: App.Data.Protocol.V1.WorkspaceInfo | null,
phpDependencyExtensions: App.Data.Protocol.V1.PhpDependencyExtension[] | null,
image: App.Data.Protocol.V1.ImageFacts | null,
commands: App.Data.Protocol.V1.CommandSuggestion[] | null,
schedulers: App.Data.Protocol.V1.SchedulerFact[] | null,
envDefaults: string[] | null,
rootCandidates: string[] | null,
securityPatches: App.Data.Protocol.V1.SecurityPatchResult[] | null,
static: App.Data.Protocol.V1.StaticOutput | null,
staticKept: App.Enums.Builds.StaticKept | null,
assets: App.Data.Protocol.V1.AssetOutput | null,
};
export type BuildWarning = {
code: string,
message: string,
};
export type CertStorageStatus = {
state: string,
mirrored: number,
message?: string,
};
export type CertificateStatus = {
host: string,
state: App.Enums.CertStatus,
wildcard?: boolean,
issuer?: string,
notBefore?: string | null,
notAfter?: string | null,
lastError?: string,
lastErrorAt?: string | null,
failureKind?: App.Enums.CertFailureKind | null,
retryAfter?: string | null,
};
export type CleanupResult = {
at: string,
trigger: string,
removedImages: number,
removedContainers: number,
reclaimedMb: number,
error?: string,
};
export type ClientCertificate = {
serverId: string,
certificate: string,
caCertificates: string[],
notBefore: string,
notAfter: string,
renewAfter: string,
};
export type CommandSuggestion = {
name: string,
label: string,
description: string,
args: string[],
danger: boolean,
};
export type ContainerInspectionResult = {
workload: string,
containerId: string,
imageId: string,
imageMatches: boolean,
startedAt: string,
restartCount: number,
user: string | null,
workingDir: string | null,
changesTotal: number,
changes: {
path: string,
kind: string,
type?: string,
size?: number,
executable?: boolean,
modifiedAt?: string,
flags?: string[],
}[],
collapsed: {
prefix: string,
count: number,
}[],
changesTruncated: boolean,
processesTotal: number,
processes: {
pid: number,
ppid: number,
user: string,
command: string,
flags?: string[],
}[],
processesTruncated: boolean,
inspectedAt: string,
parentsUnknown: boolean,
};
export type CopyProgress = {
doneBytes: number,
totalBytes: number,
};
export type CronRequestOutcome = {
durationMs: number,
status?: number,
body?: string,
error?: string,
};
export type CronRequestResult = {
startedAt: string,
durationMs: number,
status?: number,
body?: string,
error?: string,
timedOut?: boolean,
};
export type CronRequestSpec = {
id: string,
service: string,
environment: string,
deployment: string,
target: string,
method: string,
path: string,
schedule: {
cron: string,
timeZone: string,
timeoutSeconds?: number,
},
host: string | null,
sealedHeaders: string | null,
headersFingerprint: string | null,
};
export type DaemonConfig = {
nudge: App.Data.Protocol.V1.NudgeConfig | null,
};
export type DataExportResult = {
format: string,
sizeBytes: number,
chunks: number,
sha256: string,
durationMs: number,
compressed?: boolean,
fileDetails?: App.Data.Protocol.V1.FileDetails | null,
files?: number,
contentBytes?: number,
};
export type DataImportResult = {
mode: unknown,
empty: boolean,
durationMs: number,
tables?: number,
keys?: number,
sourceKeys?: number,
files?: number,
sizeBytes?: number,
serverVersion?: string,
rootOwner?: {
uid: number,
gid: number,
} | null,
format?: string,
compressed?: boolean,
sourceVersion?: string,
readBytes?: number,
sourceBytes?: number,
warnings?: string[],
rows?: number,
jobs?: number,
databases?: number,
verified?: boolean,
fileDetails?: App.Data.Protocol.V1.FileDetails | null,
chunks?: number,
sha256?: string,
contentBytes?: number,
};
export type DbMaintenanceResult = {
action: App.Enums.Databases.MaintenanceAction,
measuredAt: string,
serverVersion: number,
databaseBytes: number,
tables: App.Data.Protocol.V1.DbTableStat[],
tableCount: number,
durationMs: number,
freeBytes: number | null,
diskBytes: number | null,
beforeBytes: number | null,
afterBytes: number | null,
refusal: App.Enums.Databases.MaintenanceRefusal | null,
neededBytes: number | null,
};
export type DbPasswordResult = {
otherValid: boolean,
refusal: App.Enums.Databases.PasswordRefusal | null,
};
export type DbTableStat = {
schema: string,
name: string,
totalBytes: number,
indexBytes: number,
liveRows: number,
deadRows: number,
fullNeedsBytes: number,
reclaimableBytes: number | null,
vacuumedAt: string | null,
};
export type EnrollRequest = {
apiVersion: string,
kind: string,
token: string,
signingKey: string,
sealingKey: string,
daemonVersion: string,
protocolVersions: string[],
host: App.Data.Protocol.V1.HostFacts,
};
export type EnrollResponse = {
serverId: string,
status: unknown,
controlPlaneKeys: Record<string, string>,
registry: App.Data.Protocol.V1.RegistryInfo,
pollIntervals: App.Data.Protocol.V1.PollIntervals,
nudge: App.Data.Protocol.V1.NudgeConfig | null,
};
export type EnvAlias = {
name: string,
from: App.Enums.EnvAliasSource,
};
export type EventTakeover = {
volume: string,
by: string,
epoch: number,
way: App.Enums.Storage.TakeoverWay,
};
export type FileDetails = {
files: number,
skipped?: number,
missing?: App.Enums.Backups.FileDetailsMissing,
};
export type FoundStorage = {
kind: App.Enums.Storage.StorageKind,
sizeBytes: number,
sharing: App.Enums.Storage.StorageSharing,
name: string | null,
device: string | null,
model: string | null,
serial: string | null,
label: string | null,
freeMb: number | null,
uuid: string | null,
filesystem: string | null,
mountPoint: string | null,
source: string | null,
marker: App.Data.Protocol.V1.StorageMarker | null,
temporary: boolean | null,
blocked: App.Enums.Storage.StorageBlock | null,
};
export type GeneratedSecret = {
name: string,
length: number,
encoding: string,
scope: string | null,
shared: string | null,
};
export type HardwareFacts = {
cpuModel?: string,
cpuVendor?: string,
dmi?: Record<string, any> | null,
deviceTreeModel?: string,
virtualization?: App.Enums.Servers.Virtualization,
osName?: string,
kernel?: string,
timezone?: string,
battery?: boolean,
hostModel?: string,
};
export type HealthSpec = {
type: string,
startPeriod: string,
interval: string,
timeout: string,
failureThreshold: number,
path: string | null,
expectStatus: string | null,
host: string | null,
restartAfter: string | null,
port: number | null,
};
export type HibernationGroupSpec = {
key: string,
environment: string,
members: {
service: string,
stage: number,
}[],
idleMinutes: number,
wakeScreen: boolean,
};
export type HostFacts = {
hostname: string,
os: string,
arch: string,
cpus: number,
memoryMb?: number,
hardware?: App.Data.Protocol.V1.HardwareFacts | null,
};
export type HostInspectionResult = {
docker: App.Data.Protocol.V1.HostInspection.HostDocker,
containers: App.Data.Protocol.V1.HostInspection.ForeignContainer[],
volumes: App.Data.Protocol.V1.HostInspection.ForeignVolume[],
networks: App.Data.Protocol.V1.HostInspection.ForeignNetwork[],
sealed: string,
inspectedAt: string,
truncated: boolean,
};
export type HostStatus = {
cpus: number,
memoryMb: number,
diskTotalMb: number,
diskFreeMb: number,
daemonVersion: string,
dockerVersion?: string,
health?: Record<string, any> | null,
mesh?: Record<string, any> | null,
hardware?: App.Data.Protocol.V1.HardwareFacts | null,
links?: Record<string, any>[] | null,
features?: string[] | null,
controlPlane?: Record<string, any> | null,
runtime?: Record<string, any> | null,
publicAddresses?: Record<string, any> | null,
registry?: Record<string, any> | null,
docker?: Record<string, any> | null,
reconcile?: Record<string, any> | null,
daemon?: Record<string, any> | null,
lastRefusal?: Record<string, any> | null,
};
export type ImageFacts = {
user: string | null,
exposedPorts: number[] | null,
};
export type IngressSpec = {
storage: {
address: string,
keyPrefix: string,
sealed: string,
fingerprint: string,
} | null,
dns: {
provider: string,
domains: string[],
sealed: string,
fingerprint: string,
} | null,
trace: {
sealed: string,
fingerprint: string,
} | null,
botCheck: {
sealed: string,
fingerprint: string,
} | null,
};
export type IngressStandbyStatus = {
httpPort: number,
httpsPort: number,
ports: App.Data.Protocol.V1.PublicPortStatus[],
};
export type IngressStatus = {
state: string,
routes: number,
appliedAt?: string | null,
message?: string,
certificates?: App.Data.Protocol.V1.CertificateStatus[] | null,
storage?: App.Data.Protocol.V1.CertStorageStatus | null,
waf?: App.Data.Protocol.V1.WafStatus | null,
reason?: App.Enums.IngressFailureReason | null,
port?: number,
process?: string,
output?: App.Data.Protocol.V1.LogLine[] | null,
mode?: string,
standby?: App.Data.Protocol.V1.IngressStandbyStatus | null,
};
export type InspectedFile = {
path: string,
content: string,
truncated: boolean,
};
export type InventoryComponent = {
ecosystem: string,
name: string,
version: string,
purl: string | null,
kind: string,
scope: string,
presence: string,
direct: boolean,
};
export type InventoryResult = {
image: string,
platform: string,
generator: string,
distro: {
id: string,
versionId?: string,
} | null,
sourceAnalyzed: boolean,
lockfiles: {
path: string,
kind: string,
packages: number,
}[],
components: App.Data.Protocol.V1.InventoryComponent[],
dropped: number,
truncated: boolean,
notes: string[],
durationMs: number,
};
export type LeaseRequest = {
apiVersion: string,
kind: string,
max: number,
types: string[],
};
export type LogBatch = {
apiVersion: string,
kind: string,
chunks: App.Data.Protocol.V1.LogChunk[],
};
export type LogChunk = {
source: App.Data.Protocol.V1.LogSource,
seq: number,
lines: App.Data.Protocol.V1.LogLine[],
};
export type LogLine = {
time: string,
stream: string,
text: string,
step?: string,
};
export type LogSource = {
kind: App.Enums.LogSourceKind,
id: string,
};
export type MaintenanceResult = {
durationMs: number,
removedSnapshots?: number,
};
export type MeshAllowRule = {
port: number,
from: string[],
};
export type NetworkSpec = {
id: string,
name: string,
subnet: string,
};
export type NextBuildInfo = {
adapterVersion: string,
nextVersion: string,
middleware: boolean,
imageOptimization: boolean,
sharp: boolean,
cacheHandler: boolean,
routes: App.Data.Protocol.V1.NextRouteCounts,
deploymentId: string | null,
serverEntry: string | null,
middlewareRuntime: string | null,
isrRoutes: string[] | null,
cacheHandlerSource: string | null,
};
export type NextRouteCounts = {
appPages: number,
appRoutes: number,
pages: number,
pagesApi: number,
staticFiles: number,
prerendered: number,
isr: number,
edge: number,
};
export type NodeState = {
serverId: string,
version: number,
issuedAt: string,
system: App.Data.Protocol.V1.SystemSpec,
networks: App.Data.Protocol.V1.NetworkSpec[],
volumes: App.Data.Protocol.V1.VolumeSpec[],
workloads: App.Data.Protocol.V1.WorkloadSpec[],
ambassadors: App.Data.Protocol.V1.AmbassadorSpec[],
routes: App.Data.Protocol.V1.RouteSpec[],
meshAllow: App.Data.Protocol.V1.MeshAllowRule[],
deleteVolumes: App.Data.Protocol.V1.VolumeDeletion[],
ingress: App.Data.Protocol.V1.IngressSpec | null,
hibernation: App.Data.Protocol.V1.HibernationGroupSpec[],
cronRequests: App.Data.Protocol.V1.CronRequestSpec[],
staticSites: App.Data.Protocol.V1.StaticSiteSpec[],
bucketMirrors: App.Data.Protocol.V1.BucketMirrorSpec[],
storages: App.Data.Protocol.V1.StorageSpec[],
goneServers: string[],
takenOver: App.Data.Protocol.V1.VolumeTakenOver[],
};
export type NudgeConfig = {
key: string,
url: string | null,
};
export type ObjectCopyResult = {
mode: unknown,
durationMs: number,
objects?: number,
bytes?: number,
largest?: number,
overLimit?: boolean,
sampleKeys?: string[] | null,
present?: number,
copied?: number,
copiedBytes?: number,
failed?: number,
failures?: {
key: string,
reason: string,
}[] | null,
columns?: {
table: string,
column: string,
prefix: number,
rows: number,
capped?: boolean,
}[] | null,
columnsScanned?: number,
columnsSkipped?: number,
};
export type PhpDependencyExtension = {
name: string,
for: string,
};
export type PhpExtension = {
name: string,
for: string,
};
export type PlanResult = {
durationMs: number,
summary: App.Data.Protocol.V1.BuildSummary,
};
export type PollIntervals = {
state: string,
tasks: string,
};
export type PresetDecision = {
id: string,
title: string,
detail: string | null,
};
export type ProbeOutcome = {
listening: boolean,
afterMs: number,
exited: boolean,
httpStatus?: number,
listeningPorts?: number[],
};
export type ProbeStatus = {
state: App.Enums.ProbeState,
consecutiveFailures: number,
lastError?: string,
lastCheckedAt?: string | null,
attempts?: number,
body?: string,
hint?: App.Enums.ProbeHint | null,
};
export type ProcessSuggestion = {
name: string,
args: string[],
stopTimeout: string | null,
};
export type PublicPortStatus = {
port: number,
free: boolean,
process?: string,
};
export type PullProgress = {
stage: string,
downloadedBytes: number,
totalBytes: number,
updatedAt?: string | null,
};
export type RegistryInfo = {
address: string,
forwardTo: string | null,
};
export type RepoInspection = {
tree: string[] | null,
treeTruncated: boolean,
files: App.Data.Protocol.V1.InspectedFile[] | null,
};
export type Report = {
apiVersion: string,
kind: string,
serverId: string,
observedAt: string,
seq: number,
full: boolean,
appliedVersion: number,
workloads: App.Data.Protocol.V1.WorkloadStatus[],
host?: App.Data.Protocol.V1.HostStatus | null,
stateRejected?: App.Data.Protocol.V1.StateRejection | null,
volumeDeletions?: App.Data.Protocol.V1.VolumeDeletionResult[] | null,
ingress?: App.Data.Protocol.V1.IngressStatus | null,
metrics?: Record<string, any> | null,
walArchives?: Record<string, any>[] | null,
events?: App.Data.Protocol.V1.WorkloadEvent[] | null,
controlPlane?: Record<string, any> | null,
hibernation?: Record<string, any>[] | null,
hibernationEvents?: Record<string, any>[] | null,
staticSites?: App.Data.Protocol.V1.StaticSiteStatus[] | null,
bucketMirrors?: App.Data.Protocol.V1.BucketMirrorStatus[] | null,
storage?: App.Data.Protocol.V1.StorageReport | null,
};
export type RequiredSecret = {
name: string,
reason: string | null,
};
export type ResolvedPackage = {
name: string,
version: string,
source: string | null,
};
export type Resources = {
cpus: number,
memoryMb: number,
pids: number,
};
export type RestoreResult = {
sizeBytes: number,
durationMs: number,
restoredTo?: string | null,
fileDetails?: App.Data.Protocol.V1.FileDetails | null,
};
export type RouteAssets = {
path: string,
versions: {
site: string,
version?: string,
}[],
headers: Record<string, string>,
};
export type RouteSpec = {
id: string,
hosts: string[],
tls: string,
upstreams: ({
workload: string,
port: number,
}| {
address: string,
server?: string,
})[],
redirectWwwTo: string | null,
headers: Record<string, string> | null,
protection: {
forwardAuth: {
url: string,
stripHeaders?: string[],
},
except?: string[],
} | null,
loadBalancing: string | null,
clientAuth: {
mode: string,
caCertificates: string[],
edgeSecret: {
sealed: string,
fingerprint: string,
},
} | null,
waf: {
mode: string,
paranoia?: number,
inspectBodyKiB?: number,
exclusions?: {
rule: number,
path?: string,
target?: string,
}[],
uninspectedBodies?: string[],
} | null,
stopped: boolean,
service: string | null,
redirect: {
url: string,
status: number,
keepPath?: boolean,
} | null,
paths: {
prefix: string,
upstreams: ({
workload: string,
port: number,
}| {
address: string,
server?: string,
})[],
strip?: boolean,
service?: string,
static?: {
site: string,
spa?: boolean,
base?: string,
fallback?: string[],
},
}[] | null,
allowFrom: string[] | null,
maintenance: boolean,
rateLimit: {
mode: string,
rules: {
prefix?: string,
requests: number,
windowSeconds: number,
}[],
except?: string[],
} | null,
static: App.Data.Protocol.V1.RouteStatic | null,
botCheck: {
mode: string,
except?: string[],
} | null,
assets: App.Data.Protocol.V1.RouteAssets | null,
};
export type RouteStatic = {
site: string,
spa: boolean,
base: string | null,
fallback: string[],
};
export type RunOnceResult = {
exitCode: number,
durationMs: number,
probe?: App.Data.Protocol.V1.ProbeOutcome | null,
outputTruncated?: boolean,
};
export type SchedulerFact = {
library: string,
source: string | null,
};
export type ScreenshotResult = {
outcome: string,
capturedAt: string,
durationMs: number,
reason: string | null,
status: number | null,
image: string | null,
width: number | null,
height: number | null,
finalUrl: string | null,
title: string | null,
};
export type Sealed = {
sealed: string,
};
export type SecurityPatch = {
ecosystem: string,
name: string,
version: string,
fixed: string,
};
export type SecurityPatchResult = {
ecosystem: string,
name: string,
version: string,
fixed: string,
status: App.Enums.Security.PatchOutcome,
to: string | null,
reason: App.Enums.Security.PatchSkipReason | null,
source: string | null,
};
export type SelfUpdateResult = {
scope: App.Enums.Updates.UpdateScope,
fromVersion: string,
toVersion: string,
rolledBack: boolean,
reason: string | null,
};
export type ServerTestCpu = {
cores: number,
singleMbps: number,
allMbps: number,
singleSpreadPct: number,
stealPct: number | null,
};
export type ServerTestDisk = {
writeMbps: number | null,
readMbps: number | null,
randomReadIops: number | null,
fsyncP50Ms: number | null,
fsyncP99Ms: number | null,
};
export type ServerTestResult = {
startedAt: string,
durationMs: number,
arch: string,
cpu: App.Data.Protocol.V1.ServerTestCpu | null,
disk: App.Data.Protocol.V1.ServerTestDisk | null,
diskSkipped: string | null,
};
export type SessionCommandResult = {
op: string,
status: unknown,
rows: number,
durationMs: number,
truncated?: boolean,
};
export type SessionResult = {
endReason: App.Enums.Sessions.SessionEndReason,
bytesIn: number,
bytesOut: number,
startedAt?: string,
exitCode?: number | null,
commands?: App.Data.Protocol.V1.SessionCommandResult[],
failure: App.Enums.Sessions.StartFailure | null,
};
export type SnapshotInfo = {
id: string,
time: string,
tags: string[],
sizeBytes?: number,
};
export type StateRejection = {
version: number,
error: string,
rejectedAt: string,
};
export type StaticOutput = {
root: string,
spa: boolean,
base: string | null,
};
export type StaticSiteSpec = {
id: string,
image: string,
root: string,
service: string,
};
export type StaticSiteStatus = {
id: string,
state: App.Enums.StaticSites.StaticSiteState,
files: number | null,
bytes: number | null,
failure: App.Enums.StaticSites.StaticSiteFailure | null,
message: string | null,
};
export type StorageAddressMove = {
from: string,
to: string,
};
export type StorageChecks = {
xattr: boolean,
lock: boolean,
warnings: App.Enums.Storage.StorageSetupRefusal[] | null,
};
export type StorageClaim = {
name: string,
server: string,
mode: App.Enums.Storage.ClaimMode,
epoch: number,
};
export type StorageFolder = {
name: string,
volume: string | null,
sizeMb: number | null,
lastChangedAt: string | null,
};
export type StorageMarker = {
version: number,
storage: string,
installation: string,
volumes: App.Data.Protocol.V1.StorageMarkerVolume[] | null,
server: string | null,
};
export type StorageMarkerVolume = {
volume: string,
name: string,
};
export type StorageReport = {
measuredAt: string,
unavailable: App.Enums.Storage.StorageUnavailable | null,
storages: App.Data.Protocol.V1.StorageStatus[] | null,
found: App.Data.Protocol.V1.FoundStorage[] | null,
};
export type StorageSetupResult = {
action: App.Enums.Storage.StorageSetupAction,
durationMs: number,
totalMb: number | null,
freeMb: number | null,
marker: App.Data.Protocol.V1.StorageMarker | null,
refusal: App.Enums.Storage.StorageSetupRefusal | null,
address: string | null,
checks: App.Data.Protocol.V1.StorageChecks | null,
};
export type StorageSpec = {
id: string,
installation: string,
kind: App.Enums.Storage.StorageKind,
filesystem: string,
uuid: string | null,
mountPoint: string | null,
host: string | null,
port: number | null,
exportPath: string | null,
nfsVersion: App.Enums.Storage.NfsVersion | null,
allowPublic: boolean | null,
};
export type StorageStatus = {
id: string,
state: App.Enums.Storage.StorageState,
since: string,
inUse: boolean,
message: string | null,
totalMb: number | null,
freeMb: number | null,
device: string | null,
marker: App.Data.Protocol.V1.StorageMarker | null,
folders: App.Data.Protocol.V1.StorageFolder[] | null,
foldersMeasuredAt: string | null,
claims: App.Data.Protocol.V1.StorageClaim[] | null,
address: string | null,
addressSince: string | null,
problem: App.Enums.Storage.StorageProblem | null,
moved: App.Data.Protocol.V1.StorageAddressMove | null,
};
export type SystemContainer = {
enabled: boolean,
image: string | null,
ingress: string | null,
};
export type SystemSpec = {
caddy: App.Data.Protocol.V1.SystemContainer,
buildkit: App.Data.Protocol.V1.SystemContainer,
tailscale: App.Data.Protocol.V1.TailscaleSpec,
registryForwardTo: string | null,
registryServeOnMesh: boolean,
certStorageServeOnMesh: boolean,
certStorageAllowFrom: string[],
linkProbePeers: {
serverId: string,
ipv4: string,
signingKey: string,
}[] | null,
controlPlaneUrl: string | null,
watchdog: App.Data.Protocol.V1.WatchdogSpec | null,
};
export type TailscaleSpec = {
enabled: boolean,
image: string | null,
loginServer: string | null,
tags: string[],
authKeySealed: string | null,
authKeyFingerprint: string | null,
};
export type Task = {
id: string,
type: App.Enums.DaemonTaskType,
leaseExpiresAt: string,
attempt: number,
deadline: string,
spec: App.Data.Protocol.V1.Tasks.TaskSpec,
};
export type TaskCompletion = {
apiVersion: string,
kind: string,
attempt: number,
outcome: unknown,
error?: string,
results: App.Data.Protocol.V1.TaskResult,
inventory?: Record<string, any> | null,
containerInspection?: Record<string, any> | null,
};
export type TaskFailure = {
class: string,
retryable: boolean,
step: string | null,
hints: App.Data.Protocol.V1.BuildWarning[] | null,
summary: App.Data.Protocol.V1.BuildSummary | null,
};
export type TaskHeartbeat = {
apiVersion: string,
kind: string,
attempt: number,
progress?: string,
access?: App.Data.Protocol.V1.AccessStatus | null,
copy?: App.Data.Protocol.V1.CopyProgress | null,
};
export type TaskHeartbeatResult = {
leaseExpiresAt: string,
cancel: boolean,
serverId: string | null,
};
export type TaskLease = {
tasks: App.Data.Protocol.V1.Task[],
serverId: string | null,
};
export type TaskResult = {
build: App.Data.Protocol.V1.BuildResult | null,
runOnce: App.Data.Protocol.V1.RunOnceResult | null,
plan: App.Data.Protocol.V1.PlanResult | null,
failure: App.Data.Protocol.V1.TaskFailure | null,
backup: App.Data.Protocol.V1.BackupResult | null,
restore: App.Data.Protocol.V1.RestoreResult | null,
snapshots: App.Data.Protocol.V1.BackupSnapshotsResult | null,
maintenance: App.Data.Protocol.V1.MaintenanceResult | null,
selfUpdate: App.Data.Protocol.V1.SelfUpdateResult | null,
verify: App.Data.Protocol.V1.VerifyResult | null,
session: App.Data.Protocol.V1.SessionResult | null,
inspection: App.Data.Protocol.V1.RepoInspection | null,
dataImport: App.Data.Protocol.V1.DataImportResult | null,
dataExport: App.Data.Protocol.V1.DataExportResult | null,
access: App.Data.Protocol.V1.AccessResult | null,
cleanup: App.Data.Protocol.V1.CleanupResult | null,
cronRequest: App.Data.Protocol.V1.CronRequestResult | null,
objectCopy: App.Data.Protocol.V1.ObjectCopyResult | null,
hostInspection: App.Data.Protocol.V1.HostInspectionResult | null,
serverTest: App.Data.Protocol.V1.ServerTestResult | null,
screenshot: App.Data.Protocol.V1.ScreenshotResult | null,
dbMaintenance: App.Data.Protocol.V1.DbMaintenanceResult | null,
dbPassword: App.Data.Protocol.V1.DbPasswordResult | null,
storageSetup: App.Data.Protocol.V1.StorageSetupResult | null,
volumeCopy: App.Data.Protocol.V1.VolumeCopyResult | null,
streamRefusal: App.Enums.Transfers.StreamRefusal | null,
};
export type TransferAck = {
apiVersion: string,
kind: string,
next: number,
attempt: number,
};
export type TransferStream = {
state: App.Enums.Transfers.TransferStreamState,
next: number,
acked: number,
chunks: number | null,
sizeBytes: number | null,
sha256: string | null,
};
export type VerifyResult = {
passed: boolean,
checks: {
name: string,
passed: boolean,
detail?: string,
}[],
durationMs: number,
tables?: number,
rows?: number,
files?: number,
bytes?: number,
restoredTo?: string | null,
fileDetails?: App.Data.Protocol.V1.FileDetails | null,
};
export type VolumeClaim = {
mode: App.Enums.Storage.ClaimMode,
epoch: number,
takeoverFrom: string | null,
database: boolean,
};
export type VolumeCopyResult = {
pass: App.Enums.Storage.VolumeCopyPass,
sourceBytes: number,
files: number,
copiedBytes: number,
verified: boolean,
durationMs: number,
refusal: App.Enums.Storage.VolumeCopyRefusal | null,
neededBytes: number | null,
freeBytes: number | null,
};
export type VolumeDeletion = {
id: string,
name: string,
service: string,
environment: string,
requestedAt: string,
storage: string | null,
copy: boolean,
};
export type VolumeDeletionResult = {
id: string,
name: string,
outcome: string,
at: string,
message?: string,
};
export type VolumeSpec = {
id: string,
name: string,
service: string | null,
storage: string | null,
claim: App.Data.Protocol.V1.VolumeClaim | null,
};
export type VolumeSuggestion = {
path: string,
reason: string,
};
export type VolumeTakenOver = {
volume: string,
name: string,
storage: string,
epoch: number,
by: string,
};
export type WafStatus = {
state: string,
routes: number,
engine?: string,
ruleSet?: string,
droppedRecords?: number,
message?: string,
};
export type WatchdogSpec = {
role: unknown,
fallbackKind: unknown | null,
fallbackSecretSealed: string | null,
fallbackSecretFingerprint: string | null,
smtp: {
host: string,
port: number,
from: string,
to: string[],
} | null,
allowPrivateHosts: boolean,
serverLabel: string | null,
};
export type WorkloadEvent = {
seq: number,
workload: string,
at: string,
kind: App.Enums.WorkloadEventKind,
deployment?: string,
reason?: App.Enums.WorkloadEventReason | null,
exitCode?: number | null,
oomKilled?: boolean,
restarts?: number,
failures?: number,
message?: string,
output?: App.Data.Protocol.V1.LogLine[] | null,
signal?: number,
byLaunchroom?: boolean,
code?: App.Enums.WorkloadFailureCode | null,
request?: App.Data.Protocol.V1.CronRequestOutcome | null,
takeover?: App.Data.Protocol.V1.EventTakeover | null,
};
export type WorkloadFailure = {
code: App.Enums.WorkloadFailureCode | null,
at: string,
message?: string,
claimedBy: string | null,
};
export type WorkloadIssue = {
kind: App.Enums.WorkloadIssueKind,
since: string,
port?: number | null,
listening?: number[] | null,
exitCode?: number | null,
oomKilled?: boolean,
restarts?: number,
};
export type WorkloadSpec = {
id: string,
service: string,
environment: string,
deployment: string,
image: string,
sealedEnv: string,
envFingerprint: string,
cpus: number,
memoryMb: number,
pids: number,
networks: {
network: string,
aliases: string[],
}[],
role: string,
command: string[] | null,
args: string[] | null,
port: number | null,
health: App.Data.Protocol.V1.HealthSpec | null,
capabilities: string[] | null,
mounts: {
volume: string,
target: string,
readOnly?: boolean,
initOwner?: {
uid: number,
gid: number,
},
}[] | null,
restart: string,
drainUntil: string | null,
publishOnMesh: number | null,
shipLogs: boolean,
walArchive: Record<string, any> | null,
walArchiveFingerprint: string | null,
stop: {
signal: string,
timeout: string,
noInit?: boolean,
} | null,
schedule: {
cron: string,
timeZone: string,
timeoutSeconds?: number,
} | null,
files: {
path: string,
content: string,
}[] | null,
shmSizeMb: number | null,
tmpfs: {
target: string,
sizeMb: number,
}[] | null,
user: string | null,
publishOnMeshExtra: {
target: number,
port: number,
}[] | null,
buckets: {
port: number,
accessKeyEnv: string,
secretKeyEnv: string,
region: string,
buckets: {
name: string,
public?: boolean,
}[],
} | null,
meilisearch: {
port: number,
masterKeyEnv: string,
keys: {
uid: string,
access: string,
}[],
} | null,
};
export type WorkloadStatus = {
id: string,
phase: App.Enums.WorkloadPhase,
observedAt: string,
restartCount: number,
containerId?: string,
startedAt?: string | null,
exitCode?: number | null,
message?: string,
detectedPorts?: number[] | null,
health?: App.Data.Protocol.V1.ProbeStatus | null,
pull?: App.Data.Protocol.V1.PullProgress | null,
issue?: App.Data.Protocol.V1.WorkloadIssue | null,
portHint?: App.Enums.PortHint | null,
failure?: App.Data.Protocol.V1.WorkloadFailure | null,
image?: App.Data.Protocol.V1.ImageFacts | null,
};
export type WorkspaceInfo = {
packageName: string,
manager: string,
root: string | null,
tool: string | null,
dependsOn: string[] | null,
};
namespace HostInspection {
export type ForeignCompose = {
project: string,
service: string | null,
oneoff: boolean,
dependsOn: string[] | null,
stack: boolean,
};
export type ForeignContainer = {
id: string,
name: string,
state: string,
created: string,
image: string | null,
imageId: string | null,
imageDigests: string[] | null,
startedAt: string | null,
finishedAt: string | null,
exitCode: number,
compose: App.Data.Protocol.V1.HostInspection.ForeignCompose | null,
envKeys: string[] | null,
labels: Record<string, string> | null,
sealedLabels: string[] | null,
customCommand: boolean,
workingDir: string | null,
user: string | null,
exposedPorts: string[] | null,
ports: App.Data.Protocol.V1.HostInspection.ForeignPort[] | null,
mounts: App.Data.Protocol.V1.HostInspection.ForeignMount[] | null,
networks: App.Data.Protocol.V1.HostInspection.ForeignNetLink[] | null,
networkMode: string | null,
restartPolicy: string | null,
memoryBytes: number,
nanoCpus: number,
healthcheck: boolean,
flags: string[] | null,
};
export type ForeignMount = {
type: string,
destination: string,
volume: string | null,
source: string | null,
readOnly: boolean,
};
export type ForeignNetLink = {
network: string,
ipv4: string | null,
aliases: string[] | null,
};
export type ForeignNetwork = {
name: string,
driver: string,
scope: string | null,
subnets: string[] | null,
project: string | null,
};
export type ForeignPort = {
containerPort: number,
protocol: string,
hostIp: string | null,
hostPort: number,
};
export type ForeignVolume = {
name: string,
driver: string,
sizeBytes: number,
bindsHostPath: boolean,
project: string | null,
usedBy: string[] | null,
};
export type HostDocker = {
version: string,
swarm: string,
rootless: boolean,
};
}
namespace Tasks {
export type AccessSpec = {
access: string,
kind: string,
workload: string,
user: string,
allowFrom: string[],
idleTimeout: string,
engine: string | null,
authorizedKeys: string[] | null,
hosts: string[] | null,
allowWrites: boolean | null,
volume: string | null,
image: string | null,
password: App.Data.Protocol.V1.Sealed | null,
viaToken: boolean | null,
connectionsPerMinute: number | null,
};
export type BackupDestination = {
kind: string,
endpoint: string | null,
bucket: string | null,
region: string | null,
prefix: string | null,
credentials: App.Data.Protocol.V1.Sealed | null,
privateNetwork: boolean | null,
};
export type BackupMaintenanceSpec = {
operation: unknown,
destination: App.Data.Protocol.V1.Tasks.BackupDestination,
retention: App.Data.Protocol.V1.Tasks.Retention | null,
tags: string[] | null,
};
export type BackupSnapshotsSpec = {
destination: App.Data.Protocol.V1.Tasks.BackupDestination,
tags: string[],
};
export type BackupSpec = {
kind: unknown,
target: App.Data.Protocol.V1.Tasks.BackupTarget,
destination: App.Data.Protocol.V1.Tasks.BackupDestination,
tags: string[],
};
export type BackupTarget = {
engine: string | null,
workload: string | null,
volume: string | null,
consistency: string | null,
};
export type BuildInputs = {
service: string,
environment: string,
repo: App.Data.Protocol.V1.Tasks.RepoSpec,
builder: App.Data.Protocol.V1.Tasks.BuilderSpec,
platform: string,
cacheKey: string,
deployment: string | null,
rootDir: string | null,
buildArgs: string[] | null,
cloneToken: App.Data.Protocol.V1.Sealed | null,
sshKey: App.Data.Protocol.V1.Sealed | null,
env: App.Data.Protocol.V1.Sealed | null,
noCache: boolean | null,
securityPatches: App.Data.Protocol.V1.SecurityPatch[] | null,
cacheScope: string | null,
};
export type BuildSpec = {
inputs: App.Data.Protocol.V1.Tasks.BuildInputs,
image: string,
};
export type BuilderSpec = {
kind: unknown,
dockerfilePath: string | null,
dockerfile: string | null,
preset: string | null,
railpackVersion: string | null,
disabledDecisions: string[] | null,
installCommand: string | null,
buildCommand: string | null,
startCommand: string | null,
railpackEnv: Record<string, string> | null,
phpExtensions: App.Data.Protocol.V1.PhpExtension[] | null,
target: string | null,
};
export type CertRetrySpec = {
hosts: string[],
};
export type CleanupSpec = object;
export type CronRequestTaskSpec = {
workload: string,
};
export type DbExportSpec = {
engine: string,
transfer: App.Data.Protocol.V1.Tasks.TransferTarget,
workload: string | null,
snapshot: string | null,
destination: App.Data.Protocol.V1.Tasks.BackupDestination | null,
};
export type DbImportSource = {
kind: unknown,
file: App.Data.Protocol.V1.Tasks.TransferRef | null,
url: App.Data.Protocol.V1.Sealed | null,
maxBytes: number | null,
sameHost: App.Data.Protocol.V1.Tasks.SameHostSource | null,
workload: string | null,
};
export type DbImportSpec = {
mode: unknown,
engine: string,
workload: string,
resources: App.Data.Protocol.V1.Resources,
source: App.Data.Protocol.V1.Tasks.DbImportSource | null,
targetDatabase: string | null,
replace: boolean | null,
profile: string | null,
parallel: boolean | null,
};
export type DbMaintenanceSpec = {
workload: string,
engine: string,
action: App.Enums.Databases.MaintenanceAction,
table: App.Data.Protocol.V1.Tasks.TableRef | null,
};
export type DbPasswordSpec = {
workload: string,
engine: string,
keepOther: boolean | null,
password: App.Data.Protocol.V1.Sealed | null,
other: App.Data.Protocol.V1.Sealed | null,
};
export type FileOwner = {
uid: number,
gid: number,
};
export type HibernationTaskSpec = {
group: string,
action: App.Enums.Hibernation.HibernationAction,
force: boolean | null,
};
export type HostInspectionSpec = {
sealTo: string,
};
export type HostKey = {
type: string,
key: string,
};
export type InspectContainerSpec = {
workload: string,
maskEnv: string[] | null,
};
export type InventoryPatch = {
ecosystem: string,
name: string,
from: string,
to: string,
};
export type InventorySource = {
repo: App.Data.Protocol.V1.Tasks.RepoSpec,
rootDir: string | null,
cloneToken: App.Data.Protocol.V1.Sealed | null,
sshKey: App.Data.Protocol.V1.Sealed | null,
patches: App.Data.Protocol.V1.Tasks.InventoryPatch[] | null,
};
export type InventorySpec = {
image: string,
platform: string,
service: string | null,
source: App.Data.Protocol.V1.Tasks.InventorySource | null,
};
export type LogsSpec = {
workload: string,
tail: number,
follow: boolean,
since: string | null,
};
export type ObjectCopySpec = {
mode: unknown,
source: App.Data.Protocol.V1.Tasks.ObjectSource | null,
target: App.Data.Protocol.V1.Tasks.ObjectTarget | null,
scan: App.Data.Protocol.V1.Tasks.UrlScanSpec | null,
maxBytes: number | null,
maxObjects: number | null,
};
export type ObjectSource = {
kind: unknown,
endpoint: string | null,
path: string | null,
region: string | null,
bucket: string | null,
prefix: string | null,
pathStyle: boolean | null,
credentials: App.Data.Protocol.V1.Sealed | null,
database: App.Data.Protocol.V1.Tasks.UrlDatabase | null,
prefixes: string[] | null,
workload: string | null,
port: number | null,
accessKeyEnv: string | null,
secretKeyEnv: string | null,
};
export type ObjectTarget = {
workload: string | null,
port: number | null,
region: string,
accessKeyEnv: string | null,
secretKeyEnv: string | null,
bucket: string,
path: string | null,
prefix: string | null,
createBucket: boolean | null,
kind: unknown | null,
endpoint: string | null,
pathStyle: boolean | null,
credentials: App.Data.Protocol.V1.Sealed | null,
};
export type PlanSpec = {
inputs: App.Data.Protocol.V1.Tasks.BuildInputs,
inspect: boolean | null,
};
export type RepoSpec = {
provider: string,
cloneUrl: string,
sha: string,
ref: string | null,
knownHosts: App.Data.Protocol.V1.Tasks.HostKey[] | null,
privateNetwork: boolean | null,
};
export type RestoreRuntime = {
image: string,
mountPath: string,
dataDirectory: string,
resources: App.Data.Protocol.V1.Resources,
archiveDirectory: string | null,
env: App.Data.Protocol.V1.Sealed | null,
};
export type RestoreSpec = {
kind: unknown,
snapshot: string,
target: App.Data.Protocol.V1.Tasks.BackupTarget,
destination: App.Data.Protocol.V1.Tasks.BackupDestination,
mode: unknown,
pointInTime: string | null,
walTags: string[] | null,
runtime: App.Data.Protocol.V1.Tasks.RestoreRuntime | null,
};
export type Retention = {
keepLast: number | null,
keepHourly: number | null,
keepDaily: number | null,
keepWeekly: number | null,
keepMonthly: number | null,
keepWithinHours: number | null,
};
export type RunOnceMount = {
volume: string,
target: string,
readOnly: boolean | null,
};
export type RunOnceProbe = {
port: number,
within: string,
path: string | null,
};
export type RunOnceSpec = {
service: string,
environment: string,
deployment: string,
image: string,
network: App.Data.Protocol.V1.NetworkSpec,
timeout: string,
resources: App.Data.Protocol.V1.Resources,
command: string[] | null,
args: string[] | null,
maskEnv: string[] | null,
probe: App.Data.Protocol.V1.Tasks.RunOnceProbe | null,
env: App.Data.Protocol.V1.Sealed | null,
mounts: App.Data.Protocol.V1.Tasks.RunOnceMount[] | null,
outputLimit: number | null,
};
export type SameHostSource = {
name: string,
port: number,
};
export type ScreenshotSpec = {
url: string,
image: string,
viewport: App.Data.Protocol.V1.Tasks.ScreenshotViewport,
waitMs: number,
};
export type ScreenshotViewport = {
width: number,
height: number,
scale: number,
};
export type SelfUpdateSpec = {
version: string,
image: string,
scope: unknown | null,
};
export type ServerTestSpec = {
storage: string | null,
};
export type SessionSpec = {
session: string,
kind: unknown,
workload: string,
channel: string,
idleTimeout: string,
shell: string | null,
cols: number | null,
rows: number | null,
record: boolean | null,
engine: string | null,
key: App.Data.Protocol.V1.Sealed | null,
allowChanges: boolean | null,
};
export type StorageDevice = {
device: string,
sizeBytes: number,
serial: string | null,
};
export type StorageMarkerRef = {
storage: string,
installation: string,
server: string | null,
};
export type StorageSetupSpec = {
storage: App.Data.Protocol.V1.StorageSpec,
action: App.Enums.Storage.StorageSetupAction,
disk: App.Data.Protocol.V1.Tasks.StorageDevice | null,
expect: App.Data.Protocol.V1.Tasks.StorageMarkerRef | null,
};
export type TableRef = {
name: string,
schema: string | null,
};
export type TaskSpec = object;
export type TransferRef = {
id: string,
sizeBytes: number,
chunkBytes: number,
chunks: number,
sha256: string,
};
export type TransferStreamRef = {
id: string,
chunkBytes: number,
expectBytes: number,
};
export type TransferTarget = {
id: string,
chunkBytes: number,
stream: boolean | null,
};
export type UrlDatabase = {
engine: string,
workload: string,
database: string | null,
};
export type UrlScanSpec = {
database: App.Data.Protocol.V1.Tasks.UrlDatabase,
prefixes: string[],
};
export type VerifyRestoreSpec = {
kind: unknown,
snapshot: string,
destination: App.Data.Protocol.V1.Tasks.BackupDestination,
resources: App.Data.Protocol.V1.Resources,
engine: string | null,
image: string | null,
dataPath: string | null,
dataDirectory: string | null,
walTags: string[] | null,
databaseUser: string | null,
databaseName: string | null,
storage: string | null,
};
export type VolumeCopySpec = {
volume: string,
service: string,
environment: string,
source: App.Data.Protocol.V1.Tasks.VolumeLocation,
target: App.Data.Protocol.V1.Tasks.VolumeLocation,
pass: App.Enums.Storage.VolumeCopyPass,
};
export type VolumeExportSpec = {
transfer: App.Data.Protocol.V1.Tasks.TransferTarget,
volume: string | null,
consistency: unknown | null,
snapshot: string | null,
destination: App.Data.Protocol.V1.Tasks.BackupDestination | null,
};
export type VolumeImportSpec = {
mode: unknown,
volume: string,
file: App.Data.Protocol.V1.Tasks.TransferRef | null,
replace: boolean | null,
stripComponents: number | null,
owner: App.Data.Protocol.V1.Tasks.FileOwner | null,
foreignVolume: string | null,
stream: App.Data.Protocol.V1.Tasks.TransferStreamRef | null,
};
export type VolumeLocation = {
name: string,
storage: string | null,
};
}
}
}
namespace Registry {
export type RegistryCredentialData = {
id: string,
host: string,
username: string,
status: App.Enums.Registry.RegistryCredentialStatus,
lastCheckedAt: string | null,
lastError: string | null,
createdAt: string | null,
};
export type RegistryCredentialInput = {
host: string,
username: string,
password: string | null,
};
export type RegistryCredentialsPageData = {
credentials: App.Data.Registry.RegistryCredentialData[],
canManage: boolean,
mirrorPrefix: string,
};
export type RegistryScope = {
repository: string,
actions: string[],
};
export type RegistrySettingsData = {
storage: App.Data.Registry.RegistryStorageData | null,
applied: boolean | null,
writtenAt: string | null,
applyCommand: string,
};
export type RegistryStorageData = {
endpoint: string,
bucket: string,
region: string | null,
prefix: string,
forcePathStyle: boolean,
allowPrivateNetwork: boolean,
updatedAt: string | null,
};
export type RegistryStorageInput = {
endpoint: string,
bucket: string,
region: string | null,
prefix: string | null,
accessKeyId: string | null,
secretAccessKey: string | null,
forcePathStyle: boolean,
allowPrivateNetwork: boolean,
};
export type RegistryTokenRequest = {
apiVersion: string,
kind: string,
scopes: App.Data.Registry.RegistryScope[],
task?: string,
};
}
namespace RemoteAccess {
export type AccessCertificateData = {
sha256: string,
pem: string,
};
export type AccessHostKeyData = {
type: string,
sha256: string,
publicKey: string,
};
export type OpenRemoteAccessData = {
allowFrom: string[],
publicKeys: string[],
durationMinutes: number,
allowWrites: boolean,
workload: string | null,
volume: string | null,
};
export type RemoteAccessData = {
id: string,
kind: App.Enums.RemoteAccess.RemoteAccessKind,
status: App.Enums.TaskBackedAccessStatus,
isMine: boolean,
userName: string,
replicaLabel: string,
serverName: string | null,
engine: string | null,
engineLabel: string | null,
username: string,
password: string | null,
authMethod: string,
keyFingerprints: string[],
allowFrom: string[],
allowWrites: boolean,
host: string | null,
port: number | null,
database: string | null,
hostKeyFingerprint: string | null,
knownHostsLine: string | null,
certificateSha256: string | null,
certificatePem: string | null,
behindNat: boolean,
privateAddresses: string[],
activeConnections: number,
connections: number,
idleSeconds: number,
createdAt: string,
expiresAt: string,
lastActivityAt: string | null,
endedAt: string | null,
endReason: string | null,
canEnd: boolean,
volumeId: string | null,
mountPath: string | null,
fileOwner: string | null,
endedByOther: boolean,
protocol: App.Enums.RemoteAccess.RemoteAccessProtocol | null,
client: string | null,
ending: boolean,
};
export type RemoteAccessPanelData = {
kind: App.Enums.RemoteAccess.RemoteAccessKind,
available: boolean,
unavailableReason: string | null,
requesterPrefix: string | null,
replicas: App.Data.Sessions.SessionReplicaData[],
engineLabel: string | null,
idleMinutes: number,
durations: number[],
defaultDuration: number,
accesses: App.Data.RemoteAccess.RemoteAccessData[],
serviceName: string,
environmentName: string,
volumeId: string | null,
mountPath: string | null,
volumeServer: string | null,
writable: boolean,
};
export type VolumeOwnerData = {
uid: number,
gid: number,
};
}
namespace Scaling {
export type ReplicaHintData = {
serviceId: string,
serviceName: string,
title: string,
detail: string,
replicas: number,
since: string,
canAct: boolean,
};
export type ReplicaHintFinding = {
since: string,
evaluatedAt: string,
replicas: number,
cpuPct: number,
memoryPct: number | null,
p95QuietMs: number,
p95BusyMs: number,
requestsPerMinute: number,
server: string,
};
}
namespace Security {
export type AddWafExclusionData = {
rule: number | null,
path: string | null,
target: string | null,
note: string | null,
body: boolean,
};
export type AddWafExclusionsData = {
exclusions: App.Data.Security.AddWafExclusionData[],
};
export type AdvisoryCursorData = {
after: string[] | null,
};
export type AdvisoryDetailData = {
ids: string[],
summary: string | null,
details: string | null,
published: string | null,
modified: string | null,
cvssV3: string | null,
cvssV4: string | null,
cwe: string[],
references: App.Data.Security.InvestigationLinkData[],
source: string,
};
export type AuditLogOverviewData = {
verification: App.Data.Security.AuditVerificationData | null,
entries: number,
lastCheckpointAt: string | null,
publicKey: string,
keyId: string,
sinks: App.Data.Security.AuditSinkData[],
canAdd: boolean,
};
export type AuditSinkData = {
id: string,
kind: App.Enums.Audit.AuditSinkKind,
name: string,
target: string | null,
status: App.Enums.Audit.AuditSinkStatus,
behind: number,
deliveredThroughAt: string | null,
lastSuccessAt: string | null,
lastError: string | null,
failures: number,
nextAttemptAt: string | null,
privateNetwork: boolean,
objectLock: boolean | null,
retentionDays: number | null,
lockMode: string | null,
};
export type AuditVerificationData = {
ok: boolean,
mode: string,
checkedAt: string,
entries: number,
verifiedUpTo: string | null,
problem: string | null,
problemEntry: number | null,
};
export type AutomaticFixData = {
id: string,
package: string,
ecosystem: string,
fromVersion: string,
toVersion: string,
status: string,
service: App.Data.Security.SecurityServiceRefData,
at: string,
deploymentHref: string | null,
lockfile: string | null,
failure: string | null,
vulnerabilities: number,
};
export type AutomaticFixesData = {
vulnerabilities: number,
services: number,
pending: number,
failed: number,
fixes: App.Data.Security.AutomaticFixData[],
};
export type BotCheckCountsData = {
challenged: number,
passed: number,
failed: number,
crawler: number,
detected: number,
domains: number,
};
export type ClientCertificateModeData = {
mode: App.Enums.ClientCertificateMode,
force: boolean,
};
export type ClientCertificatesOverviewData = {
mode: string,
changedAt: string | null,
caFingerprint: string | null,
caExpiresAt: string | null,
lifetimeDays: number,
servers: App.Data.Security.ServerCertificateReadinessData[],
readyCount: number,
blockingCount: number,
};
export type DismissFindingData = {
reason: App.Enums.Security.DismissReason,
note: string | null,
};
export type DismissFindingsData = {
findings: string[],
reason: App.Enums.Security.DismissReason,
note: string | null,
};
export type FeedStateData = {
feed: string,
label: string,
host: string,
enabled: boolean,
lastSuccessAt: string | null,
failingSince: string | null,
lastError: string | null,
items: number,
};
export type FindingCardData = {
id: string,
href: string,
advisory: string,
title: string | null,
severity: App.Enums.Security.Severity,
cvss: number | null,
knownExploited: boolean,
knownExploitedSince: string | null,
public: boolean,
ecosystem: string,
package: string,
version: string,
fixedVersion: string | null,
level: App.Enums.Security.FindingLevel,
reasons: string[],
status: App.Enums.Security.SecurityFindingStatus,
firstSeenAt: string,
service: App.Data.Security.SecurityServiceRefData,
investigation: App.Data.Security.FindingInvestigationData | null,
};
export type FindingCheckData = {
rule: string,
passed: boolean,
label: string,
};
export type FindingDeploymentData = {
id: string,
sha: string | null,
href: string,
at: string | null,
};
export type FindingDetailData = {
finding: App.Data.Security.FindingCardData,
headline: string,
fix: App.Data.Security.FindingFixData,
kind: string,
scope: string,
presence: string,
direct: boolean,
lockfile: string | null,
otherServices: App.Data.Security.SecurityServiceRefData[],
domains: string[],
checks: App.Data.Security.FindingCheckData[],
dismissedReason: string | null,
dismissedNote: string | null,
dismissedBy: string | null,
dismissedAt: string | null,
advisory: App.Data.Security.AdvisoryDetailData | null,
investigation: App.Data.Security.InvestigationDetailData | null,
wafMode: string,
canDismiss: boolean,
canInvestigate: boolean,
canChangeFirewall: boolean,
firewallUrl: string,
deployment: App.Data.Security.FindingDeploymentData | null,
lastSeenAt: string | null,
resolvedAt: string | null,
};
export type FindingFixData = {
kind: string,
text: string,
command: string | null,
redeployUrl: string | null,
settingsUrl: string | null,
};
export type FindingInvestigationData = {
id: string,
status: App.Enums.Security.InvestigationStatus,
startedAt: string,
finishedAt: string | null,
summary: string[],
};
export type FixGroupAdvisoryData = {
id: string,
title: string | null,
severity: App.Enums.Security.Severity,
cvss: number | null,
knownExploited: boolean,
fixedVersion: string | null,
services: number,
finding: string,
};
export type FixGroupData = {
key: string,
ecosystem: string,
package: string,
versions: string[],
fixedVersion: string | null,
severity: App.Enums.Security.Severity,
cvss: number | null,
knownExploited: boolean,
knownExploitedSince: string | null,
impact: string | null,
headline: string | null,
production: boolean,
services: App.Data.Security.FixGroupServiceData[],
advisories: App.Data.Security.FixGroupAdvisoryData[],
lead: string,
};
export type FixGroupServiceData = {
service: App.Data.Security.SecurityServiceRefData,
production: boolean,
version: string,
fixedVersion: string | null,
severity: App.Enums.Security.Severity,
knownExploited: boolean,
findings: string[],
lead: string,
investigation: App.Data.Security.FindingInvestigationData | null,
};
export type InventoryPackageData = {
name: string,
ecosystem: string,
versions: App.Data.Security.InventoryUseData[],
};
export type InventorySearchData = {
query: string,
packages: App.Data.Security.InventoryPackageData[],
truncated: boolean,
};
export type InventoryUseData = {
version: string,
scope: string,
kind: string,
services: App.Data.Security.SecurityServiceRefData[],
findings: App.Data.Security.FindingCardData[],
};
export type InvestigatedReplicaData = {
workload: string,
server: string,
serverName: string,
slot: number,
task: string | null,
state: string,
message: string | null,
};
export type InvestigationCheckData = {
label: string,
window: string,
state: string,
note: string | null,
};
export type InvestigationDetailData = {
id: string,
status: string,
automatic: boolean,
startedBy: string | null,
startedAt: string,
finishedAt: string | null,
replicas: App.Data.Security.InvestigationReplicaData[],
report: App.Data.Security.InvestigationReportData | null,
};
export type InvestigationLineData = {
level: string,
text: string,
network: string | null,
};
export type InvestigationLinkData = {
label: string,
href: string,
external: boolean,
};
export type InvestigationReplicaData = {
server: string,
state: string,
message: string | null,
};
export type InvestigationReportData = {
checked: App.Data.Security.InvestigationCheckData[],
found: App.Data.Security.InvestigationLineData[],
steps: App.Data.Security.InvestigationStepData[],
partial: boolean,
summary: string[],
honesty: string,
};
export type InvestigationStepData = {
kind: string,
text: string,
command: string | null,
links: App.Data.Security.InvestigationLinkData[],
};
export type RuntimeCardData = {
key: string,
product: string,
label: string,
logo: string | null,
version: string,
cycle: string | null,
services: number,
releaseDate: string | null,
eol: string | null,
isEol: boolean,
latest: string | null,
patchAvailable: boolean,
packageVersions: string[],
};
export type SecurityPageData = {
hasServices: boolean,
checkedAt: string | null,
checksOff: boolean,
feeds: App.Data.Security.FeedStateData[],
canCheckNow: boolean,
nextCheckAt: string | null,
canManageSources: boolean,
canManage: boolean,
summary: App.Data.Security.SecuritySummaryData,
fixGroups: App.Data.Security.FixGroupData[],
firewall: App.Data.Security.WafOverviewData,
worthKnowing: App.Data.Security.WorthKnowingGroupData[],
runtimes: App.Data.Security.RuntimeCardData[],
baseImages: App.Data.Security.RuntimeCardData[],
notices: string[],
dismissed: number,
scope: App.Data.Security.SecurityScopeData | null,
dismissedFindings: App.Data.Security.FindingCardData[],
fixedFindings: App.Data.Security.FindingCardData[],
automaticFixes: App.Data.Security.AutomaticFixesData | null,
};
export type SecurityScopeData = {
kind: string,
id: string,
name: string,
projectName: string | null,
};
export type SecurityServiceRefData = {
id: string,
name: string,
logo: string | null,
kind: string,
projectId: string,
projectName: string,
environmentId: string,
environmentName: string,
href: string,
};
export type SecuritySourcesData = {
osv: boolean,
kev: boolean,
eol: boolean,
};
export type SecuritySummaryData = {
actionNeeded: number,
actionNeededServices: number,
packages: number,
servicesChecked: number,
pendingInventories: number,
blocked: number,
previousBlocked: number | null,
blockedSeries: number[],
protectedServices: number,
watchingServices: number,
routedServices: number,
requests: number | null,
rateLimited: number,
rateDetected: number,
botCheck: App.Data.Security.BotCheckCountsData,
};
export type SecurityUpdatesSettingData = {
enabled: boolean,
dockerfile: boolean,
applied: number,
};
export type ServerCertificateReadinessData = {
id: string,
name: string,
team: string,
state: string,
ready: boolean,
fingerprint: string | null,
expiresAt: string | null,
lastPresentedAt: string | null,
lastMissingAt: string | null,
reissueUntil: string | null,
canAllowReissue: boolean,
};
export type ServiceFirewallData = {
mode: string,
paranoia: number,
inspectBodyKiB: number,
routed: boolean,
canManage: boolean,
blocked: number,
detected: number,
series: number[],
watching: App.Data.Security.WafServiceCountData | null,
exclusions: App.Data.Security.WafExclusionData[],
edges: App.Data.Security.WafEdgeProblemData[],
recent: App.Data.Security.WafEventData[],
ruleSet: string | null,
updateUrl: string,
exclusionsUrl: string,
investigateUrl: string,
canInvestigate: boolean,
rateLimited: number,
rateDetected: number,
rateLimitedDomains: number,
botCheck: App.Data.Security.BotCheckCountsData,
};
export type SetSecurityUpdatesData = {
enabled: boolean,
};
export type SetWafSettingsData = {
mode?: App.Enums.Security.WafMode,
paranoia?: number,
inspectBodyKiB?: number,
};
export type WafCategoryCountData = {
category: string,
label: string,
blocked: number,
detected: number,
};
export type WafEdgeProblemData = {
server: string,
serverId: string,
state: string,
message: string | null,
};
export type WafEventData = {
id: string,
at: string,
action: string,
method: string,
path: string,
rules: App.Data.Security.WafRuleData[],
categories: string[],
targets: string[],
clientNetwork: string | null,
score: number,
reference: string,
service: App.Data.Security.SecurityServiceRefData,
exclusion: App.Data.Security.WafExclusionDraftData | null,
};
export type WafExclusionData = {
id: string,
rule: number | null,
message: string,
path: string | null,
target: string | null,
note: string | null,
addedBy: string | null,
addedAt: string,
fromTemplate: boolean,
};
export type WafExclusionDraftData = {
rules: App.Data.Security.WafExclusionDraftRuleData[],
path: string | null,
uncovered: number[],
settingsHref: string,
allowUrl: string,
};
export type WafExclusionDraftRuleData = {
rule: number,
message: string,
target: string | null,
};
export type WafOverviewData = {
range: string,
bucketSeconds: number,
timestamps: string[],
series: App.Data.Security.WafSeriesData[],
blocked: number,
detected: number,
categories: App.Data.Security.WafCategoryCountData[],
services: App.Data.Security.WafServiceCountData[],
watching: App.Data.Security.WafServiceCountData[],
recent: App.Data.Security.WafEventData[],
edges: App.Data.Security.WafEdgeProblemData[],
ruleSet: string | null,
networksVisible: boolean,
deploys: App.Data.Metrics.DeployMarkerData[],
};
export type WafReportData = {
state: App.Enums.Security.WafEdgeState,
since: string,
routes: number,
reportedAt: string,
engine: string | null,
ruleSet: string | null,
droppedRecords: number | null,
message: string | null,
};
export type WafRuleData = {
id: number,
message: string,
category: string,
};
export type WafSeriesData = {
key: string,
label: string,
values: number[],
};
export type WafServiceCountData = {
service: App.Data.Security.SecurityServiceRefData,
blocked: number,
detected: number,
categories: string[],
topPath: string | null,
settingsUrl: string | null,
};
export type WorthKnowingGroupData = {
reason: string,
label: string,
count: number,
items: App.Data.Security.WorthKnowingItemData[],
};
export type WorthKnowingItemData = {
key: string,
package: string,
version: string,
ecosystem: string,
advisory: string | null,
title: string | null,
severity: string,
fixedVersion: string | null,
href: string | null,
services: App.Data.Security.SecurityServiceRefData[],
reason: string,
text: string,
};
}
namespace Servers {
export type CapabilityRowData = {
name: App.Enums.Servers.RuntimeCapability,
state: App.Enums.Servers.CapabilityState,
explanation: string | null,
};
export type CleanupTaskData = {
status: App.Enums.DaemonTaskStatus,
requestedAt: string | null,
finishedAt: string | null,
removedImages: number | null,
removedContainers: number | null,
reclaimedMb: number | null,
error: string | null,
};
export type ControlPlaneHealthData = {
checkedAt: string,
ready: boolean | null,
notReadyReports: number,
services: {
name: string,
state: string,
startedAt: string | null,
restarts: number,
oomKilled: boolean,
badSince: string | null,
}[],
restarts: {
service: string,
at: string,
reason: string,
}[],
notices: {
kind: string,
at: string,
sent: boolean,
error: string | null,
}[],
};
export type ControlPlaneLoadData = {
serverId: string,
serverName: string,
cpuPct: number | null,
memoryPct: number | null,
};
export type ControlPlaneUrlReportData = {
state: string,
reportedAt: string,
configured: string | null,
adopted: string | null,
active: string | null,
message: string | null,
};
export type CreateEnrollmentData = {
roles: string[],
name: string | null,
machine: string | null,
losesStorageAck: boolean,
};
export type DaemonExitData = {
kind: App.Enums.Servers.DaemonExitKind,
at: string | null,
reportedAt: string,
panic: string | null,
bootedAt: string | null,
};
export type DeviceData = {
kind: App.Enums.DeviceKind,
detected: App.Enums.DeviceKind,
overridden: boolean,
model: string | null,
provider: App.Enums.HostingProvider | null,
providerName: string | null,
virtualized: boolean,
};
export type DiskCauseData = {
label: string,
detail: string | null,
sizeMb: number,
href: string,
service: boolean,
};
export type DiskForecastData = {
perDayMb: number,
freeMb: number,
daysLeft: number,
};
export type DiskGrowerData = {
instanceId: string,
name: string,
detail: string,
perDayMb: number,
href: string,
};
export type DiskGrowthData = {
disk: string,
totalMb: number,
points: App.Data.Servers.DiskGrowthPointData[],
perDayMb: number | null,
service: string | null,
servicePerDayMb: number | null,
serviceGrows: boolean,
};
export type DiskGrowthPointData = {
at: string,
usedMb: number,
serviceMb: number | null,
};
export type DiskVolumeData = {
id: string,
label: string,
detail: string | null,
mountPath: string | null,
sizeMb: number,
retired: boolean,
href: string | null,
};
export type DmiFactsData = {
sysVendor: string | null,
productName: string | null,
productFamily: string | null,
boardVendor: string | null,
boardName: string | null,
biosVendor: string | null,
chassisType: number | null,
};
export type EnrollmentData = {
id: string,
name: string | null,
roles: App.Enums.ServerRole[],
expiresAt: string,
expired: boolean,
server: App.Data.Servers.ServerData | null,
};
export type FleetStatusData = {
total: number,
online: number,
state: App.Enums.StatusTone,
label: string,
};
export type HardwareFactsData = {
cpuModel: string | null,
cpuVendor: string | null,
dmi: App.Data.Servers.DmiFactsData | null,
deviceTreeModel: string | null,
virtualization: App.Enums.Servers.Virtualization | null,
osName: string | null,
kernel: string | null,
timezone: string | null,
battery: boolean | null,
hostModel: string | null,
};
export type HealthCheckData = {
key: string,
label: string,
state: App.Enums.HealthCheckState,
value: string | null,
detail: string | null,
href: string | null,
action: string | null,
summary: string | null,
};
export type HostFactsData = {
hostname: string | null,
os: string | null,
arch: string | null,
cpus: number | null,
memoryMb: number | null,
hardware: App.Data.Servers.HardwareFactsData | null,
};
export type HostStealData = {
serverId: string,
reported: boolean,
stealPct: number | null,
iowaitPct: number | null,
minutes: number,
sustained: boolean,
line: string | null,
};
export type IngressSwitchViewData = {
status: App.Enums.Servers.ServerIngressMode,
platform: App.Enums.Servers.SideBySidePlatform | null,
ports: App.Data.Ingress.StandbyPortData[],
portsFree: boolean,
lastError: string | null,
switchedAt: string | null,
switchBackUntil: string | null,
certificatesReady: number,
certificatesTotal: number,
crowdedDomain: string | null,
crowdedHosts: number,
dnsProvider: boolean,
swarm: string | null,
canSwitch: boolean,
};
export type LinkQualityData = {
latencyMs: number | null,
measuredAt: string | null,
error: string | null,
latencyHistory: (number| null)[],
probes: number,
failedProbes: number,
downloadMbps: number | null,
uploadMbps: number | null,
throughputAt: string | null,
};
export type LinkSpeedData = {
from: string,
to: string,
mbps: number,
};
export type LocationData = {
label: string,
latitude: number,
longitude: number,
countryCode: string | null,
source: string,
confirmed: boolean,
};
export type MeshLinkData = {
from: string,
to: string,
path: App.Enums.Mesh.MeshPath,
relay: string | null,
latencyMs: number | null,
speeds: App.Data.Servers.LinkSpeedData[],
};
export type MeshOverviewData = {
enabled: boolean,
mode: App.Enums.Mesh.MeshMode | null,
builtInAvailable: boolean,
canManage: boolean,
loginServer: string | null,
error: string | null,
errorAt: string | null,
enabledAt: string | null,
};
export type MeshPeerData = {
ip: string,
serverId: string | null,
name: string | null,
isControlPlane: boolean,
online: boolean,
path: App.Enums.Mesh.MeshPath,
relay: string | null,
lastHandshake: string | null,
quality: App.Data.Servers.LinkQualityData | null,
};
export type MeshReportData = {
state: App.Enums.Mesh.MeshClientState,
ipv4: string | null,
ipv6: string | null,
message: string | null,
checkedAt: string | null,
peers: App.Data.Servers.MeshReportPeerData[],
};
export type MeshReportPeerData = {
ipv4: string,
online: boolean,
connection: App.Enums.Mesh.MeshPath,
relay: string | null,
lastHandshake: string | null,
};
export type NodeStateFacts = {
networks: string[],
workloads: string[],
meshAllow: string[][],
images: string[],
};
export type PinnedLocationData = {
label: string,
latitude: number,
longitude: number,
countryCode: string | null,
};
export type PublicEntryData = {
needed: boolean,
hidden: App.Data.Servers.PublicEntryServerData[],
entry: App.Data.Servers.PublicEntryServerData | null,
entryStatus: App.Enums.Servers.PublicEntryStatus | null,
entryError: string | null,
candidate: App.Data.Servers.PublicEntryServerData | null,
keepsDashboard: string | null,
addUrl: string | null,
};
export type PublicEntryServerData = {
id: string,
name: string,
url: string,
atHome: boolean,
};
export type RenderErrorData = {
message: string,
problems: string[],
deployments: string[],
at: string,
};
export type ReplaceServerData = {
replacement: string,
restore: string[],
places: Record<string, string>,
confirmed: boolean,
sourceOff: boolean,
};
export type ReplaceableServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
roles: App.Enums.ServerRole[],
labels: Record<string, string>,
isControlPlane: boolean,
lastSeenAt: string | null,
replacedBy: string | null,
replacedAt: string | null,
};
export type ReplacedServiceData = {
instance: string,
service: string,
name: string,
kind: App.Enums.ReplacedServiceKind,
restore: {
snapshot: string,
takenAt: string | null,
pointInTime?: boolean,
restoredTo?: string | null,
} | null,
restoreRuns: string[],
deployment: string | null,
status: App.Enums.ReplacedServiceStatus,
message: string | null,
fallback: {
snapshot: string,
takenAt: string | null,
destination: number | null,
bytes: number | null,
} | null,
};
export type ReplacedServiceProgressData = {
instance: string,
name: string,
kind: App.Enums.ReplacedServiceKind,
restore: {
snapshot: string,
takenAt: string | null,
pointInTime?: boolean,
restoredTo?: string | null,
} | null,
status: App.Enums.ReplacedServiceStatus,
message: string | null,
backupFrom: string | null,
};
export type ReplacementBackupInput = {
instance: string,
};
export type ReplacementPlanItemData = {
instanceId: string,
name: string,
stateful: boolean,
restore: App.Data.Servers.ReplacementSourceData | null,
fallback: App.Data.Servers.ReplacementSourceData | null,
reason: string | null,
archiveReason: string | null,
};
export type ReplacementSourceData = {
snapshot: string,
pointInTime: boolean,
restoresTo: string | null,
completeTo: string | null,
};
export type RequestRejectionData = {
reason: App.Enums.Servers.RequestRejection,
at: string,
skewSeconds: number | null,
};
export type RestoreLeftOutData = {
places: Record<string, string>,
confirmed: boolean,
};
export type RetiredVolumeData = {
id: string,
label: string,
name: string,
mountPath: string,
reason: string,
status: App.Enums.VolumeRetirementStatus,
retainUntil: string,
needsConfirmation: boolean,
confirmedAt: string | null,
requestedAt: string | null,
deletedAt: string | null,
message: string | null,
storage: string | null,
server: string | null,
};
export type RoleHintData = {
id: string,
tone: App.Enums.Servers.RoleHintTone,
title: string,
body: string,
docs: string | null,
};
export type RunningContainerData = {
container: string,
project: string,
environment: string,
service: string,
projectSlug: string,
environmentSlug: string,
serviceSlug: string,
serverName: string,
here: boolean,
engine: App.Enums.DatabaseEngine | null,
};
export type RuntimeCapabilityData = {
name: App.Enums.Servers.RuntimeCapability,
state: App.Enums.Servers.CapabilityState,
message: string | null,
reason: App.Enums.Servers.CapabilityReason | null,
};
export type ServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
roles: App.Enums.ServerRole[],
isControlPlane: boolean,
daemonVersion: string | null,
lastSeenAt: string | null,
mesh: App.Data.Servers.ServerMeshData | null,
workloads: number,
device: App.Data.Servers.DeviceData | null,
location: App.Data.Servers.LocationData | null,
specs: App.Data.Servers.ServerSpecsData | null,
openAlerts: App.Data.Alerts.OpenAlertData[],
refused: App.Data.Servers.ServerNoticeData | null,
};
export type ServerDetailData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
roles: App.Enums.ServerRole[],
isControlPlane: boolean,
daemonVersion: string | null,
protocolVersion: string | null,
signingKeyFingerprint: string | null,
facts: App.Data.Servers.HostFactsData,
desiredVersion: number,
observedVersion: number,
lastSeenAt: string | null,
enrolledAt: string | null,
approvedAt: string | null,
revokedAt: string | null,
canApprove: boolean,
canRevoke: boolean,
device: App.Data.Servers.DeviceData | null,
location: App.Data.Servers.LocationData | null,
specs: App.Data.Servers.ServerSpecsData | null,
canUpdateAppearance: boolean,
openAlerts: App.Data.Alerts.OpenAlertData[],
notices: App.Data.Servers.ServerNoticeData[],
};
export type ServerDiskData = {
totalMb: number | null,
freeMb: number | null,
inodesFreePercent: number | null,
imagesMb: number | null,
imagesReclaimableMb: number | null,
buildCacheMb: number | null,
walBacklogMb: number | null,
registryMb: number | null,
volumes: App.Data.Servers.DiskVolumeData[],
measuredAt: string | null,
lastCleanup: App.Data.Servers.Host.DiskCleanupData | null,
cleanupTask: App.Data.Servers.CleanupTaskData | null,
canFreeSpace: boolean,
freeSpaceUnavailable: string | null,
cause: App.Data.Servers.DiskCauseData | null,
forecast: App.Data.Servers.DiskForecastData | null,
storages: App.Data.Storage.StorageData[],
};
export type ServerHardeningData = {
securityUpdates: App.Enums.Servers.HardeningState | null,
fail2ban: App.Enums.Servers.HardeningState | null,
value: string,
detail: string | null,
};
export type ServerHealthData = {
state: App.Enums.HealthCheckState,
collectedAt: string | null,
stale: boolean,
checks: App.Data.Servers.HealthCheckData[],
};
export type ServerLocationInputData = {
label: string,
latitude: number,
longitude: number,
countryCode: string | null,
};
export type ServerMeshData = {
state: App.Enums.Mesh.MeshMemberState,
ip: string | null,
pathToControlPlane: App.Enums.Mesh.MeshPath | null,
message: string | null,
checkedAt: string | null,
needsHelp: boolean,
};
export type ServerNoticeData = {
key: string,
state: App.Enums.HealthCheckState,
title: string,
detail: string,
at: string | null,
trace: string | null,
anchor: string | null,
};
export type ServerPlacementData = {
labels: Record<string, string>,
allowPreviews: boolean,
allowProduction: boolean,
canUpdate: boolean,
allocatedMemoryMb: number,
freeMemoryMb: number | null,
allocatedCpus: number,
workloads: App.Data.Servers.ServerWorkloadData[],
measureLinks: boolean,
volumes: string[],
};
export type ServerReplacementData = {
id: string,
status: App.Enums.ServerReplacementStatus,
oldServer: string,
oldServerId: string,
newServer: string,
newServerId: string,
services: App.Data.Servers.ReplacedServiceProgressData[],
recovery: boolean,
error: string | null,
createdAt: string | null,
finishedAt: string | null,
};
export type ServerRuntimeData = {
docker: App.Enums.Servers.DockerMode,
guard: boolean,
capabilities: App.Data.Servers.RuntimeCapabilityData[],
reportedAt: string,
hostOs: App.Enums.Servers.HostOs | null,
engine: App.Enums.Servers.DockerEngine | null,
buildPlatforms: string[] | null,
hostInspectionUntil: string | null,
swarm: string | null,
};
export type ServerSpecsData = {
cpus: number | null,
memoryMb: number | null,
diskTotalMb: number | null,
arch: string | null,
cpuModel: string | null,
osName: string | null,
};
export type ServerTestData = {
canRun: boolean,
unavailable: string | null,
offer: boolean,
task: App.Data.Servers.ServerTestTaskData | null,
report: App.Data.Servers.ServerTestReportData | null,
};
export type ServerTestLineData = {
key: string,
label: string,
value: string,
state: App.Enums.HealthCheckState,
detail: string,
};
export type ServerTestReportData = {
testedAt: string,
durationSeconds: number,
state: App.Enums.HealthCheckState,
headline: string,
cpu: App.Data.Servers.ServerTestLineData[],
disk: App.Data.Servers.ServerTestLineData[],
diskSkipped: string | null,
};
export type ServerTestTaskData = {
status: App.Enums.DaemonTaskStatus,
requestedAt: string | null,
finishedAt: string | null,
error: string | null,
};
export type ServerWorkloadData = {
workloadId: string,
serviceId: string,
serviceName: string,
environmentId: string,
environmentName: string,
projectId: string,
projectName: string,
deploymentId: string,
slot: number,
role: App.Enums.WorkloadRole,
phase: App.Enums.WorkloadPhase,
active: boolean,
memoryMb: number,
cpus: number,
};
export type SmallServerHintData = {
serverId: string,
serverName: string,
cpus: number,
memoryMb: number,
};
export type StateRejectionData = {
version: number,
error: string,
rejectedAt: string,
};
export type StaticSitesReportData = {
sites: Record<string, App.Data.Protocol.V1.StaticSiteStatus>,
};
export type UpdateServerAppearanceData = {
device?: App.Enums.DeviceKind | null,
location?: App.Data.Servers.ServerLocationInputData | null,
};
export type UpdateServerRolesData = {
roles: string[],
};
export type UpdateServerSettingsData = {
labels: Record<string, string>,
allowPreviews: boolean,
allowProduction: boolean,
measureLinks: boolean | null,
};
export type UseOwnTailscaleData = {
loginServer: string,
authKey: string,
};
namespace Host {
export type DaemonRefusalData = {
at: string,
status: number,
clockSkewMs: number | null,
message: string | null,
};
export type DaemonRunData = {
startedAt: string,
hostBootedAt: string | null,
};
export type DiskBreakdownData = {
measuredAt: string,
volumes: App.Data.Servers.Host.VolumeUsageData[],
walBacklogMb: number | null,
registryMb: number | null,
};
export type DiskCleanupData = {
at: string,
trigger: App.Enums.Servers.CleanupTrigger,
removedImages: number,
removedContainers: number,
reclaimedMb: number,
error: string | null,
};
export type DiskUsageData = {
totalMb: number,
freeMb: number,
inodesTotal: number | null,
inodesFree: number | null,
};
export type DockerReachData = {
reachable: boolean,
checkedAt: string,
error: string | null,
};
export type DockerUsageData = {
imagesMb: number,
imagesReclaimableMb: number,
containersMb: number,
};
export type HostHardeningData = {
securityUpdates: App.Enums.Servers.HardeningState,
fail2ban: App.Enums.Servers.HardeningState,
};
export type HostHealthData = {
collectedAt: string | null,
dataDisk: App.Data.Servers.Host.DiskUsageData | null,
dockerDisk: App.Data.Servers.Host.DiskUsageData | null,
memory: App.Data.Servers.Host.MemoryUsageData | null,
load: App.Data.Servers.Host.LoadAverageData | null,
inotify: App.Data.Servers.Host.InotifyLimitsData | null,
networks: App.Data.Servers.Host.NetworkCountData | null,
docker: App.Data.Servers.Host.DockerUsageData | null,
buildCacheMb: number | null,
clockSkewMs: number | null,
cleanup: App.Data.Servers.Host.DiskCleanupData | null,
disk: App.Data.Servers.Host.DiskBreakdownData | null,
hardening: App.Data.Servers.Host.HostHardeningData | null,
};
export type HostStatusData = {
cpus: number,
memoryMb: number,
diskTotalMb: number,
diskFreeMb: number,
daemonVersion: string,
dockerVersion: string | null,
health: App.Data.Servers.Host.HostHealthData | null,
registry: App.Data.Servers.Host.RegistryReachData | null,
docker: App.Data.Servers.Host.DockerReachData | null,
reconcile: App.Data.Servers.Host.ReconcileStatusData | null,
daemon: App.Data.Servers.Host.DaemonRunData | null,
lastRefusal: App.Data.Servers.Host.DaemonRefusalData | null,
};
export type InotifyLimitsData = {
maxUserWatches: number,
maxUserInstances: number,
maxQueuedEvents: number,
};
export type LoadAverageData = {
load1: number,
load5: number,
load15: number,
};
export type MemoryUsageData = {
totalMb: number,
availableMb: number,
swapFreeMb: number,
measuredAt: string | null,
};
export type NetworkCountData = {
total: number,
managed: number,
};
export type ReconcileErrorData = {
code: string,
target: string | null,
message: string | null,
};
export type ReconcileStatusData = {
lastPassAt: string,
lastCompleteAt: string | null,
errors: App.Data.Servers.Host.ReconcileErrorData[],
};
export type RegistryReachData = {
reachable: boolean,
checkedAt: string | null,
latencyMs: number | null,
error: string | null,
};
export type VolumeUsageData = {
id: string,
sizeMb: number,
retired: boolean,
name: string | null,
lastChangedAt: string | null,
};
}
}
namespace Services {
export type AddVolumeData = {
mountPath: string,
storage: string | null,
};
export type AttachVolumeData = {
mountPath: string,
};
export type BucketSettings = {
name: string,
public: boolean,
};
export type BucketSource = {
engine: App.Enums.StorageEngine,
version: string,
buckets: App.Data.Services.BucketSettings[],
};
export type BuildSettings = {
builder: string,
dockerfilePath: string | null,
installCommand: string | null,
buildCommand: string | null,
railpackVersion: string | null,
watchPaths: string[],
disabledDecisions: string[],
generatedDockerfile: string | null,
target: string | null,
};
export type ChangeBucketsData = {
buckets: App.Data.Services.BucketSettings[],
};
export type ChangeImageData = {
image: string,
};
export type ConfigFile = {
path: string,
content: string,
};
export type ConnectionVariableData = {
key: string,
value: string,
};
export type CreateServiceData = {
name: string,
kind: App.Enums.ServiceKind,
source: App.Data.Services.GitSource | App.Data.Services.ImageSource | App.Data.Services.DatabaseSource | null,
slug: string | null,
icon: string | null,
parentServiceId: string | null,
port: number | null,
startCommand: string[] | null,
storage: string | null,
};
export type CronAppData = {
name: string,
serviceId: string,
hasCronSecret: boolean,
};
export type CronRequest = {
path: string,
method: App.Enums.CronRequestMethod,
headers: App.Data.Services.CronRequestHeader[],
};
export type CronRequestHeader = {
name: string,
value: string,
};
export type CronRunData = {
startedAt: string | null,
finishedAt: string | null,
exitCode: number | null,
oomKilled: boolean,
running: boolean,
failed: boolean,
exitMeaning: string | null,
timedOut: boolean,
manual: boolean,
commandRunId: string | null,
statusCode: number | null,
durationMs: number | null,
response: string | null,
requestError: string | null,
taskId: string | null,
};
export type DatabaseSource = {
engine: App.Enums.DatabaseEngine,
version: string,
flavour: App.Enums.DatabaseFlavour | null,
};
export type DeployLimitsData = {
startPeriod: App.Data.Forms.NumberRangeData,
interval: App.Data.Forms.NumberRangeData,
timeout: App.Data.Forms.NumberRangeData,
failures: App.Data.Forms.NumberRangeData,
drain: App.Data.Forms.NumberRangeData,
rolloutTimeout: App.Data.Forms.NumberRangeData,
healthTimeout: App.Data.Forms.NumberRangeData,
rolloutTimeoutDefault: number,
stopTimeout: App.Data.Forms.NumberRangeData,
stopTimeoutWeb: number,
stopTimeoutProcess: number,
restartAfterDefault: number,
};
export type DeploySettings = {
port: number | null,
startCommand: string[] | null,
releaseCommand: string[] | null,
seedCommand: string[] | null,
healthcheck: App.Data.Services.HealthcheckSettings,
drainSeconds: number,
entrypoint: string[] | null,
capabilities: string[],
schedule: App.Data.Services.ScheduleSettings | null,
files: App.Data.Services.ConfigFile[],
rolloutTimeoutSeconds: number | null,
healthTimeoutSeconds: number | null,
stopTimeoutSeconds: number | null,
stopSignal: string | null,
overlapOnVolumes: boolean,
commands: App.Data.Services.NamedCommand[],
shortGap: App.Enums.ShortGapPolicy,
shmSizeMb: number | null,
tmpfs: App.Data.Services.TmpfsMount[],
user: string | null,
privatePorts: number[],
};
export type ExternalKey = {
key: string,
secret: boolean,
};
export type ExternalSource = {
preset: string,
keys: App.Data.Services.ExternalKey[],
previews: App.Enums.External.ExternalPreviewValues,
};
export type GitSource = {
repositoryId: number,
fullName: string,
installationId: number | null,
rootDirectory: string,
provider: App.Enums.Git.GitProviderKind,
cloneUrl: string | null,
branch: string | null,
};
export type HealthcheckSettings = {
type: App.Enums.HealthcheckType,
path: string,
expectStatus: string,
startPeriodSeconds: number,
intervalSeconds: number,
timeoutSeconds: number,
failureThreshold: number,
restartAfterSeconds: number | null,
port: number | null,
};
export type ImageSource = {
reference: string,
};
export type NamedCommand = {
name: string,
command: string[],
description: string | null,
danger: boolean,
};
export type PreviewScalingData = {
scaling: App.Data.Services.ScalingSettings,
};
export type RemoveVolumeData = {
confirm: string | null,
};
export type RenameServiceData = {
name: string,
};
export type ScalingSettings = {
replicas: number,
cpus: number,
memoryMb: number,
placementLabels: Record<string, string>,
strategy: App.Enums.PlacementStrategy,
allowServers: string[],
denyServers: string[],
};
export type ScheduleSettings = {
cron: string,
timeZone: string,
timeoutSeconds: number | null,
request: App.Data.Services.CronRequest | null,
};
export type ServiceLifecycleData = {
processes: boolean,
};
export type ServicePlanData = {
status: App.Enums.ServicePlanStatus,
task: string | null,
inputs: string | null,
sha: string | null,
branch: string | null,
requestedAt: string | null,
finishedAt: string | null,
summary: App.Data.Protocol.V1.BuildSummary | null,
error: string | null,
failureClass: string | null,
};
export type TmpfsMount = {
target: string,
sizeMb: number,
};
export type UpdateServiceSettingsData = {
build?: App.Data.Services.BuildSettings,
deploy?: App.Data.Services.DeploySettings,
scaling?: App.Data.Services.ScalingSettings,
enabled?: boolean,
branchOverride?: string | null,
};
export type UpdateVolumeData = {
mountPath: string,
};
}
namespace Sessions {
export type AuthorizeSessionData = {
socketId: string,
ticket: string,
};
export type ConsoleTabData = {
available: boolean,
unavailableReason: string | null,
replicas: App.Data.Sessions.SessionReplicaData[],
shells: string[],
record: boolean,
idleMinutes: number,
maxMinutes: number,
sessions: App.Data.Sessions.SessionHistoryItemData[],
recovery: App.Data.Sessions.RecoveryShellData | null,
};
export type DataTabData = {
available: boolean,
unavailableReason: string | null,
engine: string,
engineLabel: string,
dialect: 'sql' | 'redis' | 'mongo',
replica: App.Data.Sessions.SessionReplicaData | null,
idleMinutes: number,
history: App.Data.Sessions.QueryHistoryItemData[],
countsLater: boolean,
};
export type OpenSessionData = {
workload: string | null,
shell: string | null,
cols: number,
rows: number,
allowChanges: boolean,
};
export type OpenedSessionData = {
id: string,
kind: App.Enums.Sessions.InteractiveSessionKind,
channel: string,
ticket: string,
key: string,
idleSeconds: number,
maxSeconds: number,
record: boolean,
replica: App.Data.Sessions.SessionReplicaData,
shell: string | null,
engine: string | null,
};
export type QueryHistoryItemData = {
id: string,
statement: string | null,
status: App.Enums.Sessions.DatabaseQueryStatus,
allowWrites: boolean,
truncated: boolean,
rows: number | null,
durationMs: number | null,
createdAt: string,
};
export type RecoveryShellData = {
available: boolean,
unavailableReason: string | null,
replicas: App.Data.Sessions.SessionReplicaData[],
changesNeedStop: boolean,
sessions: App.Data.Sessions.SessionHistoryItemData[],
};
export type SessionCommandData = {
command: unknown,
schema?: string | null,
table?: string | null,
page?: number,
pageSize?: number,
pattern?: string | null,
cursor?: string | null,
key?: string | null,
statement?: string | null,
allowWrites?: boolean,
skipCounts?: boolean,
reason?: string,
};
export type SessionHistoryItemData = {
id: string,
kind: App.Enums.Sessions.InteractiveSessionKind,
status: App.Enums.TaskBackedAccessStatus,
userName: string,
isMine: boolean,
replicaLabel: string,
serverName: string | null,
shell: string | null,
openedAt: string,
endedAt: string | null,
durationSeconds: number | null,
endReason: string | null,
exitCode: number | null,
canEnd: boolean,
hasRecording: boolean,
failure: string | null,
};
export type SessionReplicaData = {
workload: string,
slot: number,
label: string,
serverId: string,
serverName: string,
phase: string,
};
}
namespace Settings {
export type NetworkMemberData = {
id: string,
name: string,
isControlPlane: boolean,
online: boolean,
mesh: App.Data.Servers.ServerMeshData,
device: App.Enums.DeviceKind,
};
}
namespace SitePreviews {
export type SitePreviewData = {
pending: boolean,
source: App.Enums.SitePreviewSource | null,
host: string,
imageUrl: string | null,
width: number | null,
height: number | null,
iconUrl: string | null,
title: string | null,
reason: string | null,
takenAt: string | null,
};
export type SitePreviewsSettingInput = {
enabled: boolean,
};
}
namespace Specs {
export type BucketBackingSpec = {
provider: App.Enums.Buckets.StorageProvider,
endpoint: string,
region: string,
pathStyle: boolean,
buckets: Record<string, string>,
returning: boolean,
};
export type ChangeItem = {
path: string,
kind: App.Enums.ChangeKind,
effect: App.Enums.ChangeEffect,
promotion: App.Enums.PromotionClass,
label: string,
serviceId: string | null,
before: string | null,
after: string | null,
};
export type ConnectionSpec = {
id: string,
fromServiceId: string,
toServiceId: string,
mode: App.Enums.ConnectionMode,
style: App.Enums.ConnectionStyle,
};
export type DomainSpec = {
id: string,
hostname: string,
kind: App.Enums.DomainKind,
redirectTo: string | null,
redirect: App.Data.Domains.DomainRedirectData | null,
targetPort: number | null,
headers: App.Data.Domains.DomainHeaderData[],
allowFrom: string[],
paths: App.Data.Domains.DomainPathData[],
rateLimit: App.Data.Domains.DomainRateLimitData | null,
botCheck: App.Data.Domains.DomainBotCheckData | null,
};
export type EnvironmentMetaSpec = {
id: string,
slug: string,
name: string,
kind: App.Enums.EnvironmentKind,
projectId: string,
projectSlug: string,
triggers: App.Data.Environments.EnvironmentTriggers,
branch: string | null,
};
export type EnvironmentSpec = {
environment: App.Data.Specs.EnvironmentMetaSpec,
services: Record<string, App.Data.Specs.ServiceSpec>,
connections: Record<string, App.Data.Specs.ConnectionSpec>,
sharedVariables: Record<string, App.Data.Specs.VariableSpec>,
sharedServices: Record<string, string>,
};
export type ServiceSpec = {
id: string,
instanceId: string,
slug: string,
name: string,
kind: App.Enums.ServiceKind,
parentId: string | null,
source: Record<string, any>,
icon: string | null,
enabled: boolean,
branchOverride: string | null,
build: App.Data.Services.BuildSettings,
deploy: App.Data.Services.DeploySettings,
scaling: App.Data.Services.ScalingSettings,
variables: Record<string, App.Data.Specs.VariableSpec>,
connectionVariables: Record<string, App.Data.Specs.VariableSpec>,
sharedVariableIds: string[],
domains: Record<string, App.Data.Specs.DomainSpec>,
volumes: Record<string, App.Data.Specs.VolumeSpec>,
phpExtensions: App.Data.Protocol.V1.PhpExtension[],
backing: App.Data.Specs.BucketBackingSpec | null,
};
export type StagedChanges = {
items: App.Data.Specs.ChangeItem[],
services: Record<string, App.Enums.ChangeEffect>,
};
export type VariableSpec = {
id: string,
key: string,
type: App.Enums.VariableType,
version: number,
exposure: App.Enums.VariableExposure,
ciphertext: string,
layer: App.Enums.VariableLayer,
generated: boolean,
references: string[],
connectionId: string | null,
withheld: boolean,
};
export type VolumeSpec = {
id: string,
mountPath: string,
sharedFrom: string | null,
};
}
namespace StagedChanges {
export type DiscardChangesData = {
paths: string[] | null,
};
export type PromotedImageData = {
serviceId: string,
serviceName: string,
commitSha: string,
deploymentId: string,
fromEnvironment: string,
};
export type RevisionData = {
id: string,
number: number,
message: string | null,
createdAt: string,
author: string | null,
current: boolean,
};
export type ShortGapData = {
serviceId: string,
name: string,
serverName: string,
allowed: boolean,
};
export type StagedChangesData = {
projectId: string,
projectName: string,
environmentId: string,
environmentName: string,
count: number,
neverDeployed: boolean,
revision: number | null,
groups: App.Data.StagedChanges.StagedServiceData[],
blockers: string[],
canDeploy: boolean,
environmentKind: App.Enums.EnvironmentKind,
promotedImages: App.Data.StagedChanges.PromotedImageData[],
configFile: App.Data.ConfigAsCode.StagedConfigFileData | null,
shortGaps: App.Data.StagedChanges.ShortGapData[],
blockerServiceId: string | null,
};
export type StagedServiceData = {
serviceId: string | null,
name: string,
slug: string | null,
effect: App.Enums.ChangeEffect,
items: App.Data.Specs.ChangeItem[],
note: string | null,
};
}
namespace Storage {
export type AddNetworkStorageInput = {
name: string,
host: string,
path: string,
port: number,
version: App.Enums.Storage.NfsVersion,
replaces: string | null,
adopt: boolean,
};
export type AddStorageInput = {
action: App.Enums.Storage.FoundDiskAction,
name: string,
found: App.Data.Storage.FoundDiskRef,
confirmName: string | null,
temporaryAck: boolean,
};
export type BuiltInDiskPageData = {
teamId: string,
host: App.Data.Storage.StorageHostData,
place: string | null,
disk: App.Data.Servers.ServerDiskData,
moves: App.Data.Storage.StorageMoveData[],
can: App.Data.Storage.StorageCanData,
retired: App.Data.Servers.RetiredVolumeData[],
retiredHref: string,
canTest: boolean,
testing: boolean,
testFailed: boolean,
};
export type ConnectStorageInput = {
found: string | null,
};
export type DataRescueData = {
kind: App.Enums.Storage.RescueKind,
id: string,
name: string,
storage: string,
server: string | null,
services: string[],
};
export type FoundDiskData = {
ref: App.Data.Storage.FoundDiskRef,
name: string,
type: App.Enums.Storage.StorageType,
bytes: number,
model: string | null,
serial: string | null,
label: string | null,
source: string | null,
filesystem: string | null,
mountPoint: string | null,
action: App.Enums.Storage.FoundDiskAction | null,
reason: string | null,
askTemporary: boolean,
network: boolean,
suggestedName: string,
storage: string | null,
storageName: string | null,
from: string | null,
services: number,
asksOff: boolean,
move: string | null,
};
export type FoundDiskRef = {
kind: App.Enums.Storage.StorageKind,
device: string | null,
uuid: string | null,
mountPoint: string | null,
};
export type FoundStoragesData = {
measuredAt: string,
items: App.Data.Protocol.V1.FoundStorage[],
};
export type NetworkAddressInput = {
host: string,
path: string,
port: number,
version: App.Enums.Storage.NfsVersion,
};
export type NetworkSetupData = {
id: string,
status: App.Enums.Storage.StorageStatus,
href: string,
reason: string | null,
message: string | null,
address: string | null,
publicIp: string | null,
firewallOff: boolean,
joinId: string | null,
joinName: string | null,
canAdopt: boolean,
};
export type RenameStorageInput = {
name: string,
};
export type ServiceDataPlaceData = {
id: string,
mountPath: string,
bytes: number | null,
key: string,
place: string,
type: App.Enums.Storage.StorageType,
};
export type ServiceStoragePlanData = {
instanceId: string,
service: string,
kind: App.Enums.ServiceKind,
server: string | null,
device: App.Data.Servers.DeviceData | null,
data: App.Data.Storage.ServiceDataPlaceData[],
targets: App.Data.Storage.StorageTargetData[],
blocked: string | null,
copySeconds: number | null,
downtimeSeconds: number | null,
longestDowntimeSeconds: number | null,
asksAfterSeconds: number,
heldServices: string[],
canAddStorage: boolean,
};
export type ServiceStoragePlanQuery = {
volumes: string[] | null,
};
export type StartStorageMoveInput = {
storage: string,
volumes: string[] | null,
confirmed: boolean,
};
export type StorageAddressChangeData = {
status: App.Enums.Storage.StorageAddressChangeStatus,
to: App.Data.Storage.StorageAddressData,
server: string,
since: string | null,
waitsFor: string[],
slow: boolean,
failure: string | null,
asksPublic: boolean,
foundAddress: string | null,
publicIp: string | null,
firewallOff: boolean,
};
export type StorageAddressData = {
host: string,
port: number,
path: string,
version: App.Enums.Storage.NfsVersion,
};
export type StorageCanData = {
manage: boolean,
move: boolean,
};
export type StorageChoiceData = {
id: string,
server: string,
target: App.Data.Storage.StorageTargetData,
};
export type StorageChoicesQuery = {
kind: App.Enums.ServiceKind,
};
export type StorageConnectableData = {
id: string,
name: string,
reason: string | null,
};
export type StorageCopyData = {
id: string,
label: string,
bytes: number | null,
reason: App.Enums.Storage.VolumeCopyReason,
status: App.Enums.Storage.VolumeCopyStatus,
createdAt: string | null,
place: string,
message: string | null,
needed: boolean,
lost: string | null,
};
export type StorageData = {
id: string,
name: string,
type: App.Enums.Storage.StorageType,
status: App.Enums.Storage.StorageStatus,
filesystem: string,
model: string | null,
source: string | null,
servers: App.Data.Storage.StorageServerData[],
totalBytes: number | null,
freeBytes: number | null,
usedByServicesBytes: number,
oldCopiesBytes: number,
oldCopies: number,
services: App.Data.Storage.StorageServiceData[],
speed: App.Data.Storage.StorageTestData | null,
testing: boolean,
conflict: string[],
canConfirmShared: boolean,
shared: boolean,
failure: string | null,
forecast: App.Data.Servers.DiskForecastData | null,
href: string,
address: App.Data.Storage.StorageAddressData | null,
failureReason: string | null,
buckets: boolean,
locks: boolean,
};
export type StorageHostData = {
id: string,
name: string,
device: App.Data.Servers.DeviceData,
href: string,
serverHref: string,
status: App.Enums.ServerStatus,
online: boolean,
unavailable: string | null,
totalBytes: number | null,
freeBytes: number | null,
speed: App.Data.Storage.StorageTestData | null,
services: App.Data.Storage.StorageServiceData[],
copies: App.Data.Storage.StorageCopyData[],
found: App.Data.Storage.FoundDiskData[],
measuredAt: string | null,
networkUnavailable: string | null,
firewallOff: boolean,
forecast: App.Data.Servers.DiskForecastData | null,
};
export type StorageIndexPageData = {
teamId: string,
storages: App.Data.Storage.StorageData[],
servers: App.Data.Storage.StorageHostData[],
moves: App.Data.Storage.StorageMoveData[],
can: App.Data.Storage.StorageCanData,
};
export type StorageMoveData = {
id: string,
instanceId: string,
service: string,
href: string,
status: App.Enums.Storage.StorageMoveStatus,
server: string,
device: App.Data.Servers.DeviceData,
from: string,
fromType: App.Enums.Storage.StorageType,
to: string,
toType: App.Enums.Storage.StorageType,
volumes: App.Data.Storage.StorageMoveVolumeData[],
percent: number | null,
cancelling: boolean,
message: string | null,
startedAt: string | null,
stoppedAt: string | null,
finishedAt: string | null,
downtimeSeconds: number | null,
estimatedDowntimeSeconds: number | null,
changedBytes: number | null,
copies: App.Data.Storage.StorageCopyData[],
canCancel: boolean,
canConfirm: boolean,
canGoBack: boolean,
lost: string | null,
toId: string | null,
};
export type StorageMoveVolumeData = {
name: string,
from: string,
bytes: number | null,
copiedBytes: number | null,
totalBytes: number | null,
done: boolean,
};
export type StoragePlaceData = {
key: string,
name: string,
type: App.Enums.Storage.StorageType,
totalBytes: number | null,
freeBytes: number | null,
freeAfterBytes: number | null,
speed: App.Enums.Storage.StorageSpeedRating | null,
state: App.Enums.Storage.StorageState | null,
conflict: boolean,
filesystem: string | null,
attributes: boolean,
locks: boolean,
open: boolean,
};
export type StoragePlanData = {
items: App.Data.Storage.StoragePlanItemData[],
places: App.Data.Storage.StoragePlaceData[],
ok: boolean,
needsConfirmation: boolean,
};
export type StoragePlanItemData = {
key: string,
name: string,
suggested: string | null,
chosen: string | null,
bytes: number | null,
source: App.Enums.Storage.StorageSizeSource,
estimate: boolean,
neededBytes: number,
warnings: App.Enums.Storage.StoragePlanWarning[],
refusal: App.Enums.Storage.StoragePlanRefusal | null,
refusalText: string | null,
};
export type StorageServerData = {
id: string,
name: string,
href: string,
state: App.Enums.Storage.StorageState | null,
since: string | null,
mountPoint: string | null,
inUse: boolean,
problem: string | null,
hint: string | null,
address: string | null,
connecting: boolean,
connectFailure: string | null,
asksPublic: boolean,
mounts: boolean,
firewallOff: boolean,
publicIp: string | null,
};
export type StorageServiceData = {
instanceId: string,
name: string,
detail: string,
logo: string,
bytes: number | null,
href: string,
server: string,
};
export type StorageShowPageData = {
teamId: string,
storage: App.Data.Storage.StorageData,
copies: App.Data.Storage.StorageCopyData[],
unknownFolders: App.Data.Storage.StorageUnknownFolderData[],
moves: App.Data.Storage.StorageMoveData[],
can: App.Data.Storage.StorageCanData,
addedAt: string | null,
measuredAt: string | null,
serial: string | null,
uuid: string | null,
removeBlocked: string | null,
testFailed: boolean,
addressChange: App.Data.Storage.StorageAddressChangeData | null,
connectable: App.Data.Storage.StorageConnectableData[],
handover: App.Data.Moves.HandoverData | null,
canMoveServer: boolean,
takeovers: App.Data.Storage.TakeoverData[],
retired: App.Data.Servers.RetiredVolumeData[],
};
export type StorageSpeedData = {
serverId: string,
disk: App.Data.Protocol.V1.ServerTestDisk,
};
export type StorageStepData = {
shown: boolean,
server: string,
device: App.Data.Servers.DeviceData,
from: App.Data.Servers.DeviceData,
rows: App.Data.Storage.StorageStepRowData[],
places: App.Data.Storage.StoragePlaceData[],
ok: boolean,
warnings: string[],
needsConfirmation: boolean,
canLeaveOut: boolean,
canAddStorage: boolean,
offWarning: string | null,
};
export type StorageStepInput = {
target: string | null,
places: Record<string, string>,
restore: string[] | null,
};
export type StorageStepRowData = {
key: string,
name: string,
type: App.Enums.Storage.StorageType,
services: App.Data.Storage.StorageStepServiceData[],
canBring: boolean,
};
export type StorageStepServiceData = {
id: string,
name: string,
logo: string,
volumes: string[],
bytes: number | null,
empty: boolean,
place: string | null,
refusal: string | null,
};
export type StorageSuggestionData = {
instanceId: string,
service: string,
kind: App.Enums.Storage.StorageSuggestionKind,
title: string,
text: string,
serverId: string,
target: string | null,
targetName: string | null,
freeAfterBytes: number | null,
volumes: string[] | null,
reclaimableBytes: number | null,
sizeBytes: number | null,
maintenanceHref: string | null,
guide: string | null,
guideProvider: string | null,
unavailable: string | null,
};
export type StorageTargetData = {
place: App.Data.Storage.StoragePlaceData,
suggested: boolean,
recommended: boolean,
current: boolean,
refusal: string | null,
warnings: string[],
needsConfirmation: boolean,
};
export type StorageTestData = {
rating: App.Enums.Storage.StorageSpeedRating | null,
writeMbps: number | null,
readMbps: number | null,
readIops: number | null,
fsyncMs: number | null,
testedAt: string | null,
server: string | null,
};
export type StorageUnknownFolderData = {
name: string,
bytes: number | null,
};
export type TakeoverData = {
id: string,
title: string,
text: string,
canClose: boolean,
};
}
namespace Systems {
export type HandledForYouData = {
status: App.Data.Systems.SystemStatusData,
servers: App.Data.Systems.HandledServerData[],
rows: App.Data.Systems.HandledRowData[],
recoveries: App.Data.Systems.RecoveryStoryData[],
recoveryCount: number,
};
export type HandledLineData = {
tone: App.Enums.StatusTone,
text: string,
href: string | null,
};
export type HandledRowData = {
key: string,
title: string,
sentence: string,
tone: App.Enums.StatusTone,
value: string | null,
unit: string | null,
href: string | null,
action: string | null,
};
export type HandledServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
device: App.Enums.DeviceKind,
roles: App.Enums.ServerRole[],
isControlPlane: boolean,
workloads: number,
href: string,
cpu: App.Data.Systems.HandledLineData | null,
};
export type RecoveryStoryData = {
id: string,
kind: App.Enums.Recoveries.RecoveryStoryKind,
title: string,
outcome: string,
context: string | null,
at: string,
href: string | null,
};
export type SystemStatusData = {
state: App.Enums.Systems.SystemState,
count: number,
items: App.Data.Attention.AttentionItemData[],
};
}
namespace Tasks {
export type AccessPasswordSeal = {
access: string,
};
export type CloneSeal = {
source: App.Data.Services.GitSource,
};
export type EnvSeal = {
deployment: number | null,
keys: string[] | null,
defaults: boolean,
names: string[] | null,
values: Record<string, string> | null,
};
export type SessionKeySeal = {
session: string,
};
export type TaskSeal = {
env: App.Data.Tasks.EnvSeal | null,
cloneToken: App.Data.Tasks.CloneSeal | null,
sourceCloneToken: App.Data.Tasks.CloneSeal | null,
sessionKey: App.Data.Tasks.SessionKeySeal | null,
accessPassword: App.Data.Tasks.AccessPasswordSeal | null,
destination: number | null,
restoreRuntimeEnv: number | null,
databasePassword: number | null,
};
}
namespace Teams {
export type AcceptInvitationData = {
name: string,
password: string,
};
export type ChangeMemberRoleData = {
role: App.Enums.TeamRole,
};
export type ConsoleRecordingData = {
enabled: boolean,
};
export type CreateTeamData = {
name: string,
};
export type InvitationData = {
id: string,
email: string,
role: App.Enums.TeamRole,
invitedBy: string | null,
expiresAt: string,
expired: boolean,
};
export type InvitationPreviewData = {
teamName: string,
email: string,
role: App.Enums.TeamRole,
invitedBy: string | null,
hasAccount: boolean,
};
export type InviteMemberData = {
email: string,
role: App.Enums.TeamRole,
};
export type InviteMembersData = {
role: App.Enums.TeamRole,
email: string | null,
emails: string | null,
};
export type MemberData = {
id: string,
name: string,
email: string,
role: App.Enums.TeamRole,
isCurrentUser: boolean,
canEdit: boolean,
canRemove: boolean,
grants: App.Enums.Permission[],
grantable: App.Enums.Permission[],
twoFactor: boolean | null,
lastSignedInAt: string | null,
};
export type MemberPermissionsData = {
permissions: string[] | null,
};
export type TeamContextData = {
current: App.Data.Teams.TeamData | null,
all: App.Data.Teams.TeamData[],
canCreateTeam: boolean,
canSearchLogs: boolean,
canAddServers: boolean,
canInvite: boolean,
canImport: boolean,
};
export type TeamData = {
id: string,
name: string,
personal: boolean,
role: App.Enums.TeamRole | null,
};
export type TeamSettingsData = {
requireServerApproval: boolean,
productionSecretsMustDiffer: boolean,
previewCloneLimitMb: number | null,
recordConsoleSessions: boolean,
generateDockerfiles: boolean,
};
}
namespace Templates {
export type ServerRoomData = {
server: string,
freeMb: number | null,
largestMb: number | null,
replicaMemoryMb: number,
};
export type TeamTemplateFactsData = {
publicId: string,
source: App.Enums.Templates.TeamTemplateSource,
sourceUrl: string | null,
fetchedAt: string | null,
updatedAt: string | null,
images: App.Data.Templates.TemplateImageData[],
problems: App.Data.Blueprints.BlueprintNote[],
};
export type TeamTemplateInput = {
source: App.Enums.Templates.TeamTemplateSource,
content: string | null,
url: string | null,
};
export type TemplateChangeData = {
kind: 'added' | 'removed' | 'changed',
subject: string,
detail: string | null,
};
export type TemplateCheckData = {
template: App.Data.Templates.TemplateSummaryData | null,
notes: App.Data.Blueprints.BlueprintNote[],
images: App.Data.Templates.TemplateImageData[],
slug: string | null,
replaces: string | null,
url: string | null,
error: string | null,
};
export type TemplateFirstStepData = {
title: string,
text: string | null,
open: string | null,
};
export type TemplateImageData = {
service: string,
image: string,
pinned: boolean,
};
export type TemplateInputData = {
id: string,
label: string,
type: 'text' | 'email' | 'domain' | 'repository',
optional: boolean,
description: string | null,
placeholder: string | null,
};
export type TemplateSignInData = {
user: string,
password: string | null,
passwordVariable: string | null,
};
export type TemplateSummaryData = {
id: string,
name: string,
tagline: string,
description: string,
category: string,
logo: string,
website: string | null,
license: string | null,
inputs: App.Data.Templates.TemplateInputData[],
preview: App.Data.Blueprints.BlueprintPreviewData,
needsRepository: boolean,
notes: string[],
starter: string | null,
signIn: App.Data.Templates.TemplateSignInData | null,
teamTemplate: App.Data.Templates.TeamTemplateFactsData | null,
};
export type TemplateUpdateData = {
changed: boolean,
changes: App.Data.Templates.TemplateChangeData[],
check: App.Data.Templates.TemplateCheckData | null,
sha256: string | null,
error: string | null,
};
export type UseTemplateData = {
name: string | null,
inputs: Record<string, string>,
repository: string | null,
branch: string | null,
deploy: boolean,
};
}
namespace Traces {
export type RequestTraceData = {
receivedAt: string,
requestId: string,
method: string | null,
path: string | null,
protocol: string | null,
status: number,
upstreamStatus: number | null,
origin: App.Enums.Traces.TraceOrigin,
failure: App.Enums.Traces.TraceFailure | null,
edgeTimeUs: number | null,
upstreamTimeUs: number | null,
attempts: number | null,
firewall: App.Data.Traces.TraceFirewallData | null,
edge: App.Data.Traces.TraceServerData,
upstreamServer: App.Data.Traces.TraceServerData | null,
sameServer: boolean,
host: string | null,
service: App.Data.Security.SecurityServiceRefData | null,
dashboard: boolean,
endsAt: App.Enums.Traces.TraceStop,
requestClass: 'success' | 'redirect' | 'clientError' | 'blocked' | 'serverError' | 'upgrade',
summary: string,
logsHref: string | null,
firewallHref: string | null,
allow: App.Data.Security.WafExclusionDraftData | null,
wake: App.Data.Traces.TraceWakeData | null,
bot: App.Enums.Traces.TraceBot | null,
};
export type TraceFindData = {
address: string,
host: string,
path: string,
service: App.Data.Security.SecurityServiceRefData | null,
from: string,
to: string,
around: boolean,
logsHref: string | null,
firewall: App.Data.Traces.TraceFindEventData[],
command: string,
};
export type TraceFindEventData = {
at: string,
action: 'blocked' | 'detected',
method: string,
path: string,
requestId: string,
logsHref: string,
};
export type TraceFirewallData = {
mode: App.Enums.Security.WafMode,
outcome: App.Enums.Traces.TraceFirewallOutcome,
score: number,
rules: App.Data.Security.WafRuleData[],
};
export type TraceQueryData = {
t: string | null,
url: string | null,
at: string | null,
};
export type TraceServerData = {
id: string,
name: string,
status: App.Enums.ServerStatus,
device: App.Data.Servers.DeviceData,
href: string,
};
export type TraceWakeData = {
outcome: App.Enums.Traces.TraceWake,
ms: number,
};
}
namespace Transfers {
export type ChunkReceiptData = {
index: number,
received: number,
chunks: number,
};
export type CopyBackupData = {
snapshot: string,
takenAt: string,
sizeBytes: number | null,
mountPath: string | null,
};
export type CopyInspectionData = {
target: App.Data.Transfers.ImportInspectionData,
source: App.Data.Transfers.ImportInspectionData | null,
};
export type CopyOptionsData = {
serviceName: string,
subject: App.Enums.Transfers.DataSubject,
versionLabel: string | null,
environmentName: string,
environmentKind: App.Enums.EnvironmentKind,
refusal: string | null,
hasDestination: boolean,
sources: App.Data.Transfers.CopySourceData[],
dependents: App.Data.Transfers.DependentServiceData[],
volumes: App.Data.Transfers.TransferVolumeData[],
urls: {
inspect: string,
copies: string,
},
stopEstimate: {
baseSeconds: number,
bytesPerMinute: number,
},
};
export type CopyRunData = {
id: string,
status: App.Enums.Transfers.CopyRunStatus,
subject: App.Enums.Transfers.DataSubject,
sourceEnvironmentName: string,
sourceEnvironmentKind: App.Enums.EnvironmentKind,
targetEnvironmentName: string,
mountPath: string | null,
point: App.Enums.Transfers.CopySourcePoint,
snapshotAt: string | null,
sizeBytes: number | null,
steps: App.Data.Transfers.CopyStepData[],
error: string | null,
actorName: string | null,
createdAt: string | null,
finishedAt: string | null,
cancellable: boolean,
safetySnapshot: string | null,
warnings: string[],
};
export type CopySourceData = {
environmentId: string,
environmentName: string,
environmentKind: App.Enums.EnvironmentKind,
versionLabel: string | null,
backups: App.Data.Transfers.CopyBackupData[],
mountPaths: string[],
refusal: string | null,
backupsReadable: boolean,
noRoom: Record<string, string>,
};
export type CopyStepData = {
key: App.Enums.Transfers.CopyStep,
label: string,
state: App.Enums.Transfers.CopyStepState,
detail: string | null,
};
export type DatabasePreparationData = {
state: 'needed' | 'starting' | 'ready' | 'failed',
serverName: string | null,
message: string | null,
};
export type DependentServiceData = {
id: string,
name: string,
};
export type DownloadLinkData = {
url: string,
expiresAt: string,
};
export type ExportRunData = {
id: string,
subject: App.Enums.Transfers.DataSubject,
source: App.Enums.Transfers.ExportSource,
snapshot: string | null,
volume: App.Data.Transfers.TransferVolumeData | null,
status: App.Enums.Transfers.ExportRunStatus,
fileName: string,
sizeBytes: number,
format: string | null,
compressed: boolean,
error: string | null,
createdAt: string | null,
readyAt: string | null,
expiresAt: string | null,
details: string | null,
};
export type ImportFormatData = {
formats: string,
urlExample: string,
objects: string,
};
export type ImportInspectionData = {
id: string,
status: unknown,
empty: boolean | null,
tables: number | null,
keys: number | null,
sizeBytes: number | null,
serverVersion: string | null,
rootUid: number | null,
rootGid: number | null,
sourceVersion: string | null,
error: string | null,
sourceKeys: number | null,
};
export type ImportResultData = {
tables: number,
keys: number,
sourceKeys: number,
files: number,
sizeBytes: number,
serverVersion: string | null,
sourceVersion: string | null,
format: string | null,
warnings: string[],
durationMs: number,
};
export type ImportRunData = {
id: string,
subject: App.Enums.Transfers.DataSubject,
status: App.Enums.Transfers.ImportRunStatus,
sourceKind: App.Enums.Transfers.ImportSourceKind,
sourceLabel: string,
replace: boolean,
stopDependents: boolean,
volume: App.Data.Transfers.TransferVolumeData | null,
step: string | null,
result: App.Data.Transfers.ImportResultData | null,
error: string | null,
createdAt: string | null,
startedAt: string | null,
finishedAt: string | null,
finished: boolean,
safetySnapshot: boolean,
transferId: string | null,
waitingFor: string[],
waitingOn: string | null,
details: string | null,
};
export type ServiceTransfersData = {
serviceInstanceId: string,
serviceName: string,
confirmationText: string,
subject: App.Enums.Transfers.DataSubject | null,
engine: string | null,
engineLabel: string | null,
engineVersion: string | null,
importSupported: boolean,
unavailableReason: string | null,
canImport: boolean,
canExport: boolean,
hasDestination: boolean,
volumes: App.Data.Transfers.TransferVolumeData[],
dependents: App.Data.Transfers.DependentServiceData[],
imports: App.Data.Transfers.ImportRunData[],
exports: App.Data.Transfers.ExportRunData[],
urls: {
self: string,
transfers: string,
inspect: string,
imports: string,
exports: string,
prepare: string,
copyOptions: string,
},
chunkBytes: number,
maxBytes: number,
preparation: App.Data.Transfers.DatabasePreparationData | null,
importFormat: App.Data.Transfers.ImportFormatData | null,
copies: App.Data.Transfers.CopyRunData[],
canCopy: boolean,
};
export type TransferData = {
id: string,
purpose: App.Enums.Transfers.TransferPurpose,
direction: App.Enums.Transfers.TransferDirection,
status: App.Enums.Transfers.TransferStatus,
fileName: string,
sizeBytes: number,
chunkBytes: number,
chunks: number,
receivedChunks: number[],
format: string | null,
compressed: boolean,
sourceVersion: string | null,
detail: string | null,
error: string | null,
createdAt: string | null,
expiresAt: string | null,
entries: string[],
topFolder: string | null,
};
export type TransferSniffData = {
family: string | null,
serverVersion: string | null,
toolVersion: string | null,
entries: string[],
entriesComplete: boolean,
topFolder: string | null,
mariaDbOnly: boolean,
rdbVersion: number | null,
};
export type TransferVolumeData = {
id: string,
mountPath: string,
};
namespace Inputs {
export type CreateTransferInput = {
purpose: string,
fileName: string,
sizeBytes: number,
volume: string | null,
};
export type InspectCopyInput = {
source: string | null,
volume: string | null,
};
export type InspectImportInput = {
volume: string | null,
sourceUrl: string | null,
};
export type OwnerInput = {
uid: number,
gid: number,
};
export type StartCopyInput = {
source: string,
point: App.Enums.Transfers.CopySourcePoint,
snapshot: string | null,
volume: string | null,
confirmation: string | null,
replaceProduction: boolean,
};
export type StartExportInput = {
volume: string | null,
snapshot: string | null,
};
export type StartImportInput = {
transfer: string | null,
sourceUrl: string | null,
replace: boolean,
stopDependents: boolean,
confirmation: string | null,
volume: string | null,
stripComponents: number,
owner: App.Data.Transfers.Inputs.OwnerInput | null,
};
}
}
namespace Updates {
export type ControlPlaneUpdateData = {
id: string,
fromVersion: string,
toVersion: string,
status: App.Enums.Updates.ControlPlaneUpdateStatus,
skipBackup: boolean,
updateServers: boolean,
automatic: boolean,
backupStatus: App.Enums.Backups.BackupRunStatus | null,
backupFinishedAt: string | null,
existingBackup: boolean,
fleetUpdateId: string | null,
progress: string | null,
error: string | null,
createdAt: string | null,
startedAt: string | null,
finishedAt: string | null,
lastActivityAt: string | null,
stalled: boolean,
backupBytes: number | null,
backupAttempts: number,
canCancel: boolean,
};
export type FleetServerData = {
id: string,
name: string,
roles: string[],
status: App.Enums.ServerStatus,
isControlPlane: boolean,
daemonVersion: string | null,
protocolVersion: string | null,
outdated: boolean,
newer: boolean,
compatible: boolean,
};
export type FleetUpdateData = {
id: string,
toVersion: string,
status: App.Enums.Updates.FleetUpdateStatus,
error: string | null,
steps: App.Data.Updates.FleetUpdateStepData[],
createdAt: string | null,
finishedAt: string | null,
};
export type FleetUpdateStepData = {
position: number,
server: string | null,
serverName: string,
fromVersion: string | null,
status: App.Enums.Updates.FleetUpdateStepStatus,
progress: string | null,
error: string | null,
};
export type PreUpgradeBackupData = {
id: string,
status: App.Enums.Backups.BackupRunStatus,
startedAt: string | null,
finishedAt: string | null,
sizeBytes: number | null,
};
export type ReleaseCheckData = {
currentVersion: string,
channel: string,
available: App.Data.Updates.ReleaseData | null,
checkedAt: string | null,
error: string | null,
};
export type ReleaseData = {
version: string,
tag: string,
name: string,
notes: string,
url: string,
publishedAt: string | null,
prerelease: boolean,
dashboardImage: string | null,
daemonImage: string | null,
cannotInstallReason: string | null,
installerCommand: string,
};
export type StartControlPlaneUpdateInput = {
version: string,
skipBackup: boolean,
updateServers: boolean,
backupRunId: string | null,
retryOf: string | null,
};
export type UpdatePreferencesData = {
channel: string,
autoUpdate: boolean,
canAutoUpdate: boolean,
windowStart: number,
windowEnd: number,
timezone: string,
};
export type UpdatePreferencesInput = {
channel: string,
autoUpdate: boolean,
};
}
namespace Variables {
export type ConnectableDatabaseData = {
id: string,
name: string,
};
export type EnvImportData = {
content: string,
only: string[] | null,
types: Record<string | number, string>,
};
export type EnvironmentOptionData = {
id: string,
name: string,
kind: App.Enums.EnvironmentKind,
};
export type ImportPreviewData = {
entries: App.Data.Variables.ImportPreviewEntryData[],
errors: {
line: number,
message: string,
}[],
warnings: {
line: number,
message: string,
}[],
};
export type ImportPreviewEntryData = {
key: string,
line: number,
suggestedType: App.Enums.VariableType,
browserInlined: boolean,
status: string,
existingSecret: boolean,
};
export type ImportResult = {
created: string[],
updated: string[],
warnings: {
line: number,
message: string,
}[],
};
export type RawEditResult = {
created: string[],
updated: string[],
removed: string[],
warnings: {
line: number,
message: string,
}[],
};
export type RawVariablesData = {
content: string | null,
};
export type ReferenceFixData = {
expression: string,
suggestions: string[],
};
export type ReferenceScopeData = {
scope: string | null,
label: string,
keys: string[],
};
export type ServiceVariablesData = {
serviceSlug: string,
environmentId: string,
variables: App.Data.Variables.VariableRowData[],
shared: App.Data.Variables.SharedVariableRowData[],
system: App.Data.Variables.SystemVariableData[],
scopes: App.Data.Variables.ReferenceScopeData[],
environments: App.Data.Variables.EnvironmentOptionData[],
canWrite: boolean,
secretPlaceholder: string,
usedBy: string[],
databases: App.Data.Variables.ConnectableDatabaseData[],
};
export type SharedVariableRowData = {
id: string,
key: string,
type: App.Enums.VariableType,
value: string | null,
preview: string | null,
errors: string[],
used: boolean,
exposure: App.Enums.VariableExposure,
exposureOverridden: boolean,
browserInlined: boolean,
targets: App.Data.Variables.VariableTargetChipData[],
canEdit: boolean,
};
export type SharedVariableUsageData = {
used: boolean,
};
export type SystemVariableData = {
key: string,
value: string,
note: string | null,
overridden: boolean,
removedNextDeploy: boolean,
};
export type VariableInput = {
key: string,
value: string,
type: App.Enums.VariableType,
targets: App.Data.Variables.VariableTargetData[],
exposureOverride: App.Enums.VariableExposure | null,
};
export type VariableRowData = {
id: string,
key: string,
type: App.Enums.VariableType,
value: string | null,
exposure: App.Enums.VariableExposure,
exposureOverridden: boolean,
browserInlined: boolean,
generated: boolean,
references: string[],
preview: string | null,
errors: string[],
connection: string | null,
overridden: boolean,
targets: App.Data.Variables.VariableTargetChipData[],
canEdit: boolean,
canReveal: boolean,
managedByFile: boolean,
inheritedFrom: string | null,
fixes: App.Data.Variables.ReferenceFixData[],
notLive: boolean,
};
export type VariableTargetChipData = {
environmentId: string | null,
label: string,
allPreviews: boolean,
branchPattern: string | null,
};
export type VariableTargetData = {
environmentId: string | null,
allPreviews: boolean,
branchPattern: string | null,
};
export type VariableTargetRow = {
environmentId: number | null,
allPreviews: boolean,
branchPattern: string | null,
};
export type VariableUpdate = {
key?: string,
value?: string,
type?: App.Enums.VariableType,
targets?: App.Data.Variables.VariableTargetData[],
exposureOverride?: App.Enums.VariableExposure | null,
onlyEnvironment?: string,
};
}
}
namespace Drivers {
namespace DatabaseEngines {
export type ConnectionPart = 'url' | 'host' | 'port' | 'native_port' | 'user' | 'password' | 'database';
export type DatabaseEngineCategory = 'relational' | 'key_value' | 'document' | 'analytics' | 'search';
}
}
namespace Enums {
export type ActorType = 'user' | 'server' | 'system';
export type AdvisoryLock = 'audit_chain' | 'client_ca' | 'mesh_ports' | 'subnets';
export type AnalyticsRange = '1h' | '24h' | '7d' | '30d';
export type AnalyticsView = 'traffic' | 'resources';
export type ApiAbility = 'read' | 'deploy' | 'env:read' | 'env:write' | 'secrets:read' | 'domains:write' | 'data:transfer' | 'run' | 'fix' | 'update' | 'projects:import' | 'databases:connect';
export type ApiTokenClient = 'dashboard' | 'cli' | 'mcp' | 'robot';
export type AuditAction = 'instance.setup_token_created' | 'instance.owner_created' | 'instance.team_claimed' | 'instance.owner_two_factor_reset' | 'team.created' | 'team.member_invited' | 'team.invitation_revoked' | 'team.invitation_accepted' | 'team.member_role_changed' | 'team.member_removed' | 'instance.signing_key_created' | 'server.enrollment_created' | 'server.enrollment_canceled' | 'server.enrolled' | 'server.approved' | 'server.revoked' | 'server.volume_deletion_confirmed' | 'instance.mesh_enabled' | 'instance.mesh_own_tailscale_configured' | 'server.mesh_node_removed' | 'server.mesh_rejoin_started' | 'project.created' | 'project.imported' | 'project.deleted' | 'project.renamed' | 'project.secrets_policy_changed' | 'project.icon_changed' | 'environment.created' | 'environment.deployed' | 'environment.changes_discarded' | 'environment.updated' | 'environment.deleted' | 'environment.reverted' | 'environment.changes_promoted' | 'environment.auto_deploy_resumed' | 'deployment.promoted' | 'service.created' | 'service.removed' | 'service.renamed' | 'variable.created' | 'variable.updated' | 'variable.deleted' | 'variable.imported' | 'variable.secret_revealed' | 'connection.created' | 'connection.deleted' | 'domain.added' | 'domain.removed' | 'domain.www_redirect_changed' | 'instance.apps_domain_changed' | 'instance.dashboard_domain_started' | 'instance.dashboard_domain_cancelled' | 'instance.dashboard_domain_switched' | 'instance.dashboard_domain_reverted' | 'instance.dashboard_domain_reset' | 'deployment.rolled_back' | 'deployment.redeployed' | 'deployment.cancelled' | 'deployment.checks_skipped' | 'variable.raw_edited' | 'github.app_created' | 'github.app_disconnected' | 'github.installation_linked' | 'git.connection_created' | 'git.connection_authorized' | 'git.connection_disconnected' | 'git.connection_private_network_allowed' | 'git.host_keys_confirmed' | 'git.webhook_secret_revealed' | 'backup.destination_created' | 'backup.destination_updated' | 'backup.destination_deleted' | 'backup.destination_private_network_allowed' | 'backup.repository_password_revealed' | 'backup.schedule_updated' | 'backup.started' | 'backup.restore_started' | 'data.import_started' | 'data.import_finished' | 'data.import_cancelled' | 'data.import_source_checked' | 'data.import_prepared' | 'data.export_started' | 'data.export_downloaded' | 'data.copy_started' | 'data.copy_finished' | 'data.copy_cancelled' | 'database.upgrade_started' | 'database.upgrade_finished' | 'database.upgrade_cancelled' | 'database.upgrade_rolled_back' | 'database.upgrade_kept' | 'database.maintenance_started' | 'database.maintenance_cancelled' | 'database.password_change_started' | 'database.password_change_continued' | 'database.password_change_finished' | 'backup.restore_swapped' | 'backup.volume_updated' | 'backup.final_backup_skipped' | 'backup.point_in_time_updated' | 'backup.verification_started' | 'service.volume_added' | 'service.volume_changed' | 'service.volume_removed' | 'service.volume_attached' | 'service.volume_detached' | 'service.image_changed' | 'service.buckets_changed' | 'service.storage_moved' | 'service.storage_changed' | 'storage.created' | 'storage.formatted' | 'storage.adopted' | 'storage.renamed' | 'storage.tested' | 'storage.detached' | 'storage.attached' | 'storage.removed' | 'storage.shared_confirmed' | 'storage.takeover_confirmed' | 'storage.taken_over_stopped' | 'storage.takeover_closed' | 'volume.shared_across_servers' | 'volume.kept_on_one_server' | 'storage.copy_deleted' | 'storage.network_added' | 'storage.address_changed' | 'storage.public_confirmed' | 'storage.server_disconnected' | 'service.data_move_started' | 'service.data_move_cancelled' | 'service.data_move_downtime_accepted' | 'service.data_move_finished' | 'service.data_move_failed' | 'service.data_move_reverted' | 'service.bucket_copy_added' | 'service.bucket_copy_removed' | 'service.bucket_copy_deletes_approved' | 'service.bucket_copy_used' | 'service.external_values_saved' | 'service.external_checked' | 'service.external_previews_changed' | 'service.external_from_variables' | 'service.stopped' | 'service.started' | 'service.restarted' | 'service.hibernation_changed' | 'service.woken' | 'service.hibernated' | 'server.replaced' | 'instance.recovery_finished' | 'recovery.data_chosen' | 'backup.recovery_passphrase_set' | 'backup.recovery_kit_downloaded' | 'backup.recovery_kit_confirmed' | 'preview.settings_updated' | 'preview.strategy_changed' | 'preview.approved' | 'preview.destroyed' | 'preview.share_link_created' | 'preview.share_link_revoked' | 'preview.bypass_rotated' | 'instance.update_started' | 'instance.update_finished' | 'instance.fleet_update_started' | 'instance.fleet_update_finished' | 'instance.update_preferences_changed' | 'instance.site_previews_changed' | 'instance.dns_provider_changed' | 'server.shared_edge_changed' | 'domain.hsts_changed' | 'domain.routing_changed' | 'environment.protection_changed' | 'instance.registry_storage_configured' | 'instance.registry_storage_private_network_allowed' | 'instance.registry_storage_removed' | 'instance.registry_config_written' | 'server.settings_updated' | 'server.roles_updated' | 'server.public_entry_moved' | 'server.appearance_updated' | 'server.replicas_rescheduled' | 'service.degraded' | 'session.console_started' | 'session.console_ended' | 'session.data_started' | 'session.data_ended' | 'session.recovery_started' | 'session.recovery_ended' | 'database.statement_executed' | 'session.recording_viewed' | 'team.console_recording_changed' | 'team.member_permissions_changed' | 'api_token.created' | 'api_token.revoked' | 'api_token.cli_login_approved' | 'api_token.cli_login_denied' | 'api_token.app_sign_in_approved' | 'api_token.app_sign_in_denied' | 'robot_token.created' | 'robot_token.rotated' | 'robot_token.revoked' | 'deploy_hook.created' | 'deploy_hook.revoked' | 'deploy_hook.called' | 'variable.env_exported' | 'deployment.requested' | 'alerts.channel_created' | 'alerts.channel_updated' | 'alerts.channel_deleted' | 'audit.sink_created' | 'audit.sink_updated' | 'audit.sink_deleted' | 'alerts.rules_updated' | 'config_file.applied' | 'config_file.invalid' | 'config_file.exported' | 'config_file.settings_updated' | 'instance.email_settings_updated' | 'instance.email_settings_removed' | 'ai_provider.updated' | 'team.dockerfile_generation_changed' | 'dockerfile_generation.started' | 'dockerfile_generation.used' | 'dockerfile_generation.pull_request_opened' | 'instance.client_certificates_changed' | 'server.client_certificate_issued' | 'server.client_certificates_revoked' | 'server.client_certificate_reissue_allowed' | 'server.move_started' | 'server.move_item_finished' | 'server.move_item_retried' | 'server.move_item_stopped' | 'server.move_cancelled' | 'server.move_completed' | 'instance.control_plane_move_started' | 'instance.control_plane_move_claimed' | 'instance.control_plane_move_approved' | 'instance.control_plane_move_cancelled' | 'instance.control_plane_handover_started' | 'instance.control_plane_handover_aborted' | 'instance.control_plane_handed_over' | 'instance.control_plane_taken_over' | 'instance.control_plane_move_finished' | 'access.ssh_started' | 'access.ssh_ended' | 'access.database_started' | 'access.database_ended' | 'access.volume_started' | 'access.volume_ended' | 'access.connected' | 'access.auth_failed' | 'access.locked' | 'waf.mode_changed' | 'waf.paranoia_changed' | 'waf.inspect_body_changed' | 'waf.exclusion_added' | 'waf.exclusion_removed' | 'security.finding_dismissed' | 'security.finding_reopened' | 'security.investigation_started' | 'instance.security_sources_changed' | 'security.updates_changed' | 'account.email_changed' | 'account.password_changed' | 'account.email_change_requested' | 'account.password_reset' | 'account.address_proven' | 'account.two_factor_enabled' | 'account.two_factor_disabled' | 'account.recovery_codes_regenerated' | 'account.passkey_added' | 'account.passkey_removed' | 'account.sign_in_link_issued' | 'registry.credential_created' | 'registry.credential_updated' | 'registry.credential_deleted' | 'command.started' | 'command.finished' | 'command.cancelled' | 'app_update.started' | 'app_update.cancelled' | 'app_update.auto_changed' | 'import.source_connected' | 'import.source_removed' | 'import.started' | 'import.finished' | 'import.cancelled' | 'import.item_skipped' | 'import.foreign_volume_copied' | 'template.added' | 'template.replaced' | 'template.updated' | 'template.removed' | 'server.ingress_switched' | 'server.ingress_switched_back' | 'server.ingress_switch_blocked' | 'dns.connection_saved' | 'dns.connection_removed' | 'domain.dns_records_applied';
export type BlueprintNoteKind = 'translated' | 'ignored' | 'refused' | 'warning';
export type BuildCacheScope = 'lasting' | 'preview' | 'fork';
export type CanvasEdgeType = 'connection' | 'process' | 'inherited';
export type CertFailureKind = 'rate_limited' | 'dns_mismatch' | 'caa' | 'timeout' | 'dns_provider' | 'other';
export type CertStatus = 'issued' | 'pending' | 'failed';
export type ChangeEffect = 'none' | 'route' | 'restart' | 'rebuild' | 'new' | 'remove';
export type ChangeKind = 'added' | 'removed' | 'changed';
export type CheckGateState = 'waiting' | 'passed' | 'none' | 'unsupported' | 'skipped' | 'failed' | 'timed_out';
export type CliLoginStatus = 'pending' | 'approved' | 'denied' | 'consumed';
export type ClientCertificateMode = 'off' | 'verify' | 'require';
export type ConnectionMode = 'private' | 'public';
export type ConnectionStyle = 'url' | 'laravel' | 'parts' | 'next-cache' | 'api' | 'smtp';
export type CronRequestMethod = 'GET' | 'POST';
export type DaemonFeature = 'linkProbe' | 'shipLogs' | 'pointInTime' | 'verifyRestore' | 'stopSpec' | 'consoleSessions' | 'dataSessions' | 'controlPlaneUrl' | 'gitProviders' | 'generatedDockerfile' | 'mongoClickhouse' | 'dnsProviders' | 'cronSchedule' | 'clientCertificates' | 'dataTransfer' | 'projectImports' | 'preparedVolumes' | 'requestAnalytics' | 'remoteAccessSsh' | 'remoteAccessDatabase' | 'remoteAccessVolume' | 'inventory' | 'containerInspection' | 'waf' | 'wafUninspectedBodies' | 'configFiles' | 'serviceStop' | 'phpExtensions' | 'sharedVolumes' | 'probeHost' | 'livenessRestart' | 'volumeInitOwner' | 'releaseMounts' | 'recoverySessions' | 'watchdog' | 'cleanupTask' | 'certificateRetry' | 'requestTrace' | 'commandRuns' | 'hibernation' | 'routeRules' | 'cronTimeout' | 'buildOptions' | 'runtimeOptions' | 'probePort' | 'meshExtraPorts' | 'cronRequest' | 'securityPatches' | 'redisImports' | 'supabaseImports' | 'bucketService' | 'objectCopy' | 'hostInspection' | 'ingressStandby' | 'importRelay' | 'foreignVolumeCopy' | 'finalCopy' | 'rateLimit' | 'cloudflareTrust' | 'dbUpgrade' | 'edgeStatic' | 'objectCopyBackings' | 'botCheck' | 'bucketMirror' | 'meilisearch' | 'hardeningStatus' | 'buildCacheScopes' | 'backupEndpointCheck' | 'hostSteal' | 'serverTest' | 'systemUsage' | 'dbMaintenance' | 'dbPassword' | 'dbConnections' | 'accessRate' | 'schemaCounts' | 'screenshot' | 'storage' | 'storageClaims' | 'networkStorage' | 'streamTransfer' | 'edgeAssets';
export type DaemonNudge = 'state.changed' | 'task.available' | 'logs.requested' | 'task.cancelled';
export type DaemonTaskPurpose = 'release' | 'seed' | 'sanitize' | 'dockerfile_check' | 'command' | 'move_image' | 'cp_update' | 'fleet_update' | 'console' | 'data' | 'recovery' | 'access_ssh' | 'access_database' | 'access_volume' | 'log_tail' | 'database_upgrade';
export type DaemonTaskStatus = 'pending' | 'leased' | 'succeeded' | 'failed' | 'cancelled';
export type DaemonTaskType = 'build' | 'plan' | 'run_once' | 'backup' | 'restore' | 'backup_maintenance' | 'logs' | 'self_update' | 'backup_snapshots' | 'verify_restore' | 'session' | 'db_import' | 'volume_import' | 'db_export' | 'volume_export' | 'access' | 'inventory' | 'inspect_container' | 'cleanup' | 'cert_retry' | 'hibernation' | 'cron_request' | 'object_copy' | 'host_inspection' | 'server_test' | 'db_maintenance' | 'db_password' | 'screenshot' | 'storage_setup' | 'volume_copy';
export type DashboardDomainStatus = 'pending' | 'ready' | 'active' | 'cancelled' | 'reverted';
export type DatabaseEngine = 'postgres' | 'mysql' | 'mariadb' | 'redis' | 'valkey' | 'mongodb' | 'clickhouse' | 'meilisearch';
export type DatabaseFlavour = 'pgvector' | 'postgis' | 'cache';
export type DeploymentFailureClass = 'plan_error' | 'build_error' | 'build_timeout' | 'transient' | 'release_error' | 'runtime_error' | 'port_mismatch' | 'health_timeout' | 'config_error' | 'placement_error';
export type DeploymentFilter = 'in_progress' | 'queued' | 'ready' | 'active' | 'failed' | 'cancelled' | 'superseded';
export type DeploymentPurpose = 'release' | 'prebuild' | 'prepare_import' | 'database_upgrade';
export type DeploymentStatus = 'queued' | 'building' | 'releasing' | 'rolling_out' | 'health_checking' | 'ready' | 'routing' | 'active' | 'failed' | 'cancelled' | 'superseded';
export type DeploymentStepName = 'plan' | 'build' | 'release' | 'rollout' | 'health' | 'route' | 'cleanup';
export type DeploymentStepStatus = 'running' | 'succeeded' | 'failed' | 'skipped';
export type DeploymentTrigger = 'push' | 'pr' | 'tag' | 'manual' | 'rollback' | 'promote' | 'config' | 'api' | 'restart' | 'start' | 'update' | 'security_update';
export type DeviceKind = 'cloud' | 'dedicated' | 'tower' | 'minipc' | 'compact' | 'sbc' | 'nas' | 'laptop' | 'vm' | 'unknown';
export type DnsProvider = 'cloudflare' | 'hetzner' | 'route53' | 'digitalocean' | 'porkbun' | 'desec' | 'gandi' | 'ovh' | 'netcup';
export type DomainKind = 'generated' | 'custom' | 'deployment';
export type EnvAliasSource = 'DOMAIN' | 'DOMAINS' | 'PUBLIC_URL' | 'PUBLIC_URLS' | 'PORT' | 'ALLOWED_HOSTS_LIST' | 'TRUSTED_PROXY_CIDRS' | 'TRUSTED_PROXY_ADDRESSES';
export type EnvironmentKind = 'production' | 'persistent' | 'preview';
export type FailureFixAction = 'set_port' | 'raise_health_timeout' | 'add_variable' | 'generate_dockerfile' | 'use_tcp_healthcheck' | 'accept_4xx' | 'add_capabilities' | 'fix_volume_owner' | 'free_disk' | 'provide_secrets' | 'short_gap' | 'open_setting' | 'set_root_directory';
export type FailureFixOutcome = 'deploying' | 'staged' | 'freeing_disk';
export type FeatureDowngrade = 'drop_field' | 'drop_item' | 'render_without';
export type HealthCheckState = 'ok' | 'warning' | 'critical' | 'unknown';
export type HealthcheckType = 'http' | 'tcp' | 'none';
export type HoldKind = 'restore' | 'import' | 'move' | 'upgrade' | 'storage_move' | 'volume_doubt' | 'storage_address';
export type HostingProvider = 'hetzner' | 'digitalocean' | 'aws' | 'gcp' | 'azure' | 'linode' | 'vultr' | 'ovh' | 'scaleway' | 'oracle' | 'upcloud' | 'exoscale';
export type IngressCredentialPurpose = 'dns_token' | 'storage_key' | 'storage_password';
export type IngressFailureReason = 'port_in_use' | 'config_refused' | 'image' | 'not_running' | 'other';
export type LogLineLevel = 'error' | 'warning' | 'info' | 'debug';
export type LogLineSource = 'build' | 'runtime';
export type LogRange = '15m' | '1h' | '24h' | '7d' | '30d';
export type LogSourceKind = 'task' | 'deployment' | 'workload';
export type LogStream = 'stdout' | 'stderr' | 'system';
export type MetricRange = '1h' | '6h' | '24h' | '7d' | '30d' | '90d' | '1y';
export type NodeStateField = 'system.linkProbe' | 'system.controlPlane' | 'routes[].clientAuth' | 'routes[].waf' | 'routes[].waf.uninspectedBodies' | 'routes[].stopped' | 'volumes[]' | 'volumes[].service' | 'workloads[].shipLogs' | 'workloads[].files' | 'workloads[].schedule' | 'workloads[].schedule.timeoutSeconds' | 'workloads[].stop' | 'workloads[].walArchive' | 'ingress.dns.provider' | 'system.watchdog' | 'workloads[].health.host' | 'workloads[].health.restartAfter' | 'workloads[].mounts[].initOwner' | 'ingress.trace' | 'routes[].service' | 'routes[].upstreams[].server' | 'hibernation' | 'routes[].redirect' | 'routes[].paths' | 'routes[].paths[].service' | 'routes[].paths[].upstreams[].server' | 'routes[].allowFrom' | 'routes[].protection.except' | 'workloads[].shmSizeMb' | 'workloads[].tmpfs' | 'workloads[].user' | 'workloads[].health.port' | 'workloads[].publishOnMesh.extra' | 'cronRequests' | 'cronRequests[].schedule.timeoutSeconds' | 'workloads[].buckets' | 'system.caddy.ingress' | 'routes[].maintenance' | 'routes[].rateLimit' | 'staticSites' | 'routes[].static' | 'routes[].assets' | 'routes[].paths[].static' | 'routes[].botCheck' | 'ingress.botCheck' | 'bucketMirrors' | 'workloads[].meilisearch' | 'storages' | 'volumes[].storage' | 'deleteVolumes[].storage' | 'deleteVolumes[].copy' | 'volumes[].claim' | 'goneServers' | 'takenOver' | 'storages[].host' | 'storages[].port' | 'storages[].exportPath' | 'storages[].nfsVersion' | 'storages[].allowPublic';
export type NodeStatusReason = 'removal_staged' | 'disabled' | 'stopped' | 'paused' | 'moving' | 'waiting_for_storage' | 'deploying' | 'queued' | 'deploy_failed' | 'last_deploy_failed' | 'not_deployed' | 'server_down' | 'server_unreachable' | 'degraded' | 'crashed' | 'unhealthy' | 'not_running' | 'starting' | 'hibernating' | 'waking' | 'wake_refused' | 'live' | 'running' | 'at_provider' | 'external' | 'external_missing' | 'external_check_failed' | 'external_left_out' | 'no_services' | 'services_failed' | 'services_need_attention' | 'partly_running';
export type Permission = 'team.manage' | 'servers.manage' | 'members.manage' | 'projects.manage' | 'projects.import' | 'deployments.create' | 'variables.write' | 'secrets.reveal' | 'secrets.reveal_non_production' | 'containers.exec' | 'databases.query' | 'exposure.manage' | 'resources.view' | 'backups.manage' | 'alerts.manage';
export type PlacementIssueKind = 'stateful_server_down' | 'unplaceable';
export type PlacementStrategy = 'spread' | 'pack';
export type PlanPreviewStatus = 'ready' | 'pending' | 'failed' | 'unavailable';
export type PortHint = 'loopback_only' | 'no_port' | 'wrong_port';
export type PreviewStrategy = 'new_empty' | 'clone' | 'share';
export type ProbeHint = 'host_not_allowed';
export type ProbeState = 'starting' | 'passing' | 'failing';
export type ProjectIconMode = 'automatic' | 'uploaded' | 'none';
export type ProjectSettingsSection = 'general' | 'environments' | 'previews' | 'config-file' | 'logs' | 'danger';
export type PromotionClass = 'structural' | 'environment_specific' | 'never';
export type PromotionEntryType = 'service' | 'field' | 'variable' | 'shared_variable' | 'shared_usage' | 'volume' | 'connection' | 'triggers';
export type PromotionKind = 'created' | 'promoted';
export type ReplacedServiceKind = 'stateful' | 'stateless';
export type ReplacedServiceStatus = 'pending' | 'deploying' | 'restoring' | 'restored' | 'done' | 'running' | 'failed' | 'gone' | 'left_out';
export type ServerReplacementStatus = 'running' | 'completed' | 'failed';
export type ServerRole = 'edge' | 'runtime' | 'build' | 'registry';
export type ServerStatus = 'pending_approval' | 'online' | 'unreachable' | 'offline' | 'revoked';
export type ServerTab = 'overview' | 'resources' | 'network' | 'settings';
export type ServiceKind = 'app' | 'image' | 'database' | 'worker' | 'cron' | 'bucket' | 'external';
export type ServicePanelTab = 'deployments' | 'logs' | 'variables' | 'commands' | 'console' | 'data' | 'settings';
export type ServicePlanStatus = 'planning' | 'ready' | 'failed';
export type ServiceRemedy = 'start' | 'start_containers' | 'restart' | 'retry_deploy' | 'wake';
export type ServiceSettingsSection = 'general' | 'source' | 'variables' | 'build' | 'deploy' | 'hibernation' | 'schedule' | 'domains' | 'networking' | 'firewall' | 'scaling' | 'volumes' | 'backups' | 'maintenance' | 'advanced' | 'danger';
export type ServiceSourceType = 'git' | 'image' | 'database' | 'bucket' | 'external';
export type ShortGapPolicy = 'ask' | 'allow' | 'never';
export type SigningKeyStatus = 'active' | 'retired';
export type SitePreviewSource = 'capture' | 'og_image' | 'icon';
export type StatusTone = 'active' | 'progress' | 'failed' | 'warning' | 'idle' | 'staged';
export type StorageEngine = 'versitygw';
export type SystemComponent = 'web_traffic' | 'builds' | 'private_network' | 'registry' | 'dashboard' | 'dashboard_database' | 'dashboard_cache' | 'server' | 'tasks';
export type TaskBackedAccessStatus = 'pending' | 'open' | 'ended';
export type TaskFailureClass = 'plan_error' | 'build_error' | 'transient' | 'clone_error' | 'config_error' | 'timeout' | 'internal_error' | 'archive_unusable';
export type TeamRole = 'owner' | 'admin' | 'developer' | 'viewer';
export type ToastType = 'success' | 'info' | 'warning' | 'error';
export type TokenScopeLevel = 'team' | 'project' | 'service' | 'own';
export type TrafficReadinessReason = 'no_address' | 'not_serving' | 'waiting';
export type VariableExposure = 'runtime' | 'build' | 'both';
export type VariableLayer = 'environment' | 'branch';
export type VariableType = 'config' | 'secret';
export type VolumeRetirementStatus = 'retained' | 'requested' | 'deleted';
export type WithheldReason = 'not_requested' | 'token' | 'role' | 'production' | 'used_in_production';
export type WorkloadCapability = 'CHOWN' | 'DAC_OVERRIDE' | 'FOWNER' | 'NET_BIND_SERVICE' | 'SETGID' | 'SETUID';
export type WorkloadEventKind = 'created' | 'create_failed' | 'started' | 'exited' | 'restarted' | 'health_passing' | 'health_failing' | 'stopped' | 'removed';
export type WorkloadEventReason = 'drained' | 'not_desired' | 'spec_changed' | 'duplicate' | 'port_not_bound' | 'health' | 'hibernated' | 'timed_out' | 'data_load' | 'taken_over';
export type WorkloadFailureCode = 'command_not_found' | 'not_executable' | 'wrong_platform' | 'mount_failed' | 'invalid_user' | 'image_not_found' | 'unauthorized' | 'rate_limited' | 'network' | 'no_space' | 'storage_missing' | 'storage_mismatch' | 'storage_claimed' | 'other';
export type WorkloadIssueKind = 'crash_loop' | 'loopback_only' | 'wrong_port' | 'unresponsive' | 'bucket_setup' | 'search_keys';
export type WorkloadPhase = 'pending' | 'pulling' | 'starting' | 'running' | 'healthy' | 'unhealthy' | 'draining' | 'exited' | 'failed' | 'removed' | 'hibernating';
export type WorkloadRole = 'serving' | 'draining';
namespace Alerts {
export type AlertChannelKind = 'email' | 'slack' | 'discord' | 'webhook';
export type AlertDeliveryEvent = 'fired' | 'repeated' | 'resolved' | 'test' | 'live' | 'rolled_back' | 'preview_ready' | 'import_finished' | 'import_needs_you';
export type AlertDeliveryStatus = 'pending' | 'sent' | 'failed';
export type AlertKind = 'unhealthy' | 'restarting' | 'rolled_back' | 'copy_behind' | 'deletions_held';
export type AlertRule = 'deploy_failed' | 'service_unhealthy' | 'error_rate_high' | 'server_offline' | 'cpu_high' | 'memory_high' | 'disk_full' | 'disk_filling' | 'storage_missing' | 'storage_conflict' | 'storage_move_waiting' | 'certificate_expiring' | 'backup_failed' | 'connections_high' | 'vulnerability' | 'waf_unavailable' | 'ingress_down' | 'certificate_failed' | 'service_crashed' | 'cron_failed' | 'control_plane_degraded' | 'queue_backlog' | 'update_available' | 'bucket_copy';
export type AlertSeverity = 'warning' | 'critical';
export type AlertStatus = 'firing' | 'resolved';
}
namespace AppUpdates {
export type AppUpdateStatus = 'backing_up' | 'deploying' | 'watching' | 'succeeded' | 'failed' | 'rolled_back' | 'cancelled';
export type AutoUpdateMode = 'off' | 'patch' | 'minor';
export type UpdateCheckStatus = 'current' | 'available' | 'unknown' | 'failed';
export type UpdateKind = 'major' | 'minor' | 'patch' | 'build';
}
namespace Audit {
export type AuditChainProblem = 'edited' | 'broken_link' | 'truncated' | 'forged_checkpoint' | 'checkpoint_mismatch';
export type AuditSinkKind = 'syslog' | 'webhook' | 's3';
export type AuditSinkStatus = 'pending' | 'delivering' | 'failing' | 'paused';
}
namespace Backups {
export type BackupAlertKind = 'backup' | 'backup_verify' | 'backup_overdue' | 'wal_archive';
export type BackupBlocker = 'no_permission' | 'owner_only' | 'no_storage' | 'no_launchroom_storage' | 'storage_removed' | 'storage_needs_https' | 'no_passphrase' | 'kit_not_downloaded' | 'not_deployed' | 'stopped' | 'server_offline' | 'running' | 'nothing_to_back_up';
export type BackupHealth = 'ok' | 'stale' | 'failing' | 'running' | 'none' | 'unconfigured';
export type BackupItemKind = 'control_plane' | 'database' | 'volume';
export type BackupItemState = 'failed' | 'overdue' | 'running' | 'queued' | 'waiting' | 'paused' | 'ok';
export type BackupReason = 'scheduled' | 'manual' | 'pre_upgrade' | 'pre_restore' | 'pre_delete' | 'pre_deploy' | 'pre_move' | 'pre_update';
export type BackupRunPhase = 'queued' | 'waiting' | 'preparing' | 'streaming' | 'finishing' | 'stored';
export type BackupRunStatus = 'pending' | 'running' | 'succeeded' | 'failed';
export type BackupSubject = 'database' | 'volume' | 'control_plane' | 'base_backup';
export type BackupsSummaryState = 'unconfigured' | 'running' | 'attention' | 'waiting' | 'ok';
export type DeletionOutcome = 'deleted' | 'waiting_for_final_backup' | 'blocked' | 'busy';
export type DeletionRequestStatus = 'backing_up' | 'blocked' | 'ready' | 'overridden' | 'completed' | 'cancelled';
export type DestinationErrorKind = 'wrong_credentials' | 'wrong_repository_password' | 'bucket_missing' | 'unreachable' | 'needs_https' | 'other';
export type DestinationScope = 'team' | 'instance';
export type DestinationStatus = 'unverified' | 'checking' | 'ok' | 'failing';
export type FileDetailsMissing = 'unavailable' | 'not_in_backup' | 'not_copied';
export type NotBackedUpReason = 'volume_off' | 'schedule_off' | 'preview' | 'no_schedule';
export type RecoveryKitStep = 'passphrase' | 'download' | 'keep_safe' | 'done';
export type RestoreMode = 'new_service' | 'in_place';
export type RestoreRunStatus = 'waiting_for_safety_backup' | 'waiting_for_target' | 'restoring' | 'succeeded' | 'failed';
export type SnapshotListingStatus = 'pending' | 'ready' | 'failed';
export type SnapshotSource = 'run' | 'repository';
export type VerificationReason = 'scheduled' | 'manual';
export type VerificationStatus = 'pending' | 'running' | 'passed' | 'failed' | 'skipped';
export type VolumeConsistency = 'live' | 'pause';
export type WalArchiveState = 'active' | 'waiting' | 'failing';
}
namespace Buckets {
export type BucketBackingStatus = 'copying' | 'copy_failed' | 'active' | 'returning' | 'return_failed';
export type BucketMirrorState = 'syncing' | 'idle' | 'failing';
export type BucketStandbyStatus = 'copying' | 'active' | 'rejoining';
export type StorageProvider = 'r2' | 's3' | 'b2' | 'hetzner' | 'other';
}
namespace Builds {
export type BuildHintCode = 'railpack-cannot-plan' | 'buildkit-not-ready' | 'buildkit-crash-loop' | 'buildkit-oom' | 'buildkit-userns-restricted' | 'pnpm-outdated-lockfile' | 'npm-ci-lockfile' | 'yarn-frozen-lockfile' | 'node-gyp-toolchain' | 'missing-module' | 'php-extension' | 'django-improperly-configured' | 'python-module-not-found' | 'out-of-memory' | 'no-start-command' | 'registry-rate-limit' | 'vite-env-undefined' | 'disk-full' | 'build-dns' | 'build-database' | 'build-idle' | 'toolchain-version' | 'app-in-subfolder';
export type BuilderReason = 'explicit' | 'dockerfile_detected' | 'preset' | 'railpack';
export type ChosenBuilder = 'dockerfile' | 'railpack';
export type StaticKept = 'own-caddyfile' | 'workspace' | 'start-command' | 'turned-off' | 'unknown-server';
}
namespace Commands {
export type CommandRunStatus = 'queued' | 'running' | 'succeeded' | 'failed' | 'timed_out' | 'cancelled' | 'error';
export type CommandSource = 'framework' | 'config';
}
namespace ConfigAsCode {
export type ConfigFileStatus = 'applied' | 'staged' | 'unchanged' | 'invalid' | 'missing';
export type ConfigTrust = 'trusted' | 'preview' | 'fork';
}
namespace Crypto {
export type ProjectCiphertext = 'var' | 'env' | 'query' | 'investigation' | 'db_password';
}
namespace Databases {
export type DatabasePasswordStatus = 'changing' | 'restarting' | 'finishing' | 'attention' | 'succeeded' | 'put_back' | 'failed';
export type DatabaseUpgradeStatus = 'preparing' | 'holding' | 'copying' | 'switching' | 'succeeded' | 'rolling_back' | 'rolled_back' | 'completed' | 'failed' | 'cancelled';
export type MaintenanceAction = 'inspect' | 'vacuum' | 'vacuum_full';
export type MaintenanceRefusal = 'no_space' | 'space_ran_out' | 'free_unknown' | 'table_missing' | 'locked' | 'busy';
export type PasswordChangeMode = 'single' | 'both' | 'both_until_restart' | 'at_start';
export type PasswordRefusal = 'login_refused' | 'root_refused';
export type PasswordRestartState = 'waiting' | 'restarting' | 'done' | 'failed';
}
namespace Dns {
export type DnsRecordChange = 'add' | 'replace' | 'remove' | 'proxy' | 'keep';
export type DnsSetupOffer = 'ready' | 'connect' | 'not_covered';
}
namespace Dockerfiles {
export type AiProvider = 'anthropic';
export type DockerfileConfidence = 'high' | 'medium' | 'low';
export type DockerfileGenerationStatus = 'reading' | 'drafting' | 'building' | 'starting' | 'verified' | 'failed' | 'cancelled';
export type DockerfileGenerationTrigger = 'plan_failed' | 'build_failed' | 'on_demand';
}
namespace Domains {
export type BotCheckMode = 'log' | 'on';
export type DnsCheckStatus = 'ok' | 'proxied' | 'mismatch' | 'missing' | 'unknown' | 'error';
export type DnsLookupStatus = 'ok' | 'nxdomain' | 'empty' | 'error';
export type DnsProvider = 'cloudflare' | 'godaddy' | 'namecheap' | 'squarespace' | 'porkbun' | 'route53' | 'azure' | 'digitalocean' | 'hetzner' | 'ionos' | 'ovh' | 'gandi' | 'hostinger' | 'strato' | 'namecom' | 'dnsimple' | 'netlify' | 'vercel' | 'bunny' | 'desec' | 'linode' | 'vultr' | 'infomaniak' | 'transip';
export type RateLimitMode = 'log' | 'block';
}
namespace External {
export type ExternalCheckState = 'passed' | 'failed' | 'not_checked';
export type ExternalPresetKind = 'api' | 'email' | 'database' | 'values';
export type ExternalPreviewValues = 'staging' | 'none' | 'production';
export type SmtpProbeOutcome = 'accepted' | 'reachable' | 'refused' | 'unreachable' | 'tls_failed' | 'no_tls' | 'no_auth';
}
namespace Git {
export type CommitCheckState = 'pending' | 'passed' | 'failed';
export type DeploymentReportState = 'queued' | 'in_progress' | 'success' | 'failure' | 'cancelled';
export type GitAuthMethod = 'oauth' | 'token' | 'deploy_key' | 'none';
export type GitConnectionStatus = 'pending' | 'active' | 'needs_reauth';
export type GitEventSource = 'webhook' | 'polling';
export type GitProviderKind = 'github' | 'gitlab' | 'gitea' | 'git';
export type GitServerKind = 'gitlab' | 'gitea' | 'forgejo' | 'git';
export type PullRequestAction = 'opened' | 'reopened' | 'synchronize' | 'edited' | 'closed' | 'labeled' | 'unlabeled' | 'other';
export type RepositorySelection = 'all' | 'selected';
export type WebhookDeliveryStatus = 'received' | 'processed' | 'ignored' | 'failed';
export type WebhookHealth = 'healthy' | 'stale' | 'never';
export type WebhookReceipt = 'accepted' | 'duplicate' | 'invalid' | 'unauthorized';
}
namespace Hibernation {
export type HibernationAction = 'wake' | 'hibernate';
export type HibernationBlocker = 'no_domain' | 'server_unsupported' | 'other_server' | 'several_edges' | 'private_consumers' | 'slow_start' | 'scheduler' | 'static_site';
export type HibernationEventKind = 'hibernated' | 'woke' | 'wake_refused' | 'wake_failed';
export type HibernationFix = 'domains' | 'update_servers' | 'scaling' | 'canvas' | 'health_check' | 'confirm';
export type HibernationHold = 'no_route' | 'edge_unavailable' | 'task' | 'changing';
export type HibernationMode = 'off' | 'wake_screen' | 'hold';
export type HibernationOutcome = 'ready' | 'refused' | 'failed';
export type HibernationState = 'awake' | 'hibernating' | 'asleep' | 'waking';
export type HibernationTrigger = 'idle' | 'manual' | 'request' | 'change' | 'schedule' | 'task' | 'policy' | 'edge';
export type StartSampleSource = 'deploy' | 'restart' | 'wake';
}
namespace Http {
export type ErrorPageKind = 'not_found' | 'forbidden' | 'expired' | 'too_many_requests' | 'server_error' | 'unavailable';
export type MissingResource = 'project' | 'environment' | 'service' | 'server';
export type WebhookPostFailure = 'unsafe_url' | 'response_too_large' | 'unreachable' | 'failed' | 'status';
}
namespace Imports {
export type CutoverState = 'at_source' | 'switching' | 'live';
export type DataPath = 'same_host' | 'url' | 'backup_file' | 'backup_link' | 'upload' | 'empty';
export type DataUnlock = 'dokploy_external_port' | 'coolify_make_public' | 'railway_public_networking' | 'secret_connection_string' | 'netlify_database_owner' | 'heroku_pg_backups' | 'render_ip_allow_list' | 'caprover_port_mapping' | 'portainer_publish_port' | 'fly_proxy' | 'supabase_network_restrictions' | 'docker_host_dump';
export type DiscoveryPhase = 'projects' | 'services' | 'variables' | 'databases' | 'domains' | 'backups';
export type ImportItemKind = 'project' | 'database' | 'volume' | 'domain' | 'bucket';
export type ImportItemStatus = 'pending' | 'running' | 'waiting' | 'done' | 'failed' | 'skipped' | 'cancelled';
export type ImportItemStep = 'create' | 'prepare' | 'wait_for_data' | 'deploy' | 'health' | 'ready' | 'reach' | 'copy' | 'verify' | 'done' | 'upload' | 'fill' | 'filled' | 'dns' | 'live' | 'list_files' | 'copy_files' | 'files_copied';
export type ImportPlanStep = 'choose' | 'review';
export type ImportRunStatus = 'discovering' | 'planning' | 'running' | 'needs_you' | 'finished' | 'finished_with_issues' | 'cancelled';
export type ImportSourceGroup = 'hosted' | 'panel' | 'docker';
export type ImportSourceKind = 'dokploy' | 'coolify' | 'railway' | 'heroku' | 'vercel' | 'netlify' | 'render' | 'supabase' | 'fly' | 'caprover' | 'portainer' | 'docker_host';
export type LinkKind = 'explicit' | 'hostname' | 'credentials';
export type NeedsYouChoice = 'provide_value' | 'leave_empty' | 'use_server' | 'use_suggested_name' | 'rename' | 'leave' | 'move_here' | 'check_again' | 'backup_link' | 'upload' | 'start_empty' | 'credentials_added' | 'keep_at_source' | 'without_extension' | 'set_schedule' | 'pick_repository' | 'copy' | 'provide_keys' | 'copy_from_server' | 'use_at_provider';
export type NeedsYouType = 'value_unknown' | 'choose_server' | 'name_taken' | 'domain_taken' | 'reach_database' | 'registry_credentials' | 'volume_data' | 'persistent_redis' | 'redis_data' | 'unsupported_extension' | 'cron_schedule' | 'pick_repository' | 'bucket_keys' | 'bucket_home';
export type NeedsYouWait = 'start' | 'deploy' | 'copy' | 'nothing';
export type PlannedServiceStatus = 'ready' | 'needs_you' | 'cant_import' | 'left_out' | 'already_imported';
export type ReferencePart = 'url' | 'host' | 'port' | 'user' | 'password' | 'database' | 'private_host' | 'public_host' | 'value';
export type SourceBucketKind = 's3' | 'supabase' | 'urls';
export type SourceBuilder = 'auto' | 'dockerfile' | 'railpack' | 'nixpacks' | 'static' | 'buildpacks';
export type SourceDatabaseEngine = 'postgres' | 'mysql' | 'mariadb' | 'mongodb' | 'redis' | 'valkey' | 'keydb' | 'dragonfly' | 'clickhouse' | 'meilisearch' | 'sqlite' | 'libsql';
export type SourceFailureReason = 'unreachable' | 'unauthorized' | 'missing_scope' | 'api_disabled' | 'rate_limited' | 'unexpected_response';
export type SourceServiceKind = 'app' | 'static' | 'worker' | 'cron' | 'image' | 'compose' | 'template';
export type SourceVolumeKind = 'volume' | 'bind' | 'file';
export type UnsupportedFeature = 'serverless' | 'edge_function' | 'forms' | 'host_network' | 'privileged' | 'devices' | 'docker_socket' | 'gpu' | 'basic_auth' | 'middleware' | 'custom_certificate' | 'path_routing' | 'host_command' | 'platform_service' | 'no_source' | 'platform_feature' | 'other';
}
namespace Instance {
export type OnboardingScope = 'instance' | 'team';
export type OnboardingStep = 'server' | 'project' | 'domain' | 'github' | 'backups' | 'alerts';
export type OnboardingStepStatus = 'done' | 'pending' | 'skipped';
export type SystemCheckStatus = 'ok' | 'warn' | 'fail' | 'skip';
}
namespace Mail {
export type MailProvider = 'resend' | 'postmark' | 'ses' | 'smtp';
}
namespace Mesh {
export type MeshClientState = 'starting' | 'needs_login' | 'connected' | 'error';
export type MeshCredentialPurpose = 'headscale_api_key' | 'tailscale_auth_key' | 'pre_auth_key';
export type MeshMemberState = 'off' | 'connecting' | 'connected' | 'error';
export type MeshMode = 'embedded' | 'byo';
export type MeshPath = 'direct' | 'relay' | 'idle';
}
namespace Moves {
export type ControlPlaneMoveStatus = 'waiting_for_server' | 'claimed' | 'joining' | 'joined' | 'moving' | 'ready_to_hand_over' | 'handing_over' | 'handover_ready' | 'handed_over' | 'cancelled';
export type HandoverPhase = 'preparing' | 'stopping' | 'releasing' | 'attaching' | 'checking' | 'starting' | 'returning' | 'ended';
export type HandoverStep = 'waiting' | 'changed' | 'switched' | 'given_back';
export type MoveImagePlatform = 'fits' | 'missing' | 'unknown' | 'unreachable';
export type MoveItemKind = 'stateless' | 'dump' | 'files' | 'in_place';
export type MoveItemStatus = 'pending' | 'building' | 'backing_up' | 'stopping' | 'exporting' | 'preparing' | 'importing' | 'starting' | 'done' | 'failed' | 'rolling_back' | 'rolled_back' | 'cancelled' | 'skipped' | 'stopped';
export type ServerMoveScope = 'server' | 'storage' | 'service';
export type ServerMoveStatus = 'running' | 'ready' | 'cancelling' | 'completed' | 'cancelled';
}
namespace Previews {
export type ForkPolicy = 'off' | 'approval';
export type PreviewHealth = 'none' | 'building' | 'live' | 'failed' | 'stopped';
export type PreviewStatus = 'skipped' | 'awaiting_approval' | 'queued' | 'preparing' | 'running' | 'failed' | 'closed' | 'expired';
}
namespace Recoveries {
export type RecoveryKind = 'unresponsive' | 'crashed';
export type RecoveryStatus = 'watching' | 'restarting' | 'recovered' | 'relapsed';
export type RecoveryStoryKind = 'unresponsive' | 'crashed' | 'rolled_back' | 'watchdog';
}
namespace Registry {
export type RegistryCopyStatus = 'pending' | 'copying' | 'succeeded' | 'failed';
export type RegistryCredentialStatus = 'unverified' | 'ok' | 'failed';
}
namespace RemoteAccess {
export type RemoteAccessEndReason = 'ended' | 'idle' | 'deadline' | 'locked' | 'refused' | 'error';
export type RemoteAccessKind = 'ssh' | 'database' | 'volume';
export type RemoteAccessProtocol = 'postgres' | 'redis';
}
namespace Scaling {
export type ReplicaHintRefusal = 'not_web' | 'database' | 'volume' | 'sqlite' | 'replica_warnings' | 'replicas' | 'not_enough_data' | 'cpu_not_high' | 'memory_bound' | 'no_traffic' | 'latency_flat' | 'no_room';
}
namespace Security {
export type AdvisoryFeed = 'osv' | 'kev' | 'eol';
export type AutoFixState = 'expected' | 'pending' | 'failed' | 'stalled' | 'none';
export type DismissReason = 'not_used' | 'mitigated' | 'accepted';
export type FindingLevel = 'action_needed' | 'fixing' | 'worth_knowing';
export type FindingReason = 'dev' | 'client' | 'bundled_unknown' | 'unknown_scope' | 'os_package' | 'tls_at_edge' | 'third_party_image' | 'low_severity' | 'severity_unknown' | 'denial_of_service' | 'limited_impact' | 'impact_unknown' | 'no_fix' | 'local_vector' | 'not_public' | 'preview' | 'end_of_life' | 'patch_available';
export type ImpactClass = 'code_execution' | 'database_access' | 'access_bypass' | 'server_requests' | 'file_read' | 'data_disclosure' | 'request_smuggling' | 'object_tampering' | 'cache_poisoning' | 'script_injection' | 'open_redirect' | 'denial_of_service' | 'unknown';
export type InventorySource = 'built' | 'registry';
export type InventoryStatus = 'pending' | 'ready' | 'failed';
export type InvestigationStatus = 'running' | 'completed' | 'partial' | 'failed';
export type PatchOutcome = 'applied' | 'skipped';
export type PatchSkipReason = 'dockerfile' | 'not_found' | 'already_fixed' | 'no_lockfile' | 'unsupported' | 'own_override' | 'own_install_command' | 'several_lines' | 'resolution_failed' | 'install_failed' | 'not_verified' | 'no_release' | 'set_in_launchroom';
export type SecurityFindingStatus = 'open' | 'dismissed' | 'resolved';
export type SecurityPatchStatus = 'pending' | 'deployed' | 'failed';
export type Severity = 'critical' | 'high' | 'medium' | 'low' | 'unknown';
export type WafCategory = 'method' | 'scanner' | 'protocol' | 'lfi' | 'rfi' | 'rce' | 'php' | 'generic' | 'xss' | 'sqli' | 'session_fixation' | 'java' | 'other';
export type WafEdgeState = 'on' | 'off' | 'error' | 'unsupported';
export type WafExclusionOrigin = 'manual' | 'template';
export type WafMode = 'off' | 'log' | 'block';
}
namespace Servers {
export type CapabilityReason = 'full_socket' | 'vm' | 'rootless' | 'no_rootlesskit_api' | 'ports_pending' | 'ports_refused' | 'turned_off' | 'error' | 'docker_desktop' | 'userns_profile' | 'userns_blocked' | 'no_swap' | 'build_limits';
export type CapabilityState = 'full' | 'degraded' | 'unavailable';
export type CleanupTrigger = 'schedule' | 'disk_pressure' | 'manual';
export type DaemonExitKind = 'crash' | 'stalled' | 'reboot' | 'unexpected';
export type DockerEngine = 'docker-engine' | 'docker-desktop' | 'orbstack' | 'colima';
export type DockerMode = 'rootful' | 'rootless';
export type HardeningState = 'on' | 'off' | 'unknown';
export type HostOs = 'linux' | 'darwin';
export type PublicEntryStatus = 'checking' | 'unreachable' | 'moved';
export type RequestRejection = 'clock_skew' | 'revoked' | 'certificate' | 'certificate_required';
export type RoleHintTone = 'info' | 'warning';
export type RuntimeCapability = 'dockerAccess' | 'edgePorts' | 'clientAddresses' | 'firewall' | 'mesh' | 'portDiscovery' | 'workloads' | 'builds';
export type ServerIngressMode = 'standby' | 'switching' | 'public';
export type SideBySidePlatform = 'dokploy' | 'coolify' | 'caprover' | 'easypanel' | 'other';
export type Virtualization = 'kvm' | 'qemu' | 'vmware' | 'virtualbox' | 'xen' | 'hyperv' | 'parallels' | 'apple' | 'bhyve' | 'container' | 'other';
}
namespace Sessions {
export type DatabaseQueryStatus = 'sent' | 'ok' | 'error' | 'refused';
export type InteractiveSessionKind = 'console' | 'data' | 'recovery';
export type SessionEndReason = 'closed' | 'exited' | 'idle' | 'deadline' | 'disconnected' | 'ended' | 'never_connected' | 'refused' | 'error';
export type StartFailure = 'no_shell' | 'shell_missing' | 'shell_start_failed' | 'kind_disabled' | 'guard_refused' | 'policy_refused' | 'not_running' | 'relay_unreachable' | 'session_key';
}
namespace StaticSites {
export type StaticSiteFailure = 'image' | 'no_root' | 'too_large' | 'too_many_files' | 'disk' | 'internal';
export type StaticSiteState = 'pending' | 'ready' | 'failed';
}
namespace Storage {
export type ClaimMode = 'exclusive' | 'shared';
export type FoundDiskAction = 'create' | 'adopt' | 'format' | 'join' | 'take_over' | 'redirect' | 'fork';
export type NfsVersion = '4.2' | '4.1';
export type RescueKind = 'service' | 'disk';
export type StorageAddressChangeStatus = 'checking' | 'stopping' | 'done' | 'failed' | 'cancelled';
export type StorageBlock = 'system' | 'in_use' | 'filesystem' | 'mount_path' | 'read_only' | 'temporary' | 'unreadable' | 'duplicate';
export type StorageItemKind = 'database' | 'bucket' | 'files';
export type StorageKind = 'disk' | 'mount' | 'nfs';
export type StorageMoveStatus = 'copying' | 'waiting' | 'stopping' | 'finishing' | 'reverting' | 'switching' | 'unhealthy' | 'going_back' | 'succeeded' | 'cancelled' | 'failed' | 'rolled_back';
export type StoragePlanPurpose = 'new_service' | 'move' | 'restore_in_place' | 'restore_as_new' | 'verification' | 'replace_server' | 'server_move' | 'environment_copy' | 'database_upgrade' | 'import';
export type StoragePlanRefusal = 'no_space' | 'storage_missing' | 'wrong_server' | 'conflict' | 'unsupported_server' | 'same_storage' | 'unsuitable' | 'size_unknown';
export type StoragePlanWarning = 'estimate' | 'estimate_too_big' | 'fits_after_emptying' | 'slow' | 'network_database' | 'unknown_speed' | 'tight' | 'size_unknown' | 'no_lock' | 'firewall_off';
export type StorageProblem = 'unresolved' | 'refused_address' | 'public_address';
export type StorageSetupAction = 'create' | 'adopt' | 'format' | 'take_over' | 'fork';
export type StorageSetupRefusal = 'missing' | 'changed' | 'not_blank' | 'in_use' | 'read_only' | 'temporary' | 'system' | 'filesystem' | 'marker_exists' | 'marker_mismatch' | 'folder_exists' | 'interrupted' | 'unreachable' | 'denied' | 'version' | 'address' | 'public' | 'not_writable' | 'owner' | 'sync' | 'other_installation' | 'marker_version' | 'duplicate' | 'other_server' | 'claimed';
export type StorageSharing = 'one_server' | 'shared' | 'unknown';
export type StorageSizeSource = 'live' | 'at_backup' | 'snapshot' | 'empty' | 'unknown';
export type StorageSpeedRating = 'slow' | 'fine' | 'fast';
export type StorageState = 'ready' | 'missing' | 'mismatch' | 'read_only' | 'error';
export type StorageStatus = 'setting_up' | 'failed' | 'ready' | 'detached' | 'removed';
export type StorageSuggestionKind = 'clean_up' | 'move' | 'unsuitable' | 'add_storage';
export type StorageType = 'own' | 'disk' | 'network';
export type StorageUnavailable = 'docker_version' | 'mount_table' | 'unsupported_host';
export type TakeoverWay = 'dashboard' | 'storage';
export type VolumeAccess = 'one_server' | 'several_servers';
export type VolumeCopyPass = 'live' | 'final';
export type VolumeCopyReason = 'moved' | 'moved_back' | 'restored' | 'unfinished';
export type VolumeCopyRefusal = 'no_space' | 'space_ran_out' | 'storage_missing' | 'source_not_declared' | 'target_declared' | 'source_in_use' | 'source_changed' | 'unsupported_files' | 'target_differs';
export type VolumeCopyStatus = 'kept' | 'requested' | 'deleted';
}
namespace Systems {
export type SystemState = 'ok' | 'needs_you' | 'empty';
}
namespace Templates {
export type TeamTemplateSource = 'upload' | 'paste' | 'url';
}
namespace Traces {
export type TraceBot = 'challenged' | 'passed' | 'failed' | 'crawler' | 'detected' | 'pass';
export type TraceFailure = 'refused' | 'timeout' | 'no_healthy_upstream' | 'transport' | 'client_closed';
export type TraceFirewallOutcome = 'clean' | 'detected' | 'blocked';
export type TraceOrigin = 'app' | 'firewall' | 'upstream_failure' | 'stopped' | 'redirect' | 'no_route' | 'access_refused' | 'edge' | 'hibernating';
export type TraceStop = 'edge' | 'firewall' | 'app_server' | 'service';
export type TraceWake = 'woke' | 'wake_screen' | 'refused' | 'timed_out' | 'health_answer';
}
namespace Transfers {
export type CopyRunStatus = 'exporting' | 'importing' | 'succeeded' | 'failed' | 'cancelled';
export type CopySourcePoint = 'latest_backup' | 'backup' | 'live';
export type CopyStep = 'export' | 'snapshot' | 'stop' | 'import' | 'start';
export type CopyStepState = 'done' | 'current' | 'waiting' | 'failed' | 'skipped' | 'cancelled';
export type DataSubject = 'database' | 'volume';
export type ExportRunStatus = 'preparing' | 'ready' | 'failed' | 'expired';
export type ExportSource = 'live' | 'snapshot';
export type ImportRunStatus = 'waiting_for_safety_backup' | 'holding' | 'importing' | 'succeeded' | 'failed' | 'cancelled';
export type ImportSourceKind = 'file' | 'url' | 'remote_file' | 'same_host' | 'workload';
export type StreamChunkOutcome = 'stored' | 'not_next' | 'refused' | 'full' | 'ended';
export type StreamRefusal = 'source_in_use' | 'no_space' | 'stream_differs' | 'target_differs';
export type TransferDirection = 'upload' | 'download';
export type TransferMode = 'staged' | 'stream';
export type TransferPurpose = 'database_import' | 'volume_import' | 'database_export' | 'volume_export';
export type TransferStatus = 'receiving' | 'ready' | 'failed' | 'expired';
export type TransferStreamState = 'open' | 'complete' | 'failed';
}
namespace Updates {
export type ControlPlaneUpdateStatus = 'pending' | 'backing_up' | 'updating' | 'succeeded' | 'failed' | 'rolled_back' | 'cancelled';
export type FleetUpdateStatus = 'running' | 'succeeded' | 'failed' | 'cancelled';
export type FleetUpdateStepStatus = 'pending' | 'updating' | 'succeeded' | 'failed' | 'rolled_back' | 'skipped';
export type UpdateScope = 'daemon' | 'control_plane';
}
}
}
declare namespace Illuminate {
export type CursorPaginator<TKey, TValue> = {
data: TKey extends string ? Record<TKey, TValue> : TValue[],
links: {
url: string | null,
label: string,
active: boolean,
}[],
meta: {
path: string,
per_page: number,
next_cursor: string | null,
next_page_url: string | null,
prev_cursor: string | null,
prev_page_url: string | null,
},
};
export type CursorPaginatorInterface<TKey, TValue> = Illuminate.CursorPaginator<TKey, TValue>;
export type LengthAwarePaginator<TKey, TValue> = {
data: TKey extends string ? Record<TKey, TValue> : TValue[],
links: {
url: string | null,
label: string,
active: boolean,
}[],
meta: {
total: number,
current_page: number,
first_page_url: string,
from: number | null,
last_page: number,
last_page_url: string,
next_page_url: string | null,
path: string,
per_page: number,
prev_page_url: string | null,
to: number | null,
},
};
export type LengthAwarePaginatorInterface<TKey, TValue> = Illuminate.LengthAwarePaginator<TKey, TValue>;
}
declare namespace Spatie {
namespace LaravelData {
export type CursorPaginatedDataCollection<TKey, TValue> = Illuminate.CursorPaginator<TKey, TValue>;
export type PaginatedDataCollection<TKey, TValue> = Illuminate.LengthAwarePaginator<TKey, TValue>;
}
}
