# 03: The execution model, its extension points and a fit test

Research note (2026-12-12) for the "cloud-like features" question. Sources: docs/01, 04 §1 §10 §12.1, 05 §5, 06 §1 §3.2 §4, 08 §3 §13 §16, 24, design-system §1 §10, D44, D51, D63, D65, D73, D75, D101, D115, D127, D139, D144, and the code named below. The point: a new capability should land on a surface people already know, so test every idea against §1 before designing it.

## 1. The model in one page

```
team
 └─ project ............ a canvas
     └─ environment .... production, staging, pr-12: a full copy of the graph (the switcher swaps the canvas)
         ├─ service .... a node: app, image, database, bucket, worker, cron
         │    ├─ variables, volumes, domains (routes), settings
         │    └─ deployments (immutable: image digest + resolved config + env snapshot)
         └─ connection . an edge: injects variables, opens the private path, orders startup
 staged changes ........ diff(intent tables, last revision) → Review & apply → new revision → deployments
```

| Concept | What it is for | Facing |
|---|---|---|
| **Project** | One product: the canvas everything for it lives on. | User |
| **Environment** | A copy of the whole graph with its own variables, domains, volumes and placements. Kinds production (one), persistent (staging), preview (per PR, copied from a base, stateful services empty plus seed). Compare & promote moves config between them. | User |
| **Service** | The one runnable noun. Its **kind** decides source, build and settings (`App\Enums\ServiceKind`): `app` (git, built), `image` (registry image), `database` (engine driver), `bucket` (S3 storage engine, D144), `worker` and `cron` (processes of an app: its image, variables and connections, D101). | User |
| **Service instance** | A service in one environment; holds the settings and the deployments. | Internal (users just see "the service in staging") |
| **Connection** | A canvas edge. Accepting the Connect popover stores reference variables (`${{postgres.DATABASE_URL}}`) named for the framework (`ConnectionStyle` url, laravel, parts; `ConnectionMode` private, public) or the target's own provided variables (D65). Deleting the edge removes them. | User |
| **Variable** | Config and secrets, targeted per environment and branch, references resolved at deploy, build vs runtime classified automatically. | User |
| **Volume** | Data of one service; can be shared on the canvas as its own node with edges (D73). | User |
| **Domain** | Where a web service answers: generated, custom, redirect; with path rules, headers, a second port (D127), protection (D128), web firewall (D63). Applied instantly, not staged. | User |
| **Deployment** | One immutable version of a service instance, with steps Plan, Build, Release, Rollout, Health, Route. Rollback re-points traffic. | User |
| **Staged changes / revision** | Every edit writes the intent tables; the diff against the last `EnvironmentSpec` revision is "4 changes", **Review & apply** writes a revision and deploys only affected services (D24, D75). Revisions also feed previews, promotion, `launchroom.json` and blueprints. | User sees "changes" and "Apply"; revision is internal (`#12` on `/changes`) |
| **Server** | Where things run; roles build, runtime, edge. | User (never "daemon" or "agent", D27) |
| Placement, workload, `NodeState`, `RouteSpec`, `cronRequests`, hibernation groups, ambassadors, mesh, daemon features | The compiled form launchroomd converges to. | Internal only |

The key property for this question: **launchroomd has no idea what a service kind is.** `WorkloadSpec` has no kind field (its fields: image, command, args, env, port, health, resources, capabilities, networks, mounts, restart, role, stop, schedule, files, shmSizeMb, tmpfs, user, buckets). `NodeState` is workloads, routes, volumes, ambassadors, firewall, ingress, hibernation, cronRequests. Kinds, connections and environments are dashboard ideas compiled into those lists. So most new ideas cost little on the daemon if they compile to a container plus a route, and a lot if they need a new runtime primitive.

Other places things live, outside the canvas, and why they are allowed:
- **Team pages that aggregate** the same primitives across projects: Logs, Analytics, Security, Backups (D74, D95, D114). They never own something a project runs; they read and link back.
- **Team and instance settings for accounts and infrastructure**: git providers, DNS providers (D47), backup storage, registry storage, private registries. These are credentials and places, not things that run per environment.

## 2. Extension points (cheapest first)

| # | Where it lives | Cost: protocol / daemon / UI | Precedents |
|---|---|---|---|
| A | **Template in the catalog** (YAML in `dashboard/resources/templates`, D44, D136) | None / none / none. Can declare provided connection variables (D65) so it connects like a first-class service. | Keycloak, RabbitMQ, Listmonk, Meilisearch, versitygw, Supabase (8 image services with provided `NEXT_PUBLIC_SUPABASE_*`). |
| B | **Connection style or provided variables** | None / none / Connect popover only (`ConnectionVariables`, `ConnectionStyle`). | Laravel names, PHP drivers added to the build for a connected database (D71), Bucket injecting S3 and AWS SDK names, provided variables (D65). |
| C | **Engine of an existing managed kind** (driver class) | Usually none (image, port, probe, credentials, exported variables live in the driver) / daemon only for engine-specific tasks (dump, restore) / one tile in Add database. | MariaDB (D135), ClickHouse and MongoDB (D47), pgvector and PostGIS flavours (D132), Bucket's `StorageEngine::Versitygw`. |
| D | **Build output option of an app** (builder, preset, decision) | Build pipeline in launchroomd (`internal/build`, presets) / plan preview shows the decision with Override. | `static` builder, SPA fallback, Next.js deployment adapter (decision `deployment-adapter`, `summary.next`), generated framework secrets (D86), security patches at build (D140). |
| E | **Option of an existing kind** (a Settings page or card on the service) | A `WorkloadSpec` field or a new `NodeState` list behind a daemon feature (`App\Enums\DaemonFeature`, 56 today; `NodeStateField` drops it for older servers) / a settings section. | Cron schedule (D51, `WorkloadSpec.schedule`, daemon minute loop); **request-path cron** (D139: no new kind, "Each run: Run a command / Request a path", rendered as `NodeState.cronRequests[]` with no container); config files (D65); shm, tmpfs, user (D130); **hibernation** (D115: a Settings page on App and Image services plus a preview environment switch; cost was large underneath: `internal/hibernate`, a Caddy module `lr_wake`, memory admission, exemptions across status, alerts, backups; the only new user word is the status "Hibernating"). |
| F | **Domain / route option** | `RouteSpec` field, Caddy render, sometimes a module baked into launchroom-caddy (pinned image) / Domains or Network settings. | Path rules, response headers, second port (D127, feature `routeRules`); redirect domains (D126); protection (D128); **web firewall** (D63: `RouteSpec.waf`, Coraza in launchroom-caddy, per-service Settings → Web firewall, with the team Security page only aggregating events). |
| G | **Environment or project setting** | Usually dashboard only / a few settings rows. | Environment protection (D128), preview hibernation default, triggers, previews on/off. |
| H | **Team or instance integration** (an account or a place) | Dashboard only, plus sealed credentials into NodeState or tasks where a server needs them / a Settings page with provider tiles. | Backup storage, DNS providers (Cloudflare token), registry on S3, private registries. |
| I | **A canvas node that is not a service** | Dashboard canvas plus whatever it compiles to / a node type, popovers, edges. | Shared volumes (D73): a node that still has an owner service. |
| J | **New service kind** | The most expensive and the most visible. Dashboard: `ServiceKind` case and its predicates (`isWeb`, `isManaged`, `ownsVolumes`, `configFields`, `sourceType`), a source Data (`BucketSource`), a driver, `AddService::source`, `ServiceProvisioner`, `ServiceGlyph`, `ConnectionVariables`, blueprints (`BlueprintValidator`, `ApplyBlueprint`), `launchroom.json` (`StageConfigFile`), imports (`ImportPlanner`), canvas groups (`features/canvas/groups.ts`), Add sheet entry and form (`features/add-service/add-service-sheet.tsx` `choices`, `bucket-form.tsx`), settings section (`buckets-source.tsx`, `sections.ts`). Protocol: one `WorkloadSpec` field and feature (`buckets`, `bucketService`). Daemon: one post-start step (`internal/reconcile/buckets.go`, own S3 client). | Bucket (D144) is the only kind added after the original five. It was justified because its data isn't queried, dumped or restored like a database, so a `DatabaseEngine` member would have needed exceptions everywhere. It still compiles to an ordinary container with a volume. |

Rule of thumb from history: every addition since the first release landed in A to H, except Bucket. Crons got a second mode instead of a second kind; hibernation and the firewall got a settings page each instead of a new area; the Security page only aggregates.

Two unused but natural points worth naming:
- **A service with no workload** (an "external" service): a node whose only job is to provide connection variables per environment, like a template service without a container. Request-path crons prove the compiler already handles entries with no container, and provided connection variables (D65) already define what an edge injects. This is the cheapest way to put cloud integrations (a remote Postgres, R2, an email API) on the canvas without a new area.
- **A daemon-owned edge capability expressed as a route option**: caching, compression, image resizing at the edge. Cost sits in launchroom-caddy and `RouteSpec`, the UI is one card on Domains.

## 3. The fit test

A proposed feature should pass all eight. Two "no" answers mean it is a different product.

1. **Word.** Does it use an existing word (service, connection, variable, domain, volume, environment, deployment, server)? If it needs a new noun, does a beginner need it before their first deploy, and does it collide with a word we have ("Worker" already means a queue process)?
2. **Place.** Is it a node on the canvas (it runs, has a status, logs and resources) or an option of a node, an edge or a domain (it changes how something existing is built, connected or served)? Nothing a project runs may live only on a team page.
3. **Connect.** If an app uses it, does drawing an edge give the app what it needs as ordinary variables with framework-aware or provided names, private by default?
4. **Apply.** Do its changes go through staged changes and **Review & apply** into the revision (routing-only changes may apply instantly like domains), and so automatically through previews, Compare & promote, `launchroom.json`, blueprints and imports?
5. **Environments.** Is it per environment, with a sensible preview story (empty instance plus seed, or shared read-only), and promotable?
6. **One server.** Does it work on one server with no extra account or setup (principle 2)? An external provider may be an option, never a requirement.
7. **Desired state.** Can it be expressed as typed desired state launchroomd converges to (a workload, a route field, a NodeState list) under the policy floor, still working while the dashboard is down, with no shell and no new long-running control process?
8. **Portable.** Does the app talk to it through a standard interface (HTTP, S3, SMTP, Redis or AMQP protocol, env vars), so code runs the same off launchroom and nothing needs a launchroom SDK?

### Applied to the candidates

| Candidate | Word | Place | Connect | Apply | Envs | One server | Desired state | Portable | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| **Workers (functions on workerd)** | Fails: "Worker" is taken; "Function" is new | Passes only as an **app** whose build detects a Workers project and runs workerd as a long-running container (D) | Bindings are config, not env; connections would need to render workerd config (`WorkloadSpec.files`) | Passes as an app | Passes | Passes | Passes as a workload; per-request isolation or scale to zero does not (non-goal in docs/01; hibernation is the closest) | Partial: code targets the Workers API | Only as a build/runtime option of App ("Runs on workerd"), reusing domains, connections and hibernation. A separate Functions area fails 1, 2 and docs/01's non-goal. |
| **Static asset offloading to a CDN** | Passes (a setting) | Option of an app's build output (D): the Next adapter already separates `.next/static` and `public/` | n/a | Passes (rebuild) | Passes | Fails if it needs an external CDN; passes if the default is "served by your edge with long cache headers" | Upload is a build-task step; serving is a route detail | Passes | Fits as an app option plus a team integration for the CDN account (H). Ship the local version first. |
| **CDN in front of domains** | Passes | Domain option (F): "Cache at the edge" per domain or path rule, or "Proxied through Cloudflare" using the existing DNS provider token (D47) | n/a | Instant like other domain changes | Per environment by construction | Edge cache passes; external CDN is optional | `RouteSpec` field plus a caching module in launchroom-caddy | Passes | Fits as a domain option. No node, no page. |
| **Queues** | Fails as a new noun | Already covered: Redis or Valkey database plus a worker; RabbitMQ template | Passes today | Passes | Passes | Passes | Passes | Passes | Add engines (C) or templates (A), maybe a connection style with queue names. No Queue product. |
| **KV** | Fails: duplicates Redis or Valkey | A Valkey database | Passes (`REDIS_URL`) | Passes | Passes | Passes | Passes | Passes | Nothing to add beyond maybe a "KV" connection style. A Cloudflare-KV API clone fails 8. |
| **S3-like storage vs Bucket** | Passes: Bucket exists | Bucket service | Passes (S3 and AWS SDK names) | Passes | Passes | Passes | Passes | Passes | Extend Bucket, never a second storage concept: per-app keys through connections (D144 "later"), CDN or cache on its domain (F), an external backend as a storage engine (C). |
| **Cloud-backed volumes** | Passes (volume) | Volume option | n/a | Passes | Passes | Fails: needs a storage driver on every host; D73 rejected NFS-style volumes | Fails on the policy floor and host installs | Passes | Do not build. Point to Bucket and backups to S3 instead. |
| **Image optimization** | Passes as a setting | App build option (Next's optimizer with sharp, already reported in `summary.next`) or an imgproxy template plus a path rule `/_img` (A + F) | Passes | Passes | Passes | Passes | Passes | Passes | Fits with zero new concepts. An edge resizing module would be a route option (F). |
| **Email sending** | Passes if it is a service ("Mail") with connection variables | An external service node (see §2) for SES, Postmark, Resend; a catalog SMTP relay or a preview catcher (Mailpit-like) as a template | Passes: edge injects `MAIL_*` Laravel names or `SMTP_URL` | Passes | Passes: previews can connect to the catcher | Sending reliably needs an external provider; the catcher works locally | Passes (no container for the external one) | Passes (SMTP) | Fits through the "external service" point plus a template. A launchroom-run mail server fails 6 in practice (deliverability). |
| **Auth** | Fails as a built-in product (users, sessions, its own pages) | Template (Keycloak, Supabase's GoTrue) | Passes with provided variables (D65) | Passes | Passes | Passes | Passes | Passes | Template only. A built-in auth product would need its own pages and data model and fails 1, 2 and 8. |

## 4. What this means for the "cloud" direction

- The canvas stays the one place a project's runtime lives. A feature passes if it becomes a service kind, an engine, an option on a service, a domain or an edge, or a template. "Cloud" is a description of what those services do, never a second area of the dashboard.
- The single best new extension point is the **external service** (a node with provided variables and no workload). It turns most "cloud integrations" into ordinary nodes and edges, keeps one-server use unaffected and costs nothing on the daemon.
- Edge features (cache, CDN, image resizing, static offload) belong on Domains and in the app's build, priced in launchroom-caddy and `RouteSpec`, like the firewall and hibernation were.
- Workers/functions is the only candidate that fights the model: it collides with a word, contradicts a documented non-goal and only fits as "an app that runs on workerd". If pursued, it needs a decision log entry that revisits docs/01's non-goals first.
