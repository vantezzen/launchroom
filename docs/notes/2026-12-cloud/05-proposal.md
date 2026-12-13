# launchroom x cloud: proposal (2026-12-12)

Based on 01 (what people miss when they leave Vercel, Cloudflare, AWS and others), 02 (feasibility of each building block), 03 (launchroom's execution model and the fit test) and 04 (the skeptical review, which corrected some claims against the code).

## The answer in short

Both ideas are right about the feeling and wrong about the means. What makes Vercel and Cloudflare feel like "the cloud" for a 1–2 server team is not a second runtime. It's that sites are fast without configuration, static content costs nothing, and the expensive parts (a CDN, big storage, email) plug in without changing how the app is built. launchroom can give that inside the existing model: options on domains, apps and buckets, and no new top-level concept.

The two concrete examples don't hold up:

- **Postgres volume on S3: no.** Object storage has no real fsync and no partial writes. Every FUSE option either refuses random writes, rewrites whole objects, or loses committed data on a crash, and all of them need `SYS_ADMIN` and `/dev/fuse`, which launchroom's container rules refuse by design. The designs that work (Neon's storage split, OrioleDB's S3 mode) are separate database products. Revisit when OrioleDB's S3 mode ships as a supported image: it would become a Postgres flavour, not a volume feature.
- **Workers on workerd: no.** workerd "is not a hardened sandbox" and enforces no CPU or memory limits on its own, most real Worker projects depend on bindings it can't provide self-hosted (KV, D1, Durable Objects at scale), "Worker" already means a background process in launchroom, and docs/01 lists serverless functions as a non-goal. Hibernation already gives the part of the value that matters at this scale (an idle app costs nothing). Revisit when upstream enforces limits, the bindings leave experimental and imports show real demand.

## What to build, in order

1. **Cloudflare in front, done right.** Today the edge trusts no proxies, so behind Cloudflare the IP allow-lists, rate limits and the apps see Cloudflare's address. launchroom detects Cloudflare (a domain resolving to its ranges) and the edge trusts `CF-Connecting-IP` from Cloudflare's published ranges only, while still rewriting `X-Forwarded-For` to a single value (the PHP, SvelteKit and Django presets rely on that). Shown on the domain as "Through Cloudflare", with nothing to configure. Cache purge is not part of it: the stored DNS token can't purge, and a purge token is a second credential for little gain at this scale.
2. **Static sites with no container.** A static build is served by the edge from the build output: the node shows 0 MB, nothing to wake, nothing to crash. Previews, domains, rollbacks and immutable deployment URLs work as today.
3. **Major database version upgrades** (Postgres 16 to 17 and the like) as a guided action on the database: the most-missed managed-database feature, already on the roadmap.
4. **External backing for a Bucket, per environment.** The same Bucket node on the canvas, the same `S3_*` variables, backed by R2/S3/B2 in production and by the local versitygw bucket in previews. The app doesn't change; the canvas doesn't gain a concept. This is the "practically infinite storage" from idea 1, without moving data through the server.
5. **Rate limiting at the edge**, per domain and path, after item 1 so it counts real visitors.
6. **A guided public front door for servers behind NAT**, if home servers are part of the audience: a small public server (any VPS) with the edge role in front of the home server over the existing mesh, set up from Add server. Most of the parts exist (edge role, mesh).

## Maybe later

- **Edge-served `/_next/static`** (never `public/`, because that skips Next middleware): takes asset traffic off Node and keeps old assets available during rollouts. Worth it once item 2's mechanism exists.
- **A generic "external service" node** (a remote database, an email API): a canvas node that provides connection variables and runs nothing. Item 4 tests the idea on buckets first.
- **Per-app keys on Buckets.**
- **A build preset that turns Vercel `api/` and Netlify `functions/` folders into one Node app**, only if refused imports show demand.
- **A shared Next.js cache across replicas**, once people run several replicas.

## Won't build

| Idea | Why |
|---|---|
| Workers / edge functions (workerd) | not a sandbox, bindings missing, word collision, non-goal; hibernation covers the value |
| S3-backed volumes | no safe semantics for databases; needs privileges launchroom refuses |
| Pushing assets to S3 + CDN (the OpenNext split) | a pull CDN caches hashed assets with no credentials or cleanup |
| Edge HTTP cache | cache-key traps with Next's RSC headers, protected routes, purge on every deploy across edges |
| ClickHouse S3 tiering | backups and server moves would silently miss the data kept on S3 |
| Queue, KV, Durable Objects services | frameworks bring Redis or database queues; Valkey + a worker covers it |
| Image optimization at the edge (imgproxy) | memory and SSRF risk; fix sharp's memory in the Next preset instead |
| Autoscaling, multi-region, an auth product | not a 1–2 server need; templates cover auth |

## Owner decisions

1. Are home servers behind NAT part of the audience (item 6)?
2. May a canvas node be backed by something outside your servers (item 4), and what do previews use by default?
3. Static sites without a container: the default for every static build, or opt-in first?
4. Is Cloudflare-only CDN trust acceptable for now (other CDNs later, by request)?
5. Does the docs/01 non-goal also rule out the `api/` to Node app preset?

## Owner decisions (2026-12-13)

1. Build items 1 to 6: Cloudflare trust (Cloudflare only for now) and rate limiting, static sites without a container, major database upgrades, Bucket backing per environment, and the guided public entry for home servers.
2. Static sites are served by the edge **by default**; a site that needs a server-side process is detected and keeps its container.
3. Home servers behind NAT are part of the audience: Add server offers a public server in front.
