# h-nd: Public server in front of servers behind NAT (workstream ND)

Decision: **D151** (docs/README.md). BK took D150.

## What was built

1. **Detection**
   - launchroomd: `Report.host.publicAddresses.behindNat` (`hostinfo.BehindNAT`: the detected IPv4 is on none of the host's non-virtual interfaces). Report field only, no feature flag; schemas regenerated (+ site copies), fixture `report.behind-nat.json`, protocol CHANGELOG.
   - Dashboard: `servers.behind_nat`, `public_reachable`, `public_reach_checked_at`, `public_reach_error` (migration `2027_05_28_100000_add_public_entry`). `EdgeReachability::checkServer` sends the existing signed check to `http://<public IPv4>/` with the IP as host (launchroomd's `normalizeHost` already accepts an IPv4), pinned, and only accepts this server's signature.
   - Checked: on the first report saying NAT (edges only), every 10 min (`launchroom:servers:check-public-reach`, online edges with NAT + public entries not moved), at most once a minute from reports of a public entry being set up, and on "Check again" (`POST servers/{server}/public-reach`, update permission). Hidden = `behind_nat && public_reachable === false` (`Server::isHiddenFromInternet`).
   - `PublicEntryOverview` (team): `needed` when every approved edge is hidden; also the entry being set up, a candidate server with a public address, the control-plane server that keeps its edge.
2. **UI** (`features/servers/public-entry.tsx`): server page note (Overview + Network) with "Put a public server in front", "Check again", "Run launchroom at home", "Or turn on Serve traffic on X"; Domains section note; Add server machine tile **Public server in front** (Serve traffic only, Run apps/Build disabled with reason) with flow figure, what to rent, what happens; enrollment page progress (checking / unreachable / takes your traffic now, polls). The "only-edge" role hint is dropped on a hidden server; the edge-at-home hint now links `servers/run-at-home`. Gallery section `nd-public-entry`.
3. **Flow**: `CreateEnrollmentData` machine `entry` (store refuses roles other than `[edge]`); `server_enrollments.public_entry` and `shared_edge` (instance owner + team holds the control plane). `EnrollServer` sets `servers.public_entry = checking` and, with `shared_edge`, admits it to the certificate storage (re-renders edges).
4. **Move** (`RecordPublicReach` → `MovePublicEntry`, `PublicEntryStatus` checking → moved | checking → unreachable (after 5 min grace) → moved): hidden edges with other roles lose `edge` via `UpdateServerRoles`; the control-plane server keeps `edge` (dashboard system route needs it, D43 code path `DashboardRoute::apply`); edge-only home servers keep it. Audit `server.public_entry_moved`. Decision: home server stops serving traffic (no LAN edge), reasons in D151 and docs/05 §4.4.
5. **DNS targets**: `PublicEdges::prefer` in `EdgeAddresses`, `ServiceSettings` (edges, now one shared query) and `GeneratedDomains`: hidden edges are left out while another edge exists.
6. **Verified "works when the edge has no workloads"**: routes need only the edge role (`NodeStateContent`), `AllocateMeshPorts` gives home web placements mesh ports once the team has another edge, ACL `tag:lr-edge → tag:lr-runtime:31000-32999`, every mesh server gets the registry forwarder (static site pulls), WAF/rate limit/Cloudflare trust are per-edge Caddy settings. No code change needed there.

## Files

- daemon: `internal/hostinfo/hostinfo.go` (+test), `internal/state/messages.go`, `internal/state/publicip_test.go`, `cmd/launchroomd/runtime.go`, `test/integration/publicentry_test.go` (new).
- protocol: schemas, `fixtures/v1/report.behind-nat.json`, `CHANGELOG.md`; site/public/schema copies.
- dashboard: migration above; `Enums/Servers/PublicEntryStatus.php`, `Enums/AuditAction.php`; `Models/Server.php`, `ServerEnrollment.php`; `Data/Protocol/V1/HostStatus.php`; `Data/Servers/PublicEntryData.php`, `PublicEntryServerData.php`, `CreateEnrollmentData.php`; `Data/Canvas/ServiceSettingsData.php`; `Actions/Servers/RecordReport.php`, `EnrollServer.php`, `CreateEnrollment.php`, `RecordPublicReach.php`, `MovePublicEntry.php`; `Jobs/Servers/CheckPublicReachJob.php`; `Console/Commands/Servers/CheckPublicReachCommand.php`, `routes/console.php`; `Services/Dns/EdgeReachability.php`, `EdgeAddresses.php`; `Services/Domains/GeneratedDomains.php`; `Support/Servers/PublicEdges.php`, `RoleHints.php`; `Queries/PublicEntryOverview.php`, `ServerPages.php`, `ServiceSettings.php`, `ServerRoleHints.php`; `Http/Controllers/Servers/PublicReachController.php`, `ServerEnrollmentController.php`; `routes/web.php`; frontend `features/servers/public-entry.tsx`, `add-server.tsx`, `service-settings/domains-section.tsx`, `pages/servers/{show,create,enrollment}.tsx`, `features/design-gallery/nd-public-entry-states.tsx`, `pages/dev/design.tsx`; generated types.
- tests: `tests/Feature/Servers/PublicEntryTest.php` (12), `tests/Unit/Servers/PublicEdgesTest.php`, updated `ServerRoleHintsTest` (42 wizard keys), `RoleHintsTest` (docs link).
- docs: README D151; 02 §4.2a + §5 row; 03 §9 publicAddresses; 05 §2 Requirement, new §4.4, §8 line; 07 servers/server_enrollments; 08 §14.
- site: `docs/servers/run-at-home.mdx` (new, in meta.json), `home-machines.mdx` link, changelog draft `changelog/public-server-in-front.mdx` with a real dev-stack screenshot `public-entry-add` (Add server → Public server in front, light/dark, imported with `scripts/import-screenshots.mjs`, entry in `lib/screenshots.json`).

## Tests run

- `make test-daemon PKG=./internal/state/ ./internal/hostinfo/ ./cmd/...`: pass. `make lint-daemon` on those + test/integration: 0 issues.
- Integration ITEST=nd `TestPublicEntryRoutesToHomeServer`: **pass (62 s)**. Real Headscale with the dashboard ACL; the entry is the test daemon's namespace with a mesh client tagged `tag:lr-edge` only and launchroomd's Caddy manager rendering a NodeState with zero workloads and one route to the home peer's mesh address; the home peer (`tag:lr-runtime`) drops all new inbound on its underlay. Checks: entry serves the home app over the mesh; home app unreachable on its underlay; with the entry's mesh down the app keeps running and answers at home while the entry errors; traffic resumes when the mesh is back. (Used a dedicated dind, not `up-multi`: lighter, and covers the path.)
- `make check-dashboard` (Pint, Rector, PHPStan max, tsc, vp check) on all touched files + 77 Pest tests (PublicEntry, PublicEdges, RoleHints, ServerRoleHints, AddServer, Enrollment, PublicAddress): green.
- `CanvasQueryBudgetTest` measures 82 > 81: unchanged by ND (I removed my extra query by reusing the loaded edges); this is CF's known +1 (see h-st).
- `make gen-protocol`, `make gen-types`, `make lint-site`, `make site-build`: pass.
- Screenshots (`dev/screenshots/nd-d151/`, git-ignored): `{desk,desk-dark,phone}-wizard-{machine,roles}`, `{desk,desk-dark,phone}-server{,-note}` (real dev server page: I set `behind_nat/public_reachable` on the control-plane server for about a minute, then reset them to null), `{desk,desk-dark,phone}-gallery`. Looked at; the flow figure's arrow labels are hidden on phones after review.

## Unverified / for INT

- A real VPS + home box end to end (enroll entry, move, ACME HTTP-01 on the entry). Multi-edge cert issuance with shared storage is covered by `TestMultiEdgeSharedStorage`; the move is covered by Pest only.
- The real-domain notice on a service's Domains section has no dev-stack screenshot (dev had no project with domains); gallery only.
- Hairpin: a home control plane with working port forwards behind a router without hairpin NAT is reported unreachable (documented, never blocks).
- Generated sslip.io names created before the move keep the home IP (documented; not rewritten).
- A dashboard unreachable from the internet (home CP behind CGNAT) can't take an entry: the entry must join over HTTPS (documented as not covered).
- Full gates not run.

## make dev-status (end)

Core stack only (dashboard, horizon, reverb, scheduler, postgres, valkey, vite, zot, mailpit, git-fixtures, server-1), about 8 % of one core. No optional parts running. ITEST=nd project removed by the make target; `launchroom_test_nd` dropped. No e2e projects created. Orphan `server-2`/`headscale` containers in the dev compose project predate ND and were left alone.
