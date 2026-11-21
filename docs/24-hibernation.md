# 24: Hibernation

Hibernation stops a service's containers when nobody uses it and starts them again when the next request arrives at its
domain. The memory is free while it hibernates. Previews hibernate by default; other environments opt in per service.
Decision D115. Research input: the sleep lab of 2026-11-21 (cold starts, suspend techniques, request holding in Caddy).

User-facing words: **Hibernation**, **Hibernating**, "Hibernation off", **Wake now**, **Hibernate now**. UI copy never
says daemon or agent; it talks about servers.

## 1. Goals and non-goals

Goals:

- Free the memory of idle previews and rarely used services on one or two servers.
- The first visitor after a hibernation gets the page, slower by the app's start time (0.1 to 1.5 s for the stacks in
  the lab). Nothing is lost: data volumes and the container stay.
- launchroomd decides and acts locally (D4, D51): hibernation and wakes work while the dashboard is unreachable. The
  dashboard is never in the wake path.
- No Caddy config reload per wake or hibernation.
- Everything that treats "not running" as a problem (status, alerts, probation, fail open, backups, crons) knows the
  difference.

Non-goals:

- Serverless or scale to zero per request. A woken service is an ordinary long-running container again until it is idle
  for the configured time ([01](01-vision-and-principles.md)).
- Pausing (`docker pause`), memory reclaim and CRIU. Pause frees no memory; freeze plus reclaim crashed the JVM and
  MySQL in the lab; CRIU needs a host install and can't dump Node or Python processes on common kernels. Stop and
  start is the only technique (lab §2).
- Waking across servers. A service hibernates only when every replica runs on the server that is the edge for all of
  its domains and nothing reaches it over the private network or the mesh (§3.2).
- Evicting other services to make room for a wake.
- Hibernating databases of lasting environments on their own.

## 2. Behaviour

### 2.1 Modes

A service instance has one of three modes (Settings → Hibernation):

| Mode | Stored value | Behaviour |
|---|---|---|
| Off | `off` | Never hibernates. |
| On, with a wake screen | `wake_screen` | Top-level browser navigations see a "waking up" page that opens the original URL when the app is ready (§6.4). Every other request waits. |
| On, requests wait | `hold` | Every request waits until the app is up (at most 30 s). |

**Hibernate after**: 5 min, 15 min, 30 min (default), 1 h, 3 h, 12 h or 24 h without a request that counts (§7).

### 2.2 Defaults

| Environment | Default | Scope |
|---|---|---|
| Preview | On, with a wake screen, after 30 min | The whole preview environment hibernates and wakes together, databases included (§5). |
| Production and lasting | Off | Opt in per service. Databases, workers and crons are never offered the setting. |

Previews:

- Project settings → Previews has "Hibernate previews" (switch, default on), "Hibernate after" (default 30 min) and the
  mode (default with a wake screen). Stored as `preview_settings.hibernation_enabled` (default true),
  `hibernation_idle_minutes` (30) and `hibernation_mode` (`wake_screen` or `hold`); `PreviewSettingsInput` takes them as
  optional fields (omitted: unchanged). A change re-renders the servers of the project's previews.
- Each preview environment can turn it off: environment settings → Hibernation "Project default" / "Off"
  (`environments.hibernation`, null = project default, `off`).
- A preview whose services don't all run on its edge server doesn't hibernate; its settings show the reason (§3.2).
- Preview expiry is unchanged: a preview is still destroyed `expiry_days` after its last push, hibernating or not.

### 2.3 Applying a change

Hibernation is an operational setting, like the firewall mode and Stop (D68): a change applies at once (a new NodeState
render), is not staged, needs no Deploy and is not part of `launchroom.json` in this phase. Turning it off wakes the
service (trigger `policy`). Changing "Hibernate after" applies to the running idle timer.

Toast after turning it on: "Hibernation is on. web hibernates after 30 minutes without requests."

### 2.4 Manual actions

- **Wake now** (panel header of a hibernating service, the previews list, the attention popover): task `hibernation`
  with `action: wake`. If the memory check refuses (§8), the panel shows "Not enough free memory: web needs about
  180 MB, the server has 90 MB" with **Wake anyway** (`force: true`).
- **Hibernate now** (panel actions menu while awake and hibernation is on): task `hibernation` with
  `action: hibernate`. Not offered while a hold applies (§4.5); the menu item is disabled with the hold's text.
- Both need the same ability as Start and Stop (D68) and write audit entries `service.woken` and `service.hibernated`
  (meta: environment, instance, trigger manual). For a preview group the subject is the environment.

## 3. Eligibility

### 3.1 Where the setting appears

- Lasting environments: App and Image services that have at least one domain (`kind->isWeb()` and a route). Not
  databases, workers or crons.
- Previews: the environment-level switch only.

### 3.2 Blocking reasons

Evaluated by `App\Services\Hibernation\HibernationEligibility::forInstance(ServiceInstance)` (returns
`HibernationEligibilityData`: `offered`, the mode-independent `general` reason, `startMs`, `scheduler`, one option per
"on" mode, warnings, the monitor hint, and `checks` (the domain, server and private network checks as rows with
what each found); `blocker(mode)` and `allows(mode)` combine them) and `::forPreview(Environment)`
(the first reason or null) at settings render and at every NodeState render. A blocked service shows the mode cards disabled with the first reason and its
fix. If a service with hibernation on becomes blocked later, the render leaves it out (it wakes) and the section says
"Hibernation is paused: <reason>".

| Code | Condition | Text (example values) |
|---|---|---|
| `no_domain` | No domain routes to the service | "Hibernation wakes web when a request arrives at its domain. Add a domain to use it." |
| `server_unsupported` | The server doesn't announce feature `hibernation` | "fra-1 runs an older launchroom. Update it to use hibernation." |
| `other_server` | A replica runs on a server that isn't the edge for all of the service's domains | "web runs on fra-2, but its requests arrive at fra-1. Hibernation needs both on the same server." |
| `several_edges` | The service's domains are routed by more than one edge | "web's domains are served by 2 servers. Hibernation works when one server serves them." |
| `private_consumers` | Another service connects to it over the private network (a canvas connection or variable reference to its private URL), or a serving replica is published on the mesh (the mesh port stays with the placement, so this lasts until a deploy places it where no other server needs it: "web is reachable over the private network between your servers. … Redeploy once it runs on one server only.") | "api connects to web over the private network (WEB_URL). That traffic doesn't pass the domain, so it couldn't wake web." |
| `slow_start` | Start-to-ready time above the mode's limit (§3.4) | "web took 34 s to pass its health check after a recent start. Requests can wait 30 s at most. Use the wake screen, or make it start faster." With the wake screen: "… That's longer than visitors should wait on the wake screen. Make it start faster." |
| `scheduler` | The build found an in-process scheduler (§3.3) and nobody confirmed | "web runs scheduled jobs in its own process (node-cron in package.json). They don't run while it hibernates." Checkbox: "Hibernate anyway, the scheduled jobs can wait" |

Server checks, per server a serving replica runs on: `server_unsupported` first; then, because every edge routes every
service of the team (docs/05 §4), two or more edges in the team always mean `several_edges`; with one edge, a replica on
another server (or no edge at all) is `other_server`. A private consumer is another service of the environment (not one
of the service's own processes) with a reference to `<slug>.PRIVATE_URL` or `<slug>.PRIVATE_HOST`, any connection
variable referencing it, or a canvas connection to it. Each blocker has a fix (`HibernationFix`: add a domain, open
servers, open scaling, open canvas, open health check, hibernate anyway).

For previews the checks are `server_unsupported`, `several_edges` and `other_server` over the serving replicas of all
services of the environment, then `private_consumers` for a replica still published on the mesh; consumers inside the
environment are fine (they hibernate together).

The `scheduler` confirmation is stored as `service_instances.hibernation_scheduler_ack_at` and `_by_id` and resets when a
new build reports a library that wasn't in the confirmed list (`hibernation_scheduler_ack` keeps the library names).

### 3.3 In-process schedulers

launchroomd's build reports `BuildSummary.schedulers [{library, source}]` (≤ 16). It reads the manifests it already
parses for presets (`daemon/internal/build/presets/facts*.go`) and, for JVM apps, scans sources for annotations. The
list:

| Ecosystem | Libraries (dependency name, or annotation) |
|---|---|
| Node | `node-cron`, `cron`, `node-schedule`, `croner`, `agenda`, `bree`, `bull`, `bullmq` (repeatable jobs), `@nestjs/schedule` |
| Python | `apscheduler`, `schedule`, `rq-scheduler`, `celery` with a beat process in the same service, `django-q`, `huey` |
| Ruby | `sidekiq-cron`, `sidekiq-scheduler`, `rufus-scheduler`, `clockwork`, `whenever`, `good_job` with cron, `solid_queue` with recurring tasks |
| PHP | Laravel `schedule:work` as the start command, `spatie/laravel-cronless-schedule` |
| JVM | `@Scheduled` with `@EnableScheduling`, `org.quartz-scheduler` |
| Go | `github.com/robfig/cron`, `github.com/go-co-op/gocron` |
| Elixir | `quantum`, `oban` with the Cron plugin |
| .NET | `Hangfire`, `Quartz` |

Rules of the detection (`daemon/internal/build/schedulers.go`):

- Only the app's own runtime dependencies count: `dependencies` of package.json (not devDependencies), composer.json
  `require` (not `require-dev`), the Gemfile's gems and Gemfile.lock's DEPENDENCIES (not transitive specs), go.mod
  requirements not marked `// indirect`, the runtime sections of pyproject.toml (`[project] dependencies`,
  `[tool.poetry.dependencies]`), requirements(.txt, base, prod, production) and Pipfile `[packages]`. Python names are
  compared in PEP 503 form (`APScheduler` is `apscheduler`); `django-q2` counts like `django-q`.
- Some libraries count only with their scheduler configured: `celery` when the start command or the Procfile's `web`
  process runs a beat (`celery … beat`, `-B`, `--beat`); `good_job` with `good_job.cron` or `good_job.enable_cron` in
  `config/**.rb`; `solid_queue` with `config/recurring.yml`; `oban` with `Oban.Plugins.Cron` in `config/**.exs`;
  `@Scheduled` only with `@EnableScheduling` somewhere below `src/` (at most 2,000 Java or Kotlin files and 8 MiB,
  symlinks never followed) and a JVM build file.
- Names: Laravel's `artisan schedule:work` as the start command (or Procfile `web`) is reported as
  `laravel/schedule-work` (the library grammar has no `:`); Go modules without their major version suffix
  (`github.com/robfig/cron`); every `Hangfire.*` package as `Hangfire`, `Quartz.*` as `Quartz`; Quartz on the JVM
  (`org.quartz-scheduler` or `spring-boot-starter-quartz`) as `org.quartz-scheduler`.
- `source` is the manifest (or the first file with `@Scheduled`) relative to the app directory; omitted for the start
  command. Facts are sorted by library, at most 16.

Dockerfile builds report what the manifests in the build context show. A missing fact is not a block.

### 3.4 Start time

- Source: per service instance the last 5 start-to-ready samples. A sample is the time from a container's `started`
  event to its first `health_passing` (`App\Actions\Hibernation\RecordStartSamples`: a `started` is cached for an hour
  until its `health_passing` arrives; source `deploy` while the deployment rolls out, else `restart`; starts while the
  group is `waking` are left out), or a `woke` event's `durationMs` for a service group (source `wake`). Stored in
  `workload_start_samples (service_instance_id, workload_id, started_at, ready_ms, source deploy|restart|wake)`,
  20 newest kept per instance. The value is the highest of the last 5 (p100 of 5, so one slow start counts).
- Limits:

| Mode | Fine | Note shown | Blocked |
|---|---|---|---|
| Requests wait | ≤ 5 s | 5–20 s: "Visitors wait about 12 s for the first page after hibernation. The wake screen tells them what's happening." | > 20 s |
| With a wake screen | ≤ 20 s | 20–90 s: "Visitors see the wake screen for about 40 s." | > 90 s |

- No sample yet (never deployed with launchroomd ≥ D115): allowed, measured on the next start.

### 3.5 Warnings (never block)

- Long-lived connections: requests counted as neither 2xx nor 3xx/4xx/5xx in `request_metric_samples` over 7 days
  (`requests − Σ status classes`, which are WebSocket upgrades and streams) above 0: "web had 34 long-lived connections
  (WebSockets or event streams) in the last 7 days. An open connection keeps web awake, and connections close when it
  hibernates."
- A volume: "web keeps its files in a volume. They stay while it hibernates." (informational, only for Image services).

## 4. launchroomd

### 4.1 Protocol

Contract in `daemon/internal/state/hibernation.go`, fixtures `node-state.hibernation.json`, `report.hibernation.json`,
`task-lease.hibernation.json`, `task-completion.build-schedulers.json`, invalid fixtures `node-state.hibernation-*.json`.
Feature `hibernation` (§9).

- `NodeState.hibernation.groups[] {key, environment, members[] {service, stage}, idleAfter, wakeScreen?}`.
  - `key` is `env_…` (a whole preview environment) or `sin_…` (one service instance, exactly one member).
  - Members are the workloads of the listed services in `environment` on this server, serving and draining.
  - `stage` 0–3 orders a wake: databases 0; any other member 1 + the highest stage of the members it connects to
    (variable references), capped at 3; members of a cycle share a stage. Stops run in reverse order.
  - `idleAfter` 5m–24h. `wakeScreen` true for mode `wake_screen`.
  - Validate refuses: duplicate keys; a service in two groups; an `env_` key whose environment differs; a `sin_` group
    with more than one member; `publishOnMesh` on a member; a route that reaches a member and anything else (another
    group's member, a non-member, an address upstream). The dashboard's `NodeStateValidator` ports these rules and
    replays the invalid fixtures.
- Workload phase `hibernating`: a member whose container launchroomd stopped because its group is asleep (or not woken in
  a partial wake).
- Workload event reason `hibernated` on `stopped` events (the matching `exited` event is `byLaunchroom`).
- `Report.hibernation[]` (full snapshot): `{key, state (awake|hibernating|asleep|waking), since, partial?,
  lastActivityAt?, hibernatesAt?, hold?, freedMb?, lastWake? {at, trigger, outcome?, readyMs?}}`.
- `Report.hibernationEvents[]` (≤ 64, buffered ≤ 512 and repeated until a report carrying them was accepted):
  `{seq, group, at, kind (hibernated|woke|wake_refused|wake_failed), trigger, durationMs?, freedMb?, needMb?,
  availableMb?, workload?, message?}`.
- Triggers: `idle`, `manual`, `request`, `change`, `schedule`, `task`, `policy`, `edge`.
- Task `hibernation {group, action (wake|hibernate), force?}`: succeeds once accepted; a group not in the verified
  NodeState fails with `config_error` "This service doesn't hibernate on this server."; `hibernate` on a group with any
  hold fails with `config_error` and the hold's text (`no_route` "Nothing could wake this service again: no domain on
  this server routes to it.", `edge_unavailable` "This server's edge can't wake services right now, so it stays
  awake.", `task` "A task uses this service right now.", `changing` "This service is being deployed or changed right
  now."), and so does `hibernate` while the group is waking ("This service is waking up. Try again when it is
  awake."). `hibernate` on an asleep group and `wake` on an awake one succeed without a change.
- `BuildSummary.schedulers[] {library, source?}` (§3.3).

### 4.2 Package and ownership

New package `daemon/internal/hibernate`:

- `Controller` owns the group states, timers, the persisted file, the wake queue and the loopback wake endpoint (§6.2).
  One goroutine per transition; transitions of one group are serialised by a per-group mutex.
- A pure function `Decide(groups, observations, now) []Action` computes what to do each tick (15 s) and on events; it is
  unit-tested with a fake clock.
- The reconciler asks the controller through an interface (`Asleep(workload) bool`, `Member(workload) (key, stage, ok)`,
  `NeedsWake(key, trigger)`); the controller starts and stops containers through the same Docker client and guard routes
  as liveness and `RunDue` (no new guard route).

### 4.3 States

| State | Meaning | Members | Edge table (§6.3) |
|---|---|---|---|
| `awake` | Running normally. `partial` while a scheduled run woke only lower stages. | Running (or hibernating in a partial wake) | `awake` with dials |
| `hibernating` | Stopping | Being stopped, highest stage first | `asleep` |
| `asleep` | Every member stopped | Phase `hibernating` | `asleep` |
| `waking` | Starting stage by stage | Phase `starting` | `asleep` until the route's members are ready |

Transitions:

| From | To | When |
|---|---|---|
| awake | hibernating | No hold, no in-flight request and `now − max(lastActivity, awakeSince, daemonStart) ≥ idleAfter`; or `hibernate` task |
| hibernating | asleep | Every member stopped |
| hibernating | waking | A wake trigger arrived; stops not begun are cancelled, running stops finish first |
| asleep | waking | Request, task, change, schedule (partial), manual, policy removal, edge loss (after 1 min without the wake handler, so a Caddy that starts after launchroomd at boot doesn't wake everything) |
| waking | awake | Every member woken is ready (outcome `ready`), or the wake deadline passed (`failed`) |
| waking or asleep | asleep | Wake refused by the memory check (§8): members stay stopped |
| any | (removed) | The group left `NodeState.hibernation`: wake with trigger `policy`, then forget it |

Hibernating, step by step:

1. The tick finds the group idle with no hold.
2. Push the group's routes as `asleep` to the edge (§6.3). From here new requests go to the wake path.
3. Read the edge's activity (§7.2). If a route has in-flight requests or a newer activity time, push `awake` again and
   stay awake. The edge admits and counts requests under one lock with the state switch, so a request that passed the
   handler before step 2 is in-flight at step 3.
4. Persist `hibernating`, record each member's memory (last usage sample, for `freedMb` and the wake estimate).
5. Stop members by descending stage (a stage in parallel), each with its `StopSpec` or the reconciler's grace; mark the
   containers as stopped by launchroom (`stopping` map), so the exit watcher reports `exited {byLaunchroom}` and
   `stopped {reason: hibernated}`.
6. Persist `asleep`; event `hibernated {trigger, durationMs, freedMb}`.

Manual `hibernate` skips the idle condition and waits up to 10 s for in-flight requests before step 4.

Waking, step by step:

1. Memory check (§8) unless the trigger is `change`, `policy`, `edge` or a forced manual wake.
2. Persist `waking` with the trigger.
3. For each stage in ascending order: start the stopped (or newly created) containers of the stage (never draining
   ones), then wait until each is ready. Ready: its HealthSpec check passes, run by the controller every 100 ms (timeout
   `min(spec.timeout, 2s)`) from the start until the first pass, which it hands to the health monitor as passing; a
   member with a port and no check is ready on the first TCP connect; a member without a port is ready when running.
4. When the members a route reaches are ready, push the route `awake` with its dials (released held requests go on at
   once); continue with later stages.
5. All ready: `awake`, event `woke {trigger, durationMs}`. Deadline 120 s from step 2: `awake`, event
   `wake_failed {workload, message}`; the usual health rules (unhealthy, crash loop, alerts) take over.

Wake coalescing: one wake per group at a time; every trigger during a wake joins it. A request trigger during
`hibernating` is remembered and starts the wake when the running stops end.

### 4.4 Persistence and restart recovery

- `data/daemon/hibernation.json` (0600, atomic write, `version: 1`): per group `{key, state, since, partial,
  lastActivityAt, awakeSince, members [{service, lastMemoryMb}], freedMb, lastWake}`. Written on every transition and at
  most once a minute for activity.
- Loaded before the first reconcile pass, so a restarted launchroomd never starts sleeping containers.
- On load: `hibernating` continues as stopping, then `asleep`; `waking` starts the wake again with its trigger;
  `asleep` stays. A group that leaves the NodeState while launchroomd runs wakes (`policy`); one that is in the file but
  not in the first NodeState after a restart is forgotten, and the reconciler starts its members by their restart
  policy. A missing or unreadable file means every group is awake (fail open); the reconciler starts what Docker has
  stopped and the groups idle out again.
- A member of an asleep group that runs although no wake started it (an `always` restart policy after a Docker
  restart) is stopped again, with the usual `stopped {hibernated}` event.
- The idle clock never starts before launchroomd's own start: after a restart every awake group waits at least
  `idleAfter`. Nor before the group appeared in the NodeState: turning hibernation on (or a new preview) waits a full
  `idleAfter`, because earlier requests to its routes were never counted.
- Server reboot: Docker keeps containers stopped with `docker stop` stopped (`unless-stopped`), so asleep groups stay
  asleep; awake ones come back through their restart policy. Caddy starts with an empty edge table; launchroomd pushes
  it after its first ingress sync (§6.3).
- The token for the wake endpoint (§6.2) is `data/daemon/wake-token` (32 random bytes, base64), created once.

### 4.5 Holds

An awake group doesn't hibernate on its own while a hold applies (`Report.hibernation[].hold`):

| Hold | Condition |
|---|---|
| `no_route` | No route on this server reaches a member: nothing could wake it. Covers worker-only preview environments. |
| `edge_unavailable` | The applied Caddy config lacks the wake handler for a group route (refused config, Caddy restarting or unreachable). After 1 min of it launchroomd also wakes every asleep group (trigger `edge`). |
| `task` | A task uses a member: a console, data or recovery session, remote access, a backup, a data transfer, a one-off command, an inspection. |
| `changing` | A member is pulling, being created or recreated, or a new workload of a member service is not ready yet (a rollout). Not counted during the first wake deadline after a wake, while woken members settle. |

### 4.6 Reconciler integration

- `modeOf` gains a hibernation mode wrapping `longRunning` (and `scheduledRun` for cron members): `wantsStart` is false
  while the controller says `Asleep`; `status` reports `hibernating` for an exited or created container of an asleep
  member. `needsStart` is unchanged for everything else.
- Create or recreate of a member of an asleep group (a new deployment, a changed spec, a new member): the pass creates
  the container without starting it (`CreateOnly`) and calls `NeedsWake(key, change)`; the wake starts it in its stage.
  The dashboard's rollout then sees it start and become healthy as usual. Old workloads drain and are removed normally.
- A task that targets a member workload wakes the stages up to the target's (trigger `task`) and starts after them,
  within the wake deadline; it holds the group awake while it runs, and the idle clock restarts when it ends. The tasks:
  `session` and `access` (the workload), `inspect_container`, `db_import` and `db_export` of a live database, `backup`
  of a database (`target.workload`). A volume backup doesn't wake anything (a stopped container needs no pause). A
  `run_once` (one-off command) of a member service runs in its own container: only the stages below the service wake
  (`partial`). A task whose wake is refused by the memory check fails with the numbers. Whether a database backup of a
  hibernating preview is skipped is the dashboard's decision (§10).
- Scheduled members (crons in a preview group): when due while the group is asleep, the controller wakes the stages
  below the cron's stage (trigger `schedule`, `partial`), waits up to 60 s for them, then lets `RunDue` start the run.
  If they aren't ready, the run is skipped with the reason logged. The run holds the group (no hibernation while it
  runs); the woken members hibernate again `idleAfter` after the run ends unless a request comes.
- Liveness restarts (`restartAfter`) skip members that aren't awake and the first wake deadline after a wake.
- Lifecycle `Watch` applies to woken members as to any start. The startup log follower (D68) doesn't run for wakes:
  startup lines belong to deployments. `shipLogs` followers resume from their cursor.
- Health probes stop with the container (targets are running containers only).
- Disk cleanup keeps images of hibernating members: their containers exist, so the images are in use.
- Usage metrics have no samples while a member is stopped.

### 4.7 Races

| Race | Outcome |
|---|---|
| Request during the stop | Held; the wake starts as soon as the running stops end; stops not begun are cancelled. |
| Request between the idle decision and the push | In-flight at step 3: the group stays awake. |
| Deploy during hibernation | Created stopped, wake trigger `change`; the rollout proceeds after the wake. |
| Config change (env vars, resources) | Same as a deploy: recreate stopped, then wake. |
| Hibernation turned off while asleep | Group leaves the NodeState: wake `policy`. |
| Service stopped (D68) while asleep | Workloads leave the NodeState and are removed; the route becomes `stopped`. |
| Two wake triggers | One wake; both wait on it. |
| Caddy restarts while asleep | Edge table empty; the first request asks launchroomd, which answers with the current state. |
| launchroomd restarts mid-wake | Wake starts again from the persisted `waking`. |
| launchroomd down while asleep | Requests are held 30 s and get the "starting" answer; nothing wakes until launchroomd is back. |

## 5. Wake groups and order

- Previews: one group per preview environment, every service with a placement on the server: apps, image services,
  databases, workers and crons. Stage 0 databases, then by connections (§4.1). A shared database (preview strategy
  `share`) belongs to the base environment and is not a member.
- Lasting environments: one group per service instance with hibernation on. Its databases never hibernate (they aren't
  offered the setting and never join a `sin_` group), so a woken service finds them running.
- A request to any route of a preview wakes the whole environment, stage by stage; the route is released when the
  members it reaches are ready.

## 6. The edge

### 6.1 The `lr_wake` module

A Go module `deploy/images/caddy/lrwake` (own `go.mod`, pinned to the image's Caddy version; `make test-caddy-module`
and `make lint-caddy-module` cover it) built into launchroom-caddy with xcaddy. The image gets the label
`io.vantezzen.launchroom.wake=1`; the build's `list-modules` check requires `http.handlers.lr_wake`,
`http.reverse_proxy.upstreams.lr_wake` and `admin.api.lr_wake`. launchroomd renders it only while the running Caddy
carries the label (value exactly `1`) and announces `hibernation` for that time, like the trace (docs/23 §3).

Modules:

- **Handler `http.handlers.lr_wake`**: in the route's subroute after the www redirect, the firewall, forward auth,
  client authentication and response headers, right before `encode` and the proxy. Requests the firewall blocks or
  forward auth refuses never wake anything. Config:

  | Key | Rule |
  |---|---|
  | `route` | the `rt_` id |
  | `wake_screen` | bool, from the group |
  | `health_path` | the members' HTTP health path when it is not `/` (omitted otherwise) |
  | `wake_url` | `http://127.0.0.1:2024` (loopback ip:port, checked at render and in `Provision`) |
  | `token_file` | `/data/launchroom/secrets/wake-token`; refused unless a clean file directly in that dir; read once in `Provision` |
  | `hold` | `30s` |
  | `screen_after` | `1s` |

- **Upstream source `http.reverse_proxy.upstreams.lr_wake`** (`dynamic_upstreams`): returns the route's current dials
  from the edge table; no static `upstreams` are rendered for a group route, so wakes and IP changes never change the
  config.
- **Admin API `admin.api.lr_wake`** on Caddy's admin listener (127.0.0.1:2019, launchroomd only, same trust as `/load`):
  `PUT /launchroom/wake/state` and `GET /launchroom/wake/activity` (§6.3, §7.2).

The edge table lives in a process-wide store in the module, so config reloads keep it; a Caddy restart empties it.

### 6.2 Loopback wake endpoint (launchroomd)

launchroomd listens on `LR_INGRESS_WAKE_ADDR` (default `127.0.0.1:2024`, loopback only, refused otherwise).

- `POST /wake/v1/routes/{routeId}?wait=1` with `Authorization: Bearer <token>`. No body; no request data (path, headers,
  client address) is sent.
- Token: compared in constant time (`subtle.ConstantTimeCompare`); missing or wrong is `401` (fail closed). launchroomd
  copies the token into Caddy's secrets dir with the other ingress files; it is part of the files fingerprint.
- `routeId` checked by grammar; a route that isn't a group route of the current NodeState is `404`.
- Answers (`Content-Type: application/json`, `Cache-Control: no-store`):
  - `200 {"state":"awake","dials":["10.231.4.7:3000"],"gen":42}`
  - `200 {"state":"waking","gen":41}` (`wait=0`, or `wait=1` after 25 s without readiness)
  - `200 {"state":"refused","retryAfter":30}` (memory, §8)
  - `429` above 50 calls per second over all routes (burst 100); the module treats it like `waking`.
- `wait=1` long-polls until the route is awake (at most 25 s); calls for one route share one wake.
- `gen` is the edge table generation; the module ignores a dial set older than the one it holds. The module treats an
`awake` answer without dials as an error and asks again a second later, so an awake group whose members aren't running
(a crash) holds requests until `hold` and then answers "This app is starting".

### 6.3 Edge table

launchroomd pushes `PUT /launchroom/wake/state` with the full table after every ingress sync, every group transition
and every change of a group route's dials (a replica restarted with a new IP, a rollout's new workload became ready):

```json
{"gen": 42, "routes": {
  "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NC": {"state": "asleep"},
  "rt_01J9Z8X7W6V5T4S3R2Q1P0N9Q5": {"state": "awake", "dials": ["10.231.5.4:3000"]}
}}
```

Dials follow `ResolveRoutes` (serving ready replicas, then draining, then fail open to running ones), computed by the
same function and sent to the table instead of the config. A route missing from the table counts as unknown and goes
through the wake path.

The module answers `200 {"gen":n}`, or `409 {"gen":<its gen>}` to a table older than the one it holds (a launchroomd
whose clock went back across a restart continues above that generation). Each route keeps the generation of its last
update, so a PUT or a wake answer never replaces newer dials. The generation starts at launchroomd's start time in
microseconds, so a restarted launchroomd's tables are always newer. An asleep route carries no dials.

### 6.4 Request handling

For a group route, in this order:

1. **Wake status path** `GET /.well-known/launchroom/wake`: `200 {"state":"waking"|"awake"|"refused"}`,
   `Cache-Control: no-store`. Never wakes, never counts. Only on group routes; on other routes the path reaches the app.
2. **Awake with dials**: count the request (§7.1) and continue to the proxy.
3. **Health path** (`health_path` set, exact match, GET or HEAD) while not awake: `200`, `text/plain`, body `ok\n`,
   `Cache-Control: no-store`. Never wakes, never counts. External uptime monitors pointed at the health path stay green
   without waking the app; an app with the implicit `/` check has no such path, and a monitor on `/` wakes it (the
   settings say so: "An uptime monitor on / keeps web awake. Point it at a health path such as /up.").
4. **Wake**: call the endpoint (`wait=1`). Calls for one route are coalesced in the module; at most 512 waiting requests
   per route and 4,096 per edge, beyond that `503`, `Retry-After: 5`.
5. **Wake screen**, when `wake_screen` is on and the request is a browser navigation (below): wait up to `screen_after`
   (1 s); if the route is awake by then, proxy; otherwise answer with the wake screen (§6.5). Fast stacks never show it.
6. **Hold** everything else up to `hold` (30 s), then proxy.

A browser navigation is a request with all of:

- method `GET`;
- `Sec-Fetch-Mode: navigate` and `Sec-Fetch-Dest: document`, or, when the request has no `Sec-Fetch-*` headers,
  `Accept` containing `text/html` and a `User-Agent` starting with `Mozilla/`;
- no `Sec-Purpose` or `Purpose` header containing `prefetch` or `prerender`;
- no `Upgrade` and no `Range` header;
- a `User-Agent` that matches none of the bot keywords of the access log reduction (`traffic.Reductions`: bot, crawl,
  spider, slurp, archiver, externalhit, headless, lighthouse, monitor, preview, curl, wget, python, httpclient,
  http-client, okhttp, java/, libwww, scrapy, go-http; case-insensitive).

Everything else (XHR and fetch, POST, assets, APIs, webhooks, WebSockets, bots, monitors) waits and gets the app's
answer.

Answers the edge makes itself (constant text, `Cache-Control: no-store`):

| Case | Status | Browser (Accept text/html) | Others |
|---|---|---|---|
| Held 30 s, still waking | 503, `Retry-After: 5` | page "This app is starting" (error page style, refresh 5 s) | `launchroom: this app is starting. Try again in a moment.\n` |
| Refused (memory) | 503, `Retry-After: 30` | wake screen in the refused state | `launchroom: this app can't start right now because its server is short on memory. Try again in a few minutes.\n` |
| launchroomd unreachable for the whole hold | 503, `Retry-After: 5` | "This app is starting" | as held |
| Too many waiting | 503, `Retry-After: 5` | "This app is starting" | as held |

The page "This app is starting": title "This app is starting", text "It was hibernating and is taking longer than
usual to start. This page refreshes automatically." with the host box, built from `errorPage` (`refresh` 5 s).

Trace (docs/23): the module sets `lr_origin = hibernating` (new origin 9) on every answer it makes, and the vars
`lr_wake` (1 held and woke, 2 wake screen, 3 refused, 4 timed out, 5 health answer) and `lr_wake_ms`; the trace adds tag
`0x12 wake` (1 byte outcome, 4 bytes milliseconds held). A held request that reached the app keeps origin 1 with the
wake tag. The trace view shows "Waited 412 ms for web to wake up".

### 6.5 The wake screen

Served by the module from an embedded file, `200`, `Content-Type: text/html; charset=utf-8`, headers
`Cache-Control: no-store, private`, `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer`,
`Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-<hash of the inline script,
computed by the module at init>'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`.
Status 200 so request metrics don't count a wake as an error; `no-store, private` keeps caches and CDNs from storing it.
The only variable is `{{HOST}}`, the request's host, inserted HTML-escaped by the module (the route's host matcher has
already passed). It shows nothing else about the app: no name, project, server or timing.

The script polls the status path every 500 ms for 10 s, then every second, and calls `location.replace(location.href)`
on `awake`, so the address bar never changed and Back never returns to this page. After 20 s it shows the slow text; on
`refused` the refused text; after 150 s the failed text. Without JavaScript the `noscript` refresh reloads every 3 s.

Exact markup (CSS from the edge error pages, `pageCSS` in `daemon/internal/ingress/caddy/errorpages.go`, plus the
bar):

```html
<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<noscript><meta http-equiv="refresh" content="3"></noscript>
<title>Waking up</title><style>
:root{color-scheme:light dark;--bg:#fff;--fg:#171717;--mu:#4d4d4d;--bd:#ebebeb;--rc:#fafafa;--tr:#ebebeb}
@media (prefers-color-scheme:dark){:root{--bg:#0a0a0a;--fg:#ededed;--mu:#a1a1a1;--bd:#1f1f1f;--rc:#111;--tr:#1f1f1f}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:48px 16px;background:var(--bg);color:var(--fg);font:400 14px/20px Geist,"Geist Sans",ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased}
main{width:100%;max-width:420px}
header{display:flex;align-items:center;gap:8px;margin-bottom:40px;font-size:15px;font-weight:600;letter-spacing:-.01em}
svg{width:24px;height:24px;flex:none}
h1{margin:0 0 8px;font-size:24px;line-height:30px;font-weight:600;letter-spacing:-.02em;text-wrap:balance}
p{margin:0;color:var(--mu)}
.h{margin-top:24px;padding:10px 12px;border:1px solid var(--bd);border-radius:8px;background:var(--rc);color:var(--fg);font-family:"Geist Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px;overflow-wrap:anywhere}
.t{position:relative;height:2px;margin-top:24px;overflow:hidden;border-radius:1px;background:var(--tr)}
.t i{position:absolute;inset:0 auto 0 0;width:30%;background:var(--fg);animation:m 1.6s cubic-bezier(.4,0,.2,1) infinite}
@keyframes m{from{transform:translateX(-100%)}to{transform:translateX(340%)}}
@media (prefers-reduced-motion:reduce){.t i{animation:none;width:100%;opacity:.35}}
[hidden]{display:none}
button{margin-top:24px;height:32px;padding:0 12px;border:1px solid var(--bd);border-radius:6px;background:var(--bg);color:var(--fg);font:inherit;font-weight:500;cursor:pointer}
</style></head><body><main>
<header>{{MARK}}launchroom</header>
<h1 id="t">This app is waking up</h1>
<p id="d" role="status" aria-live="polite">It was hibernating while nobody used it. The page opens by itself in a few seconds.</p>
<div class="h">{{HOST}}</div>
<div class="t" id="b" aria-hidden="true"><i></i></div>
<button id="r" type="button" hidden>Try again</button>
</main><script>
(function(){var s=Date.now(),t=document.getElementById("t"),d=document.getElementById("d"),b=document.getElementById("b"),r=document.getElementById("r");
r.onclick=function(){location.replace(location.href)};
function end(h,x){t.textContent=h;d.textContent=x;b.hidden=true;r.hidden=false}
function poll(){var e=Date.now()-s;if(e>150000){end("This app didn't start","It's taking longer than expected. Try again in a moment.");return}
if(e>20000){d.textContent="Still starting. Larger apps can take up to a minute."}
fetch("/.well-known/launchroom/wake",{cache:"no-store",credentials:"same-origin"}).then(function(x){return x.json()}).then(function(j){
if(j.state==="awake"){location.replace(location.href);return}
if(j.state==="refused"){end("This app can't start right now","Its server is short on memory. Try again in a few minutes.");return}
setTimeout(poll,e<10000?500:1000)}).catch(function(){setTimeout(poll,1000)})}
setTimeout(poll,500)})();
</script></body></html>
```

`{{MARK}}` is `pageMark` from `errorpages.go`. The refused state is served with the same markup and the refused texts
already in place (`hidden` swapped), so it works without JavaScript too.

### 6.6 Route rendering and the proxy hold fix (all routes)

The lab showed that a route with one upstream returns 502 after 5 s even when the app answers after 1 s: the first
refused dial counts as a passive failure, `max_fails 1` marks the only upstream down for 10 s, and retries find none.
An app's own 502, 503 or 504 does the same through `unhealthy_status`. New proxy settings (`appRoutes` in
`daemon/internal/ingress/caddy/render.go`):

| Route | Upstreams | Passive health | try_duration / try_interval |
|---|---|---|---|
| One dial address | static | none | 5s / 250ms |
| Two or more dial addresses | static | `max_fails 1`, `fail_duration 2s`, no `unhealthy_status` (dial failures only) | 5s / 250ms |
| Group route | `dynamic_upstreams {source: lr_wake, route}` | none | 10s / 100ms |

launchroomd's active probe stays the health signal: only ready replicas (or running ones, fail open) are dials. A group
route is always rendered with `lr_wake` and the proxy, also while no member runs (never the 503 page of a route without
upstreams). Without the module (an edge without the label, or a fallback config Caddy accepted after refusing one with
`lr_wake`), group routes render like any route and launchroomd sets hold `edge_unavailable` and wakes every group. The
Manager's fallback chain (docs/22 §6.6, docs/23 §3) drops `lr_wake` in its last step.

## 7. Idle detection

### 7.1 What counts as activity

The handler counts, per route, every request that reaches step 2, 4 or 5 of §6.4: the request's start and end move
`lastActivity`, and the request is in flight until its response ends (a WebSocket or event stream until it closes).
Not counted:

- the health path (awake or not) and the wake status path;
- requests answered before the handler: www redirects, firewall blocks, forward-auth refusals, the reachability check;
- launchroom's own probes, which go to the container address and never pass the edge;
- traffic over the private network between services (it never passes the edge; for previews it stays inside the group,
  for lasting services `private_consumers` blocks the setting).

Bots and monitors count like any visitor: they get a real answer, so they wake the app.

### 7.2 How launchroomd reads it

`GET /launchroom/wake/activity` on Caddy's admin API every 15 s and at step 3 of a hibernation:

```json
{"gen": 42, "routes": {"rt_01J9Z8X7W6V5T4S3R2Q1P0N9NC": {"inFlight": 0, "lastActivity": "2026-11-21T12:11:00Z", "requests": 1842}}}
```

`gen` is the generation of the module's table (0 after a Caddy restart): when it differs from the last one launchroomd
pushed, launchroomd pushes the table again.

A group's activity is the newest of its routes; `inFlight` is their sum. launchroomd keeps the newest value it has seen
(persisted, §4.4), so a Caddy restart that resets the module's counters never makes a group look older. The access log
(docs/15 §1) stays the source of request metrics only: it is written when a response ends and can't see open
connections.

## 8. Memory

### 8.1 Wake admission (launchroomd)

- Need: per member to start, its memory just before it last hibernated (`lastMemoryMb`); unknown: `min(memoryMb limit,
  256)`.
- Available: `MemAvailable` from `/proc/meminfo`, read at the decision.
- Reserve: `max(256 MB, 5 % of MemTotal)`.
- Admit when `available − need ≥ reserve`. Otherwise refuse: the members stay stopped, event `wake_refused {needMb,
  availableMb}` (once per refusal episode; an episode ends with a wake that starts or a manual Wake now), the edge
  answers "refused" (§6.4). While requests are held the module asks again every 2 s, and each call checks again, until
  the hold ends. `lastMemoryMb` is per service (the sum of its replicas' last samples before the stop).
- Not checked for triggers `change`, `policy` and `edge` (the dashboard placed the deployment; turning hibernation off
  or losing the edge must never leave a service down) and for a forced manual wake.

### 8.2 Placement accounting (dashboard)

Hibernating placements stay (unlike Stop, which deletes them). `App\Services\Deployments\Placer::servers()`:

- Lasting environments: a hibernating placement keeps its expected memory. Because the server's reported available
  memory grows while it sleeps, `availableMemoryMb` is reduced by the expected memory of every hibernating lasting
  placement, so a wake always fits.
- Previews: hibernating placements count 0. Previews are overcommitted on purpose; wake admission is the guard.
- Expected memory of a hibernating placement uses the peak over the last 7 days instead of 6 hours (there are no recent
  samples).

### 8.3 Memory freed

- Per group: `freedMb` (sum of the members' last usage before the stop) while `asleep` or `hibernating`.
- Server: sum over its asleep groups. Project: sum over its groups. Shown as "about 180 MB" rounded to 10 MB (to
  100 MB above 1 GB, as "1.2 GB").

## 9. Feature, flags and versions

- Feature `hibernation`: announced only while the running Caddy has `io.vantezzen.launchroom.wake=1` and the local
  `LR_HIBERNATION` isn't `off`. With `off`, launchroomd announces nothing, wakes every group and never hibernates
  (an operator kill switch, `install.sh --no-hibernation`).
- `App\Enums\NodeStateField::Hibernation = 'hibernation'` → `DaemonFeature::Hibernation`, downgrade `DropField`.
  `TaskSpec::requiredFeatures()` of the hibernation task: `hibernation`.
- Phase `hibernating`, event reason `hibernated`, `Report.hibernation` and `Report.hibernationEvents` are sent only to a
  dashboard that rendered `NodeState.hibernation`, so the strict enums of older dashboards never see them; the update
  order (dashboard first, docs/03 §10) holds.

## 10. Exemptions (everything that assumed "not running is a problem")

| Area | Rule |
|---|---|
| Status (D108) | `NodeStatus::for()` takes the instance's group (`ServiceStatusIndex::hibernationGroups()`: its own `sin_` group, else its preview environment's). `NodeStatusReason::Waking` "Waking up" (Progress) while the group is `waking`; `Hibernating` "Hibernating" (Idle, moon icon) when every reachable serving placement is `hibernating`, since the group went to sleep; `WakeRefused` "Can't wake" (Warning, cause "its server is short on memory", remedy `wake` = Wake anyway with `force`) when that group's last wake was refused. Live (or Running) carries cause "woke" and the wake time for 60 s after a ready wake ("Woke 3 s ago"). A hibernating replica is skipped by the other phase rules. `WakeRefused` is in `isNotServing()`, `Hibernating` is not. Aggregate: hibernating services count as running for "Live"; an environment of only idle services says "Hibernating" or "N services hibernating" when hibernating ones are at least as many as stopped ones. |
| Alerts | `ServiceUnhealthy` counts Unhealthy, Exited and Failed only, so `hibernating` never fires; a wake isn't a restart (Docker's restart count doesn't move). `ServiceCrashed` ignores `byLaunchroom` exits. `CronFailed` already skips previews; cron members exist only in previews. A failed wake becomes ordinary health and alerts. A refused wake raises the attention chip (not an alert): "web can't wake: its server is short on memory." |
| Probation (D89) | `hibernating` placements are neither healthy nor down; a crash after a wake inside the window still rolls back. |
| Rollouts and drains | `WorkloadPhase::runsNothing()` (stopped or `hibernating`): a stateful rollout counts a hibernating predecessor as stopped, and `SweepDeployments` drops drained hibernating workloads like stopped ones. |
| Fail open (HEAL-10) | Computed for group routes and sent to the edge table (§6.3); never to stopped replicas. |
| Exit watcher | Stops are `byLaunchroom`, events `stopped {reason: hibernated}`; no crash rows. |
| Liveness | Skips members that aren't awake and the first wake deadline after a wake. |
| Backups | Volume backups run as usual (a stopped container needs no pause). Only preview databases hibernate, and previews have no scheduled backups (`NotBackedUpReason::Preview`), so this only concerns manual backups, exports, copies and sessions: `DatabaseWorkloads::servingPlacement()` accepts `hibernating`, and the task wakes the database's stage (trigger `task`). |
| Crons | Preview crons wake the lower stages for their run (§4.6). Lasting crons are never members. |
| Preview expiry | Unchanged (based on pushes, `last_activity_at`). |
| Metrics | Usage charts draw hibernating spans as a hatched idle band with "Hibernating", not as zero. Request metrics include the edge's own answers. |
| Deployments | A deploy wakes the group (trigger `change`); "Not running after 10 minutes" (`STARTING_MINUTES`) doesn't apply to `hibernating`. |
| Console, data browser, remote access, one-off commands, inspection | Wake the needed stages first (trigger `task`); the UI says "Waking web" while it waits. |
| Server health | Hibernated containers are not "not running" in any server check. |

## 11. Security

New surface and how it is bounded:

- **Wake endpoint** (127.0.0.1:2024): loopback only, bearer token compared in constant time, fail closed on a missing or
  wrong token, route id by grammar and only routes of the verified NodeState, rate limited, no request data received.
  It can only start containers launchroomd would run anyway; the policy floor and the guard apply unchanged. It returns
  container addresses only to the token holder.
- **Module admin endpoints**: on Caddy's admin listener (loopback), which already accepts whole configs; no new
  exposure.
- **Edge pages**: constant text plus the validated route host. No service, project, server, version or timing. The
  health answer is `ok`. The status path returns one of three words.
- **Order**: firewall, forward auth (preview protection) and client authentication run before `lr_wake`, so an
  anonymous visitor can't wake a protected preview and a blocked request can't wake anything.
- **Caching**: the wake screen is `no-store, private`, `noindex`, and never served to bots, prefetches or non-browser
  clients, so a CDN or crawler can't store it as the page.
- **DoS**: a flood is coalesced into one wake per group, waiting requests are capped (512 per route, 4,096 per edge),
  the endpoint is rate limited, and wake admission stops wakes from exhausting memory. Someone sending requests can keep
  a service awake, which equals hibernation off. Knowing many unprotected preview hostnames lets a visitor wake them
  until admission refuses; that is the bound.
- **R1** (no shell strings): start and stop go through the Docker Engine API and the guard; the module runs no process.
  **R2** (CLI arguments): no CLI is involved. **R4** (no host paths): the token path is fixed and checked by the module
  like the trace key; no user input names a file. **R5** (outbound URLs): the module dials only the loopback wake URL
  that launchroomd rendered and the module re-checks; nothing from a request becomes a URL.
- **Authorization** (dashboard): the settings change uses the service instance's update policy; Wake now and Hibernate
  now use the Start/Stop ability; both audited.
- **Secrets**: no new secret leaves the server; the token never appears in the config (`{file}`-style read in
  `Provision`), in logs or in reports.

Rule R48 in [09](09-security.md) summarises this.

## 12. Observability

- `hibernation_groups (id, team_id, server_id, key, environment_id, service_instance_id null, state, since, partial,
  last_activity_at, hibernates_at, hold, freed_mb, last_wake jsonb, updated_at)`, unique `(server_id, key)`,
  replaced from each current report's snapshot (omitted: none; a stale delta leaves it) by
  `App\Actions\Hibernation\RecordHibernation`; keys resolve inside the server's team; a nudge `service.status` for the
  members on every state change.
- `hibernation_events (id, server_id, seq, key, environment_id, service_instance_id null, kind, trigger, at,
  duration_ms, freed_mb, need_mb, available_mb, workload_id, message)`, unique `(server_id, seq)`, kept 30 days.
- `hibernation_events` are stored once per `(server, seq)` (also from a stale report, like workload events) and pruned
  daily by `launchroom:hibernation:prune`.
- Runtime logs: a system line per event in the live deployment's log of every member on that server (step `runtime`): "Hibernated after 30 minutes without requests. Freed
  about 180 MB.", "Woke on a request. Ready in 0.4 s.", "Couldn't wake: needs about 420 MB, 180 MB available."
- Activity: not every wake. `TeamActivity::hibernation()` adds, as kind `service`: "turned on/off hibernation for web"
  (`service.hibernation_changed`, also a preview's opt-out), "woke web" / "hibernated web" (`service.woken`,
  `service.hibernated`) and "web couldn't wake: its server is short on memory" for `wake_refused` events (detail "Needs
  about 420 MB, 180 MB available."). The service panel shows the history.
- Trace (docs/23): origin 9 `hibernating` and tag `0x12` decode to `TraceOrigin::Hibernating` and `TraceWake` (woke,
  wake screen, refused, timed out, health answer) with the milliseconds held. `RequestTraceView` words them: "web was
  hibernating, so the edge showed the wake screen while it woke up.", "… its server was short on memory, so it didn't
  wake.", "web was still waking up after 30 s, …", "… answered its health path itself.". A request that waited and
  then reached the app adds "It waited 412 ms for web to wake up."
- Wake samples feed `workload_start_samples` (source `wake`).

## 13. UI

Follows [design-system.md](design-system.md): monochrome, colour only with meaning plus a non-colour cue.

### 13.1 Settings → Hibernation (service, lasting environments)

New `ServiceSettingsSection::Hibernation`, in the sidebar under Resources after Scaling (App and Image services; a preview service shows its preview's setting there), search index entries "Hibernation" and "Hibernate after". Data:
`GET p/{project}/{environment}/s/{service}/hibernation` (`ServiceHibernationData` from
`App\Queries\Hibernation\HibernationView`: mode, idle time and options, eligibility, recommendation, the group's status
with the last 24 hours as spans, `paused` when a blocker applies to a mode that is on, abilities and action URLs).

- Heading "Hibernation". Description: "Stop web while nobody uses it and start it again on the next request. Its memory
  is free while it hibernates."
- Recommendation callout (when shown, §13.6) at the top.
- Three radio cards:
  - "Off"
  - "On, with a wake screen": "Visitors see a short waking-up page, then the app. API clients and bots wait for the app."
  - "On, requests wait": "Every request waits until web is up, about 0.4 s." (the measured start time; "Not measured
    yet" without a sample)
- "Hibernate after" select (5 min to 24 h).
- Blocking reason (§3.2) under the cards with its fix link; the cards are disabled.
- Warnings (§3.5) as rows with the warning icon.
- Scheduler block with its checkbox.
- Monitor hint for services with the implicit `/` check (§6.4 step 3).
- Status line when on: "Hibernates after 30 minutes without requests. Last woke 3 hours ago, ready in 0.4 s."

### 13.2 Previews

- Project settings → Previews: "Hibernate previews" switch, "Hibernate after", mode select; description "Previews
  stop while nobody opens them and start again on the next visit, databases included."
- Preview environment settings: "Hibernation" select "Project default (on)" / "Off", with the eligibility reason when it
  can't hibernate.
- Previews list: status "Hibernating" with the moon icon, **Wake now** in the row menu.

### 13.3 Status vocabulary

| State | Word | Cue |
|---|---|---|
| Stopped by hibernation, wakes on the next request | **Hibernating** + "since 14:02" | moon icon, idle grey |
| Starting after hibernation | **Waking up** | amber spinner |
| Its last wake was refused for memory | **Can't wake** + "its server is short on memory", fix **Wake anyway** | amber ⚠ |

Added to design-system §3.3. "Woke 3 s ago" appears as the status `since` for 60 s after a wake in the panel header.

### 13.4 Canvas, panel and lists

- Canvas node: moon icon + "Hibernating" in the status line; the node isn't dimmed. Environment header pill
  "Hibernating" when every service hibernates.
- Panel header: "Hibernating" with "since 14:02"; secondary button **Wake now**. Awake with hibernation on: the actions
  menu has **Hibernate now**.
- Panel overview: a "Hibernation" row: "Hibernates after 30 minutes without requests." and the last 24 hours as a
  strip of awake and hibernating spans with counts ("Woke 4 times today, ready in 0.4 s on average.").
- ⌘K, project cards, top bar: the same word from the live-status store.
- Live deployment card while hibernating: "Live deployment, hibernating since 14:02. Wakes on the next request."

### 13.5 Server and project summaries

- Server page memory card: a line "Hibernation frees about 1.2 GB" with "6 services" opening a sheet: service, project,
  since, memory. Data: the Overview prop `hibernation` (`ServerHibernationData` from
  `App\Queries\Hibernation\HibernationSummary::forServer()`: asleep and hibernating groups, largest first, plus the
  recommendation line of the first of up to 20 lasting web services on the server that qualifies), null when there is
  neither.
- Project overview: in the environment summary, "2 services hibernating, about 420 MB free"
  (`EnvironmentSummaryData.hibernating` and `freedMb`, `HibernationSummary::freedByEnvironment()`).

### 13.6 Recommendation

`App\Services\Hibernation\HibernationRecommendation::for()`. Shown in the Settings → Hibernation section and as one line
on the server page memory card when all hold:

- lasting environment, mode Off, no blocking reason;
- the instance has served traffic through launchroom for at least 7 days (its first `active` or `superseded` deployment
  finished ≥ 7 days ago);
- requests over the last 7 days (sum of `request_metric_samples.requests`, resolution 10) ≤ 100;
- average memory over 7 days (sum of the replicas' `mem_mb`, resolution 10 averages) ≥ 50 MB;
- not dismissed in the last 90 days (`service_instances.hibernation_recommendation_dismissed_at`).

Text: "web had 12 requests in the last 7 days. Hibernation would free about 180 MB." (0 requests: "web had no
requests in the last 7 days."). Actions: **Turn on hibernation** (mode wake screen, 30 min) and **Dismiss**.

## 14. Dashboard data model

Migration `2027_02_10_100000_add_hibernation.php`:

- `service_instances`: `hibernation_mode` (null, `off`, `wake_screen`, `hold`; null = off in lasting environments),
  `hibernation_idle_minutes` (null = 30), `hibernation_scheduler_ack_at`, `hibernation_scheduler_ack_by_id`,
  `hibernation_scheduler_ack` (jsonb list of libraries), `hibernation_recommendation_dismissed_at`.
- `environments.hibernation` (null = project default, `off`).
- `preview_settings`: `hibernation_enabled` (default true), `hibernation_idle_minutes` (30), `hibernation_mode`
  (`wake_screen` default, or `hold`).
- Tables `hibernation_groups`, `hibernation_events` (§12), `workload_start_samples (id, service_instance_id,
  workload_id, started_at, ready_ms, source)`, unique `(workload_id, started_at)` (§3.4).

Render: `App\Services\NodeStates\HibernationGroups::for(Server, placements, workloads, routes)` builds the groups for
`NodeStateContent` from the rendered workloads (stopped and held services have none); stages from
`App\Support\Hibernation\WakeStages` (Tarjan components over references, connections and, for a worker or cron, its
app's references). A group the rendered state would make invalid (a member published on the mesh, a route that also
reaches something else) is left out with a warning, so it stays awake. `NodeStateValidator::hibernation()` ports the Go
rules.

Actions (`App\Actions\Hibernation`): `SetServiceHibernation` (refuses a blocked mode; "Hibernate anyway" stores the
confirmed libraries), `SetEnvironmentHibernation` (previews only), `DismissHibernationRecommendation`,
`RequestHibernation` (Wake now / Hibernate now: a task pinned to the group's server, reused while one for the same group
and action is open; refused when no group row exists, the server is offline or lacks the feature, or a `no_route` /
`edge_unavailable` hold applies to Hibernate now), `RecordHibernation`, `RecordStartSamples`, `PruneHibernationEvents`.

Routes (`routes/hibernation.php`, `HibernationController`):

| Route | Ability |
|---|---|
| `GET p/{project}/{environment}/s/{service}/hibernation` (`hibernation.services.show`) | view the instance |
| `PATCH …/s/{service}/hibernation` (`hibernation.services.update`, body `mode`, `idleMinutes`, `acknowledgeSchedulers`) | update the instance |
| `POST …/s/{service}/hibernation/dismiss` | update the instance |
| `POST …/s/{service}/hibernation/wake` (body `force`), `POST …/s/{service}/hibernation/hibernate` | deploy (Start/Stop) |
| `GET p/{project}/{environment}/-/hibernation` (`hibernation.environments.show`) | view the environment |
| `PATCH …/-/hibernation` (body `off`) | update the environment |
| `POST …/-/hibernation/wake`, `POST …/-/hibernation/hibernate` | deploy |

## 15. Test plan

Unit (Go):

- `hibernate.Decide` with a fake clock: idle timing, boot grace, holds, partial wakes, coalescing, every transition and
  race of §4.7.
- Persistence: load/save, version mismatch, corrupt file fails open, restart in each state.
- Admission arithmetic and the bypassed triggers.
- Render: proxy settings for one and several dials, group routes with `dynamic_upstreams`, no static upstreams, config
  hash unchanged across a wake.
- Wake endpoint: token (missing, wrong, right; constant time), grammar, unknown route, rate limit, long-poll timeout.
- `state`: fixtures and invalid fixtures (done with the contract).

Caddy module (`deploy/images/caddy/lrwake`):

- Browser-navigation classifier table (each header rule, bot keywords, prefetch).
- Admit/count/in-flight under concurrent requests and state switches (race detector).
- Coalescing and caps, hold timeout, refused, launchroomd down, health path, status path.
- Wake screen: CSP hash matches the script, host escaping, no other variable.
- Table survives a config reload.

Pest (dashboard):

- Contract tests green with the new enums, `NodeStateField::Hibernation`, task spec, grammar and limits; the invalid
  fixtures through `NodeStateValidator`.
- Eligibility: every blocking reason and warning; preview variants.
- Recommendation thresholds (boundaries 100 requests, 50 MB, 7 days, dismissal).
- Rendering: preview env group with stages; `sin_` groups; ineligible service left out; feature gating.
- `NodeStatus` for hibernating, waking and partial; aggregate words.
- Alerts, probation, backups skip and wake, placement accounting (lasting vs preview).
- Report ingest: snapshot to `hibernation_groups`, events once per seq, start samples.
- Policy matrix for the settings update and Wake now / Hibernate now; audit entries.

Daemon integration (dind fake server, `ITEST=hibd`):

- Proxy hold fix (`TestProxyHoldFix`): lab scenario B (a replica that listens 1 s and 3 s after a restart) through the
  rendered config of an ordinary route returns 200 with no 502. Longer starts (scenario A, 8 s) are what group routes
  hold for (30 s), covered below.
- `TestHibernation`, a group of Postgres (stage 0) and a web app that listens 2 s after its start (stage 1): hibernates
  after idle (a shifted clock) → containers stopped, phase `hibernating`, `stopped {hibernated}` and `hibernated`
  events, a report that validates; the health path answers `ok` and the status path `waking` without waking; a curl
  request is held and answered 200, the database started before the app; a browser navigation gets the wake screen
  after about 1 s, the status path turns `awake` and the next navigation gets the app; a deploy while asleep wakes the
  group (trigger `change`) and the new workload serves; a restarted launchroomd keeps the group asleep and a request
  wakes it; a Caddy restart while asleep: the first request wakes; memory refusal with a lowered `MemAvailable`, then
  Wake anyway.
- Restart while waking and a server reboot are covered by the unit tests (persisted `waking` resumes; the edge grace
  and the re-stop of members Docker started on its own).

E2E (dev stack): a preview with Postgres and the Next.js fixture on a fake server. Hibernate now from the previews
list; the canvas shows Hibernating with the memory freed; a browser opens the preview URL, sees the wake screen (forced
by a slow start fixture) and lands on the app with one history entry; curl gets the app; an uptime-style request to
`/api/health` gets `ok` without waking.

## 16. Plan

Two workstreams build in parallel against the contract (`daemon/internal/state/hibernation.go`, the schemas and
fixtures). Each uses its own test DB (`TEST_DB=launchroom_test_hib`) and integration project (`ITEST=hib`).

**HIB-D (launchroomd, Caddy module, proxy fix)**

1. Proxy hold fix for all routes (§6.6) with render tests and the dind scenarios. Update docs/05 §4 and docs/11.
2. `internal/hibernate`: state machine, persistence, admission, activity merge, wake endpoint (§4, §6.2, §8.1).
3. Reconciler integration (§4.6), tasks wake their targets, the `hibernation` task handler.
4. `deploy/images/caddy/lrwake`: handler, upstream source, admin API, pages, wake screen (§6), image label and
   `list-modules` check, pins (`make caddy-image-pin`).
5. Ingress: render group routes, edge table push, fallback without `lr_wake`, feature announcement, `LR_HIBERNATION`,
   `LR_INGRESS_WAKE_ADDR`, installer flag.
6. Build facts `BuildSummary.schedulers` (§3.3).
7. Trace origin 9 and tag `0x12` in `lrtrace` and the trace format (docs/23).

**HIB-A (dashboard)**

1. Protocol mirror: `WorkloadPhase::Hibernating`, `WorkloadEventReason::Hibernated`, `DaemonTaskType::Hibernation` and
   its spec, `DaemonFeature::Hibernation`, `NodeStateField::Hibernation`, Report data for `hibernation` and
   `hibernationEvents`, `BuildSummary.schedulers`, `NodeStateValidator` rules, `make gen-types`. Contract tests green.
2. Migration and models (§14), ingest of snapshots, events and start samples.
3. Eligibility, recommendation, NodeState rendering with stages and feature gating.
4. Exemptions (§10): status, alerts, probation, backups, placement accounting, deployments.
5. Settings section, preview settings, Wake now / Hibernate now with audit, status vocabulary and icons, canvas, panel,
   lists, server and project summaries, trace view text for origin 9. Trace decoder accepts origin 9 and tag `0x12`.
6. Previews default on.

The wake screen markup in §6.5 is HIB-D's to build; HIB-A owns its copy in the docs. Integration (both merged): the dind
integration suite and the e2e scenario of §15.
