# h-bp: bot protection at the edge (workstream BP)

Decision: **D158** (docs/README.md). Owner list item 9, RS design §4 and the owner decisions: launchroom's own Caddy module (not Anubis), stateless, one key per team, the Anubis template stays in the catalog.

## What was built

1. **Caddy module `lr_bot_check`** (`deploy/images/caddy/lrbotcheck`, own go.mod on the Caddy v2.11.7 pin, go.sum from lrratelimit):
   - `lrbotcheck.go`: handler, who is checked (GET, `Accept` with `text/html`, browser UA `Mozilla/`/`Opera/` or a claimed search engine, no `Authorization`/`Upgrade`, no valid pass), always-allowed paths (`/robots.txt`, `/sitemap*.xml(.gz)` at the root, `/.well-known/*`, `/favicon.ico`, `/api`, `/api/*`; canonical paths only), modes on/log, key files only from `/data/launchroom/secrets`.
   - `token.go`: challenge `1.<keyId>.<issued>.<difficulty>.<nonce>.<mac>` (10 min) and pass cookie `__Host-lr_pass` = `1.<keyId>.<issued>.<mac>` (7 days, HttpOnly, Secure, SameSite=Lax), HMAC-SHA256/128 over host, visitor network (IPv4 /24, IPv6 /64) and user agent, constant-time compare, any configured key id verifies (rotation).
   - `page.go`: the challenge page (200, no-store, noindex, CSP with nonce + `worker-src blob:`, edge page styling, one sentence, `role=status` live region, `<noscript>` message that hides the bar, static bar under reduced motion), the 16-bit SHA-256 proof of work in a Web Worker (built from `solve.toString()`, no eval) with an on-page fallback, the solve endpoint `/.well-known/launchroom/bot-check` (303 + cookie, or 403 page), same-site return path only.
   - `crawlers.go` + `crawlers/*.json`: Google, Bing, Apple, DuckDuckGo published ranges, the engines' own files unchanged (downloaded 2026-12-13: 317, 29, 24, 486 ranges), embedded; `make update-crawler-ranges` refreshes them. UA and range must both match. No reverse DNS (documented why).
   - Marks the var `lr_bot_check` (challenged, passed, failed, crawler, detected, pass) and `lr_origin=edge` on its own answers.
2. **Image**: Dockerfile (module, label `io.vantezzen.launchroom.botcheck=1`, module check), `deploy/images/README.md`, Makefile `CADDY_MODULES` + `update-crawler-ranges`, CI module matrix and area filter, `dev/compose.yml` lint mount.
3. **Request trace**: `lrtrace/format` tag `0x13` bot (1 byte, 1–6), `lrtrace.go` reads `lr_bot_check`; fixtures `trace/valid/bot-challenged.json`, `bot-crawler.json`, `invalid/bad-bot-outcome.json`, fixtures README; docs/23 §2.
4. **Protocol** (feature `botCheck`): `RouteSpec.botCheck {mode on|log, except ≤16}` (refused on redirect, stopped, maintenance, clientAuth, protected routes), `IngressSpec.botCheck` (IngressSecret purpose `bot_check`: `key`, `keyId`, optional `previousKey` + `previousKeyId`), `RequestMetricSample.bot{Challenged,Passed,Failed,Crawler,Detected}`, vocabulary limit `botCheckExcept`. Fixture `node-state.bot-check.json`, schemas regenerated (+ site/public/schema), CHANGELOG, docs/03 §13.3.
5. **launchroomd**: `ingress/caddy/botcheck.go` (render after the rate limits, before the firewall; exceptions through the canonical-target matcher, an exception covering the solve path is dropped; not on protected routes), `tlsplan.go` (opens the key set, writes `bot-check-key`/`bot-check-previous-key` into Caddy's secrets dir, empties them otherwise), `manager.go` (label → feature `botCheck`, announced without a key; render only with module + usable key; fail open), `render.go` (access line `lr_bot`), `traffic` (counts). Goldens `botcheck-on`, `botcheck-log`.
6. **Dashboard** (sub-agent; its decisions accepted): `DaemonFeature::BotCheck`, `NodeStateField`s, FeatureGate drop, validator; `RouteSpec`/`IngressSpec` data with fingerprint; migration `2027_06_06_100000_add_bot_check.php` (`domains.bot_check`, `bot_check_keys`, five `request_metric_samples` columns); `BotCheckKey` model, `BotCheckKeys` service, `ProvisionBotCheckKeys` (create on turn-on inside `UpdateDomainRouting`, rotate after 30 days, previous key sent 7 days, then deleted; a team with no bot-protected domain retires its key), command `launchroom:bot-check:keys` hourly; `EdgeIngress` seals the team key into each edge with the feature; `DomainBotCheckData`, `BotCheckMode`, `DomainRoute::withRules` (also static routes; never protected/clientAuth/stopped/maintenance/redirect); routing editor "Bot protection" section (Off / Log only / On, excluded paths, honest line, Cloudflare Bot Fight Mode line, "Update <server>" line, a note when environment sign-in protection is on); counts on the service's Web firewall page and the Security page; ray decoding of tag 0x13 with the explanations; API `ApiTraceData.bot`; `make gen-types`, `gen-openapi`, `gen-cli` (these picked up other workstreams' uncommitted entries too).
7. **Docs**: README D158; docs/05 §4 (module list, route order, bot check paragraph, static serving order, public entry), §5 domain setting; docs/22 new §6.9; docs/23 §2 tag; docs/09 R59; docs/15 §1.1 counts; docs/03 §13.3; protocol CHANGELOG.
8. **Site**: new `security/bot-protection.mdx` (in meta.json), a section in `security/web-firewall.mdx`, changelog draft `changelog/bot-protection.mdx` (tag Security, lead screenshot `bot-protection-challenge`). Screenshots, both real: `bot-protection-challenge` (the challenge page served by the built launchroom-caddy image in Chromium) and `domain-bot-protection` (the routing editor section from the design gallery), light and dark, 2x, in `site/public/screenshots` and `site/lib/screenshots.json`.

## Decisions settled here (beyond the brief)

- 200 for the challenge page (like Anubis), 403 for a failed solution, 303 back after a solved one.
- Pass bound to the visitor's /24 or /64 and the user agent (a solved challenge can't be shared across a scraping farm; a phone that changes networks solves again).
- No no-JS pass tier (RS proposed a meta-refresh tier): it would be the scrapers' way around the check. Without JS the page explains itself.
- HEAD and requests with `Authorization` pass; `/api` and `/api/*` are always allowed ("API paths").
- Crawler ranges live in the module (not launchroomd/vocabulary): about 860 prefixes are too many to render into every route's config; the image is pinned with the release anyway.
- Block AI crawlers toggle: not built (not in the owner's final decisions).

## Tests run

- Module: `go test -race ./...` and golangci-lint for `lrbotcheck` and `lrtrace` (0 issues). Unit tests: challenge page contract (headers, CSP nonce, a11y markers, no external URLs), solve + pass + expiry + network/UA/host binding, wrong/tampered/expired/foreign solutions, return path, exemptions and canonical paths, verified/forged crawlers, log only, key rotation and dropped keys, forged passes, config refusal, `TestBotCheckPerformance` (a passed request under 200 µs, a challenge page under 1 ms).
- launchroomd: `make test-daemon PKG="./internal/ingress/... ./internal/traffic/... ./internal/state/..."` pass; `make lint-daemon` same packages 0 issues; `go build ./...`, `go vet` incl. `-tags integration`; `./cmd/...` tests pass.
- `make caddy-image`: builds, module check includes `http.handlers.lr_bot_check`, label present.
- Integration `ITEST=bp`: `TestBotCheck` passes (browser GET gets the challenge, solving passes with the cookie, a wrong answer 403, the pass from another network is challenged, curl/API/robots.txt/sitemap/excluded path reach the app, a Googlebot from its published range passes, a forged Googlebot elsewhere is challenged, Log only never blocks, metrics 3 challenged, 1 passed, 1 failed, 1 crawler, 3 detected). Re-run with `-test.short` and passing: `TestCloudflareTrustAndRateLimit`, `TestRouteRules`, `TestStaticSiteServedByEdge`, `TestRequestTrace`, `TestWafBlocksAndReports`.
- Real browsers (Playwright 1.55 in the pinned image, against the built launchroom-caddy with the module): Chromium, Firefox and WebKit each solve the challenge (0.2–0.9 s), get the HttpOnly Secure cookie and go straight to the app on the next visit; no-JS shows the message without the bar; reduced motion stops the animation; the accessibility tree reads host, heading, sentence, status, footer; the failed page renders. Screenshots looked at.
- Dashboard (sub-agent): `make check-dashboard` on all touched files with `TEST_DB=launchroom_test_bp`, 123 passed, PHPStan max green; plus Contract, Arch, OpenAPI, traces API, SealedColumns (233 passed), vitest for the new TS. I re-ran `DomainBotCheckTest`, `BotCheckContractTest`, `EnumContractTest`: 74 passed.
- `make gen-protocol`, `make lint-site`, `make site-build`: pass.

## Unverified / for INT

- Full gates not run (INT).
- No end to end through the dev dashboard: the dev servers still run the previously pinned Caddy (I didn't `caddy-image-pin`, to avoid restarting servers other workstreams use). `launchroom-dev-caddy:dev` was rebuilt with the module (harmless for others: one more label). The dashboard → NodeState → edge path is covered by the contract test against the shared fixture plus the integration test from the same fixture shape.
- Proof-of-work time on a real phone (assumed about a second for 16 bits from WebCrypto throughput; desktop browsers took 0.2–0.9 s).
- Search engines outside the four see the challenge page; Log only shows the volume. The ranges must be refreshed before each release (`make update-crawler-ranges`; the release checklist doesn't call it yet).
- The dashboard sub-agent applied only its own migration to the dev DB (`migrate --path`); EX's pending migration was left alone.
- The sub-agent widened the routing editor's shared `Group` text column (`flex-1 basis-60`) so the segmented control stays right on desktop; the other sections looked unchanged in its screenshots.

## Cleanup

- Removed: the ITEST=bp project (by the make target), my browser test containers and network (`launchroom-dev-bp-*`), test DB `launchroom_test_bp`. No e2e projects were created.
- Kept: screenshots in `dev/screenshots/bp/` (git-ignored), the rebuilt `launchroom-dev-caddy:dev`.

## make dev-status (end)

Core stack running (dashboard, horizon, reverb, scheduler, postgres, valkey, vite, zot, mailpit, git-fixtures, server-1), about 46 % of one core in total. The one optional part running, `launchroom-dev-e2e-dh-vps`, belongs to IN. No BP containers, networks or test databases left.
