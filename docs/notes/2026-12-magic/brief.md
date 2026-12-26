# Magic round: brief

Repo /Users/bennett/Projects/vantezzen/launchroom, main at bcc673e8 (v0.1.8), clean at the start.

Read first: `AGENTS.md` (binding; Tooling has the load rules: at most two Docker-heavy agents, `make dev-status` before heavy steps, e2e projects named `e2e-*`, clean up only what you created (other agents run at the same time: drop only your own test DB, delete only your own e2e projects), never restart Docker or OrbStack (if Docker is down or hangs, stop and report), never migrate:fresh the dev DB, never touch git), `docs/README.md` (decision log), `docs/design-system.md` and the docs for your area. Load the `writing-style` skill before writing any copy or docs.

## Why this round

The owner: launchroom has the magic inside (deploys, the private network, watchdog, automatic rollback, recovery) but it feels technical. A deploy ends with "the health check passed and traffic switched", not "it's live". Robustness is only visible when something warns or breaks; managed platforms feel solid because the machinery stays underground.

Owner decisions (2026-12-17 and 2026-12-21):

- **Celebrate concrete good moments**, carefully: never confetti, particles or sound, never blocking, never in a power user's way (no modal they must close, nothing that delays the next action). A celebration is useful: the "You're live" view previews the page so you can see it is the right one, has a clear link to it, and the next steps.
- **Quiet confidence**: an "All systems ok" badge at the top right; clicking it opens a designed view of everything launchroom handles for you, in the visual language of the rest of the app (server device renders, pictures before words).
- **CPU steal check**: measure steal and show it only when it matters; an opt-in active server test.
- Showing broken states in marketing screenshots is fine (it shows detection); not part of this round.

## Workstreams

| ID | Wave | Decision | Item |
|---|---|---|---|
| PV | A (Docker-heavy) | D166 (shared with LV) | Site previews: a picture of each live deployment's site |
| QC | A (dashboard, light) | D167 | Quiet confidence: systems badge, "Handled for you" view, recovery stories |
| ST | A (Docker-heavy) | D168 | CPU steal and disk wait, and an opt-in server test |
| LV | B, after PV | D166 | The live moment: "You're live", Visit first, go-live motion, design-system rule |
| INT | C | | integration, full gates, screenshots, commit proposal |

D-numbers are assigned above; add your row to docs/README.md in number order (LV extends PV's D166 row). Next free R-number in docs/09 at the time you add it.

### PV: site previews (D166)

Every deployment that goes live on a public domain gets a picture of its home page, used by LV and on project cards.

- **Capture**: a headless browser loads `https://<primary domain>/` after the deployment is live (and after probation's first minute, so a broken start doesn't become the picture), 1440×900 at 2x, waits for network idle with a hard cap (about 10 s), stores a WebP (light only; one picture). Previews (PR environments) get one too.
- **Where it runs**: a typed launchroomd task (`screenshot`, feature flag, older servers refuse cleanly), on a server the deployment's routing allows, in an on-demand container from a pinned image (`deploy/control-plane/images.env`, managed labels, removed afterwards, nothing idle). Recommended isolation: the browser's only way out is a filtering proxy inside launchroomd that applies the SafeHttpClient rule (public addresses only, resolved once and pinned, no project or control-plane networks); the container gets no other network. Memory and CPU bounded like builds (D59); skipped with a reason on servers that are too small or busy. Write the threat model as a docs/09 R-entry before coding, and decide the details there.
- **Fallback ladder** when no capture is possible (setting off, too small, page failed): the page's `og:image`, else its icon and title (FaviconFetcher already reads the home page; extend it rather than fetching twice). Every surface handles all three plus "nothing yet".
- **Storage and serving**: dashboard-side, per deployment, authorized like the deployment (scoped route, policy), cached, old pictures pruned with their deployments. Never public.
- **Setting**: Settings → instance (owners): "Site previews: On / Off", default On, with one sentence on what it does and what it costs.
- Delivers: the data on `DeploymentSummaryData`/the project card data, a `SitePreview` component (`components/`, picture + states, light/dark frame, loading without shimmer) and its gallery states. LV places it on the deployment page and the live view; PV places it on project cards and preview environment cards.

### QC: quiet confidence (D167)

- **One status, one owner**: a query (start from `TeamAttention`, `ControlPlaneHealth`, alerts) that answers "is anything waiting for a person?" with the exact list. Same source as alerts and the Activity page, so the badge can never say ok while something needs action.
- **Badge**: top right of the team pages' top bar (Projects first). "All systems ok" with a check, or "1 thing needs you" / "3 things need you" in amber with the warning icon; never colour alone. Realtime. Compact on phones (icon + count).
- **"Handled for you" view** (sheet or dialog, a route so it's linkable, Esc closes, never auto-opens): leads with the servers as device renders (online, roles), then what runs without anyone: backups (last success, last verified restore), certificates (how many, next renewal is automatic), security updates (last applied), the watchdog (checks, last time it repaired something), automatic rollbacks and recoveries this week, basic hardening, CPU (ST's line when it exists). Each row: picture or number, then a short sentence, then a link. When something needs you, that list comes first and the rest stays below.
- **Recovery stories**: when launchroom fixes something by itself, record and show it as a finished story, from existing workload events and rollbacks: "web stopped responding at 03:12. Restarted, back in 8 seconds." In Activity and in the view. No new alert noise.
- Audit the warning surfaces (canvas nodes, project cards, banners) and list in the hand-off which ones warn about something launchroom handles or the user can't act on. Change only what is clearly noise; list the rest for the owner.

### ST: CPU steal, disk wait, server test (D168)

- launchroomd already parses steal in `daemon/internal/metrics/host.go` and counts it as busy. Report `stealPct` and `iowaitPct` separately (typed report fields, feature flag, fixture). Keep `cpuPct`'s meaning for older dashboards and document it.
- Dashboard: store both with the host metrics; the server's CPU chart shows steal as its own series; check every consumer of host CPU (the replica hint D153 and its refusal, server-busy alerts, fleet load, the scheduler if it uses it) and subtract steal where the question is "is this our load". Verify what D153 reads and write it down.
- **Shown only when it matters**: sustained steal (start: above 10 % for an hour; tune and document) gives one server notice: other customers on this host take N % of this server's CPU, apps run slower than the plan promises, with what to do (ask the provider, move to another server: link to Move). Same for sustained disk wait if it is clear enough. Below the threshold, one calm line for QC's view ("Gets its full CPU").
- **Opt-in server test** ("Test this server", server page, offered once after a server connects, never automatic): a typed launchroomd task, bounded to about 60 s, CPU (single and all cores) and disk (sequential, random, fsync latency), steal during the run; results stored with the date and compared with a documented reference (what a dedicated core of this kind does), in plain words. Says up front that it slows apps on that server for a minute.
- Name it for people: never "steal" alone in UI; the docs explain the term.

### LV: the live moment (D166, wave B)

- **Design-system rule**: replace "Nothing loops, pulses or celebrates" with the owner's rule: celebrate a concrete result once, by showing the result; never block, never confetti, particles, sound or looping motion; reduced motion makes it instant. Add the live moment to the motion section.
- **"You're live"**: replaces the first-live card. The site preview large, the address as a clear link with **Visit** as the primary action, copy, how long it took, then the next steps (own domain, deploy on push, off-server backup). On the canvas, not blocking; dismissable, Esc. For the first deploy of each project (not only the team's first ever) and for a template or import going live; later deploys get the toast.
- **Every deploy**: the "is live" toast's primary action opens the site (Visit), with Details as the second. The deployment page's header leads with the preview and Visit as the primary button (Logs and Redeploy secondary); remove the repeated status and duration on that page.
- **Go-live on the canvas**: when traffic switches, the node shows it once: the new version takes over (status cross-fade, the preview updates, a short check draw, 240 ms max). Nothing loops.
- Look at Vercel's deployment page (`references/design-inspiration/vercel-deployment-details.png`) and Laravel Cloud on Mobbin (memory: reference-mobbin-laravel-cloud) for the result-first layout; never copy their marks.

## Rules

- Targeted checks only (`make check-dashboard FILES=… TEST_DB=launchroom_test_<id>`, `make test-daemon PKG=…`, `make lint-daemon PKG=…`, integration `ITEST=<id> ARGS='-test.run …'`). INT runs the full gates.
- Generated files: run `make gen-protocol` / `gen-types` after your source changes, and again right before your hand-off (another workstream may have regenerated in between; the output is deterministic from all sources).
- docs/10 conventions, final Actions with Data in/out, policies and scoped bindings, typed protocol with fixtures and feature flags, docs updated in the same change (user docs in `site/content/docs` too).
- UI per docs/design-system.md; screenshots of new UI (desktop light and dark, 390 px phone), looked at; gallery states in the design gallery.
- Writing: no em dashes, no just/easy/simple/very/really/quick, no rhetorical questions, no "·" in UI copy, lowercase launchroom, never "agent"/"daemon" in UI.
- Hand-off: `docs/notes/2026-12-magic/h-<id>.md` (files, contracts, decisions, tests, unverified, `make dev-status` at the end). Final reply: a 12-line summary.
