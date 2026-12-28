# 15: Observability: request metrics, metrics dashboards, alerts

Builds on the usage metrics (per-minute host and workload samples, rollups 1/10/1440 min, retention 48 h / 30 days / 1 year; [07](07-data-model.md) "Usage metrics", [03](03-daemon-protocol.md) §5 "Usage metrics") and covers:

1. **Request metrics** per service, measured at the edge (§1).
2. **Metrics dashboards**: the Resources view of a project's Analytics tab (also filtered to one service) and the server page's Resources tab, all with deploy markers (§2). Requests and errors are the Traffic view (§5.4); D75 made both one Analytics page.
3. **Alerts and notifications**: built-in rules plus a few thresholds, email / Slack / Discord / signed webhooks, one `RaiseAlert` / `ResolveAlert` API other parts of launchroom call (§3).
4. **Audit log forwarding** to webhooks, syslog and S3 (§4).
5. **Request analytics**: requests per hour by status class, top paths, referrer hosts and client classes per service (§5).
6. **Container lifecycle events**: what happened to each container, as management lines in the deployment log and the Logs tab (§6).

Principles (design-system §1, §9): a chart appears only when it has data; one signal colour per small chart; deltas are coloured only when the direction has a clear meaning; alerts are few, specific and calm ("web failed to deploy. production still serves 3b7d5e1."), and every alert that opens also closes.

## 1. Request metrics

### 1.1 Collection at the edge

Every edge server's Caddy (`lr-system-caddy`) writes **access logs** to launchroomd over loopback; launchroomd aggregates them per route and minute in memory and ships the completed minutes in its reports, like usage metrics. Nothing per request is stored or forwarded. For one request, the edge puts an encrypted record in the response itself (the ray in `X-Launchroom-Ray`, [23](23-request-trace.md)) that a member pastes into the dashboard; that stores nothing either.

- **Caddy config** (rendered by `internal/ingress/caddy`): the HTTPS server `lr-https` logs through the logger `lr-access` (`servers.lr-https.logs.default_logger_name`); `logging.logs.lr-access` includes only `http.log.access.lr-access` and writes with Caddy's standard `net` writer to `tcp/127.0.0.1:2022` (`LR_INGRESS_ACCESS_LOG_ADDR`, loopback only, like the ask endpoint) with `soft_start` and a 1 s dial timeout, so Caddy starts and serves while launchroomd is down (lines are then dropped). The `default` log keeps writing Caddy's own JSON log to stderr (certificate events are read from it, [05](05-networking-ingress.md) §5) and **excludes** the access logger, so access lines never land in the container's log file.
- **Data minimisation**: the `filter` encoder deletes `request>headers`, `request>remote_ip`, `request>remote_port`, `request>client_ip`, `request>tls`, `resp_headers` and `user_id` before a line leaves Caddy, and reduces `request>uri` to its path (query string and fragment removed) and the two analytics fields to a referrer host and one user agent token (§5.1). What remains per line: `request.host`, `request.method`, `request.uri` (path only), `status`, `duration`, `size`, `bytes_read`, `ts`, `lr_referer`, `lr_agent`. Client addresses, query strings, cookies, credentials and full user agents are never seen by launchroomd.
- **Plain HTTP** (`lr-http`) only redirects to HTTPS and is not logged. Requests to hosts without a route (the 404 fallback) are dropped.
- **Listener** (`internal/traffic`): accepts only loopback peers, at most 8 concurrent connections, lines ≤ 64 KiB (longer lines are skipped), never blocks Caddy longer than a parse. A process on the host could inject lines; that only skews metrics of routed hosts, so it is accepted (the host is the trust boundary, [09](09-security.md)). If the port is taken, launchroomd logs a warning and runs without request metrics.
- **Attribution**: the line's host (lowercased, port stripped) is looked up in the edge's current route table (every host of a route, including the `www` alias that redirects) → route id. Hosts are unique across routes ([05](05-networking-ingress.md) §4).
- **Aggregation** per (route, minute of arrival, UTC): `requests` (all lines), `status2xx` … `status5xx` (1xx such as WebSocket upgrades count only in `requests`), `bytesIn` (`bytes_read`), `bytesOut` (`size`), and a **latency histogram** of every non-1xx request's `duration` over fixed buckets (ms, upper bound inclusive): `1, 2, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 30000`, plus an overflow bucket: 15 counts. With rate limits (D147) also `rateLimited` and `rateDetected`: lines whose `lr_rl` field (the edge's rate limit mark, [22](22-security-center.md) §6.8) is `limited` or `detected`. `botChallenged`, `botPassed`, `botFailed`, `botCrawler` and `botDetected`: lines whose `lr_bot` field (the edge's bot check mark, [22](22-security-center.md) §6.9, D158) is `challenged`, `passed`, `failed`, `crawler` or `detected` (`pass`, a valid pass cookie, isn't counted). Histograms add up exactly across servers and minutes, so rollups and multi-edge sums keep correct percentiles (interpolated within a bucket).
- **Buffer**: completed minutes ride in every report until one carrying them was accepted (≤ 4096 route-minutes buffered, oldest dropped), exactly like host minutes; a completed minute also kicks a report.

### 1.2 Protocol

Daemon → dashboard (`protocol/CHANGELOG.md` "Request metrics"). `ReportMetrics` carries optional `requests: [RequestMetricSample] (≤ 8192)`:

```jsonc
{ "route": "rt_01J…",            // RouteID of the edge's NodeState
  "at": "2026-10-19T12:01:00Z",  // whole minute, UTC; unique per (route, at)
  "requests": 412,               // ≥ 1
  "status2xx": 380, "status3xx": 20, "status4xx": 9, "status5xx": 3,   // omitted when 0
  "bytesIn": 52113, "bytesOut": 9934120,                              // omitted when 0
  "latencyMs": [0, 4, 61, 120, 140, 60, 15, 5, 2, 1, 0, 0, 0, 0, 0] } // 15 counts; omitted when no non-1xx request
```

Validation (both sides): `latencyMs` has exactly 15 non-negative entries whose sum ≤ `requests`; the status counts sum ≤ `requests`. A minute may arrive twice: stored idempotently per (server, route, minute).

### 1.3 Storage, rollups, retention

`request_metric_samples` ([07](07-data-model.md)): PK (`server_id`, `route_id`, `resolution`, `at`), `service_instance_id`, `project_id` (FKs, cascade), `requests`, `status_2xx`, `status_3xx`, `status_4xx`, `status_5xx`, `bytes_in`, `bytes_out` (bigint), `latency` (`bigint[15]`, nullable); indexes (`service_instance_id`, `resolution`, `at`) and (`project_id`, `resolution`, `at`).

- **Attribution** (`RecordMetrics`): `rt_<ULID>` is a domain route (`dom_<ULID>`) or an immutable deployment URL (`dpl_<ULID>`, [05](05-networking-ingress.md) §5); both resolve to a service instance of the reporting server's team. Unknown routes (the dashboard's own system route, deleted domains with no earlier samples) are dropped; a route whose domain is gone keeps the attribution of its earlier samples.
- **Rollups** (`RollupMetrics`, same schedule and windows as usage metrics): counters and histogram buckets are **summed** per (server, route, bucket). Retention: 1-minute rows 48 h, 10-minute rows 30 days, daily rows 365 days.
- **Derived values** (`App\Support\Metrics\RequestStats`, at read time, after summing all servers and stored rows of a chart bucket): requests/s = requests ÷ bucket seconds (the newest bucket only counts the minutes completed so far, so charts don't dip at the right edge; buckets without traffic are 0); error rate = 5xx ÷ requests (4xx are the client's and shown, not alerted on); p50/p95 = quantile of the summed histogram, linear inside the bucket (the overflow bucket reads as "> 30 s"); bandwidth = bytes out ÷ bucket seconds.

## 2. Metrics dashboards

All charts are the existing SVG components (`TimeSeriesChart`, `StatTile`, `Sparkline`, design-system §13.8), ranges **Hour / Day / Week / Month** (`1h`, `24h`, `7d`, `30d`; `MetricRange`, the shared ranges of every observe page, design-system §9; default Day, kept in the URL as the observe scope of [08](08-dashboard-ux.md) §1), refetched on the `server.metrics` broadcast (polling every minute without Reverb). Every time chart of a service, project or server carries **deploy markers** (signal ticks, red for failed deploys; `DeployMarkerData` from `App\Queries\DeployMarkers`, the same markers as Logs, Analytics and the Security firewall chart): hovering a tick lists the service, short SHA and outcome, and each entry links to its deployment. Charts of a service or of the environment **drill into logs**: a click or Enter on a point opens "Logs from 14:00 to 15:00" and "Errors only" (the panel's Logs tab for a service, the project Logs page otherwise, with the log explorer's absolute window; a one-minute point opens ten minutes around it). Resources and Traffic are two views of one Analytics page (D75); switching between them keeps the range and the service, so there are no cross-links between them any more. With `?service=` (public id or slug) the Resources view's numbers, chart and markers are that service's; the service select, the breadcrumb or the Services rows change it.

### 2.1 Endpoints and data

- `GET /p/{project}/-/metrics?environment=&service=&range=` (`projects.metrics`, `ProjectMetricsData`) returns usage series plus:
  - per service (`ServiceUsageSeriesData.requests`, `RequestSeriesData|null`, null without traffic in the range): `requestsPerSecond[]`, `errorRatePct[]`, `p50Ms[]`, `p95Ms[]`, `bytesOutPerSecond[]` aligned with `timestamps`, plus `totals` and `previous` (`RequestTotalsData {requests, status2xx…status5xx, bytesIn, bytesOut, errorRatePct, p50Ms, p95Ms}`; `previous` = the same length of time immediately before the range, for deltas);
  - for the whole environment: `totals: EnvironmentTotalsData {requests: RequestSeriesData|null, cpuCores[], memMb[], cpuAvg, memAvg, previousCpuAvg, previousMemAvg}`;
  - `deploys[]` with `sha` (short) and `serviceName`.
- `GET /servers/{server}/-/metrics` (`ServerMetricsData`) includes `deploys[]` (deployments of services that had replicas on this server in the range) and, for edges, `traffic: RequestSeriesData|null` (everything this edge served).

### 2.2 A service's resources

The service panel has no Metrics tab since D75 (the charts need the page's width, and the same numbers were in two places under two names). Its **Analytics ↗** link, the node menu, ⌘K "Analytics of web" and `g a` open the project's Analytics tab filtered to the service: Traffic for a service with a domain, Resources otherwise (`Links::serviceAnalytics`, `serviceAnalyticsHref`). Filtered to one service, Resources asks `projects.metrics` with `service`, so its cards are that service's and CPU and memory draw one line per replica when there are several. Workers and databases have no public traffic: their cards are CPU and memory only. The panel's former URL `/s/{service}/metrics` redirects (301) to the same place with its range.

### 2.3 Project → Analytics → Resources

The **Resources** view of the project's Analytics tab (`/p/{project}/{env}/analytics/resources`, `projects.resources-page`, page `projects/analytics` with `view: 'resources'`; D75), in the Vercel CDN overview spirit. The former project Metrics tab (`/p/{project}/{env}/metrics`) redirects (301) here with its query (`range`, `service`, `from`/`to`).

- Header (shared with Traffic, `features/analytics/analytics-header.tsx`; no breadcrumb in the content, the top bar carries the project and environment, direction §3.3): "Analytics" with one line ("All services in production, last 24 hours."), the Traffic and Resources views as tabs, the service select and the range select (Hour, Day, Week).
- **Metric cards** (4 → 2 → 1 columns): CPU and Memory; with public traffic in the range also p95 latency and Bandwidth. With a managed Postgres, MySQL or MariaDB also **Connections** (D180, `ServiceUsageSeriesData.connections`): the highest number open at the same time, out of the limit, the fullest database first. When its server has no `dbConnections` feature the card says which server to update. Requests and error rate are not here: Traffic has them. Each card: label, the value for the range in `stat`, a **delta chip** against the previous period ("+12%"; green/red only for latency, where down is good; neutral otherwise), and up to **three stacked sparklines**, one per top service (logo, name, value), the rest summed into "Other". Selecting a card shows its full chart below.
- **Selected chart**: the environment's (or the selected service's) series of that metric (`TimeSeriesChart`, deploy markers, table view); CPU and memory of one service with several replicas: one line per replica.
- **Services** below (all services, more than one): one row per service with its logo, name, CPU, memory and p95 and a CPU sparkline; selecting one filters the view.
- Empty chart: "Nothing recorded in this range yet. Usage arrives about a minute after a service starts."

### 2.4 Server page

**Services** (D169) adds up to the usage tile: services (`services[]`), launchroom's parts (`current.components`, feature `systemUsage`), CPU other customers took (`stealPct`) and "Everything else", the rest of `cpuPct` × cores or of the memory in use. A server without the feature shows one line for the system and launchroom together and asks for an update.

**Services → Builds** reports the managed BuildKit container's CPU independently of app services, including build subprocesses. The existing collector samples its counter every 15 seconds and reports `Report.metrics.host[].buildCpuCores` as a minute average. The dashboard stores `server_metric_samples.build_cpu_cores` (nullable, included in rollups) and exposes the latest fresh minute as `current.buildCpuCores`; the row shows a share of the server's cores and the core value on hover. Missing measurements and older servers produce no row. This is BuildKit's combined usage, not per-deployment attribution.

The **Resources** tab (`/servers/{server}/resources`; `/servers/{server}/metrics`, its name before D75, redirects with its query) has full-size charts (CPU %, memory %, disk %, network rx/tx; for edges also **Public traffic**: req/s through this server) over the page's range, with deploy markers of the services that ran here.

The CPU chart (D168) is one line while the host takes nothing. Once steal (`host.stealPct`) reaches 1 % anywhere in the range it shows two: **Used by this server** (`cpuPct − stealPct`) and **Taken by other customers** (`stealPct`); **Waiting for the disk** (`host.iowaitPct`, not part of CPU in use) joins once it reaches 5 %. The usage tile and fleet load keep `cpuPct` with steal in it: CPU the server can't use isn't free capacity.

### 2.5 The CPU-bound hint (D153)

A calm insight, never a notification: "web could use another replica. Its replica used 96% of its CPU over the last hour, and slow requests went from 97 ms to 486 ms as traffic rose. Another replica fits on fra-1." with **Add a replica** and **Dismiss**.

- **Evaluation** (`App\Actions\Scaling\EvaluateReplicaHints`, `launchroom:scaling:replica-hints` every 10 minutes, without overlapping; idempotent): instances with 1-minute workload samples in the last hour (or a stored finding) of a lasting environment, running and deployed, are read through `App\Queries\Metrics\ReplicaHintMetrics` (per-minute CPU summed over the replicas and the highest replica's memory from `workload_metric_samples`; requests and latency histograms from `RequestMetrics` folded into twelve 5-minute buckets; the room server's hour-average `cpu_pct`). What it reads, exactly (checked for D168): the replicas' CPU is Docker's cgroup CPU time (`workload_metric_samples.cpu_cores`), which counts only time the replica ran, so steal never inflates it (a replica starved by neighbours looks less busy, and the hint stays away; the steal notice covers that case); the room's idle cores = cores × (1 − hour-average `cpu_pct`) keep steal as busy on purpose, since time other guests take isn't room for a replica. A cheap first pass skips instances whose average is below 80 % of `min(limit, 1 core)`. Room: `Placer::request` for one more replica with the live ones staying, `Scheduler::place` over `Placer::servers` (memory as the scheduler counts it), then that server's idle cores = cores × (1 − average CPU %).
- **Decision** (`App\Support\Scaling\ReplicaHint`, pure; refusals `App\Enums\Scaling\ReplicaHintRefusal`), all of: an app or image service (workers and crons have no latency to compare); not a database, no volume (own or shared: the scheduler runs such a service as one replica), not an SQLite app (`DB_CONNECTION=sqlite`, or a `DATABASE_URL`/`DB_URL` with `sqlite:`/`file:`, config variables only, `ReplicaWarnings::usesSqlite`), no Settings → Scaling warning (`ReplicaWarnings::for`: file sessions, a scheduler, ISR); 1 to 63 replicas; at least 45 of the 60 minutes with samples; in at least 75 % of them the average replica used 85 % or more of its capacity (the CPU limit, or the server's cores when fewer) and 80 % on average; the highest replica's memory under 85 % of its limit on average; at least 6 buckets with 50 requests or more (the D125 floor), and sorted by requests the busier half had at least 20 % more requests and a p95 at least 25 % and 20 ms slower than the quieter half; and the room server has at least `min(limit, 1)` cores idle. The thresholds are constants on `ReplicaHint`; they are conservative on purpose (a wrong hint costs memory and trust).
- **Storage**: `service_instances.replica_hint` (`ReplicaHintFinding`: since, evaluatedAt, replicas, cpuPct, memoryPct, p95 quiet and busy, requests per minute, server); `since` stays while evaluations hold. A miss keeps the finding for up to 30 minutes after the last holding evaluation (`EvaluateReplicaHints::GRACE_MINUTES`, three checks) while the service runs with the same replicas, so one quieter check doesn't restart the 24 hours before Needs attention; stopping, removing or a replica change clears it at the next evaluation. `replica_hint_dismissed_at`.
- **Shown** (`App\Queries\ReplicaHints`) while the finding exists, the service runs, its replicas still equal the finding's (a staged or applied change answers it) and it wasn't dismissed in the last 30 days: on the service panel under the runtime facts (`ServicePanelData.replicaHint`) and above the cards of Analytics → Resources (`replicaHints`, only the selected service's when filtered). **Needs attention** lists it only after it held for 24 hours without a break (`StatusTone::Staged`, "CPU-bound for 1 day, and another replica fits."). The public API's `ServiceResource.replicaHint` (`ApiReplicaHintData`: title, detail, replicas, since; same visibility, no actions) carries it, and `launchroom status` prints it under the table.
- **Add a replica** (`POST …/s/{service}/replica-hint`, `AddSuggestedReplica`, the instance's `update` permission like Settings → Scaling): stages replicas + 1 through `UpdateServiceSettings` only while the insight shows (a stale second click is refused) and opens the staged changes review; Apply deploys it like any scaling change. **Dismiss** (`POST …/replica-hint/dismiss`, `DismissReplicaHint`, same permission) hides it for 30 days, also from Needs attention.

### 2.6 CPU taken by other customers (steal, D168)

On a virtual server the hypervisor shares physical cores between guests. **Steal** is the time this server wanted to run but another guest had the core; overfilled hosts show it as a server that is slower than its plan. launchroomd always reports it (`Report.metrics.host[].stealPct`, feature `hostSteal`) along with disk wait (`iowaitPct`); `cpuPct` keeps counting steal as busy (docs/03 §9.3). Stored as `server_metric_samples.steal_pct` and `iowait_pct` (nullable, null for older servers, rolled up like `cpu_pct`).

- **When it shows** (`App\Queries\Metrics\HostSteal`, constants on the class): the last 60 minutes have at least 45 one-minute samples with steal and they average 10 % or more. Reasoning: a few percent is normal on shared vCPUs and comes and goes with a neighbour's cron job; a tenth of the CPU for an hour is a slowdown people notice and the level providers name as worth a ticket; an hour keeps a neighbour's backup or a VM migration from raising it. To tune with real servers.
- **The notice** (server page Overview, under the server's notices, `steal` prop, `CpuStealNotice`): "Other customers on this host take 22% of fsn-1's CPU", what it means in one paragraph (apps run slower than the plan promises), what to do (ask the provider to move the server to a less busy host, or **Move services**: the move page, docs/14 §13.2) and a docs link. No alert, no notification, nothing in Needs attention: only the provider can fix it.
- **The calm line** (`HostStealData.line`): "Gets its full CPU" (under 2 %), "Gets most of its CPU" (2 to 10 %), "Other customers on its host take N% of its CPU" (sustained), null while unknown (older server, fewer than 45 minutes). The "System status" view (D167) shows it per server.
- **"Is this our load" consumers subtract steal**: `cpu_high` (§3.4; its summary points at "what uses it" on the server page) and the control plane load notice (docs/08 §4; its advice is more resources or a build server). Capacity consumers keep it: usage tiles, fleet load, the placement picker's "uses now", D153's room check (§2.5). The scheduler reads no host CPU (reserved limits only).
- **Disk wait never raises a notice**: iowait is idle time while I/O is outstanding, so it rises on an idle server with one slow writer and falls when the CPU is busy. It is a chart line (§2.4) and the server test measures the disk directly (§2.7).
- Some hypervisors don't account steal (it stays 0); the server test's steadiness and all-core lines catch busy neighbours there.

### 2.7 "Test this server" (D168)

An opt-in measurement on the server page (Overview → **Server test**, `ServerTestSection`), never automatic: it uses the CPU and disk it measures, and says so before it starts ("Takes about a minute. Apps on this server run slower while it runs.").

- **Offer**: once, for people who may change the server, while it is online, supports the test, never ran one and was approved in the last 14 days (`ServerTests::OFFER_DAYS`): a card under the notices with **Test this server** and **Not now** (`POST servers/{server}/test/dismiss`, `servers.server_test_dismissed_at`; starting a test sets it too).
- **Run** (`POST servers/{server}/test`, `RunServerTest`, the server's `update` permission, throttled 6/min): a pinned `server_test` task (docs/03 §7), refused with a sentence while the server is offline or lacks feature `serverTest`; an open test is returned instead of a second. While it runs the section reloads `serverTest` every 4 s.
- **Results** stay on the task (`daemon_tasks.result.serverTest`) with its date; the section shows the newest one that measured something, and a failed newer attempt above it.
- **Plain words** (`App\Support\Servers\ServerTestReference`, pure, constants and reasoning on the class): a headline ("This server performs as expected", "Other customers on this host slow down its CPU", "The CPU is slower than a dedicated one", "The disk is slow for databases"), then tiles with a number and a sentence each:

| Line | Measure | Reference |
|---|---|---|
| One core | MB/s of DEFLATE input | a dedicated server core: 150 MB/s (amd64), 120 MB/s (arm64); "about as fast" from 70 %, a warning under 40 % |
| All cores | combined MB/s | 75 % or more of cores × one core is full speed; under 50 % the cores are shared (warning) |
| Shared with other customers | steal during the all-core phase | under 2 % full CPU; 10 % or more a warning |
| Steadiness | slowest half-second slice against the median | under 15 % steady; 40 % or more points at neighbours (warning) |
| Writing | sequential MB/s with fsync | 500+ local NVMe, 150+ SSD, under 80 slow (warning) |
| Reading | O_DIRECT sequential MB/s | 1,000+ local NVMe, 300+ SSD |
| Small reads | 4 KiB random reads per second, one at a time | 8,000+ local SSD, under 1,500 slow for databases (warning) |
| Saved writes | 4 KiB write + fsync, p99 (p50 in the sentence) | up to 10 ms fast, over 30 ms slow for databases (warning) |

The CPU references are estimates (an Apple M-class core in the dev setup does about 240 MB/s; a current server core at 3 to 3.5 GHz roughly 60 % of that); the work is launchroomd's own, so the numbers compare only with these constants. Tune them with real servers.

## 3. Alerts and notifications

### 3.1 Concepts

| Term | Meaning |
|---|---|
| **Rule** (`App\Enums\AlertRule`) | What can go wrong: built-in, with defaults; teams switch rules off and tune thresholds (`alert_rule_settings`). |
| **Alert** (`alerts`) | One open problem for one subject: (team, rule, subject key) is unique while it is `firing`. It records when it opened, how often it was seen, when it was notified and when it resolved. |
| **Channel** (`alert_channels`) | Where the team hears about alerts: email, Slack, Discord or a generic webhook. Secrets envelope-encrypted. |
| **Delivery** (`alert_deliveries`) | One attempt to tell one channel about one alert event (`fired`, `repeated`, `resolved`, `test`), with its outcome. |

`AlertStatus` (`firing` → `resolved`, `resolved` → `firing` when reopened) owns its transition table; status changes only through `Alert::transitionTo()`.

### 3.2 Raising and resolving alerts

```php
use App\Actions\Alerts\RaiseAlert;
use App\Actions\Alerts\ResolveAlert;
use App\Data\Alerts\AlertSignal;
use App\Enums\AlertRule;
use App\Enums\AlertSeverity;

// Raise (or refresh) an alert. Idempotent: calling it every minute while the
// problem lasts keeps one alert open and notifies once.
resolve(RaiseAlert::class)->handle(new AlertSignal(
    team: $team,                                   // App\Models\Team
    rule: AlertRule::BackupFailed,
    subject: 'backup:'.$instance->public_id,       // stable key of the thing that is broken
    title: 'Backup of postgres failed',            // one line, sentence case, names the object
    summary: 'restic could not reach the bucket. The last good backup is from 3 hours ago.',
    severity: AlertSeverity::Critical,             // optional, defaults to the rule's
    href: route('projects.canvas', …),             // optional: where to look (absolute URL)
    project: $project, environment: $environment,  // optional context (models), shown and used for Activity filters
    serviceInstance: $instance, server: $server,   // optional
    facts: ['Destination' => 'r2-eu', 'Error' => 'timeout'], // optional, ≤ 8 short display strings, never secrets
    occurrence: $run->public_id,                   // optional: a new occurrence of a firing alert (repeat notifications)
    kind: null, value: null,                       // optional: the cause (AlertKind, e.g. restarting) and the measured percentage, for the chip
));

// Resolve it when the problem is gone (no-op when nothing is firing).
resolve(ResolveAlert::class)->handle($team, AlertRule::BackupFailed, 'backup:'.$instance->public_id, reason: 'The next backup succeeded.');
```

- `RaiseAlert::handle()` returns the `Alert` (or `null` when the team switched the rule off). It runs in its own transaction with a row lock on the firing alert; notifications are queued after commit (`DeliverAlertJob` per channel: tries 3, backoff 30/120/600 s, timeout 30 s, idempotent per delivery row).
- Never put secrets, variable values or log excerpts with user data into `title`, `summary` or `facts`: they go to third-party chat services.
- Callers should call `ResolveAlert` from the code path that observes success (next backup succeeded, server came back). Condition rules are also resolved by the evaluator (§3.4).
- `ResolveAlert::handle(Team|int $team, AlertRule $rule, string $subject, ?string $reason = null, bool $notify = true): ?Alert`. Subject keys in use: `service:<service instance public id>`, `server:<server public id>`, `domain:<domain public id>`; pick `<kind>:<public id>` (grammar `AlertSignal::SUBJECT_PATTERN`).
- Tests: `Tests\Support\Alerts::signal()` / `::channel()` / `::fakeDns()` build signals and channels; deliveries are queued `DeliverAlertJob`s (assert with `Queue::fake()` or the `alerts` / `alert_deliveries` tables).

### 3.3 Notification policy (dedup, cooldown, repeat, resolve)

- **Dedup**: one firing alert per (team, rule, subject). A raise while firing updates `last_seen_at`, `occurrences`, the summary and facts, and notifies nothing, unless the signal carries a new `occurrence` and the rule's **repeat window** has passed since the last notification (`deploy_failed`: 10 min; `backup_failed`: 6 h; condition rules: never repeat).
- **Cooldown** (flap guard, 10 min): a raise within 10 minutes of the same alert's resolution reopens that alert (`resolved` → `firing`) instead of opening a new one, and only notifies if its last notification is older than 10 minutes.
- **Resolve**: resolving sends one "resolved" message to the channels that were told about the alert; alerts that were never notified (rule off, no channels) resolve silently.
- **Channels** receive every alert at or above their minimum severity (`warning` default, or `critical` only). Disabled channels receive nothing. Delivery failures are recorded on the channel (`last_error`) and shown in Settings; they never affect the alert.
- Deliveries are kept 90 days, resolved alerts a year (`launchroom:alerts:prune`, daily).

### 3.4 Built-in rules

| Rule | Default | Subject | Source | Severity | Resolves |
|---|---|---|---|---|---|
| `deploy_failed` | on; persistent environments (previews never alert) | `service:<instance public id>` | `DeploymentStatusChanged` → failed; also an automatic rollback by probation going live ("web was rolled back in production", the reason and "New pushes don't go live until you resume deploys."; stored with `kind = rolled_back`, so its chip says **Rolled back**, not "Deploy failed", D124). The rule's label is "A deploy fails or is rolled back" | critical in production, else warning | the instance's next deployment goes live |
| `service_unhealthy` | on | `service:<instance public id>` | evaluator: a replica of the live deployment is `unhealthy`, `exited` or `failed`, or restarted ≥ 3 times in 10 min ("crash-looping"), for ≥ 3 min. Within 24 h of a deploy with a rollback target it adds the fact "Roll back to: dpl_…" and "If the version deployed in the last day caused it, roll back to dpl_… on the Deployments tab." | critical in production, else warning | every replica healthy and no restart for 3 min |
| `server_offline` | on | `server:<public id>` | `ServerStatusChanged` → offline (no contact for 5 min, [03](03-daemon-protocol.md) §3) | critical | the server is online again |
| `disk_full` | on, 90 % | `server:<public id>` | evaluator: newest disk sample (or host health) | warning; critical ≥ 95 % | 5 points below the threshold |
| `disk_filling` (D169) | on | `server:<public id>` | evaluator: `DiskForecasts` over the 10-minute rollups: median growth of the 6-hour steps of the last 48 h, less than 7 days left, at least half full and 1 GB a day, a day of history | warning | more than 10 days left or it stopped growing that fast. The title names the service that makes up at least half of the growth (D172, `DiskGrowth::grower()`), otherwise the disk |
| `certificate_expiring` | on, 14 days | `domain:<public id>` | evaluator: `domains.cert_expires_at` (Caddy renews at 30 days, so < 14 days means renewal keeps failing; `*.localhost` names, served by Caddy's 12-hour internal CA, never alert) | warning; critical < 3 days or expired | renewed |
| `backup_failed` | on | `backup:`, `backup_verify:`, `backup_overdue:` or `wal_archive:` + the instance's public id | backups via `RaiseAlert` (`EvaluateBackupAlerts`, [14](14-backup-and-restore.md)) | critical for failures; warning for overdue backups and WAL lag | `ResolveAlert` on the next success |
| `backup_failed` for launchroom's own backup | on; the control-plane server's team | `control_plane:backup` | evaluator (`ControlPlaneBackups`): the newest control-plane run failed, or no success for `stale_after_hours` (36 h) | critical | the next success |
| `certificate_expiring` for the dashboard domain | on, 14 days | `dashboard:certificate` | the control-plane edge's dashboard certificate, recorded once the dashboard moved to its own domain (`RecordCertificates`) | warning; critical < 3 days | renewed |
| `cpu_high` | on, 90 % for 10 min | `server:<public id>` | evaluator: average `cpu_pct − steal_pct` (the server's own load, D168) of the last N 1-minute samples | warning | average below threshold − 10 |
| `memory_high` | on, 90 % for 10 min | `server:<public id>` | evaluator: average memory used ÷ total | warning | average below threshold − 10 |
| `connections_high` (D180) | on, 80 % for 3 min | `service:<instance public id>` | evaluator: average `connections ÷ max_connections` of managed Postgres, MySQL and MariaDB; previews never alert. The text names the services that connect and their replicas, because every replica opens a pool of its own, and how many connections come from open temporary accesses (`launchroom run`, [09](09-security.md) R39) | warning; critical ≥ 95 % | average below threshold − 10 |
| `vulnerability` | on | `security:<instance public id>` | a finding becomes "Action needed" ([22](22-security-center.md) §5, §10); a new advisory is a new occurrence (repeat after 60 min) | critical when known exploited or CVSS ≥ 9.0 in production, else warning | no open "Action needed" finding on the instance |
| `waf_unavailable` | on | `server:<public id>` | an edge reports its web firewall in `error` for 5 min while routes use it ([22](22-security-center.md) §6.6) | warning | the firewall is on again |
| `ingress_down` | on | `server:<public id>` | evaluator: an online edge's ingress isn't `applied` for 2 min; title "fra-1 isn't serving your domains", the reason and fix ([05](05-networking-ingress.md) §4), facts Port/Program | critical | applied again |
| `certificate_failed` | on | `domain:<public id>` | evaluator: at once on `rate_limited`, otherwise 30 min after the domain's DNS check is ok or proxied; lasting environments only, never `*.localhost` | warning | issued |
| `service_crashed` | **off** (opt-in) | `service:<instance public id>` | a row in `service_crashes` (an exit ≠ 0 or OOM, not `byLaunchroom`, of the live deployment) within 60 min; live, non-preview, not stopped; summary from `ExitMeaning` | warning | an hour without a crash |
| `cron_failed` | **off** (opt-in) | `cron:<instance public id>` | the newest finished run in `cron_runs` failed, or a due run in the last hour didn't start within 3 min while its server was online (schedule from the active revision) | warning | the next run succeeds |
| `control_plane_degraded` | on; the control-plane server's team | `control_plane:services` | `servers.control_plane_health`: not ready in 2 reports in a row, a restartable service down ≥ 5 min or OOM, the scheduler heartbeat older than 5 min, or a watchdog restart in the last hour (one alert); reports older than 10 min raise nothing | warning | ready and every service running |
| `queue_backlog` | on; the control-plane server's team | `control_plane:queues` | the oldest pending job on any Horizon supervisor queue is older than 5 min | warning | under 5 min |
| `update_available` | on | `updates:<team public id>` | after every version check of an image service (`NotifyAvailableUpdates`, D106, [04](04-build-and-deploy.md) §14): one digest of every running app with a new version or a new image behind a moving tag (a version tag that was only rebuilt doesn't count); title "listmonk has an update" or "3 apps have updates", facts per app ("v6.2.0 → v6.3.0", "(major)"). A different set of updates is a new occurrence: repeat after 7 days. Not counted as an open problem in the sidebar | warning | nothing left to update (quietly) |
| `error_rate_high` | on, 5 % for 5 min, ≥ 50 requests | `service:<instance public id>` | evaluator: 5xx ÷ requests over the last N minutes (`request_metric_samples`) | warning; critical ≥ 25 % | below half the threshold |

App updates that fail alert through `deploy_failed` (a deployment that didn't go live, or a probation rollback, worded "listmonk’s update to v6.3.0 didn’t go live in production" with "v6.2.0 keeps running.") and `backup_failed` (the backup before it). Rules other than `service_crashed` and `cron_failed` are on by default (`AlertRule::enabledByDefault()`). Rules about the control plane (`control_plane_degraded`, `queue_backlog`, launchroom's own backup, the dashboard certificate) go to the control-plane server's team. Two conditions may share a rule: the evaluator only resolves alerts with its own subject prefix (`AlertCondition::subjectPrefix()`).

**Where an alert links** (`href`, built with `App\Support\Links`, never a hand-written path; Activity uses the same link):

| Rule | Opens |
|---|---|
| `deploy_failed` | the failed deployment |
| `service_unhealthy` | the service's Logs tab with `level:error` from 10 minutes before (lifecycle events such as exits and failed health checks are runtime lines) |
| `error_rate_high` | the deployment that went live within 30 minutes before the alert opened, else the service's Logs tab with `level:error` over the rule's window. With such a deployment the alert gets the fact "Started 4 minutes after deploy 3b7d5e1", measured from when the alert opened so it stays the same while it fires |
| `cpu_high`, `memory_high` | the server's Resources tab over the last hour (`/servers/{server}/resources?range=1h`; these rules are per server, so there is no service filter) |
| `connections_high` | the project's Resources, filtered to the database, over the last hour |
| `disk_full`, `disk_filling` | the server's Overview at Disk (`#disk`); the text names what takes the most |
| `certificate_expiring` | the service's Settings → Domains at the domain (`#<hostname>`) |
| `backup_failed` | the service's Settings → Backups |
| `vulnerability` | the finding |
| `update_available` | the Projects page's App updates (`/projects#app-updates`) |
| `waf_unavailable` | the Security page's web firewall (`#firewall`) |
| `server_offline` | the server page |
| `ingress_down` | the server's Network tab |
| `certificate_failed` | the service's Settings → Domains at the domain |
| `service_crashed`, `cron_failed` | the service's Logs tab |
| `control_plane_degraded`, `queue_backlog` | Settings → System |
| `backup_failed` (control plane), `certificate_expiring` (dashboard) | Settings → Backups (`/settings/backups`), Settings → Dashboard domain |

Hibernation (D115, [24](24-hibernation.md) §10) never alerts: a `hibernating` replica is none of `unhealthy`,
`exited` or `failed` for `service_unhealthy`, a wake doesn't move the restart count, the `exited` before a hibernation
is `byLaunchroom` (no `service_crashed`), and cron members only exist in previews, which `cron_failed` skips. A wake
that fails is ordinary health from then on. A wake refused for memory raises the attention chip ("Can't wake"), not an
alert, and shows in the activity feed.

The evaluator (`App\Actions\Alerts\EvaluateAlertConditions`, `launchroom:alerts:evaluate` every minute, without overlapping) runs one condition class per condition rule (`App\Services\Alerts\Conditions`, which owns the rule's evaluation and resolve text; thresholds and durations come from the team's resolved rule, defaults from `AlertRule::threshold()`/`duration()`), computes the failing subjects per team, raises them and resolves the rule's firing alerts whose subject is no longer failing. It reads only recent rows (≤ 30 min) and is idempotent. Thresholds (CPU %, memory %, error rate %, disk %, certificate days) and durations (minutes) are validated per rule (`AlertRule::thresholdRange()`).

### 3.5 Channels

| Kind | Configuration | Secret (envelope-encrypted) | Message |
|---|---|---|---|
| Email | up to 10 addresses (default: the person setting it up) | none | launchroom's own mail (Settings → Email, else `MAIL_*`; D175); a calm plain layout: title, summary, facts, "Open in launchroom". While email isn't set up a delivery fails with that reason, and the channel says so with a link to Settings → Email. |
| Slack | incoming webhook URL (`https://hooks.slack.com/services/…`) | the URL | `{text, blocks}`: a section with the title in bold and the summary, a context line (project · environment · server), a button to launchroom |
| Discord | webhook URL (`https://discord.com/api/webhooks/…`, `discordapp.com` accepted) | the URL | `{content: null, embeds: [{title, description, url, fields, timestamp}]}`, `allowed_mentions: {parse: []}` |
| Webhook | any `https` URL | the URL and a signing secret `lrwh_…` (generated, shown once, rotatable) | the JSON event below, HMAC-signed |

- **Deploy news** (U62, D124, `alert_channels.events`, a list of `live`, `rolled_back`, `preview_ready`; empty for new channels): besides alerts, a channel can hear good news. `SendDeploymentNews` (on `DeploymentStatusChanged` → active, release deployments only) runs `QueueDeploymentNews`: a deployment of a lasting environment going live is `live` ("web is live in production", the commit, the address), one with a `rollback_reason` is `rolled_back`, and a preview environment whose current deployments are all live is `preview_ready` ("Preview of #42 is ready", the pull request), once per set of live deployments (a cache key over their ids, so two services finishing together send one message). Deliveries reuse the alert pipeline: `alert_deliveries.deployment_id` instead of `alert_id`, `DeliverAlertJob`, retries, the channel's last delivery line. Webhook `type`s `deployment.live`, `deployment.rolled_back`, `preview.ready`, the same body as an alert with `rule`/`severity` null, `id` the deployment, plus `address` and `pullRequest`; Slack gets a 🚀, Discord a green bar. A paused channel hears nothing. Set in the channel's ⋯ menu, **Deploy news…** (three checkboxes; `PATCH …/channels/{ach}` with `events`). **Import news** (D134.3): `import_finished` and `import_needs_you` in the same list; `NotifyImportRun` queues a delivery per subscribed channel when a run ends or starts waiting on the user, `alert_deliveries.import_run_id` names it, webhook types `import.finished` and `import.needs_you` with counts and the source's label only (`AlertMessages::forImport`, never a value read from the source).
- **Fallback channel** (D90, `alert_channels.fallback`, `allow_private_hosts`; `SetFallbackChannel`, audited): one channel per instance is also used by the servers when the dashboard is down. The channel row's ⋯ menu has "Also use when the dashboard is down" and "Allow a private address" (set explicitly, never inferred), with the line "Also used by your servers when the dashboard is down". Instance owners only (`manageInstance`), a channel of the control-plane server's team; webhook, Slack, Discord, or email when `InstanceMail::relay()` has an SMTP login on a DNS host: the saved SMTP server, the API provider's SMTP server with the same key (Resend and Amazon SES on 2587, Postmark on 2525), or the `MAIL_*` values (D175). An enabled channel whose last delivery failed is a row in Needs attention for people who manage channels. Saving, changing or deleting it re-renders the control-plane server and the peer (`FallbackWatchdog`, `system.watchdog`, [03](03-daemon-protocol.md) §5.1); launchroomd sends constant messages itself ([11](11-installation-and-dev.md) §2.6, [09](09-security.md) R43). "Allow a private address" is bound to the URL the owner saw: a new URL (`UpdateAlertChannel`, any channel manager) turns it off again (audited as `allowPrivateHostsOff`). launchroomd keeps a floor even with it on (`watchdog.blockedAddr`): loopback, link-local and metadata (`169.254.0.0/16`, `fe80::/10`, `fd00:ec2::254`), unspecified, multicast, the mesh (`100.64.0.0/10`, `fd7a:115c:a1e0::/48`) and reserved ranges are never dialled; a NAT64 address (`64:ff9b::/96`) is judged by the IPv4 address it carries.
- Every request goes through `SafeHttpClient` (https only, resolved once, private/reserved addresses refused, pinned IP, no redirects, 5 s connect / 15 s total, [09](09-security.md) R5). Slack and Discord URLs must match their host and path grammar (no port, query or fragment, each refused on its own). Text from outside (pull request titles, commit messages, names) never turns into markup: Slack escapes `&`, `<`, `>`; Discord backslash-escapes its markdown characters in title, description, fields and footer (`DiscordSender::text`); email runs Laravel's Markdown with secured encoding (`Markdown::withSecuredEncoding()`), so `[`/`]` in a value can't make a link or a remote image. The display hint stored in clear is only host + the last 4 characters (`hooks.slack.com · …x7Qa`).
- Channel secrets use the destination scheme ([09](09-security.md) R13): a per-channel data key wrapped by the KEK (context `alert_channel:<public id>`), values with associated data `alert_channel|<team id>|<public id>|<field>`; `launchroom:keys:rotate-kek` rewraps them. Secrets are `$hidden`, never in props, never logged; the webhook secret is revealed only once in the creation response flash.
- **Webhook event** (`Content-Type: application/json`):

```jsonc
{ "type": "alert.fired",               // alert.fired | alert.repeated | alert.resolved | alert.test
  "id": "alr_01J…", "rule": "deploy_failed", "severity": "critical", "status": "firing",
  "title": "web failed to deploy", "summary": "…", "url": "https://launchroom.example.com/p/…",
  "team": {"id": "team_…", "name": "Acme"},
  "project": {"id": "prj_…", "name": "shop"}, "environment": {"id": "env_…", "name": "production"},
  "service": {"id": "svc_…", "name": "web"}, "server": null,
  "facts": {"Commit": "3b7d5e1"}, "openedAt": "…", "resolvedAt": null, "sentAt": "…" }
```

  Headers: `X-Launchroom-Event` (the type), `X-Launchroom-Delivery` (unique per attempt series, for receiver-side dedup), `X-Launchroom-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>`. Receivers recompute over the raw body, compare in constant time and reject `t` older than 5 minutes. The body is encoded once and those exact bytes are signed and sent.

### 3.6 UI

- **Server outages** (D181): instance owners whose dashboard has no second server watching it see on Settings → Notifications and in Get started that the server can't report its own outage, with the `/up/ready` address for an outside monitor (`App\Queries\OutageCoverage`). Adding a channel in Get started sends its test in the same request (`sendTest`).
- **Settings → Notifications** (`/settings/notifications`, Team group; `alerts.manage` = owner/admin to change, everyone in the team can see). The page is configuration; open alerts live in Activity. Since D124 (U40) it reads top to bottom as: open problems, where we tell you, then what we tell you about as a **preset** first. While any are open it starts with one row, "3 problems are open" with the most severe status icon and **View in Activity** (`/activity?kind=alerts&state=open`), and under it the two most severe as single-line rows (title, age, chevron to the alert's `href`):
  - Without channels: one guided card **"Add a notification channel"** with four tiles (Email, Slack, Discord, Webhook, monochrome icons), then the one field that kind needs (pre-filled email), **Send a test**, and a quiet result line ("Sent. Check #ops" / the error in one sentence). Done in under a minute.
  - With channels: "Channels" rows (icon, name, hint, last delivery "Delivered 2m ago" or the failure, "Also tells you about deploys going live and previews ready", Send test, ⋯ Deploy news… / Pause / Only critical / Remove behind a confirm popover) and "Add another". **Send test** answers in its row, not in a toast (flash `alertTestResult` `{channel, ok, message}`): "Sent. Check the Slack channel this webhook posts to." with a green ✓, or "The test didn't arrive." and the cause with a red ✕. A just-added channel's Send test is the page's primary button.
  - **Alert rules**: three `OptionCards` first, **Recommended** (every rule's default, `AlertRuleData.recommended` and the default thresholds), **Only critical** (the rules that are critical by default, `critical`: a deploy fails, a service is down, a server goes offline, a backup fails, a server stops serving your domains) and **Custom**; the page shows whichever the saved rules match (`features/alerts/presets.ts`). Picking a preset sets the rows, saved through the floating `UnsavedBar`. The 18 rules sit behind one "Each alert, 13 of 18 on" disclosure, open by itself for Custom: one row per rule with a switch, the threshold as a sentence ("Above 90 % for 10 min") with **Adjust** to open the number fields, and rules about launchroom itself (`forInstanceOwner`: `control_plane_degraded`, `queue_backlog`) marked "For the instance owner". Under each rule a muted line says when it last opened an alert for the team, "Last alert 3 days ago: orders-db is offline" (`AlertRuleData.lastFiredAt`, `lastFiredTitle`), or "No alerts yet".
- **Where the broken thing lives**: firing alerts also show on what they are about, as one calm `AlertsChip` (components/attention-chip.tsx: a neutral chip whose icon carries the severity, red ✕ critical or amber ⚠ warning, with a short label as the non-colour cue, "+1" for more) linking to the alert's `href`: canvas nodes and the service panel header (alerts with the service instance), server cards and the server hero (alerts about the server alone; "offline" is left out there because the status says it) and, as `ProjectSummaryData.openAlerts`, the projects list. `App\Queries\OpenAlerts` reads them per environment, server or project, always within one team, most severe first; the label comes from the rule and the alert's stored cause and number (`alerts.kind`, `alerts.value`; the backup kind from its subject key), never from parsing its title or facts ("Errors 8%", "Disk 93%", "Restarting", "Backup overdue"). `RaiseAlert` and `ResolveAlert` broadcast `canvas.changed` after commit when an alert about an environment opens, reopens, escalates or resolves (not on the minute-by-minute refresh), so nodes update live.
- **Activity** (D125): the page leads with **Open alerts** while any fire (`TeamActivity::openAlerts`, `ActivityOpenAlertsData`): the exact count (the sidebar's and More's number: firing alerts except available updates), the three most urgent rows (critical first, then newest; the summary on two lines, project and "Opened 2h ago" under it) and **Show all N open alerts**, which is the Alerts filter with **Open only** (`state=open`). Below, alerts appear in the feed as entries ("**web** failed to deploy", open or resolved, with the time it was open) with an icon for what they are about (`ActivityEntryData.topic` from the rule: deploy, health, disk, backup, security, …); the project activity shows the project's alerts and has the Alerts filter too. Vulnerability alerts opened less than 30 minutes apart (one check) are one entry, "3 security updates: node, lodash and next" (D107, [22](22-security-center.md) §10). Alerts closed because their project or environment was deleted (or their server removed) fold into one row at the deletion, "Closed 4 alerts: the project was deleted", with their titles under it. The feed shows 50 entries and **Load older** adds 50 (`limit`, at most 500).
- Copy: what happened, then the reassurance, then where to look; never "agent"; no exclamation marks.

### 3.7 Permissions

`Permission::ManageAlerts` (`alerts.manage`): owner and admin. `AlertChannelPolicy` (view: team members; create/update/delete/test: `alerts.manage`), `AlertPolicy` (view: team members). Every controller action authorizes; channel ids are team-scoped bindings.

## 4. Audit log forwarding (D50, [09](09-security.md) R34)

Every destination receives the same records, in chain order, from its own cursor (at least once; a receiver dedupes by `id`):

```jsonc
{"type":"event","id":812,"prevHash":"<64 hex>","hash":"<64 hex>",
 "fields":{"team_id":3,"actor_type":"user","actor_id":7,"action":"server.revoked","subject_type":"server","subject_id":"srv_…",
           "ip":"203.0.113.9","user_agent":"…","meta":{…},"created_at":"2026-10-19T12:00:00.123456Z"}}
{"type":"checkpoint","id":40,"eventId":812,"count":812,"hash":"<64 hex>","createdAt":"…Z","instance":"ins_…","kid":"cp-2026-10","signature":"<base64>"}
```

`fields` are exactly the hashed fields, so `sha256(prevHash ‖ "\n" ‖ canonical_json(fields)) = hash` can be checked anywhere, and a checkpoint with the control-plane public key (protocol/SIGNING.md §7; shown in Settings → Certificates & audit and by `launchroom:audit:verify --public-key`). A checkpoint travels in the batch that contains its entry.

- **Webhook**: `POST` of `{"type":"launchroom.audit.batch","version":1,"instance","sink","batch":"<first>-<last>","records":[…]}` (≤ 200 records), headers `X-Launchroom-Event: audit.batch`, `X-Launchroom-Delivery: <sink>:<first>-<last>` (stable across retries), `X-Launchroom-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>` like alert webhooks (§3.5). Any 2xx is a delivery. "Send test" posts `launchroom.audit.test`.
- **Syslog over TLS**: RFC 5425 octet counting, one RFC 5424 message per record: `<110>1 <entry time> <dashboard host> launchroom - audit|checkpoint - <record JSON>` (facility 13 log audit, severity informational). The peer is verified against the system roots or the pasted CA for the entered host name (SNI); the TCP connection goes to the address UrlGuard vetted. No acknowledgements: written bytes count as delivered.
- **S3**: one object per batch (≤ 1000 records; a smaller batch waits until its oldest entry is 5 minutes old), `<prefix>/launchroom-audit/<instance>/<yyyy>/<mm>/<dd>/<first id>-<last id>.jsonl` (12-digit ids, JSON Lines), `PUT` with `If-None-Match: *` (never overwritten; a 412 for an earlier attempt's object counts as delivered), SigV4, path-style. With Object Lock on the bucket (detected by "Send test": `GET ?object-lock`) and a lock period chosen, each object carries `x-amz-object-lock-mode` (GOVERNANCE/COMPLIANCE), `x-amz-object-lock-retain-until-date` and `x-amz-checksum-sha256` (S3's required integrity checksum; Content-MD5 isn't used). Without Object Lock, the keys you give can delete objects: use keys without `s3:DeleteObject`.
- Delivery runs right after every audit entry commits (`DeliverAuditSinkJob`, one per sink at a time) and every minute (`launchroom:audit:deliver`) for retries and backlog: a failure keeps the cursor, records a safe message and waits 30 s × 2ⁿ (≤ 1 h); "Retry now" and resuming skip the wait.

## 5. Request analytics (D62)

A basic overview of how many requests each service serves and of what kind: requests per hour by status class, the most requested paths, referrer hosts and a coarse client class. It is not a replacement for a web analytics product: no visitors, sessions, pages per visit or locations.

### 5.1 Collection and privacy

The edge aggregates everything; nothing per request is stored or forwarded (the request trace travels in the response, [23](23-request-trace.md)).

- **Request counts** are the request metrics of §1: launchroomd already sends per (route, minute, server) counts by status class. Analytics reads them; it adds no second count.
- **Caddy** (`internal/ingress/caddy`): the first route of `lr-https` is a non-terminal `log_append` route without a matcher that adds `lr_referer` = `{http.request.header.Referer}` and `lr_agent` = `{http.request.header.User-Agent}` to the access line. The `filter` encoder then reduces them inside Caddy with `regexp` filters (Go's regexp, tested with the same patterns in `accesslog_test.go`):
  - `request>uri`: `(?s)[?#].*$` → empty, so the query string and fragment never leave Caddy;
  - `lr_referer`: only the host of the referrer URL (scheme, credentials, port, path and query removed);
  - `lr_agent`: a bot keyword (`bot`, `crawl`, `spider`, `curl`, `python`, `headless`, …) if the user agent contains one, else `Mozilla` if it starts with it, else empty. The rest of the user agent never leaves Caddy.
- **launchroomd** (`internal/traffic`, `analytics.go`, `normalize.go`) folds each line into the open **10-minute window** of its route:
  - **Path normalisation**: the query string and fragment are cut again; segments that are numbers, UUIDs, hex hashes of ≥ 16 characters or random-looking tokens (≥ 16 characters of letters, digits, `-`, `_`, with digits and letters and no run of five lowercase letters) become `:id`; `123.json` becomes `:id.json`; segments over 64 bytes or with characters outside printable ASCII become `:id`; the path is cut at a segment boundary to ≤ 128 bytes and ends with `/...` when cut. URIs that are not a path (`*` of `OPTIONS`) count as "other".
  - **Per path**: requests, 4xx and 5xx.
  - **Referrer hosts**: valid hostnames only. A referrer that is one of the route's own hosts is navigation inside the site and is not counted; another launchroom route counts.
  - **Client class**: browsers (`Mozilla` without a bot keyword), bots and crawlers, other (no user agent or anything else).
- **Cardinality**: while a window is open, at most 1,000 distinct paths and 200 referrer hosts per route and 20,000 keys per edge are tracked; requests with a new key after that count as "other". When the window completes, the top 50 paths and 20 referrers are reported and the rest summed into `otherPaths` / `otherReferrers`. Completed windows ride in every report until one carrying them was accepted (≤ 1,024 buffered, oldest dropped). A window open while launchroomd restarts is lost; request counts are not affected.
- **Never stored**: client addresses, query strings, full URLs, full user agents, cookies, headers. Paths are what the application exposes; an application that puts a secret into a path segment (not a query string) and does not look like an id could show it in the top paths, so the docs advise against secrets in paths.

### 5.2 Protocol

`ReportMetrics.analytics: [RequestAnalyticsSample] (≤ 1024)`, daemon feature `requestAnalytics` (`protocol/CHANGELOG.md` "Request analytics"):

```jsonc
{ "route": "rt_01J…", "at": "2026-10-17T12:00:00Z",   // window start, a multiple of 10 minutes, UTC
  "requests": 412,                                      // ≥ 1
  "paths": [{ "path": "/products/:id", "requests": 130, "status4xx": 6 }],   // ≤ 50, unique
  "otherPaths": { "requests": 22, "status4xx": 3 },
  "referrers": [{ "host": "news.ycombinator.com", "requests": 51 }],       // ≤ 20, unique
  "otherReferrers": 4,
  "browsers": 370, "bots": 35, "otherAgents": 7 }
```

Validation on both sides: `RequestPath` is `/` plus printable ASCII without `?` and `#`, ≤ 128 bytes; hosts follow the `Hostname` grammar; paths plus `otherPaths` add up to `requests`; referrers and the client classes don't exceed it; 4xx + 5xx of a path don't exceed its requests. The dashboard (`MetricSamples::analytics`) drops an item that doesn't fit instead of failing the report, accepts windows up to 24 hours old and stores them idempotently per (server, route, window). The feature is only used to tell users that an older edge sends no paths (`serversWithoutPaths`).

### 5.3 Storage, rollups, retention

`request_analytics_samples` ([07](07-data-model.md)): PK (`server_id`, `route_id`, `resolution`, `at`), `service_instance_id`, `project_id`, `requests`, `paths` (jsonb `[{p, r, e4, e5}]`), `other_requests`, `other_4xx`, `other_5xx`, `referrers` (jsonb `[{h, r}]`), `other_referrers`, `browsers`, `bots`, `other_agents`; attributed like request metrics (§1.3).

- **Rollups** (`RollupRequestAnalytics`, run by `launchroom:metrics:rollup` every 10 minutes): 10-minute rows → hourly rows (recomputed for the last 3 hours) → daily rows (recomputed for the last 3 days), counts summed, the merged lists cut to the top 50 paths and 20 referrers with the rest folded into `other_*`.
- **Retention**: 10-minute rows 48 hours, hourly rows `launchroom.analytics.hourly_retention_days` (`LAUNCHROOM_ANALYTICS_HOURLY_RETENTION_DAYS`, default 7), daily rows `daily_retention_days` (`LAUNCHROOM_ANALYTICS_DAILY_RETENTION_DAYS`, default 90). Request counts keep the request metrics' retention (§1.3).
- Volume: at most one row per route, server and window, each ≤ 50 + 20 list entries.

### 5.4 Reads, UI and API

`App\Queries\RequestAnalytics` and `TeamAnalytics` read each resolution where it is complete (`App\Queries\AnalyticsTiers`): the finest rows (1-minute counts, 10-minute analytics) for the last two hours, 10-minute counts and hourly analytics before that, and for daily buckets daily rows before yesterday. Ranges (`AnalyticsRange`): **Hour** (`1h`, six 10-minute buckets: the finest analytics and firewall rows are 10 minutes, D109), **Day** (`24h`, hourly, the dashboard's default, like every observe page, docs/08 §1), **Week** (`7d`, hourly, the API's default), **Month** (`30d`, daily). The result (`AnalyticsData`): per-bucket counts per status class (`status2xx` … `status5xx`, `statusOther` for 1xx) plus `blocked`, totals and the previous period's requests, error rate and blocked count, the split by server and by service, the top 25 paths with 4xx/5xx/blocked counts, the top 10 referrer hosts, client classes, `serversWithoutPaths` and the range's deploy markers (`deploys`, `App\Queries\DeployMarkers`).

**Blocked by the web firewall.** A request the firewall refuses gets a 403 from the edge's errors route inside `lr-https`, so it is an access log line of its route like any other and request metrics count it as a 4xx (confirmed by the daemon integration test `TestWafBlocksAndReports`, which checks the access log counts of the blocked requests). Analytics reads `waf_samples.blocked` (docs/22 §6.5; 10-minute rows for Hour, Day and Week, hourly rows for Month and the previous period; `App\Queries\BlockedRequests`) on the same buckets and carves it out of 4xx per bucket, per path (the firewall's top paths, matched by the same normalised path) and per project, clamped at zero where the two windows don't line up. `status4xx` is therefore the app's own client errors and `blocked` its own class; the classes still add up to the requests. Log only detections are never subtracted: those requests were served.

**Too few requests (D125).** An error share means something from 50 requests on (`RequestMetrics::MIN_REQUESTS`, mirrored as `MIN_REQUESTS` in `features/metrics/format.ts`): one failure in five requests is not "20% errors". Below that the server sends `errorRatePct`, `previousErrorRatePct`, a project's `clientErrorPct` and a split's `errorRatePct` as null (`RequestMetrics::share`) while the counts stay. The tiles then show the count out of the requests ("1 of 5 requests") with "Too few requests to compare" instead of a delta, a path's error cells show the count (the share in a tooltip, never red), and the requests delta only shows against a previous period with at least 50 requests. The same rule as the deployment page's comparison. **launchroom's own paths** (`/.well-known/launchroom/…`, the wake endpoint of docs/24) are left out of the top paths in both reads. Words follow design-system §3.3: table headers "Not found etc." and "Server errors" (4xx/5xx in their tooltips), "Slow requests (p95)" on Resources, the Blocked tile's link says "Firewall".

- **Analytics in the sidebar** (`/analytics`, page `analytics`, `TeamAnalyticsController`; data from `GET /analytics/-/data?range=`, `TeamAnalytics` → `TeamAnalyticsData`): every project of the current team, all environments, for members who may view the team's projects (`ProjectPolicy::viewAny`). Header with the range select; stat tiles (requests with the change, server errors as a 5xx share with a coloured delta, client errors as a 4xx share, both under the minimum as counts, **Blocked** with the share of requests and a neutral delta, its **Firewall** link to the Security page's firewall section); **Requests per hour by project** as `StackedBars`: the four busiest projects in their palette slot (a slot already used in the chart moves to the next free one), the rest summed into a grey "Other (n)", with the legend, readout and table view naming every series; **Projects**: one row per project with traffic (colour swatch matching the chart, the project's icon and name, requests, share, change, error rate, blocked count, sparkline) linking to its production Analytics tab; **Top paths** across projects (project name and path) and **Servers** when more than one edge served traffic (grouped by server identity; a revoked server keeps its own row marked "(removed)", `AnalyticsSplitData.removed`, since a new server may have taken its name). Empty state as on the project page. The query is a fixed number of grouped queries (counts per project, server and bucket; the previous period per project; top paths per project and path; covered traffic), scoped by `project_id IN (team's projects)` on the (`project_id`, `resolution`, `at`) indexes, with the same tiers as below (`AnalyticsTiers`).
- **Drill-down**: Analytics → project (its Analytics tab, `/p/{project}/{env}/analytics`) → service (the same page with `?service=svc_…`; the select and the Services list keep the URL in step, the URL wins on load). The project page starts with breadcrumbs "All projects / <project> / <service>"; the project crumb clears the service filter. The project top bar's Analytics tab opens the same view.
- **Project → Analytics → Traffic** (`/p/{project}/{env}/analytics`, page `projects/analytics` with `view: 'traffic'`, the tab after Logs; data from `GET /p/{project}/-/analytics?environment=&service=&range=`): the header shared with Resources (§2.3: the two views as tabs that keep range and service, a service select where `?service=` preselects by public id or slug, the range select); four stat tiles (requests with the change against the previous period, server errors as a 5xx share with a coloured delta and **See in Logs** (the project's Logs over the range, `level:error`, for the selected service) when there were any, client errors as a 4xx share of the app's own, **Blocked** with the share of requests, a neutral delta and a link to `/security?service=…` or `?project=…#firewall`); **Requests per hour** (per day for a month) as `StackedBars` by status class in the shared request breakdown (`components/charts/request-breakdown.ts`, design-system §9): 2xx signal, 3xx grey, 4xx amber, **Blocked by firewall** violet and hatched, 5xx red and hatched; legend with totals, readout per class, a table view, deploy markers that link to their deployment, and a drill-down on each bucket ("Logs from 14:00 to 15:00", "Errors from 14:00 to 15:00", opening the project's Logs at that window, filtered to the selected service); **Top paths** (path, requests and share as a bar behind the row, "Not found etc." and "Server errors" shares, a quiet "12 blocked by the firewall" line under the path when the firewall refused requests to it; "Other paths" last); **Referrers** and **Clients** with shares; **Servers** when more than one edge served traffic; **Services** when all services are shown and more than one had traffic (selecting one filters). Empty names the cause (D109, `App\Queries\TrafficReadiness` → `TrafficReadinessData`, a page prop that refreshes every 15 s while nothing serves): *not serving* when no service with an address serves (every one is stopped, crashed, not deployed, failed or on a server that is down; the statuses come from `ServiceStatusIndex`, D108): "Nothing is running in production, so no requests reach it." with one row per such service (logo, name, status word and cause) and its remedy for people who may deploy ("Start web to see traffic."); *no address* when no service has a domain: "No service in production has an address yet."; *waiting* when something serves: "No requests in the last 24 hours." with the address to open. With a service selected, the same for that service. Team Analytics says the same across the team's production environments, with links to the services instead of buttons; paths not there yet: "…appear here within 10 minutes", or "Update <server> to see the most requested paths" for older edges.
- **Projects list**: each project card shows production's requests per hour of the last 24 hours as a sparkline with the total ("1.2K req · 24h"), only when there was traffic.
- **API** (ability `read`): `GET /api/v1/analytics?range=` returns the team overview (`TeamAnalyticsData`) of the token's team; `GET /api/v1/environments/{environment}/analytics?range=` and `GET /api/v1/environments/{environment}/services/{service}/analytics?range=` return `AnalyticsData` (tag "Analytics" in the OpenAPI document).

Runtime and build log lines, their search, absolute windows and the download of a search (plain text or NDJSON, at most 10,000 lines) are in [08](08-dashboard-ux.md) §12.

## 6. Container lifecycle events (D68)

What happens to a workload's container is reported by launchroomd as typed events and worded by the dashboard, so the deployment log and the Logs tab say when a container started, crashed, failed its health check or was stopped, and why ([04](04-build-and-deploy.md) §8.1).

### 6.1 Collection

- **Sources** (`internal/reconcile/lifecycle.go`, `exitwatch.go`, `liveness.go`): the reconciler's own actions (`created`, `create_failed` with a typed `code`, `stopped` and `removed` with a typed reason: `drained`, `not_desired`, `spec_changed`, `duplicate`, `port_not_bound`; `restarted` with reason `health` from the liveness restart) and the difference between two inspections of the same container, with Docker's own times (`started`, `exited`, `restarted` with Docker's restart count). Health check transitions (`health_passing`, `health_failing` with the error and the failures in a row) come from the probe monitor.
- **Exits** are caught at the moment of exit: launchroomd waits on every container's next exit (Docker's wait) and reads the exit code, the OOM flag, the signal and the run's last 100 lines (16 KiB) before Docker's restart policy starts it again; a restart in between keeps the code, with OOM unknown. `byLaunchroom` marks exits launchroomd caused (stop, remove, liveness), which carry no lines. `exited` carries a `code` when the lines say the start command couldn't run. `stopped` and `removed` carry the last 100 lines. Exits while launchroomd was down are reported once from its persisted marks ([03](03-daemon-protocol.md) §5.2).
- **Timing**: every reconcile pass, plus a look every 2 s at starting workloads (not yet healthy for 30 s, at most 15 minutes after their start), so a crash at start is reported within seconds. Containers that started or exited before launchroomd started are reported once from the persisted marks, then not again.
- **Delivery**: `Report.events` (≤ 256 per report and ≤ 1 MiB of output, ≤ 1,024 buffered, oldest dropped), repeated until a report carrying them was accepted; `seq` is unique per launchroomd (Unix µs), so the dashboard stores each event once. No Docker event stream: dockerd-guard would need a streaming route filtered per event, and events lost while launchroomd restarts would have to be rebuilt from the state anyway.
- **Issues** (`WorkloadStatus.issue`): `crash_loop`, `loopback_only`, `wrong_port`, used to fail rollouts at once, and `unresponsive` (liveness gave up after 3 restarts in an hour). `WorkloadStatus.failure` carries typed pull, create and start failures.
- **Startup output**: a starting workload's output is shipped from its first line (step `startup`, at most 1,000 lines, nothing persisted) also when the environment keeps no runtime logs.

### 6.2 Storage and display

- `RecordWorkloadEvents` stores each event as a log chunk of its deployment (`source_kind` deployment, `stream` system, a level per kind) in the step the deployment was in (`rollout`, `health`, `route`; `runtime` once it is live, then with the exit's last lines). Lines are masked like every deployment log line and kept with the deployment (not runtime retention). Startup output goes to the same step (`StoreLogBatch`).
- **Exit meanings** (`App\Support\Deployments\ExitMeaning`): 137 is out of memory only when launchroomd saw the OOM flag; with `byLaunchroom` it is "stopped by launchroom after its stop timeout"; otherwise "killed (SIGKILL)" and the reason is unknown. It also words 127, 126, 139, 143, 130, 134, other signals and 1. The signal comes from launchroomd, else from code − 128. Typed failures read as phrases ("the image is built for a different processor").
- **Kept facts**: `placements.last_exit` (`ContainerExitData`) gains `signal`, `byLaunchroom`, `failure` and `message`; a pull failure without an event is stored there too, so fatal codes fail the rollout at once. Once a deployment is live, the tails of `stopped`, `removed` and `restarted` go into its log. `RecordWorkloadRuns` keeps `cron_runs` (a `started` opens a run, an `exited` closes it) and `service_crashes` (an exit ≠ 0 or OOM of the live deployment, not by launchroom), unique per (workload, time), pruned after 30 days; they feed `cron_failed`, `service_crashed` and the cron panel.
- Words (`LifecycleLines`): "Container exited with code 137: it was killed (SIGKILL)", "Restarted by launchroom: health check failing for 5m0s: HTTP 503 …", "Container created (replica 1, server-2)", "Container started (replica 1, server-2)", "Container exited with code 1 (replica 1, server-2)", "Out of memory: the container was killed (…). Raise its memory limit in Settings → Scaling.", "Container restarted (attempt 4, …)", "Health check failed: GET / on :8000 → connection refused (3/3, …)", "Health check passed: GET / on :8000 (…)", "Container stopped by launchroom (replaced by deployment dpl_…, …)", "Container removed by launchroom (the service was stopped, …)".
- A server writes only about what it runs: the workload's placement on it, one just retired (`RetiredWorkloads`, 2 hours, so a failed rollout's last events still land) or the event's deployment with a task or placement there.
- The Logs tab shows them with the runtime lines (they are not build output). The placement keeps the last exit (`placements.last_exit`) for failure messages, the health check's progress (`placements.probe`) for the Health step and the issue (`placements.issue`).
- No alert fires for a stopped service (its unhealthy rule skips stopped instances).

## 7. Build and deploy log retention

Runtime lines have their own retention ([08](08-dashboard-ux.md) §12, `PruneRuntimeLogs`). Build and deploy output (`log_chunks` with `runtime = false`: plan, build and release task lines, rollout and health lines, lifecycle events, startup output) is bounded too, both in what is kept and in what a server can write:

- **Retention** (`App\Actions\Logs\PruneBuildLogs`, run by `launchroom:logs:prune` every 15 minutes next to `PruneRuntimeLogs`): chunks of a deployment that ended (failed, cancelled, superseded) more than `launchroom.logs.build_retention_days` ago (`LAUNCHROOM_BUILD_LOG_RETENTION_DAYS`, default 90) are deleted, except for the newest `build_keep_deployments` (10) deployments of each service instance, so a service's recent history keeps its steps. A live deployment keeps its log however old it is. Chunks of tasks without a deployment (backups, inventory scans and the like) go the same number of days after the task ended; one-off commands keep their output as long as their run (`PruneCommandRuns`, D105). Deletes run in batches of 5,000.
- **Ingestion** (`StoreLogBatch`): a server writes only about what it runs (docs/03 §9). On top, chunks of a task, or of a deployment that failed, was cancelled or superseded, more than `launchroom.logs.late_minutes` (60) after it ended are dropped and logged, and so are non-runtime chunks beyond `max_source_mb` (`LAUNCHROOM_LOG_MAX_SOURCE_MB`, default 64 MiB of stored lines) per deployment, or per task for a task without one. The budget counts stored bytes, so fresh sequence numbers from a compromised or misbehaving launchroomd can't get around it. Runtime chunks are not counted: their retention caps them.
