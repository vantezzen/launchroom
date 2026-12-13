# 02: Cloud building blocks, feasibility and cost

Research note (2026-12-12) for the "cloud integration on top of self-hosting" (A) and "cloud-like primitives built into launchroom" (B) question. Repo sources: docs/01 (non-goals), 04 §1 §12.1, 05 §4 §5, 09 R1 to R6 and §6, 14 §9.11, 24 §1 §6 §8, D19, D31, D34, D47, D49, D59, D102, D115, D127, D144, `packages/next-adapter/README.md`, `daemon/internal/build/phpserve.go`. Web sources are linked inline and collected at the end. Resource numbers marked "estimate" are not measured in the lab; measure before deciding.

The constraints every block is judged against (from the docs, not new):

- **Small servers first** (docs/01 principle 2, D59): one 2 to 4 GB server runs the dashboard (Postgres, Valkey, Horizon, Reverb), launchroomd, Caddy, BuildKit during builds, and the user's apps. Every always-on system process is paid for by every install.
- **Typed, signed state only** (D4, R1): no shell strings, no user-supplied config files rendered verbatim, no "run on host".
- **dockerd-guard** (D49): every container shape launchroomd may create is a fixed class in the guard. A new system container is a guard change, a policy change and a release.
- **No host installs** (D15): nothing outside the install folder except labelled Docker objects. Kernel modules, FUSE drivers and Docker volume plugins are out.
- **Edge = launchroom-caddy** (D23, D47): new edge behaviour is a pinned xcaddy module or a launchroomd-rendered route field, never raw Caddy config from users (D127).
- **Non-goal on record** (docs/01): "Serverless, edge functions, or Vercel Build Output compatibility." Anything in B1 that adds a function runtime reverses this and needs a decision entry.

## Summary

| # | Block | Verdict | Effort | Always-on RAM | Why |
|---|---|---|---|---|---|
| A1a | CDN in front of an edge (Cloudflare, Bunny pull zone) | **Integrate** | S | 0 | Works today except the visitor IP. A "behind a CDN" domain setting fixes the real gap. |
| A1b | Push build assets to object storage + CDN (Vercel/OpenNext split) | **Skip** | L | 0 | A pull CDN caches hashed assets forever with no upload step, credentials or cleanup. |
| A1c | `assetPrefix` to a CDN hostname | **Integrate, opt-in** | S | 0 | Build-time value: collides with build once, promote everywhere. Variable only, documented. |
| A2a | Backups, registry on S3 | **Exists** | n/a | n/a | D19, D31, §9.11. |
| A2b | Bucket service backed by R2/S3 instead of local disk | **Integrate** (variables first) | S, then M | 0, or ~30 MB with a proxy | "External bucket" connection first; versitygw's S3 backend only if per-app keys are wanted. |
| A3 | Docker volume on S3, "1 PB Postgres on a small server" | **Skip** | n/a | n/a | Not possible with FUSE-S3; the working designs are separate products. ClickHouse on S3 disks is the realistic "big data, small server" path. |
| B1 | Workers on workerd as a platform runtime | **Skip as a runtime; integrate as a build preset** | XL vs M | 50 to 150 MB per server (estimate) | Standalone workerd enforces no CPU or memory limits and "is not a hardened sandbox". A container already is the sandbox, and hibernation frees idle memory. |
| B2a | Edge serves Next.js `/_next/static` and `public/` from the build | **Build** | M | 0 (disk only) | Best value per cost: no Node work for assets, assets of old deployments stay available, assets of a hibernating service are served without a wake. |
| B2b | Static sites with no container at all | **Build** (same mechanism) | M | saves ~20 to 50 MB per site (estimate) | Vite SPA, Astro static and `output: 'export'` run a container today only to serve files. |
| B2d | Image optimization at the edge (imgproxy) | **Skip for now** | M | 50 to 300 MB (estimate) | Next's own optimizer works self-hosted; imgproxy adds an SSRF-shaped service. Fix the glibc memory issue instead. |
| B3 | Managed Queue service type | **Skip** (document Valkey, offer pgmq) | L | 10 to 40 MB per queue service | Frameworks bring their own Redis-backed queues; a launchroom-specific queue API helps nobody's existing code. |
| B4 | KV / edge config | **Skip** | M | small | Valkey databases already are KV; edge-side rules belong in typed route fields. |
| B5 | Real S3 on local disk | **Keep versitygw** | S (IAM keys) | ~30 MB per bucket service (estimate) | Plain files on a volume keep backups, SFTP and imports working. Add per-app keys. |
| B6 | Edge HTTP cache per route (cache-handler/Souin) | **Build later, opt-in** | M | capped, 32 to 128 MB | Real value for HTML that is cacheable (ISR, CMS) and for hibernating services, but correctness traps (RSC variants, cookies, purges on every edge). |

Recommended order if anything is done: A1a (visitor IP behind a CDN), B2a/B2b (edge-served static files), A2b (external bucket), B6 (edge cache), then the workerd preset only if imports or users ask for Workers projects.

## A. Cloud integration on top of self-hosting

### A1. Static/CDN layer in front

#### What the reference platforms do

- **Vercel**: the Build Output API splits a build into static files on the CDN, functions and prerenders; everything sits behind Vercel's CDN, which also caches ISR output. Next.js's own docs say that on Vercel "a global CDN" is configured automatically and `assetPrefix` isn't needed ([assetPrefix](https://nextjs.org/docs/app/api-reference/config/next-config-js/assetPrefix)).
- **OpenNext** (Next.js on AWS) needs five moving parts to reproduce that: static assets in S3 behind CloudFront, a server Lambda, an image optimization Lambda (sharp), a revalidation function fed by a FIFO queue, and a tag cache table ([OpenNext architecture](https://opennext.js.org/aws/inner_workings/architecture)). That is the cost of the split when the server is ephemeral. launchroom's server is not ephemeral, so most of these parts have no job.
- **Coolify/Dokploy**: no split. Their guides put Cloudflare in front and use "Cache Everything" only for `/_next/static/` ([Coolify guide](https://dev.to/fabwaseem/how-to-self-host-nextjs-with-coolify-complete-production-guide-hn1)).
- **Kamal**: "asset bridging" mounts a volume holding the asset files of both the previous and the current deployment, so a client on the old version doesn't 404 during a rollout ([Kamal configuration](https://kamal-deploy.org/docs/configuration/overview/)).

Next.js itself: hashed assets get `public, max-age=31536000, immutable` (not overridable), ISR pages `s-maxage=<revalidate>, stale-while-revalidate`, dynamic pages `private, no-cache, no-store`. A CDN that respects those headers caches the right things without per-app rules, as long as its cache key handles RSC variants ([Next.js self-hosting](https://nextjs.org/docs/app/guides/self-hosting)). `deploymentId` gives version skew protection (`?dpl=` on assets, hard navigation on mismatch); launchroom already sets it (docs/04 §12.1).

#### A1a. A pull CDN in front of an edge (Cloudflare proxy, Bunny pull zone)

This already works for most of the path. docs/05 §5 covers Cloudflare: Full (strict), HTTP-01 passes through the proxy, the Cloudflare DNS-01 module (D47), the dashboard check. What does not work:

- **Visitor IP.** The edge takes `client_ip` from the TCP peer and overwrites `X-Real-IP`/`X-Forwarded-For` (docs/05 §4). There are no `trusted_proxies` on the edge (the only ones in the code are for the PHP app's inner Caddy, `daemon/internal/build/phpserve.go`). Behind a CDN, every visitor is a CDN address: the IP allow-list (`allowFrom`), the web firewall's client network and scores, request metrics, the ray's client network (D102) and the app's visitor IP all see the CDN.
- **Origin exposure.** Nothing stops a visitor from bypassing the CDN and hitting the edge directly, which defeats the CDN's DDoS and WAF layer.

What it would take:

- **Dashboard**: a per-domain setting "Traffic comes through a CDN" with a provider (`cloudflare`, `bunny`, `fastly`, `custom` with CIDRs, same grammar as R39) and an optional "only accept traffic from the CDN". Shown on the domain's DNS card next to the existing Cloudflare guidance.
- **Protocol**: route fields `trustedProxies {provider, prefixes[]}` and `originLock bool`; the dashboard ships the provider's published ranges (Cloudflare and Bunny publish them; a scheduled refresh in the dashboard, never fetched by launchroomd from a URL the user chose).
- **Edge**: Caddy's own `trusted_proxies static <ranges>` and `client_ip_headers CF-Connecting-IP` (or `X-Forwarded-For` with `trusted_proxies_strict`) are server-level in Caddy, not per route, so either one server block per trust set or a small launchroom module that sets `client_ip` per route from a header only when the peer is in the route's ranges. The origin lock is a route-level `remote_ip` matcher answering 403. Cloudflare's Authenticated Origin Pulls (mTLS) is a stronger lock but needs client certificate config on the TLS connection policy per host.
- **Hibernation and caches**: the wake screen and every edge answer are already `no-store, private` (docs/24 §6.5), so a CDN won't cache them.

Cost: no RAM, no new process. Security: trusting a header from the wrong peer is the whole risk, so the ranges must be a typed list, refreshed by the dashboard, and checked by the edge against the TCP peer. Maintenance: range lists change a few times a year. Pricing context for the user (not launchroom's cost): Bunny is $0.01/GB in Europe and North America with a $1 monthly minimum ([Bunny pricing](https://bunny.net/pricing/cdn/)); Cloudflare's proxy is free, but its CDN terms limit serving mostly large non-HTML media on the free plans.

**Verdict: integrate.** Small, removes a real correctness bug for anyone already behind Cloudflare, and needs no new component.

#### A1b. Push static assets to object storage + CDN at build time

What it would take: a build step that uploads `.next/static` (and `public/`) to a team-configured bucket (credentials sealed to the build task like backup destinations), versioned prefixes per deployment, retention that keeps the last N deployments' assets, `assetPrefix` set at build time, and a cleanup job.

Why skip: with a pull CDN, the first request for a hashed asset fills the CDN and the immutable header keeps it there; the origin serves each asset once per CDN location. The push model only pays off when the origin is ephemeral or far away (Lambda, OpenNext). It also breaks build once, promote everywhere (docs/04 §7) when environments use different CDN hostnames, adds an upload credential to the build task, and makes rollbacks depend on the bucket's retention. B2a gives the same "assets don't touch Node" benefit locally.

**Verdict: skip.**

#### A1c. `assetPrefix` to a CDN hostname

Users can already set `assetPrefix` in `next.config`. launchroom could let the adapter read a variable (`LAUNCHROOM_ASSET_PREFIX`), but `assetPrefix` is baked in at build time and covers only `/_next/` (not `public/`, per the [assetPrefix docs](https://nextjs.org/docs/app/api-reference/config/next-config-js/assetPrefix)). A separate asset hostname also costs one extra DNS and TLS handshake ([self-hosting guide](https://nextjs.org/docs/app/guides/self-hosting)). A1a (the CDN in front of the same hostname) is better for almost everyone.

**Verdict: integrate only as documentation** (how to set it in `next.config`, and that the image then differs per CDN hostname). No platform feature.

### A2. Object storage tiering and offloading

What exists (checked):

- **Backups**: restic to any S3-compatible storage, client-side encrypted, for the control plane, databases and volumes (D19, D25, D31), Postgres WAL archiving and PITR (D34).
- **Registry on S3**: Zot's S3 driver, `dedupe: false` because Zot's dedupe cache would otherwise be a local file (docs/14 §9.11).
- **Bucket service**: versitygw v1.9.0 with the posix backend, objects as plain files on the service's volume, private by default, public buckets with an anonymous-read-only policy built from validated names, `object_copy` imports from S3/R2/Tigris/Railway/Supabase (D144). Rejected there: MinIO.

#### A2b. "A bucket that is actually R2/S3 behind a launchroom service"

Two ways, very different in cost:

1. **External bucket (variables only).** A Bucket service whose engine is `external`: a team-scoped credential (envelope-encrypted like `registry_credentials`, D91) plus endpoint, region, bucket. No container. A connection injects the same variables a local Bucket injects (`S3_ENDPOINT`, `S3_BUCKET`, `AWS_*`, D144 (4)), so apps don't care which one they got, and an import (D144 (6)) can choose "keep it at R2" as a first-class target instead of copying. The endpoint goes through `EndpointGuard` (R5). Cost: no RAM. Gap: every connected app holds the same R2 key; R2 tokens can be scoped per bucket, so the user can create one per environment.
2. **versitygw S3 backend (proxy).** versitygw can front another S3 service: clients authenticate against versitygw's own IAM, and the gateway uses one backend credential and "does not forward the caller's credentials" ([versitygw S3 backend](https://github.com/versity/versitygw/wiki/S3-Backend)). That gives per-environment keys and a stable `http://storage:7070` endpoint with the real R2 key only in the gateway. Costs: every byte crosses the server twice (in and out), so the R2 "no egress fees" advantage turns into the server's own bandwidth; ACLs and policies need a metadata bucket; and checksum differences may need `--disable-data-integrity-check`. Public files should still be served by R2's own public domain, not through the proxy.

R2 for context: $0.015/GB-month standard storage, $4.50 per million Class A and $0.36 per million Class B operations, free egress ([R2 pricing overview](https://upstash.com/kb/cloudflare-r2-pricing-in-2026-storage-operations-and-real-monthly-bills)).

Tiering (old objects from the local bucket to R2) has no support in versitygw's posix backend, and building it in launchroomd means owning object lifecycle logic. Skip.

**Verdict: integrate option 1; option 2 only if users ask for per-app keys on external buckets.**

### A3. "Put a Docker volume in S3 so a 1 PB Postgres runs on a small server"

Honest answer: not possible in a form launchroom should ship, and the reasons are physics and semantics, not effort.

**Why FUSE-on-S3 under a database fails:**

- Postgres reads and writes random 8 KiB pages and relies on `fsync` for durability (WAL first, then data files). Object stores have no partial writes and first-byte latency in the tens of milliseconds, against ~0.1 ms for local NVMe.
- **mountpoint-s3**: "All writes must be sequential", overwriting an existing file needs `--allow-overwrite` and `O_TRUNC`, `fsync` "completes the upload of the object to S3 and disallow[s] further writes", no directory rename, no POSIX locks ([mountpoint-s3 semantics](https://github.com/awslabs/mountpoint-s3/blob/main/doc/SEMANTICS.md)). Postgres can't even start on it.
- **s3fs**: "Random writes or appends to files require rewriting the entire object", no atomic rename, no coordination between clients ([s3fs README](https://github.com/s3fs-fuse/s3fs-fuse)). A 1 GB relation segment rewritten per page change.
- **JuiceFS** is the serious one: POSIX-compatible, splits files into chunks/blocks in the object store and keeps metadata in a separate engine (Redis, SQL, TiKV) ([JuiceFS](https://github.com/juicedata/juicefs), [metadata engines](https://juicefs.com/docs/community/metadata_engines_benchmark/)). Postgres will run on it, but every `fsync` either waits for an object upload (slow) or is acknowledged from a local write-back cache (fast, but then a crashed server loses committed transactions unless the cache disk survives). The metadata engine is one more database to run, back up and keep consistent with the bucket.
- **SeaweedFS** (filer + volume servers + FUSE mount) has the same shape: fine for files, a distributed system to operate for a database.
- **In launchroom terms**, all FUSE options need `/dev/fuse` and `CAP_SYS_ADMIN` in the container, or a Docker volume plugin installed on the host. The first is outside the capability allow-list (D93) and the guard's workload class (D49); the second is a host install (D15). Both are refusals by design.

**And the "1 PB on a small server" part**: even with perfect tiering, a 1 PB table has indexes in the terabytes that must be hot, vacuum and analyze have to visit it, and 1 PB in R2 is about $15,000 a month in storage alone. The server size isn't the limiting factor.

**What actually works (storage separation done in the engine, not under it):**

| Approach | How | Status for self-hosting |
|---|---|---|
| Neon | Safekeepers (Paxos over WAL), pageservers that materialise pages, S3 as long-term storage that "is never accessed directly by the compute layer", local cache on compute ([Neon architecture](https://neon.com/docs/introduction/architecture-overview)) | Open source (Apache-2.0) but several services to run; designed for a fleet, not one small server |
| OrioleDB S3 mode | Tables in S3, local cache for hot data, writes at local speed with async sync | Experimental, "available only in development builds", one instance per bucket ([OrioleDB decoupled storage](https://www.orioledb.com/docs/usage/decoupled-storage)) |
| Timescale tiered storage | Old chunks to S3 as Parquet | Managed cloud only; self-hosted is a feature request ([issue #6632](https://github.com/timescale/timescaledb/issues/6632)) |
| pg_tier | Copy to Parquet on S3, swap for a foreign table | Abandoned by Tembo ([pgEdge on bottomless Postgres](https://www.pgedge.com/blog/the-long-road-to-bottomless-postgres)) |
| ClickHouse S3 disks | `s3` disk plus a `cache` disk, storage policies move parts to S3 by TTL or fill level; `s3_plain_rewritable` keeps metadata in S3 | Production use is normal; zero-copy replication "is not recommended for production use" ([ClickHouse storing data](https://clickhouse.com/docs/operations/storing-data)) |

What launchroom could reasonably offer:

- **ClickHouse with object storage** (D47 already manages ClickHouse): a database setting "Keep older data in object storage" that renders a `config.d` storage policy (local hot volume, S3 cold volume with a cache disk), credentials from a team destination, never user XML. That is real large-data-on-a-small-server for analytics and logs. Effort M; security: the S3 key lives in a file inside the database container, written by launchroomd from sealed values.
- **Postgres**: keep PITR (D34) and document partitioning plus exporting old partitions to Parquet in a Bucket for analytics. No engine change.

**Verdict: skip "volumes on S3"; consider ClickHouse cold storage as a database option.**

## B. Cloud-like primitives built into launchroom

### B1. Workers on workerd

**What workerd provides standalone** ([workerd README](https://github.com/cloudflare/workerd)):

- The open-source runtime behind Cloudflare Workers (Apache-2.0): JS and Wasm in V8 isolates, many Workers per process, configured in Cap'n Proto text (or `wrangler.json` for simple cases).
- Durable Objects self-hosted, with SQLite storage on disk or an object store, WebSocket hibernation and idle sleep.
- KV, Queues, D1, R2, Workflows and Cron Triggers are **experimental** and need `--experimental`.
- Security: "workerd is not a hardened sandbox." It isolates Workers to their configured bindings but "lacks defense-in-depth against implementation bugs"; run untrusted code in a VM or sandbox.
- Cloudflare's own model adds layers workerd doesn't have: a namespaces plus seccomp process sandbox, cordons separating tenants by trust, moving suspicious Workers into their own processes, V8 patches out "under 24 hours" ([Workers security model](https://developers.cloudflare.com/workers/reference/security-model/)).
- **No limits standalone**: self-hosted workerd wires a null limit enforcer ("single-tenant policy: no limits"), so CPU, memory and subrequest limits aren't enforced, and a busy Worker in a memory-capped container can climb to the cgroup cap and OOM-loop ([workerd #6824](https://github.com/cloudflare/workerd/issues/6824), [summary of the limiter](https://bex.co/blog/2026/07/11/workerd-openworkers-vorker-self-hosted-isolates)).
- Density: isolates start "around a hundred times faster than a Node process" and use "an order of magnitude less memory" at startup; one runtime instance runs "hundreds or thousands" of isolates ([How Workers works](https://developers.cloudflare.com/workers/reference/how-workers-works/)).

**How a launchroom "Function" service could run on it:**

1. **One workerd per server hosting every team's functions** (the Cloudflare model). launchroomd renders the Cap'n Proto config (services, sockets, `network` allow-lists so a function reaches only its connections), the edge routes function hosts to workerd. Problems: no limits means one function's loop or memory growth hurts every other function and the dashboard on the same 2 GB box; workerd isolation is the only boundary between teams, which Cloudflare itself says isn't enough; config changes reload a process shared by all teams; a new system container class in the guard; a new build pipeline (esbuild or `wrangler deploy --dry-run` output instead of an image); new bindings for Postgres/Valkey/Buckets; a new "function" service kind in the dashboard (and `worker` is already taken by background workers, docs/04 §1). Effort XL, and it reverses a docs/01 non-goal.
2. **One workerd per environment, as an ordinary container.** The container is the sandbox (seccomp, no capabilities, memory cap, the guard's workload checks), the team boundary is a process boundary, hibernation (D115) works unchanged. But the density win mostly disappears: one runtime per environment costs about what a small Node container costs (estimate 50 to 150 MB RSS with a few Workers loaded; measure).

**Alternatives:**

- **Supabase Edge Runtime** (Deno, MIT): a main worker that routes and a user worker with memory and timeout limits, explicitly for self-hosting; still beta with breaking changes announced ([edge-runtime](https://github.com/supabase/edge-runtime)). It is what the Supabase template's functions run on, so launchroom already ships it as an image when someone uses that template (D65).
- **Deno Deploy subhosting**: SaaS, not self-hostable.
- **Spin/SpinKube** (Wasm): donated to the CNCF in 2025, Fermyon acquired by Akamai in December 2025 ([SiliconANGLE](https://siliconangle.com/2025/12/01/akamai-acquires-webassembly-function-service-startup-fermyon/)). SpinKube needs Kubernetes; plain Spin is a single binary that could run as a container. Wasm apps are a niche of launchroom's audience.
- **Fly Machines model** (Firecracker microVMs with suspend/resume): the closest thing to hibernation with fast wakes, but needs KVM and a host install. Out.
- **OpenFaaS, Knative**: Kubernetes (or faasd/containerd) shaped; docs/01 rules out those backends.

**Does hibernation already give 90 %?** For launchroom's audience (one or two servers, one team): mostly yes. Hibernation frees an idle service's memory and wakes it in 0.1 to 1.5 s for the stacks in the lab (docs/24 §1). What it doesn't give: millisecond cold starts, thousands of tiny endpoints per GB, and running existing Cloudflare Workers code unchanged. The first two matter for multi-tenant hosts selling functions, not for a team running its own apps.

**What does fit:** a build preset. When a repository has `wrangler.toml`/`wrangler.json`, Railpack-style planning builds an image with the pinned workerd binary and a config generated from the wrangler file (only the parts launchroom can honour: `main`, compatibility date and flags, vars, static assets; Durable Objects with SQLite on the service's volume; unsupported bindings like KV/D1/Queues named in the plan preview as warnings). It deploys as an ordinary App service: container sandbox, memory cap, hibernation, domains, logs. That also gives imports (docs/25) a target for Workers projects. Effort M; cost per service like a small Node app; maintenance is keeping the workerd pin current (it ships often) and the compatibility table honest.

**Verdict: skip workerd as a platform runtime; integrate it as a build preset if users or imports ask for Workers projects.**

### B2. Next.js static/dynamic split served by Caddy

#### B2a. The edge serves `/_next/static` and `public/` from the build

Today the standalone `server.js` serves those files from inside the image (the adapter copies them next to it, docs/04 §12.1). The split:

- **Build/launchroomd**: after a deploy's image is on an edge server, launchroomd extracts `.next/static` and `public/` (paths from `summary.next`, the adapter's manifest) with the same mechanism volume backups use: the Engine API archive endpoint of a never-started helper container (D31). Files go into a content-addressed directory per deployment in a system volume (`lr-system-static/<deployment id>/`), pre-compressed (gzip and zstd/br) at extraction.
- **Edge**: Caddy mounts that volume read-only. Per route, before the proxy: `/_next/static/*` → `file_server` with `precompressed` from the deployment's directory, falling back to the upstream on a miss; `public/` files only for paths the manifest lists (so an app route never gets shadowed by a file). `immutable` headers for hashed files come from Next's own rules.
- **Retention**: keep the last N deployments' assets (like Kamal's asset bridging) so a client on the previous version doesn't 404 or hard-reload during a rollout; garbage-collect with image retention (D7).
- **Multi-edge**: an edge without a replica has no image. Either pull the image there for extraction (registry access exists, docs/05 §6) or ship a small tar through launchroomd; pulling is simpler and reuses digest verification.
- **Guard**: the helper container class exists (volume helper); a new archive read rule and a Caddy class change (one more read-only volume) are needed.
- **Protocol**: `RouteSpec.static {deployment, prefixes[], files[]}`, feature `edgeStatic`; edges without it keep proxying (fail open to today's behaviour).

Gains: Node's event loop no longer serves assets (most requests of a page load), assets of a hibernating service are served without waking it (only HTML wakes), old assets stay during rollouts, and pre-compressed brotli/zstd beats Node's on-the-fly gzip. Cost: disk only (tens of MB per deployment for a typical app), no RAM. Security: files come from the user's own build and are served only for that route, extraction must refuse symlinks and paths outside the root (same rules as R4 checkouts). The same split works for SvelteKit, Astro server and Nuxt with their client output directories, as a second step.

**Verdict: build.** Highest value per effort in this note.

#### B2b. Static sites with no container

Static SPAs (Vite, CRA, Angular, Astro static, Next `output: 'export'`) run a Railpack image with its own Caddy today (docs/04 §3, "Static SPA"). With B2a's extraction in place, a static deploy could skip the container: extract the output directory, render a `file_server` route with the SPA fallback setting. Saves one container per static site (estimate 20 to 50 MB each) and every wake. Health, rollout and rollback become "switch the directory". The service kind stays `app` with a "served by the edge" runtime, so the canvas and staged changes don't change.

**Verdict: build, after B2a.**

#### B2c. ISR and cache semantics

ISR is per replica on local disk today, and the adapter reserves `LAUNCHROOM_NEXT_CACHE=redis` without implementing it (docs/04 §12.1). Next's docs say a shared handler must store entries where every instance can reach them, bound the size, serialize `Buffer`/`Map` values, keep a tag index in the shared store and implement `refreshTags()` for multi-instance `revalidateTag` ([self-hosting guide](https://nextjs.org/docs/app/guides/self-hosting)). With one replica (the common case) none of this matters. For several replicas, a shared Valkey handler is the right fix, but it needs a Redis client in the app, which the adapter avoids on purpose. Recommendation: document the community handlers the Next docs list; revisit when multi-replica Next apps are common. The edge cache (B6) can serve ISR pages but must not replace Next's cache, because `revalidateTag` happens inside the app.

#### B2d. Image optimization at the edge

Next's optimizer works self-hosted "with zero configuration", but on glibc Linux it "may require additional configuration to prevent excessive memory usage" (sharp's allocator advice) ([self-hosting guide](https://nextjs.org/docs/app/guides/self-hosting)). imgproxy as a per-server system service would move that work out of the app, but: it is a new always-on process (estimate 50 MB idle, a few hundred MB under load; imgproxy's own docs recommend `MALLOC_ARENA_MAX=2` or jemalloc against fragmentation ([imgproxy memory](https://docs.imgproxy.net/memory_usage_tweaks))), it fetches URLs (SSRF unless sources are restricted to the app's own origin and URLs are signed), and it changes app behaviour through a custom loader. The cheaper fix is in the preset: set the allocator settings sharp recommends for Next apps with image optimization on (the adapter already reports `imageOptimization.sharp`), and let B6 cache `/_next/image` responses.

**Verdict: skip imgproxy; fix sharp memory in the preset.**

### B3. Queues

Options:

| Option | Shape | Notes |
|---|---|---|
| Valkey streams | Already a launchroom engine | Consumer groups, `XREADGROUP`, `XAUTOCLAIM`; Valkey doesn't have Redis 8.x's `XREADGROUP CLAIM` and related additions ([comparison](https://rivervo.com/help/applications/events-and-queues)); unacked entries live in memory |
| NATS JetStream | New engine, single Go binary | Streams on disk, small footprint; new client library for apps |
| pgmq | Postgres extension, or "SQL only" install into any Postgres | SQS-like: visibility timeout, archive, FIFO groups ([pgmq](https://github.com/tembo-io/pgmq)); used by Supabase |

What a "Queue" service type with bindings would mean outside workerd: there are no bindings, only variables and client libraries. The frameworks launchroom deploys already have queue systems on Redis or the database (Laravel queues, BullMQ, Sidekiq, Celery, Rails Solid Queue), and launchroom already has the Worker kind and Valkey/Redis databases. A launchroom-specific queue API would need its own client in every language and replace nothing users run today. What would add value without a new primitive: queue depth and failed-job counts for the queues apps already use (Horizon-style, read from the database service), and pgmq available in the managed Postgres image for people who want SQS semantics.

A push-delivery queue (deliver a message to a URL with retries, like QStash) fits launchroom's model better than a pull queue, since D139 already has the edge-request mechanism for crons. Not needed now.

**Verdict: skip a Queue service type; document Valkey for queues; consider pgmq in the Postgres image.**

### B4. KV and edge config

Vercel Edge Config and Cloudflare KV exist because functions are stateless and far from a database. On launchroom the app is next to its Valkey database on the private network (sub-millisecond). Values that change without a redeploy are a Valkey key or a database row. Edge-side behaviour that people use Edge Config for (redirect lists, maintenance mode, feature gates at the edge) is better as typed route fields (D127 path rules, redirect domains, the maintenance page imports already use (D145)) than as a user-programmable store the edge reads.

**Verdict: skip.**

### B5. A real S3 on local disk: versitygw today

versitygw (Apache-2.0) translates S3 to POSIX, ScoutFS, Azure and S3 backends, with versioning, multipart uploads and IAM ([versitygw](https://github.com/versity/versitygw)). The posix backend's property that matters for launchroom: objects are plain files on the service's volume, so volume backups, SFTP (D67), imports and server moves work without bucket-specific code (D144). Alternatives: MinIO (rejected in D144: AGPL, community edition reduced), Garage (AGPL, built for multi-node geo-replication with its own metadata store, not plain files), SeaweedFS (several components), RustFS (young). None beats versitygw for one-server buckets.

Open work: per-app keys through versitygw's IAM (D144 (4) "later"), and object versioning (relies on extended attributes on the volume's filesystem; check on the common host filesystems before offering it).

**Verdict: keep versitygw; add per-app keys.**

### B6. Edge HTTP cache per route

`caddyserver/cache-handler` is the Caddy module built on Souin: RFC-compliant HTTP caching, `Cache-Status` header, storages Badger, Redis, NutsDB, Etcd, Olric, Otter, per-path cache keys, a purge API ([cache-handler](https://github.com/caddyserver/cache-handler)).

What it would take:

- **Edge**: add the pinned module to launchroom-caddy (D47 pattern, an image label announcing it, feature `edgeCache`). In-memory Otter storage with a hard size cap per edge (32 to 128 MB, scaled by server memory like D59 budgets). Badger on disk is the alternative, but its memtables can use more RAM than expected on a small server; measure first.
- **Route order**: after the allow-list, the www redirect, forward auth (protected environments and previews must never serve a cached response to an unauthenticated visitor, so caching is off for protected routes) and the web firewall; before the proxy and `lr_wake`. A hit on a hibernating service then needs no wake, which is a real gain; a hit must still count as a request in metrics but not as activity for idle detection (docs/24 §7).
- **Correctness**: respect `Cache-Control` only (no "cache everything" switch); never store responses to requests with `Authorization` or cookies unless the response says `public`; the cache key must include Next's RSC request headers (`RSC`, `Next-Router-Prefetch`, `Next-Router-State-Tree`, `Next-Url`) or honour `Vary`, otherwise a navigation gets HTML where it expected RSC data ([Next.js CDN notes](https://nextjs.org/docs/app/guides/self-hosting)). The ray (D102) gets a "served from cache" outcome.
- **Purge**: on every deploy and rollback of the route's service (the dashboard already knows), plus a "Clear cache" button. With several edges, the purge is a task per edge; an edge that misses it serves stale content until TTL, so TTLs stay bounded.
- **Dashboard**: Settings → Networking, per domain: "Cache responses at the edge" (off by default), size shown on the server page.

Cost: the capped memory, a bit of CPU. Security: a misconfigured app that marks personalised pages `public` leaks them; that risk exists with any CDN, but launchroom would be the one turning it on, so default off and explain it. Maintenance: one more third-party module to keep compatible with each Caddy release (Souin has a small maintainer base).

**Verdict: build later, opt-in, after B2a.** Most Next.js asset traffic is already handled by B2a and browser caches; the cache is for cacheable HTML (ISR, CMSs like Ghost or WordPress images) and for answering while asleep.

## Resource view on a 2 to 4 GB server

| Addition | Always-on RAM | Disk | New system container |
|---|---|---|---|
| A1a CDN trust | 0 | 0 | no |
| A2b external bucket | 0 | 0 | no |
| A2b versitygw S3 proxy | ~30 MB per bucket service (estimate) | metadata only | no (workload) |
| B1 workerd per server | 50 to 150 MB + unbounded growth (estimate) | small | yes |
| B1 workerd preset | like a small Node app, per service, freed by hibernation | image ~100 MB | no |
| B2a/B2b edge static | 0, saves RAM for static sites | tens of MB per deployment | no (Caddy volume) |
| B2d imgproxy | 50 to 300 MB (estimate) | cache | yes |
| B3 NATS engine | 10 to 40 MB idle (estimate) | streams | no (workload) |
| B6 edge cache | capped 32 to 128 MB | 0 with Otter | no (Caddy module) |

## Sources

- workerd: <https://github.com/cloudflare/workerd>, issue on unbounded memory in standalone mode <https://github.com/cloudflare/workerd/issues/6824>, limiter write-up <https://bex.co/blog/2026/07/11/workerd-openworkers-vorker-self-hosted-isolates>
- Cloudflare Workers: <https://developers.cloudflare.com/workers/reference/how-workers-works/>, <https://developers.cloudflare.com/workers/reference/security-model/>
- Supabase Edge Runtime: <https://github.com/supabase/edge-runtime>
- Fermyon/Spin: <https://siliconangle.com/2025/12/01/akamai-acquires-webassembly-function-service-startup-fermyon/>
- Next.js: <https://nextjs.org/docs/app/guides/self-hosting>, <https://nextjs.org/docs/app/api-reference/config/next-config-js/assetPrefix>
- OpenNext: <https://opennext.js.org/aws/inner_workings/architecture>
- Kamal: <https://kamal-deploy.org/docs/configuration/overview/>
- Coolify + Cloudflare guide: <https://dev.to/fabwaseem/how-to-self-host-nextjs-with-coolify-complete-production-guide-hn1>
- Bunny CDN pricing: <https://bunny.net/pricing/cdn/>; R2 pricing summary: <https://upstash.com/kb/cloudflare-r2-pricing-in-2026-storage-operations-and-real-monthly-bills>
- mountpoint-s3: <https://github.com/awslabs/mountpoint-s3/blob/main/doc/SEMANTICS.md>; s3fs: <https://github.com/s3fs-fuse/s3fs-fuse>; JuiceFS: <https://github.com/juicedata/juicefs>, <https://juicefs.com/docs/community/metadata_engines_benchmark/>
- Neon: <https://neon.com/docs/introduction/architecture-overview>; OrioleDB: <https://www.orioledb.com/docs/usage/decoupled-storage>; Timescale self-hosted tiering request: <https://github.com/timescale/timescaledb/issues/6632>; pg_tier status: <https://www.pgedge.com/blog/the-long-road-to-bottomless-postgres>
- ClickHouse: <https://clickhouse.com/docs/operations/storing-data>
- versitygw: <https://github.com/versity/versitygw>, <https://github.com/versity/versitygw/wiki/S3-Backend>
- Caddy cache-handler: <https://github.com/caddyserver/cache-handler>
- imgproxy: <https://docs.imgproxy.net/memory_usage_tweaks>
- pgmq: <https://github.com/tembo-io/pgmq>; Valkey/NATS comparison: <https://rivervo.com/help/applications/events-and-queues>
