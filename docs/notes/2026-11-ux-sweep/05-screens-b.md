# 05: Screens, area B (servers, observe, security, settings, shell)

Research pass R5 of the 2026-11 UX sweep. Read-only. Builds on `docs/notes/2026-11-ux-round/{servers,settings,observe,shell}.md`
(SRV-, SET-, OBS-, NAV- ids). Where an item from that round is still open it is named; built items are not repeated.

Screenshots: `dev/screenshots/ux-sweep/r5/` (git-ignored). `desk-*.png` = 1440 px light full page, `phone-*.png` = 390 px
light full page, `t-*.png` = 1440x3200 viewport (settings pages scroll inside their own container, so the full-page shots
cut them), `v-*`/`pv-*` = single viewport desktop/phone. Scripts: `shoot.py`, `shoot2.py`, `shoot3.py` there (run like
`dev/screenshots/nav/shots.py`, signed in as `intf-owner`, team "Dev's team": 3 servers, 1 online, 2 offline 26 days,
1 revoked, 42 projects). Edge pages and the wake screen were read in code and in `dev/screenshots/hib-e2e/19-*`,
`dev/screenshots/ray/*`.

Ratings: **U** usability, **C** clarity, **V** visual design, 1 (poor) to 5 (excellent), judged for a first-time,
non-expert user. Frequency: daily / weekly / monthly / rare / once.

## 1. Inventory

| # | Screen | Route / source | Purpose | Freq. | U | C | V |
|---|---|---|---|---|---|---|---|
| 1 | Servers list | `/servers`, `pages/servers/index.tsx` | Fleet at a glance, add/replace | weekly | 4 | 3 | 4 |
| 2 | Add server wizard | `/servers/new`, `pages/servers/create.tsx`, `features/servers/add-server.tsx` | Enrol a machine (kind, roles, command) | once per server | 4 | 4 | 5 |
| 3 | Enrolment / waiting | `/servers/enrollments/{e}`, `pages/servers/enrollment.tsx` | Run command, wait, approve | once per server | 4 | 3 | 4 |
| 4 | Server: Overview | `/servers/{s}`, `pages/servers/show.tsx` | Health, what runs, disk, attention | weekly | 3 | 2 | 4 |
| 5 | Server: Resources | `/servers/{s}/resources` | Charts | monthly | 3 | 3 | 4 |
| 6 | Server: Network | `/servers/{s}/network` | Public traffic, mesh, capabilities, connection | rare | 2 | 2 | 3 |
| 7 | Server: Settings | `/servers/{s}/settings` | Roles, look, placement, storage, danger | monthly | 4 | 3 | 4 |
| 8 | Server: offline / revoked | same routes, other state | Explain a gone server | rare, stressful | 2 | 2 | 4 |
| 9 | Move to another server | `/servers/{s}/move`, `pages/servers/move.tsx` | Move workloads off a live server | rare | 3 | 3 | 4 |
| 10 | Replace server | `/servers/{s}/replace`, `pages/servers/replace.tsx` | Restore a dead server's work elsewhere | rare, stressful | 4 | 4 | 4 |
| 11 | Logs (team) | `/logs`, `pages/logs.tsx`, `features/log-explorer` | Search all logs | weekly | 3 | 3 | 4 |
| 12 | Analytics (team) | `/analytics`, `pages/analytics.tsx` | Requests and errors of every project | weekly | 4 | 4 | 4 |
| 13 | Security | `/security` (inventory `/security/inventory` redirects here) | Fixes, firewall, inventory | weekly | 3 | 3 | 4 |
| 14 | Finding detail | `/security/findings/{f}`, `pages/security/finding.tsx` | One vulnerability | weekly | 2 | 2 | 3 |
| 15 | Ray (paste + result) | `/trace`, `pages/trace.tsx`, `features/request-trace` | Where did a request go | rare | 2 | 2 | 5 |
| 16 | Activity | `/activity`, `pages/activity.tsx` | Team feed and alerts | daily | 3 | 3 | 4 |
| 17 | Settings → Profile | `/settings/profile` | Name, email, delete | rare | 5 | 5 | 5 |
| 18 | Settings → Sign-in | `/settings/security` | 2FA, passkeys, password | rare | 5 | 5 | 5 |
| 19 | Settings → API tokens | `/settings/api-tokens` | CLI install, personal tokens | rare | 4 | 3 | 4 |
| 20 | Settings → AI agents | `/settings/ai-agents` | Connect an editor agent | once | 4 | 4 | 4 |
| 21 | Settings → Appearance | `/settings/appearance` | Theme | once | 5 | 5 | 5 |
| 22 | Settings → Members | `/settings/team` | Invite, roles, console recording | monthly | 4 | 4 | 4 |
| 23 | Settings → Backups | `/settings/backups`, `features/backups` | Storage, everything protected, recovery kit | weekly | 2 | 3 | 3 |
| 24 | Settings → Robot tokens | `/settings/robot-tokens` | CI tokens | rare | 4 | 3 | 4 |
| 25 | Settings → Git | `/settings/git` | Git connections | once, then rare | 3 | 3 | 3 |
| 26 | Settings → Private registries | `/settings/registries` | Registry credentials | rare | 4 | 4 | 4 |
| 27 | Settings → Notifications | `/settings/notifications` | Destinations and alert rules | monthly | 3 | 4 | 3 |
| 28 | Settings → Dockerfile generation | `/settings/dockerfile-generation` | AI provider + team switch | once | 3 | 3 | 4 |
| 29 | Settings → System | `/settings/system` | Control-plane health | rare | 2 | 2 | 3 |
| 30 | Settings → Updates | `/settings/updates` | Version, channel, auto-update | monthly | 3 | 3 | 4 |
| 31 | Settings → Network | `/settings/network` | App domain, mesh, edges, certificates | once, then rare | 3 | 2 | 4 |
| 32 | Settings → Dashboard domain | `/settings/dashboard-domain` | Own domain for the dashboard | once | 3 | 3 | 4 |
| 33 | Settings → Registry | `/settings/registry` | Image storage location | once | 4 | 4 | 5 |
| 34 | Settings → Certificates & audit | `/settings/instance-security` | mTLS mode, audit log, vuln sources | rare | 4 | 4 | 5 |
| 35 | Settings → Move launchroom | `/settings/move` | Move the control plane | once | 4 | 3 | 4 |
| 36 | Command palette | `features/command-palette/command-palette.tsx` | Jump/act anywhere | daily | 2 | 4 | 4 |
| 37 | Dashboard error pages | `pages/errors/show.tsx`, `features/errors` | 403/404/419/500 | rare | 5 | 5 | 5 |
| 38 | Edge error pages | `daemon/internal/ingress/caddy/errorpages.go` | Visitor-facing 404/502/503 | rare (visitors) | 3 | 3 | 4 |
| 39 | Wake screen | `deploy/images/caddy/lrwake/pages.go` | Visitor waits for a hibernating app | per wake | 5 | 4 | 4 |
| 40 | Moved page | `pages/moved.tsx`, `features/moves/moved-screen.tsx` | Old dashboard after a move | once | 5 | 5 | 5 |
| 41 | Mobile navigation | `features/app-shell/phone-nav.tsx` | Bottom bar + More sheet | daily on phone | 3 | 4 | 4 |

## 2. Cross-cutting findings

These recur on many screens and are the main reason the clarity scores are lower than the visual ones.

- **X1. Four words for one state.** server-3 is "Offline for 26d" (card, hero), "Unreachable" (map legend, page meta "2
  unreachable"), "down" (team selector "2 servers down") and "isn't online" (Disk footer)
  (`desk-servers.png`, `desk-srv-off-overview.png`). Pick one word per state (Offline) everywhere, including
  `fleetSummary` and the map legend.
- **X2. Role names leak.** Settings and the wizard say *Run apps / Serve traffic / Build* (role cards); the hero chips,
  the wizard summary ("What it does: Runtime, Edge", `desk-enrollment.png`), move/replace target cards ("Edge, Runtime,
  and Build", `desk-srv-move.png`) and copy ("Give the edge role to a second public server", `desk-servers.png`; "This is
  your only edge", Overview) use the internal enum. `roleLabels` in `pages/servers/enrollment.tsx` is the culprit for the
  wizard; the chips come from `features/servers/server-roles.tsx`. Use the card words everywhere; "edge" never appears
  in UI copy.
- **X3. Numbers that disagree.** Same server disk: hero "287 GB disk", Usage "203 of 272 GB", Disk "84 GB free of 287
  GB", Health "84.5 GB free of 287.5 GB (29%)", Resources "73% used" vs Usage "75%" (`desk-srv-overview.png`,
  `desk-srv-resources.png`). Routes: server Network "42 applied", Settings → Network "45 routes". One source, one rounding
  rule (`features/servers/format.ts`), and the same metric shown once per page.
- **X4. Status contradicts status.** Overview Health "All good" next to the hero chip "launchroom degraded"; Settings →
  Network "On · Built-in" (green) above "launchroom can't manage the private network right now" (red); server-2 listed
  "Connected · Direct" while offline 26 days (`t-settings-network.png`); Updates "Not checked for updates yet" above two
  "Update available" cards (`desk-set-updates.png`); System "2 things need a look" above seven red "Missing" services
  (`t-settings-system.png`, at least in dev). A non-expert trusts the first green word and stops reading.
- **X5. Raw internals in product copy.** `DeliverAlertJob: 2` (System), `dpl_01M5C60…` (finding), `Installed: UNKNOWN`
  (Security), `OWASP CRS 4.25.0`, `CVSS:3.1/AV:N/…`, `v661 of v661 applied`, `Protocol v1`, signing-key fingerprints,
  `File watch limits 1,048,576 watches`, `/.well-known/launchroom/wake` in Top paths (`desk-analytics.png`), model IDs
  `claude-opus-5-5`. Each either goes behind a "Details" disclosure or gets a sentence.
- **X6. Attention below the fold.** The server Overview puts "A retired volume needs your OK" and "This is your only
  edge" at the very bottom, 2,600 px down (`desk-srv-overview.png`); Backups puts "10 items need you" as a comma list of
  ambiguous links ("postgres, timescale, postgres, mongodb, Postgres…", `t-settings-backups.png`) and the failing items
  are mixed into a 31-row list. Rule: anything that needs the user goes first, as rows with a name the user recognises
  (project / service), and healthy things collapse.
- **X7. Long uniform lists where a summary would do.** Capabilities (8 rows, 7 "Full"), System "All checks" (15 rows, 13
  OK), Notifications (18 toggles with inline thresholds), Backups (31 rows), finding "Also in" (40 names in one
  paragraph), Activity (10,500 px with no paging cue). Same pattern each time: one summary line ("7 of 8 work fully,
  1 needs a look"), problems listed, the rest behind "Show all".
- **X8. Three token pages.** API tokens, Robot tokens and AI agents each explain tokens, two repeat the CLI install
  block (`desk-set-api-tokens.png`, `t-settings-ai-agents.png`). A newcomer can't tell which one CI needs. See top-20 #10.
- **X9. Phone shell.** The phone top bar shows only the logo: no page title, no back to the parent (server detail has
  no way back to Servers except the bottom bar) (`pv-srv.png`, `pv-servers.png`). The bottom bar is Projects, Servers,
  Logs, Search, More; docs/08 §1 and D87 say Activity is in the bar, and the 51 open alerts only show as a dot on More.
  A deploy toast renders above the More sheet and hides its rows (Activity, Docs) (`pv-more.png`).

## 3. Per-screen findings

### 1. Servers list (`desk-servers.png`, `phone-servers.png`, `pv-servers.png`)
Strong: device art, place chip, spec line, topology, ghost "add a second server" card.
- Network issues card leads the page above the servers themselves; on a phone the first server starts below the fold
  (`pv-servers.png`). Put the server cards first and the issues as one amber row ("2 network issues, Open") unless
  something is down.
- "Give the edge role to a second public server" (X2), "launchroom degraded" chip on the card is unexplained: make the
  chip a link to the reason (System page) with a tooltip.
- Offline cards: "What to check" + "Replace server" are equal-weight text buttons; for a 26-day-offline server the
  likely action is Replace or Remove. Make the primary action depend on age (under 1 h: What to check; over 1 day:
  Replace).
- Map: labels "Berlin" and "Helsinki" overlap; legend "Edge: receives public traffic" (X2). The map adds little for 3
  servers; SRV-7 (fewer overview panels) is still open.
- Topology node text truncates "runs apps, builds,…" at 1440 px. Shorten to role icons + one word.
- System load: the CPU tile is selected (chart switch) but looks like a static tile; add a hover/selected affordance or
  a "Show: CPU / Memory / Disk" segmented control.
- Revoked servers sit in a collapsed list at the very bottom: fine.

### 2. Add server wizard (`desk-servers-new.png`, `v-wizard-2.png`, `phone-servers-new.png`)
Best-in-area. Visual machine picker, role cards with "Needs a public IP with ports 80 and 443 open".
- Subtitle "Any Linux machine or Mac with Docker" reads as a prerequisite, but `deploy/install/lib/host.sh:23-39` offers
  to install Docker. Say "Any Linux machine or Mac. The command installs what it needs."
- No path for "I don't have a server yet". Add a quiet link under the cards: "Need a server? Any VPS with 2 GB works"
  to a docs page with providers (no brand logos needed).
- Cloud server and Dedicated server use the same render; fine, but their description could say why it matters ("we
  suggest Run apps + Serve traffic").
- Name field placeholder "Its hostname" reads as an instruction. Use "Leave empty to use the hostname".
- Step 3 (code read, `pages/servers/enrollment.tsx:316-357`): good live wait and fallback. Missing: what the command
  does in one line ("installs Docker if needed and launchroomd, then connects out") and an estimated time.

### 3. Enrolment, expired (`desk-enrollment.png`)
- Summary shows "What is it: Any machine" though a kind was picked at creation (the kind isn't stored); and "Runtime,
  Edge" (X2).
- Expired state: "Changed your mind? Remove server" when no server exists. Say "Remove this pending server".

### 4. Server Overview (`desk-srv-overview.png`, `pv-srv.png`)
- Page is 2,890 px; order is Usage, What runs here, Health, Disk, At a glance, attention. Move attention items to the
  top, directly under the hero (X6).
- Hero banners (location question, crash report) repeat on every tab and push the tabs to y=400 (desktop) and below the
  fold on phone. Show them on Overview only; the location question belongs in Settings → Appearance after day 1.
- Health "All good" vs "launchroom degraded" chip (X4). Health rows: "Disk (Docker)", "File watch limits", "Load 3.09
  (5 min) on 12 CPUs" are sysadmin terms; Usage already shows CPU/memory/disk. Collapse Health to one status line +
  problems; keep "All 12 checks" for detail.
- Two "report" times: Health "Health report 3 minutes ago" and At a glance "Last report 7 seconds ago". Users read them
  as the same thing. Label the first "Host check".
- What runs here: rows show colour dot + name + memory bar; 25 rows with "Show 19 more". Good. The "Hibernation frees
  about 180 MB" row is a nice nudge.
- Disk: volumes list mixes in "No longer used" volumes; good link "Review unused volumes". The big black meter has no
  label on what "full" means.
- At a glance "Private network: No other servers" while two other servers exist (`features/servers/server-glance.tsx:127`
  prints it whenever `peers` is empty). Should be "Not connected to server-2, server-3 yet" or the mesh state.
- Phone: device render is 400 px tall and the name sits below it (`pv-srv.png`). On phone, shrink the render to a 64 px
  thumbnail beside the name.

### 5. Server Resources (`desk-srv-resources.png`)
- Overlaps Overview's Usage tiles (same three metrics). Either remove the sparklines from Overview or fold Resources
  into Overview with a "More charts" disclosure.
- Deploy markers overlap ("8 deploys○ ○2 deploys") and repeat on every chart. Show markers on one chart, or as a
  shared lane above the grid.
- "Requests" on a server with <0.01 req/s has a y-axis "0.01 / <0.01 / 0". Hide or show "Almost no traffic".
- "Table" toggle on each chart: good for accessibility.

### 6. Server Network (`desk-srv-network.png`)
Lowest-clarity tab.
- "What this server can do": 8 rows, 7 "Full" (X7). Row "Server access: Limited" with a warning icon while the callout
  says the server gives *more* access than needed: "Limited" reads as the opposite. Use "Too broad" and put the one fix
  ("Run the install command again") as a button that copies the command.
- "Connection" block: Server version, Protocol, Desired state v661, Hostname, Platform, Runs on, Private address,
  Approved, Signing key: a fact dump for support. Put it in a collapsed "Technical details".
- Public traffic: "Routes 42 applied", "Certificates: Own certificates" (vs "Shares certificates" elsewhere). Explain:
  "42 addresses served" and "Keeps its own certificates (fine with one server)".
- Private network says "Joining" while the server is Online and the page header shows no problem. Tie to the mesh error
  sentence that the Servers page shows.

### 7. Server Settings (`desk-srv-settings.png`)
- Role cards are good. "Looks like" is a dropdown while the wizard uses a visual picker: reuse the five machine cards
  (the "Server certificates" pattern the owner likes).
- Labels: "Services can require labels. Replicas spread across zones first, then providers." Jargon (zones,
  providers, replicas). Hint: "Optional. Tag servers (for example `gpu` or `eu`) so services can ask for them."
- Danger zone on the control plane offers "Revoke control plane". If that is allowed it needs much stronger framing
  ("This disconnects the dashboard's own server"), else hide it.

### 8. Offline / revoked server (`desk-srv-off-overview.png`, `desk-srv-revoked.png`)
- Offline 26 days: page shows stale Health (green "Desired state", disk numbers) as if current, "1 warning" badge, and
  "Nothing runs here yet". Lead with one callout: "server-3 hasn't reported for 26 days. If the machine is gone, replace
  it; if it's on, run the install command again." with Replace / Copy command / Remove. Grey out stale numbers with
  "as of 26 days ago".
- "Replace server" sits only in the top bar.
- Location question asked for an offline server.
- Revoked: "Nothing runs here yet" (should be "Nothing runs here any more"), Health still shown; "Does: Nothing, it was
  revoked". Show one sentence + the replacement link ("Replaced by …") as the hero subtitle and drop Health.

### 9. Move (`desk-srv-move.png`)
- The blocker ("server-3 is offline… use Replace server") appears mid-page after the user already picked a target; put
  it at the top and make "Replace server" a button.
- Empty sections still render with headings and "Nothing here." / "No databases or volumes live here." Collapse to one
  line "Nothing to move" when both are empty.
- Target card "Edge, Runtime, and Build, linux/arm64, 84 GB free" (X2).

### 10. Replace (`desk-srv-replace.png`)
Clear, numbered, calm. Only X2 ("Edge, Runtime, Build") and a destructive-red button for an action that is the rescue
path: use the primary style, keep the sentence about the key.

### 11. Logs (`desk-logs.png`, `pv-logs.png`)
- "Paste a ray" is a top-level button next to the range; most users never see a ray. Move it into the ⋯ or the search
  ("Paste a ray or search").
- Many rows have an empty message (blank lines from multi-line output); on phone each takes 100 px (`pv-logs.png`).
  Collapse empty lines into the previous entry or hide them.
- Service facet lists "postgres" and "Postgres" as two entries (case). Show the project next to the service name.
- Histogram is 40 px tall with deploy flags; the error bars are hard to see. OBS items from the previous round about
  levels are built; still open: a "Live" toggle visible on desktop.
- Phone: Level is not visible per row (no colour, no word).

### 12. Analytics (`desk-analytics.png`)
- Good KPI row with deltas. "Server errors 30%, +140%" should link to Logs filtered to 5xx.
- Top paths include `/.well-known/launchroom/wake` (internal). Filter launchroom's own paths.
- Project names are slugs (`apps-f-node-hello`); use the project display name + icon as on Projects.
- "Blocked … Security" label in the corner reads like a tag; say "Firewall".

### 13. Security (`desk-security.png`, `v-security-how.png`)
- Hero "6 things to fix · 2 are known to be exploited · 2,502 worth knowing": the 2,502 number is noise for a
  non-expert. Drop it from the hero (it's in Worth knowing below).
- Fix cards order: Medium 5.3 (known exploited) above Critical 9.8 and 9.1. That is right, but say why on the card:
  "Attackers use this now".
- "Installed: UNKNOWN" (X5).
- Web firewall: "OWASP CRS 4.25.0 on every edge" (X5, X2). "api in production would have blocked nothing in the last 7
  days" is hard to parse: "In watch mode, api would have blocked 0 requests in 7 days. Safe to turn on."
- Recent blocks rows show `192.168.147.0/24` and paths; fine for experts, add country/"from" when known.
- Inventory lifecycle bars have no legend: a bar per runtime with no axis. Add "time until end of support" label or
  replace with the date only.
- "Attacks blocked 0, −100%" next to a "Recent blocks" table with entries from 2 days ago: range-dependent, but the
  table ignores the range selector. Label the table "Last 7 days" or follow the range.

### 14. Finding detail (`desk-finding.png`)
- Title is the raw advisory text "Issue summary: An application using the OpenSSL HTTP client API functions may
  trigger…" (4 lines, truncated). Generate a title: "OpenSSL bug can crash clickhouse (medium)" from package + impact,
  with the CVE id as the breadcrumb (it already is).
- "Also in": 40 service names in one paragraph. Show "Also in 40 services" with grouped chips by project, collapsed.
- "Why it isn't urgent": check and cross icons, but it isn't clear whether a check means "safe" or "risk present".
  Split into "Makes it riskier" / "Makes it safer".
- No "How to fix" step though the fixed version is known: "Redeploy clickhouse to pick up libssl3 3.0.17 from the
  base image" with a Redeploy button. Today the primary button is "Investigate" for a not-urgent finding.
- "Found in Deployment dpl_01M5C60…" (X5): link "the deploy from 5 days ago".

### 15. Ray (`desk-trace.png`, `dev/screenshots/ray/trace-unhealthy-desk-light.png`)
- Result page is excellent (path diagram, failing hop in red).
- Paste page assumes the user knows the network tab and `curl -i`. A non-expert arrives here from a visitor's
  complaint. Offer "Or find a recent request" (URL + time → the last matching rays from the request log) and show the
  ray on the edge error pages so visitors can send it (see #38).
- "TTFB" in the result: say "Time to first byte".
- Result for "No healthy replica" lacks a next step link to the service ("Open web" / "See why it's unhealthy").

### 16. Activity (`v-activity.png`, `desk-activity.png`)
- 51 open alerts (sidebar count) but no "Open now" summary at the top; open alerts are interleaved with resolved ones
  across days. Add an "Open (51)" pinned group at the top, collapsible, and an "Open only" filter on the Alerts tab.
- The alert's useful sentence ("Stop services you don't need or…") is truncated at one line. Allow two lines or expand
  on click.
- "Resolved after 14m 46s. The project was deleted." rows add noise; fold alerts resolved by deletion.
- All non-deploy rows share one cube icon; use kind icons (hibernate moon, project folder, backup).
- Page is 10,500 px with no visible paging; add "Load older" after ~50 rows.

### 17-18. Profile, Sign-in (`desk-set-profile.png`, `desk-set-security.png`)
Clean. Sign-in: "Passkeys are not supported in this browser" shown as a row with no action; fine.

### 19. API tokens (`desk-set-api-tokens.png`)
- CLI install block duplicated with AI agents (X8). "Full access" token chip next to "Full access laptop" name repeats.
- No hint when to use a robot token instead ("For CI, use a Robot token: it keeps working when you leave").

### 20. AI agents (`t-settings-ai-agents.png`)
Good stepper with editor tabs and prompts. Missing: whether an agent is connected now (list of agent sign-ins with
last use, revoke). The permissions chips are repeated twice (step 2 and "What it can do").

### 22. Members (`desk-set-team.png`)
Good. Role chips have no explanation on hover; the invite dropdown doesn't say what Developer can't do. Add a
one-line role description in the dropdown items.

### 23. Backups (`t-settings-backups.png`, `crop/backups-1.png`)
- "10 items need you" comma list (X6). Replace with a "Needs you" group at the top, one row per item with the reason
  ("Not running: deploy it first", "server-2 offline").
- Failure reasons render in red monospace ("This database isn't running, so there is nothing to back up. Deploy it
  first.") (`crop/backups-1.png`). Sentences should use the body font; red only on the status word.
- Rows show "Backed up" (green) with a run-history bar that is mostly red. Explain the bar on hover or show "3 of the
  last 14 failed".
- Schedule text truncates ("Daily at 03:14 UTC, keeps 7 daily, 4 w…") in a narrow column while the right third of the
  card is empty.
- The page is the longest in Settings (~5,000 px); healthy projects should collapse to one row each ("listmonk-check: 2
  items, all backed up").

### 24. Robot tokens (`desk-set-robot-tokens.png`)
Title + "Tokens" section repeat the same sentence. "Custom, 2 permissions" chip: show which on hover. "Expires in 7
days" warning has no "Rotate" emphasis.

### 25. Git (`t-settings-git.png`)
- Seven cards, six black primary buttons ("Sign in again", "Continue setup"…). One primary per page; the rest outline.
- "Host key changed: builds wait for you" on three HTTPS GitHub repos: alarming and unexplained for a non-expert. Say
  what to do ("Check the new key and confirm") and why it matters in one line.
- The webhook upsell line repeats on each card. Show it once.
- "Connect another place" sits last; for a new team with nothing connected it must be first (check empty state).

### 27. Notifications (`t-settings-notifications.png`)
- 18 rules, each with inline thresholds. Grouped and with "Last alert" (good). Add a preset row on top: *Recommended* /
  *Only critical* / *Custom*, and keep thresholds behind "Adjust" per row. fal's settings show a delivery-channel block
  then a rule matrix with a "Critical" tag per rule
  ([fal notification settings](https://mobbin.com/screens/c3ced450-957e-4255-aa9e-a6f99cd2bae8?utm_source=claude-code&utm_medium=ai-assistant&utm_source_platform=mcp));
  incident.io splits high/low urgency
  ([incident.io](https://mobbin.com/screens/995b1f09-bf60-4b5d-8cb5-e8c92d9ffd41?utm_source=claude-code&utm_medium=ai-assistant&utm_source_platform=mcp)).
- "Background work falls behind", "launchroom itself has trouble … Goes to the main server's team" are operator rules
  in a team page; mark them "For the instance owner".
- Every alert goes to every destination; no per-destination filter (e.g. Slack only critical). Note for later.

### 28. Dockerfile generation (`t-settings-dockerfile-generation.png`)
- Instance-wide provider/key and team switch share a page under "Team". Split: provider in This launchroom (or label
  the section "For this launchroom (owners)").
- Model chips show raw IDs (`claude-opus-5-5`). Use "Best quality" / "Faster, cheaper" with the id as secondary text.

### 29. System (`t-settings-system.png`)
- Seven "Missing" services in red under a header that counts 2 problems (X4). If this is a dev-only detection gap it
  still shows that the Services grid can contradict the summary; the summary must count them.
- `DeliverAlertJob: 2` class names (X5). "Background jobs in Settings → System shows why" while on that page.
- "All checks" 15 rows, 13 OK (X7). Show problems, collapse OK.

### 30. Updates (`desk-set-updates.png`)
- "Not checked for updates yet" vs server cards "Update available" (X4).
- Offline servers show "Update available" with no way to act; say "Updates when it's back".
- Version strings in mono for everyone; fine for owners.

### 31. Network (`t-settings-network.png`)
- App domains: good two-card choice. Then "Private network … even behind NAT", "Your own Tailscale … tailnet … Headscale",
  "Edge servers", "single point of failure", "Wildcard certificates … platform domain", "Shared certificate storage":
  jargon density is the highest in the product. "platform domain" is a third name for "my domain".
- Status contradictions (X4). "Shared certificate storage: Off" is a status pill with no control or explanation of
  when you'd want it.
- Suggest: each section gets a one-line "what this means for you" ("Your servers talk to each other privately. Nothing
  to set up.") and the advanced choices go behind "Advanced".

### 32. Dashboard domain (`desk-set-domain.png`)
- Footnote "This launchroom doesn't route the dashboard through its main server yet, so the HTTPS test can't pass
  here" while Continue stays enabled. Either disable with the reason or explain what to do.
- "Locked out" recovery command is shown permanently; good safety, but place it under the form as a quiet disclosure.

### 33-34. Registry, Certificates & audit (`desk-set-registry.png`, `t-settings-instance-security.png`)
Reference-quality cards. Add a "Recommended" tag (Certificates: "Check" first, then "Require" once all servers are
ready). Rename "Registry" (This launchroom) vs "Private registries" (Team): two near-identical names. "Image storage"
for the first.

### 35. Move launchroom (`t-settings-move.png`)
- Checklist item "Dashboard address: localhost only works on this machine" has a green check but describes a blocker
  or caveat. Use an info icon.
- "Lower the TTL of your DNS records (to 60-300 seconds)": add "In your DNS provider's settings" and a docs link.

### 36. Command palette (`desk-cmdk-empty.png`, `desk-cmdk-backup.png`, `dev/screenshots/nav/after-cmdk-backups.png`)
- **Search ranking is broken.** Typing "backup" or "backups" lists "Add variable to Uptime Kuma", "Open
  uvicorn-dockerfile-production…" first; Settings → Backups doesn't appear in the first screen. Likely cause: each
  command's cmdk `value` includes the service's ULID (`features/command-palette/command-palette.tsx:441-442`,
  `words = (verb, extra) => \`${verb} ${item.label} ${extra} ${item.id}\``), so cmdk's fuzzy scorer matches the letters
  of "backup" spread across the random id. Drop `item.id` from `value` (keep it in `key`) and rank Navigate/Settings
  groups above per-service commands for single-word queries.
- Empty state is good (Recent with status, Create, Navigate with `g p` hints).

### 37. Dashboard error pages (`desk-err-404.png`)
Clear and calm. Nothing to add.

### 38. Edge error pages (`daemon/internal/ingress/caddy/errorpages.go:34-92`)
Visitors of the user's app see these, not the user.
- The header is the launchroom mark + "launchroom". For a visitor of a shop, "launchroom" means nothing. Use the
  requested host as the heading context and put "Served by launchroom" small at the bottom (or allow a project
  name later).
- "No app at this address … add the domain to a project" addresses the owner; visitors get advice they can't follow.
  Split: visitor line first ("Nothing is published here"), owner hint second ("If this is your domain: add it to a
  project in launchroom").
- The ray is only shown for firewall blocks (`reference`). Show "Reference <ray>" on every error page (502/503/404) so a
  visitor can send it and the owner can paste it in Ray. This connects #15 to real use.
- An unknown host without `Accept: text/html` answers plain text (fine); a browser gets the page.

### 39. Wake screen (`dev/screenshots/hib-e2e/19-browser-wake-screen.png`, `deploy/images/caddy/lrwake/pages.go`)
Good: one sentence, host, progress, 20 s and 150 s fallbacks, refused state with Try again. Same branding note as #38;
"It was hibernating while nobody used it" is owner language, a visitor only needs "Starting up, this takes a few
seconds".

### 40. Moved page (`features/moves/moved-screen.tsx`)
Clear. No findings.

### 41. Mobile navigation (`pv-servers.png`, `pv-more.png`, `pv-settings.png`)
- Toast over the More sheet (X9) hides rows; toasts should sit above the bottom bar but below sheets, or hide while a
  sheet is open.
- Activity missing from the bar (X9); Logs took its place. For a phone user, "what happened / what's broken" matters
  more than log search.
- No page title / back in the top bar on detail pages (X9).
- Settings on phone (list of cards with subtitles) is good.

## 4. What is still open from the 2026-11 round

- SRV-7 (fewer overview panels on Servers): map + load + topology + glance still all shown (`desk-servers.png`).
- SRV-10 (status with duration, one place): duration is on the hero, but the word differs per place (X1).
- SRV-15 (role cards say what each needs): built in the wizard ("Needs a public IP…"), not on the server Settings role
  cards (`desk-srv-settings.png`).
- The rule "a settings page never doubles as an inbox" (D87) holds for Notifications (summary row) but Backups still
  carries the full problem list inline.

## 5. Top 20 improvements in area B, ranked by impact on a non-expert

| # | Improvement | Screens | Effort |
|---|---|---|---|
| 1 | Fix command palette ranking: remove ULIDs from cmdk `value`, rank pages/settings first (`command-palette.tsx:441`) | 36 | S |
| 2 | One status vocabulary and one number source: Offline everywhere, same disk/route numbers, no green summary over a red detail (X1, X3, X4) | 1, 4, 6, 29, 30, 31 | M |
| 3 | User words for roles everywhere (Run apps / Serve traffic / Build), never "edge/runtime" (X2) | 1, 3, 4, 7, 9, 10, 13, 31 | S |
| 4 | Offline/revoked server page leads with "what happened, what to do" (Replace, copy command, Remove) and greys stale data | 8, 1 | M |
| 5 | Server Overview: attention items under the hero, banners only on Overview, Health collapsed to one line + problems | 4 | M |
| 6 | Backups: "Needs you" group on top with reasons, healthy projects collapsed, reasons in body font, bar explained | 23 | M |
| 7 | Finding detail: generated plain title, "How to fix" with Redeploy, "riskier / safer" factors, "Also in" collapsed | 14 | M |
| 8 | Activity: pinned "Open (n)" group, "Open only" filter, two-line alert text, paging | 16 | M |
| 9 | Phone shell: Activity in the bottom bar, page title + back in the top bar, toasts never over sheets, small hero render | 41, 4 | M |
| 10 | Merge token pages into one "Tokens & CLI" with three cards: For you (CLI), For CI (robot), For an AI agent | 19, 20, 24 | M |
| 11 | Edge error pages and wake screen: visitor-first copy, owner hint second, ray reference on every page | 38, 39, 15 | S |
| 12 | Server Network tab: capability summary line + problems only, "Too broad" instead of "Limited" with a copy-command fix, Connection behind "Technical details" | 6 | S |
| 13 | Notifications: presets (Recommended / Only critical / Custom), thresholds behind "Adjust", owner-only rules marked | 27 | M |
| 14 | Settings → Network: one-line "what this means for you" per section, advanced choices behind "Advanced", one name for "your domain" | 31 | M |
| 15 | Ray paste page: "find a recent request" by URL, plain words (no network tab), next-step links on the result | 15, 11 | M |
| 16 | Add server: drop "with Docker", add "Need a server?" link, say what the command does and how long it takes | 2, 3 | S |
| 17 | Security page: drop 2,502 from hero, "Attackers use this now" on known-exploited cards, plain firewall copy, inventory bar legend | 13 | S |
| 18 | System and Settings internals behind Details: job class names, protocol/desired-state versions, signing keys, CVSS vectors, model ids (X5) | 6, 14, 28, 29 | S |
| 19 | Git: one primary button per page, explain "Host key changed" with the action, webhook hint once | 25 | S |
| 20 | Server Settings: visual "Looks like" picker (reuse wizard cards), plain hint for Labels, role cards show what each needs (SRV-15) | 7 | S |

Rationale for the order: 1-3 touch every visit and cost little; 4-9 are the moments a non-expert is anxious (something
is down, a backup failed, a vulnerability, on a phone) where the current screens show data before meaning; 10-20 reduce
confusion on less frequent pages.
