# 04: Skeptical review of the "launchroom x cloud" notes

Review note (2026-12-12) of 01-switching-gaps.md, 02-building-blocks.md and 03-execution-model.md, checked against docs/01, 04, 05, 15, 22, 23, the decision log and the code. The fit test in 03 §3 is binding here. The owner's worry is the yardstick: one cohesive model, low learning curve, no loose pieces.

Short version: the notes are mostly right and appropriately cautious, but they overstate two things (what a CDN setting breaks today, and what the stored Cloudflare token can do) and understate one (the edge's "overwrite X-Forwarded-For" contract that every framework shim depends on). The best "cloud" wins are not new primitives. They are the edge doing more of the work with the same nouns.

## 1. Fact check

| # | Claim | Verdict | Evidence |
|---|---|---|---|
| F1 | The edge Caddy configures no `trusted_proxies`; behind a CDN every visitor is a CDN address | **Confirmed** | `daemon/internal/ingress/caddy/render.go` renders one `https` and one `http` server with no `trusted_proxies` or `client_ip_headers`; comments at render.go:770-773 and :829, rules.go:31. The only `trusted_proxies` in the daemon is the PHP app's inner Caddy (`internal/build/phpserve.go:56`). |
| F2 | docs/04 says the ingress trusts no proxies | **Confirmed** | docs/04 §3.2 ("The ingress Caddy configures no `trusted_proxies`"), D85, D88, R42; docs/05 §"IP allow-list" says outright "behind Cloudflare's proxy this sees Cloudflare". |
| F3 | Behind a CDN the allow-list sees the CDN | **Confirmed** | `allowFromRoute` matches `remote_ip`, the TCP peer. Note for the design: after any change it must match `client_ip` instead, or nothing changes. |
| F4 | Behind a CDN the web firewall's "client network and scores" are wrong | **Half wrong** | Client network: confirmed, and docs/22 §6 already says the event list names the proxy. Scores: wrong. CRS anomaly scores depend on request content, not on the address. |
| F5 | Behind a CDN "request metrics" and "analytics" see CDN addresses | **Wrong (no impact)** | `internal/traffic/accessline.go` deletes `remote_ip` and `client_ip` inside Caddy before a line leaves it; docs/15 says analytics store no addresses or locations. Nothing to fix there. |
| F6 | The ray's client network (D102) sees the CDN | **Wrong** | The ray carries no client address (D102 field list, docs/23). |
| F7 | "Optional purge after deploy through the Cloudflare token D47 already stores" | **Wrong as stated** | The D47 token is install-wide, owned by instance owners, and documented with Zone Read and DNS Edit only (docs/05 §5 provider table). Purge needs a Cache Purge permission, and a team-level action would be using an instance-level credential. It would be a new credential or a widened one. |
| F8 | Caddy's trust settings are server-level, so per-domain trust needs a module or separate servers | **Confirmed, and sharper** | All HTTPS routes share one Caddy server on one listener; two servers can't share `:443`. Per-domain trust therefore means a custom handler that rewrites `client_ip` and Caddy's trusted-proxy var, relying on Caddy internals. Per-edge trust is the realistic shape (see §2.1). |
| F9 | launchroom can't serve a static site without a container | **Confirmed** | docs/04 §3 "Static SPA": Railpack image with its own Caddy, patched by `build/staticserve.go`, port 8080. |
| F10 | launchroomd has no service kinds | **Confirmed with a caveat** | `WorkloadSpec` (`internal/state/nodestate.go:193`) has no kind field. It does have kind-shaped fields (`walArchive`, `buckets`, `stop`, `schedule`), and `internal/dbengine` knows engines for tasks. The point stands: new ideas are cheap when they compile to a workload, a route field or a NodeState list. |
| F11 | Major DB upgrades fit the existing copy machinery | **Confirmed** | docs/14: a dump from an older major imports, a newer one is refused before anything changes; D110 already chains export, safety snapshot and import with held dependents. |
| F12 | `LAUNCHROOM_NEXT_CACHE` is reserved, not implemented | **Confirmed** | `packages/next-adapter/README.md:63`, tests in `config.test.ts`. |
| F13 | Per-app bucket keys are "later" | **Confirmed** | D144 (4): per-environment root keys only. |
| F14 | "Behind a CDN" conflicts with the WAF, allow-list, analytics and ray design | **No conflict, one hidden dependency** | WAF and allow-list get more correct; analytics and ray don't use addresses (F5, F6); privacy (R41, /24 only) is unchanged. The hidden dependency: D85, D88 and R42 rest on "the edge overwrites `X-Forwarded-For` and `X-Real-IP` with what it saw". The PHP `visitor-ip` shim trusts private ranges and reads `X-Forwarded-For` right to left; SvelteKit uses `XFF_DEPTH=1`; Django uses `FORWARDED_ALLOW_IPS`. If the edge starts passing a CDN's `X-Forwarded-For` through (Caddy's default once a peer is trusted: prior value plus the peer), those apps read the CDN address or a client-forged entry. **The edge must keep writing a single, resolved value.** The notes don't mention this. |

Not verified here: whether coraza-caddy takes its client address from Caddy's `client_ip` variable or from `RemoteAddr`. Check before promising correct client networks in firewall events.

## 2. Red team, item by item

Legend for the fit test (03 §3): W word, P place, C connect, A apply, E environments, 1 one server, D desired state, Po portable. "Noticed" = does a user feel launchroom became more like the cloud.

### 2.1 CDN mode ("behind Cloudflare/a CDN"): **do (trust only)**

- **Demand**: real. Cloudflare in front is the default advice for self-hosters, and D57 already detects "Reached through a proxy (Cloudflare)". Every one of those users has a quietly broken allow-list and wrong addresses in their app logs today.
- **Shape I'd build**: per edge, not per domain. When any routed domain is detected behind Cloudflare (D57's check), the edge trusts Cloudflare's published ranges with `client_ip_headers CF-Connecting-IP` only, and keeps overwriting `X-Forwarded-For`/`X-Real-IP` with the resolved `client_ip` (F14). This is safe globally: a request from a Cloudflare address came through Cloudflare, which sets that header itself. Never trust `X-Forwarded-For` from Cloudflare ranges: Cloudflare appends to a client-supplied value and Workers can set it. Bunny and "custom CIDRs" wait until someone asks; each provider has its own header semantics.
- **Cost**: S to M. One `IngressSpec` field, a dashboard-refreshed range list (typed, R39 grammar), allow-list switched to the `client_ip` matcher, tests on the shims.
- **What breaks**: a stale range list (fail closed: unknown peer = its own address, today's behaviour); a future Caddy change in how trusted peers rewrite forwarded headers (pin test).
- **Cut from the notes**: purge on deploy (F7; Cloudflare doesn't cache HTML by default, hashed assets never need purging, so purge only matters for users who wrote "Cache Everything" rules) and "only accept traffic from the CDN" by IP (any Cloudflare account can proxy to your origin, so a range lock stops casual scanners, not attackers; Authenticated Origin Pulls with a per-zone certificate is the real lock and needs per-host TLS policy, later).
- **Fit**: W pass (a fact on the domain, not a new noun), P domain/edge, A instant, E per domain, 1 pass (optional), D pass, Po pass.
- **Noticed**: not as "cloud", but as "it just works behind Cloudflare". That is the feeling we want.

### 2.2 Edge serves Next.js static assets (B2a): **maybe later, `/_next/static` only**

- **Demand**: nobody asks for it. Node serving hashed files is fine at this scale, and a CDN in front (2.1) already absorbs them.
- **Real value**: keeping the previous deployment's chunks during and after a rollout, which fixes the `ChunkLoadError` class of bugs for lazily loaded chunks. Serving assets "while hibernating" is minor: the HTML request wakes the service anyway.
- **Cost**: M, and more moving parts than it looks: extraction from the image, a system volume, retention and GC tied to image retention, image pulls on edges without a replica, a guard change for Caddy's extra mount, a new feature flag.
- **What breaks**: serving `public/` from the edge skips Next middleware/proxy for those paths (apps that guard files in middleware would leak them), `basePath`, i18n, and custom asset rewrites. Limit to `/_next/static/*`, never `public/`.
- **Fit**: passes (D, F). **Noticed**: no.
- Build it only as the second user of the static-site mechanism (2.3), when the extraction and retention parts already exist.

### 2.3 Static sites with no container: **do**

- **Demand**: high in practice; landing pages, docs, SPAs are a large share of what people deploy, and every one of them is a container today (F9).
- **What users get**: the node says "Served by the edge" and uses no memory, rollbacks and promotions are a pointer switch, previews cost nothing and never hibernate because nothing sleeps.
- **Cost**: M. Extraction of the output directory from the built image, content-addressed per deployment, a `RouteSpec.static` field, retention. The work in `build/staticserve.go` (cache headers, `404.html`, base path, SPA fallback) moves into the route renderer as typed fields; that duplication must be removed, not kept in two places.
- **What breaks**: multi-edge needs the files on every edge (pull and extract, verify digest); a repository `Caddyfile` or custom headers in a Dockerfile static build can't be honoured, so those stay containers (decide by the plan, show it with Override, like every other build decision); no runtime logs (access logs only), which the UI must say instead of showing an empty Logs tab.
- **Fit**: W pass (still an App), P node, A pass, E pass, 1 pass, D pass (route field plus files), Po pass. No new concept.
- **Noticed**: yes. "0 MB" on a node is the most visible "this is more than a Docker host" moment available at this cost.

### 2.4 External bucket / external service node: **do the external bucket; maybe later for the generic node**

- **Demand**: R2/S3 users are common, and imports want "keep it at R2" as a target (D144 (6)). The generic node (Neon, SES, Resend) is weaker: shared variables (docs/06 §"Shared variables") already let a project hold `RESEND_API_KEY` once and opt services in.
- **What the node adds over shared variables**: visibility on the canvas, framework-aware names on connect, per-environment values without a variable matrix. Real but modest.
- **Cost**: external bucket S (a `StorageEngine::External`, no workload, same injected names as D144 (4)). Generic node M, and it bends a rule: 03 §3 point 2 says a node "runs, has a status, logs and resources". An external node has none of that, so it needs a defined status (configured, reachable through `EndpointGuard`, last check) or it will look broken.
- **What breaks**: users assume launchroom backs it up (it must say "Not backed up by launchroom" plainly); previews connected to production R2 write into production unless the preview gets its own bucket or prefix (decide the preview story before shipping: default to a local Bucket in previews).
- **Fit**: external bucket passes all eight. Generic node fails P softly and needs an explicit owner decision.
- **Noticed**: yes for imports from Railway, Supabase and Vercel Blob users.

### 2.5 Per-app bucket keys: **maybe later**

- **Demand**: low at 1 to 2 servers; most buckets have one app. Hygiene, not a feature anyone migrates for.
- **Cost**: M (versitygw IAM, key per connection, rotation, revocation on edge delete). **Breaks**: IAM state becomes data that backups and server moves must carry.
- **Fit**: passes (C). **Noticed**: no. Build when a bucket has two connected apps often enough to matter, or bundle with the external bucket's proxy option.

### 2.6 Edge HTTP cache: **no (for now)**

- **Demand**: low. Users who need it are behind Cloudflare, which does it for free and better once 2.1 lands.
- **Cost**: M plus permanent: a Souin-based module with a small maintainer base inside the pinned edge image, a memory budget on every edge, purge tasks per edge.
- **What breaks**: personalised pages marked `public` by a misconfigured app leak, and launchroom would be the one that turned caching on; RSC cache keys; protected and preview routes; stale content on an edge that missed a purge.
- **Fit**: passes on paper. **Noticed**: only when it goes wrong. Revisit if CDN-mode adoption is low and Ghost/WordPress users ask.

### 2.7 ClickHouse S3 tiering: **no**

- **Demand**: very low. Few users on 1 to 2 servers hold terabytes of ClickHouse data.
- **What breaks, and the notes missed it**: volume backups (restic) and server moves (D56) copy the local volume only. Parts on S3 are outside both, so a restore or a move produces a database with missing data. Fixing that means ClickHouse-aware backup, which is a second backup system.
- **Fit**: fails D in spirit (the database's real state lives outside the desired state). **Noticed**: no.

### 2.8 workerd build preset: **no**

- **Demand**: close to none in this audience. Real Workers projects lean on KV, D1, R2 and Queue bindings, which the preset can't honour (experimental upstream), so most would fail the plan anyway.
- **Cost**: M to build, ongoing to keep: workerd ships often, and the compatibility table must stay honest. Standalone workerd enforces no CPU or memory limits (02 §B1), so the container cap is the only guard and an OOM loop is the failure mode.
- **Fit**: fails W ("Worker" is taken), passes as an App runtime otherwise; Po partial (Workers API).
- **Noticed**: by the few who'd try it, mostly as "this doesn't run my project".

### 2.9 Vercel `api/` and Netlify `functions/` preset: **maybe later, gated on numbers**

- **Demand**: medium and measurable: imports refuse these projects today (docs/25 §2.3), and Coolify's request has 38 upvotes.
- **Cost**: M to build a generated server that maps files to handlers, and it never ends: Vercel's Node helpers (`req.query`, `res.json`, body parsing), Web `Request` handlers, Netlify v1 `(event, context)` and v2 `Request` signatures, config exports, per-function timeouts and regions to ignore. This is a slice of "Vercel Build Output compatibility", which docs/01 lists as a non-goal.
- **What breaks**: subtle semantics (global state assumed per invocation, streaming, size limits) that users debug as "launchroom bug".
- **Fit**: passes as a build option (D) if a decision entry narrows the non-goal to "no function runtime"; Po pass.
- **Rule to start**: count refused imports for a release or two. Build it only if functions projects are a top refusal reason, and only for Node `api/` with Web handlers first.

### 2.10 Edge rate limiting: **do, after 2.1, narrow**

- **Demand**: medium and specific: login pages, APIs, AI crawlers.
- **Hard dependency**: without 2.1, a rate limit behind Cloudflare limits a whole Cloudflare location and takes the site down for a region. Refuse to save a limit on a domain reached through a proxy unless the edge trusts it.
- **Cost**: M. The usual module (`caddy-ratelimit`) keeps counters in memory per edge, so with two edges the limit is per edge; say so. Check the module's maturity before pinning it.
- **What breaks**: shared addresses (offices, mobile carrier NAT) hit limits together. Ship a "log only" mode first, like the web firewall's Detect, with events on the existing Security page.
- **Fit**: passes as a domain/path rule next to the firewall (F). **Noticed**: yes, by anyone who was hammered.

### 2.11 Tunnel / edge VPS for home servers: **do the guided edge VPS; no to tunnels for now**

- **Demand**: strong in the home-lab segment (Coolify Tailscale 75, Dokploy Pangolin 25). Whether that segment is launchroom's audience is an owner decision (§5).
- **What exists**: a small public VPS as an edge plus the mesh already routes every team service (docs/05 "Every edge routes every service of its team"). What's missing is a guided path when launchroomd reports `behindNat`: "Your server isn't reachable from the internet. Add a small public server as its front door."
- **Tunnels (cloudflared)**: a new system container class in the guard, a Cloudflare account as a requirement for that path, a second ingress model to explain, and a different client-IP story (the peer is a local container). Not now.
- **Cost**: S (copy and a flow). **Fit**: passes (server, edge role). **Noticed**: yes, by exactly the people who hit it.

### 2.12 Major DB version upgrades: **do**

- **Demand**: strong; the RDS feature people feel every year, already on docs/12.
- **Cost**: M. The parts exist (F11): dump, safety snapshot, import into the new major, held dependents, keep the old volume for rollback.
- **What breaks**: extensions whose versions differ between images (pgvector, PostGIS flavours, D132); downtime equals dump plus restore time (say it up front with an estimate from the database size; `pg_upgrade --link` would be faster but needs both majors in one image); the PITR chain restarts (a new base backup right after, and older restore points labelled with the old version).
- **Fit**: passes (an action on the database's Settings or Backups page, a new revision for the image change). **Noticed**: yes, as "this feels managed".

### 2.13 Shared Next.js cache: **maybe later**

- **Demand**: low; multi-replica Next apps are rare on 1 to 2 servers, and the adapter already warns only when replicas > 1.
- **Cost**: M plus churn: a Redis client in the user's build (the adapter avoids this on purpose), and Next's cache handler APIs (`cacheHandler` vs `cacheHandlers` for `use cache`) still move between minors.
- **Fit**: passes (B: a connected Valkey turns it on). **Noticed**: no, unless broken. Keep the warning and document a community handler.

### Summary

| Item | Verdict | Effort | Noticed as "cloud" |
|---|---|---|---|
| CDN mode (trust only) | do | S-M | indirectly |
| Static sites, no container | do | M | yes |
| Major DB upgrades | do | M | yes |
| External bucket | do | S | yes (imports) |
| Rate limiting (after CDN mode) | do | M | yes |
| Guided edge VPS for servers behind NAT | do | S | yes, for that segment |
| Edge `/_next/static` with old assets kept | maybe later | M | no |
| Generic external service node | maybe later | M | somewhat |
| Per-app bucket keys | maybe later | M | no |
| `api/` and `functions/` preset | maybe later, gated | M, ongoing | yes, for importers |
| Shared Next cache | maybe later | M | no |
| Edge HTTP cache | no | M, ongoing | only when it breaks |
| ClickHouse S3 tiering | no | M | no |
| workerd preset | no | M, ongoing | no |

## 3. The owner's two examples

**A Docker volume in S3 (a Postgres bigger than the server): no.** Not because it's hard, because it can't work safely. Postgres needs random 8 KiB writes and real `fsync`; object stores have neither. FUSE layers either refuse (mountpoint-s3: sequential writes only), rewrite whole objects (s3fs), or acknowledge `fsync` from a local cache and lose committed transactions on a crash (JuiceFS write-back). All of them need `/dev/fuse` and `CAP_SYS_ADMIN` or a host plugin, which the guard and D15 refuse by design. And the "1 PB" goal is limited by indexes, vacuum and a $15,000/month storage bill long before the server size.

What the wish behind it really is, and what we already answer: "my data is safe off the server" (backups and PITR to S3 exist; market them), "my files outgrow the disk" (Bucket, and an external bucket from §2.4), "my analytics outgrow the disk" (not now; §2.7).

Revisit when: storage separation ships **inside** Postgres in a form one server can run, for example OrioleDB's S3 mode leaving "development builds only" with a supported image. Then it is a Postgres flavour (the D132 pgvector/PostGIS precedent) that connects to a Bucket, not a volume feature. Signal to watch: a GA release plus a maintained image.

**workerd Workers: no, neither as a runtime nor (for now) as a preset.** As a shared runtime it puts every team's code in one unhardened process with no limits on a 2 GB box, needs a new system container, a new build pipeline, a new kind and a new word, and reverses a documented non-goal. As a preset it runs only the minority of Workers projects that use no bindings, while the rest fail. Hibernation already gives this audience the part of "serverless" that matters: idle apps cost no memory.

Revisit when all three are true: (1) Cloudflare supports self-hosted workerd with enforced CPU and memory limits (the null limiter in workerd #6824 replaced); (2) the common bindings (KV, D1, R2, Queues) leave experimental and can be mapped to things launchroom already runs (Valkey, SQLite on a volume, a Bucket); (3) imports show Workers projects as a meaningful share of refusals. Even then it is "an App that runs on workerd", never a Functions area.

## 4. Three bold ideas inside the model

### 4.1 "Your site is fast" without a toggle

**What the user sees**: on a domain, a short line in the DNS card: "Reached through Cloudflare. Visitors' addresses come from Cloudflare." and, for a Next.js app, in the deployment summary: "Static files served by the edge, kept for 2 previous versions." No switch to find. If they set an IP allow-list or a rate limit, it simply works with real addresses.

**Why it feels like magic**: Vercel's speed comes from nobody configuring anything. Here the setup they already did (pointing Cloudflare at the server) is detected and honoured, and the build decides what the edge can serve, shown as a plan decision with Override like every other build choice.

**Cost**: 2.1 (S-M) now, 2.2 (M) later, no new UI area, no RAM. Risk sits in the forwarded-header contract (F14), covered by shim tests.

### 4.2 Static is free

**What the user sees**: they deploy a Vite or Astro site; the canvas node shows "Served by the edge" and "0 MB" instead of a memory bar. Rollback is instant, a preview per PR costs nothing, and the Logs tab says "Static sites have no server logs. Requests are on Analytics."

**Why it feels like magic**: this is the Netlify/Vercel experience people remember, on their own server, with no new concept: it's still an App, the build decides.

**Cost**: 2.3, M. Disk only. Precondition for 2.2, so 4.1 gets cheaper afterwards.

### 4.3 Same node, different backing per environment

**What the user sees**: a Bucket whose Settings say "Production: Cloudflare R2 (bucket shop-uploads). Staging and previews: on your server." The canvas shows one Bucket node; apps connect once and get the same variable names everywhere. Imports from Railway, Supabase or Vercel Blob can keep production data where it is and still give every preview its own empty, local bucket.

**Why it feels like magic**: it answers the "SaaS layer on top" idea without a second area. The cloud is a backing choice of a node you already have, previews stay isolated and free, and one-server installs never see it.

**Cost**: S for the external engine on Bucket; M to make the backing per environment (settings per instance already exist; Compare & promote must not promote the backing by accident, so it's a protected setting like domains). Extend to databases ("production on Neon, previews local") only after buckets prove the pattern. No daemon work.

## 5. Recommendation

**Build, in this order:**

1. **CDN trust for Cloudflare** (2.1): per edge, `CF-Connecting-IP` only, keep overwriting forwarded headers, allow-list on `client_ip`. Fixes a real bug for many users today.
2. **Static sites with no container** (2.3, idea 4.2): the clearest "more than a Docker host" win.
3. **Major database version upgrades** (2.12): already planned, most of the machinery exists.
4. **External bucket, with per-environment backing** (2.4, idea 4.3): local in previews by default.
5. **Edge rate limiting** (2.10): log-only first, refused on proxied domains without trust.
6. **Guided "add a public front door" for servers behind NAT** (2.11): copy and flow over what the mesh already does.

**Won't build, and why:**

- **Volumes on S3**: databases can't run safely on object storage; FUSE and host plugins break the guard and D15.
- **A function or Workers runtime, a Functions area, KV, Edge Config, managed queues**: new nouns for things a container, Valkey or a worker already do; contradicts docs/01.
- **workerd preset**: runs too few real projects, no upstream limits, ongoing pin churn.
- **Edge HTTP cache**: Cloudflare does it better for free; launchroom would own the leaks.
- **ClickHouse S3 tiering**: backups and server moves would silently lose data.
- **Pushing build assets to a CDN bucket, `assetPrefix` as a feature**: a pull CDN does it with no credentials or cleanup.
- **Cache purge on deploy**: almost nothing to purge with default headers, and it needs a new team-level credential.
- **cloudflared tunnels as a system container**: a second ingress model and a required account; the edge VPS path covers the need.
- **imgproxy, autoscaling, geo DNS, HA Postgres by default, an auth or mail product**: see 01 "Probably bloat"; nothing here changes that.

**Decisions the owner must make:**

1. **Audience**: are home servers behind NAT a target? That decides whether 2.11 is a flow or a docs page.
2. **Nodes that don't run**: may a canvas node be backed by something outside the servers (4.3, the generic external node)? If yes, define its status and its preview default once, for every external backing.
3. **Non-goal wording**: does "no serverless or Vercel Build Output compatibility" also exclude a preset that turns an `api/` folder into one Node app? Decide before imports start asking.
4. **Static by default**: should static output skip the container automatically (with Override), or be opt-in for a release first?
5. **Cloudflare only**: accept that CDN trust ships for Cloudflare alone and other CDNs wait for demand.
