# h-cf: Cloudflare in front + rate limiting at the edge (workstream CF)

Decision: **D147** (docs/README.md). DBU took D148 at the same time.

## What was built

1. **Cloudflare trust (per edge).** Both Caddy servers get `trusted_proxies {source: static, ranges}` with Cloudflare's published ranges and `client_ip_headers: [CF-Connecting-IP]` (never X-Forwarded-For). Requests not from those ranges lose `CF-Connecting-IP` before any route. Every proxy (app, path, forward auth) **sets** `X-Forwarded-For`/`X-Real-IP` = `{http.vars.client_ip}`, `X-Forwarded-Proto` = scheme, `X-Forwarded-Host` = hostport. Without this, Caddy would append to a trusted peer's values, and that would break the PHP/SvelteKit/Django shims. It would also let a client choose the `X-Forwarded-Host` that the dashboard's preview forward auth resolves. Allow-list switched `remote_ip` → `client_ip`.
   - Per edge, not per domain: `trusted_proxies` is a server setting, and every HTTPS route shares `:443`. It is safe edge-wide.
   - Range list pinned in launchroomd (`state.CloudflareRanges`, checked against cloudflare.com/ips-v4 and /ips-v6 on 2026-12-13, exported as vocabulary `cloudflareRanges`; the dashboard's `ProxyRanges` must equal it, contract test). No run-time refresh. Reasons: the list is a trust boundary, air-gapped edges can't fetch it, and it rarely changes. A stale list fails closed and falls back to the behaviour before D147.
   - `LR_CLOUDFLARE_IPS` (host env, passed through `deploy/daemon/compose.yml`) replaces the list or turns it `off`. It refuses ranges wider than IPv4 /8 or IPv6 /16.
   - Feature `cloudflareTrust` is announced while the list isn't empty.
2. **WAF open question, answered.** coraza-caddy v2.6.2 `getClientAddress` reads Caddy's `client_ip` var first, then RemoteAddr. So firewall events carry the visitor's network behind Cloudflare. The integration test asserts `198.51.100.0/24`.
3. **Rate limits.** Typed `RouteSpec.rateLimit {mode block|log, rules[1..8]{prefix?, requests 1..100000, windowSeconds 1..3600}, except[≤16]}`, feature `rateLimit`.
   - Implemented in launchroom's own Caddy module `deploy/images/caddy/lrratelimit` (`http.handlers.lr_rate_limit`, label `io.vantezzen.launchroom.ratelimit=1`).
   - Counting: GCRA per visitor (IPv4 address or IPv6 /64). Zones survive reloads through `caddy.UsagePool`. Memory is bounded at about 1M visitors, then fails open.
   - The module only sets the var `lr_rate_limit`. launchroomd renders one handler per rule (Caddy path matcher plus the canonical-target exception matcher), then in Block the 429 page "Too many requests". `Retry-After` comes from the module.
   - Order in the route: after the allow-list and www redirect, before the WAF. Not on redirect, stopped, maintenance or clientAuth routes.
   - mholt/caddy-ratelimit rejected: no tags, no log-only mode, per-IPv6-address ring buffers.
   - Counts: access-log field `lr_rl` → `RequestMetricSample.rateLimited/rateDetected` → `request_metric_samples.rate_limited/rate_detected` → the service's Web firewall page (7 days).
4. `Report.host.features` limit raised from 64 to 128 on both sides. It was at 58 and the other workstreams are adding more.
5. **Dashboard** (sub-agent):
   - `domains.rate_limit` jsonb and the metric columns (migration `2027_05_20_100000_add_rate_limits.php`).
   - `DomainRateLimitData` / `DomainRateLimitRuleData`, `UpdateDomainRouting` validation and audit (counts only).
   - `DomainRoute::withRules`: rendered only for edges with `rateLimit`, otherwise omitted (fail open). NodeStateField and FeatureGate drop.
   - Routing editor "Rate limit" section (presets 10/300/600 per minute plus custom).
   - "Through Cloudflare" chip and ProxyNote lines (or "Update <server> so …").
   - Firewall page count line.
   - Ray explains origin edge + 429 as the rate limit.

## Files (main)

- daemon: `internal/state/ratelimit.go` (+test), `nodestate.go`, `metrics.go`, `features.go` (maxFeatures 128), `messages.go`, `vocabulary.go`; `internal/ingress/caddy/render.go` (trust, forwarded headers, header drop), `rules.go` (client_ip), `ratelimit.go` (+test), `manager.go` (label → render.RateLimit, features), goldens (all re-generated, new `ratelimit-block/log`); `internal/traffic/{accessline,traffic}.go`; `internal/config/config.go` (`LR_CLOUDFLARE_IPS`); `cmd/launchroomd/runtime.go`; `daemon/README.md`; `test/integration/cloudflare_test.go`, `waf_test.go` (setupWafEdgeWith), `reconcile_test.go`.
- caddy image: `deploy/images/caddy/lrratelimit/` (module + tests; go.sum copied from lrwake, same deps), `Dockerfile` (module, label, module check), `deploy/images/README.md`, `Makefile` CADDY_MODULES, `.github/workflows/ci.yml` (module matrix), `dev/compose.yml` (lint mount), `deploy/daemon/compose.yml`.
- protocol: schemas regenerated (+ site/public/schema copies), fixture `node-state.rate-limit.json`, CHANGELOG section.
- docs: README D147, 03 §13.3, 04 §3 trust line, 05 §4/§5, 09 R42, 15 §1.1, 22 §6.5 and new §6.8.
- site: `projects/using-cloudflare.mdx` (new, in projects/meta.json), `projects/domains-and-tls.mdx`, `security/web-firewall.mdx` (#rate-limits), `troubleshooting/dns-and-tls.mdx`.
- dashboard: see the sub-agent list above. Tests: `tests/Feature/Domains/DomainRateLimitTest.php`, `tests/Feature/Contract/RateLimitContractTest.php`, `RequestMetricsTest` case, `routing-rules.test.ts`.

## Tests run

- `make test-daemon` PKG state, traffic, config, ingress/... and cmd/...: pass.
- `make lint-daemon` on ingress/caddy, traffic, config: 0 issues.
- state: one gofmt issue, in DBU's `dbupgrade_test.go`, not mine.
- `make test-caddy-module`-equivalent for lrratelimit (race): pass. `make lint-caddy-module`: 0 issues.
- `make caddy-image`: builds, and the module check includes `lr_rate_limit`.
- Integration, ITEST=cf:
  - `TestCloudflareTrustAndRateLimit` passes. It checks the trusted visitor in XFF/X-Real-IP/X-Forwarded-Host, that spoofed XFF, XFH and X-Real-IP are dropped, and that CF header spoofing from a non-Cloudflare address is ignored and stripped.
  - It also checks the allow-list (inside, outside, spoofed), 429 with `Retry-After: 30` and the page, `/LOGIN` and `/x/../login` limited, other visitors, paths and exceptions passing, log only never blocking, the WAF event network being the visitor's /24, and the metrics counts.
  - Re-run and passing: TestRouteRules, TestProtectedRoute, TestRequestTrace, TestWafBlocksAndReports, TestEdgeUploadsAndStreams (`-test.short`).
- Dashboard (sub-agent): `make check-dashboard` on touched files with TEST_DB=launchroom_test_cf is green. `EnumContractTest` fails on DBU's `ImportSourceKind.workload`, not CF.
- `make lint-deploy`: pass. `make site-build`: pass.
- Screenshots: `dev/screenshots/cf-d147/{desk,desk-dark,phone}-{card,block,log,errors}.png` (git-ignored). Checked; the log-only copy was fixed after review.

## Unverified / for INT

- Full gates were not run (left to INT).
- PHP/SvelteKit/Django shim e2e behind the new headers: not re-run. The contract is unchanged (one XFF value), but INT's apps-e2e covers it.
- The claim that Cloudflare-originated requests (Workers) carry Cloudflare's own address is not verified; docs/05 says so.
- The Security page has no rate limit total yet. Only the service's Web firewall page shows counts.
- The ray copy for 429 has no test.
- The dashboard sub-agent ran `make up`, which applied the new migrations, CF's and DBU's, to the dev DB (no migrate:fresh). The core stack is still running. Test DB `launchroom_test_cf` remains; `make dev-clean` drops it.
- `launchroom-dev-caddy:dev` was rebuilt with the new module. Other workstreams using it get the rate limit label too, which is harmless.

## make dev-status (end)

Core stack running: dashboard, horizon, reverb, scheduler, postgres, valkey, vite, zot, mailpit, git-fixtures, server-1 (about 11% of a core in total). One optional `launchroom-dev-test-run-*` container belongs to another workstream. ITEST=cf project removed by the make target. Heavy lock free.
