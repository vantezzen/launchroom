# R7: UX sweep, prioritized list and implementation plan (2026-11-21)

Synthesis of R1 to R6 in this folder. Every item keeps its sources: **R1#n** (01, ideas table row), **R2§n** (02,
theme), **R3#n / R3 Fn** (03, top-25 rank / walked flow), **R4 Xn / R4#n** (04, screen id / top-20 rank), **R5#n /
R5 Xn** (05, screen or top-20 rank / cross-cutting finding), **R6 An / Bn** (06). Paths are under
`dashboard/resources/js/` unless they start with `app/`, `daemon/`, `deploy/`, `site/` or `docs/`.

Legend. **Cat**: bug, onboard (first-run/onboarding), copy (clarity/copy), dump (info-dump redesign), consist
(consistency), docs (guidance/docs links), mobile, cap (capability gap). **Imp**: impact on a non-expert, 1 to 5.
**Eff**: S (a day or two), M (a workstream's main item), L (several). **WS**: workstream in section 3.

## 0. Corrections from the code spot-check

The plan below already uses the corrected facts.

- **Single point of failure** is not shown on one-server installs (R4 C2 is wrong). `app/Queries/EdgeOverview.php:45`
  sets it when one edge exists and the team has more than one approved server, so it appears as soon as a home build
  box joins (R3 F3 is right). docs/02 §5 says "never hide a single point of failure", so the fix moves it, it doesn't
  drop it.
- **Required secrets are already asked at import** when the plan preview has them (`features/new-project/import-plan-asks.tsx:87`,
  `pages/projects/new.tsx:622`). The 3m41s Rails failure (R3 F6) happens for services that are already deployed:
  `CheckRequiredSecrets` runs from `AdvanceDeployment` after the build. The import gap is `.env.example`, which is only
  counted (`new.tsx:334-348`).
- **Git host-key bug** confirmed, in three places: the status label (`features/git/git-connection-card.tsx:37-45`), the
  "Continue setup" button (`:127-129`, gated on `plain`, not `ssh` from `:74`) and the page's attention count
  (`pages/settings/git.tsx:69`). The affected cards are plain `git` connections over HTTPS (public-URL imports), not
  GitHub ones as R5#25 says.
- **⌘K ranking** confirmed: `item.id` (a ULID) is part of the cmdk `value` at `command-palette.tsx:411` and `:442`.
- **Phone bottom bar** without Activity is D114, not a regression (R5 X9 cites D87). Not changed; see section 4.
- **Unverified domain as the address** confirmed: `CanvasGraph::primaryDomain` (`app/Queries/CanvasGraph.php:128`)
  takes the first custom domain whether or not it serves; `ServiceStatusIndex.php:55` reuses it.
- **Install without sudo** confirmed: `install.sh:301` and `:321`; every command the UI and docs show ends in `| sh`
  (`app/Support/InstallCommands.php:17`, `site/content/docs/getting-started/install.mdx:115`). No port 80/443 preflight
  in `deploy/install/lib/host.sh`.
- **Memory failure** confirmed: `app/Scheduling/PlacementFailed.php:46`. A stop-then-start path exists for services
  with data (`ServiceInstance::stopsBeforeStart`, docs/04 §8), so the fallback reuses it.
- **Only Docker Hub and GHCR** are mirrored (`app/Support/Images/RegistryLayout.php:30`), no `ShmSize` in
  `daemon/internal`, no success event in `app/Enums/Alerts/AlertRule.php`: R6 A1, A6, B9 hold.

---

## 1. Master list

### P0: bugs and first-deploy blockers (15)

| ID | Title | Problem (evidence) | Change | Cat | Imp | Eff | Deps | WS | Src |
|---|---|---|---|---|---|---|---|---|---|
| U01 | Install with sudo, and a "get a server" start | Non-root `curl … \| sh` dies at `install.sh:301` or after a Docker install at `:321` (docker group, log out). The docs start at "On the server" with no word on renting a VPS. | Every shown command becomes `curl … \| sudo sh` (`InstallCommands.php`, `install.mdx`, enrollment, move). Non-root without sudo: stop before any change and print the exact sudo command. New site page "Get a server" (any VPS, 2 vCPU / 4 GB recommended, 2 GB minimum, Ubuntu 24.04, `ssh root@<ip>`), linked from the top of `install.mdx`, the site's home CTA and the add-server wizard. | onboard | 5 | S | none | W1 | R3#1 #2, R3 F1, R5#16 |
| U02 | Small servers: short-downtime fallback and a memory explanation | Adding one variable to a running 1-replica app failed in 0 s: "There isn't enough free memory … A replica needs about 128 MB, and the most any server has left is 126 MB" (R3 F4 `28-failed-list.png`). Rolling update needs room for a second copy; no fallback, no list of what uses memory. | (a) When a stateless service can't fit the extra copy but fits once its old copy stops, the review sheet says "This server has room for one copy. The update stops the old one first, a few seconds offline." with **Apply with a short gap**; the deployment reuses the `stopsBeforeStart` path for this one rollout. Settings → Deploy gets "When memory is short: Ask / Allow a short gap / Never". (b) The failure card lists the 3 biggest memory users on that server with links, a **Hibernate idle apps** link when candidates exist (D115) and **Open server**. (c) Variables changed by a failed deploy show "Not live yet" (W7). | bug | 5 | M | none | W3 (+W7 for c) | R3#3, R3 F4 F16, R2§12 |
| U03 | Git: false "Host key changed" on HTTPS connections | Every public-URL repo shows "⚠ Host key changed: builds wait for you" and a primary **Continue setup** although its deploys work (R3 F14 `87b-git-hostkey.png`, R5#25). | Gate the host-key state, the button and the attention count on SSH URLs only (the `ssh` flag already computed at `git-connection-card.tsx:74`). HTTPS shows "Checking for pushes every minute". | bug | 4 | S | none | W4 | R3#5, R5#25 |
| U04 | Docker image on New project | Pasting `nginx:alpine` gives "That doesn't look like a repository URL" (`features/new-project/repository-url.ts:77`); "Other ways to start" offers only Blank canvas and Compose file (`start-cards.tsx:87-97`). An empty port silently means "background process" (R3 F5). | Recognise image references in the URL field (same grammar as the Add sheet's image field) and show "Deploy the image nginx:alpine" with name and port. Add **Docker image** to Other ways to start. Port defaults to the image's `EXPOSE` (config blob via the D106 registry client, Docker Hub and GHCR; "Detected from the image"); without one, ask "Is this a website? Port … / No, it runs in the background" as an explicit choice. | onboard | 5 | M | none | W2 | R3#4 #20, R3 F5 |
| U05 | ⌘K finds the wrong things | "backup" ranks "Add variable to Uptime Kuma" first (R5 `desk-cmdk-backup.png`); ULIDs are scored (`command-palette.tsx:411`, `:442`). "custom domain" finds nothing; "Variables of postgres" ×40 without project (R3 F17). | Score only label and keywords (custom cmdk `filter`; the id may stay in `value` for uniqueness). Pages and Settings rank above per-service commands for one-word queries. Project name on every service row, current project first. Synonyms (domain/DNS, env/secrets/variables, rollback/undo, backup/restore). **Roll back <service>** where a rollback exists. "Nothing found" offers "Search the docs for …". | bug | 4 | S | none | W4 | R5#36, R3#24 F17, R2§10 |
| U06 | A team without a server | Team owners get a 403 on Get started (`OnboardingController.php:48`, `manageInstance`) and Projects / New project never say there is nowhere to deploy (R4 B1-B3, `nc-*.png`). Team owners can add servers (`ServerPolicy::create`, `ManageServers`). | Get started opens for anyone with `ManageServers` on the team (instance-only steps hidden). Projects empty state and New project show "This team has no server yet" with **Add a server** (or "Ask an owner to add one" without the permission); **Create and deploy** disabled with that reason. | onboard | 5 | M | none | W2 | R4#2, R4 B1-B3 |
| U07 | Get started order | Order is server, Connect GitHub, address (wildcard DNS), first app, backup (`pages/onboarding.tsx:101-533`): a GitHub App manifest and DNS come before anything runs (R3 F2). | Server → first app (public URL, template or image, on the free sslip address) → make it yours (domain; GitHub for push-to-deploy) → backups off this server. Rows titled by the action ("Use your own domain"), state as the line under it. "What's next" holds 2-3 real steps (domain, backups, invite) or goes. The hero reflects server problems instead of "ready" beside "2 servers down". | onboard | 5 | S | U06 | W2 | R3#6 F2, R4 B1 |
| U08 | Single point of failure in every project bar | Amber badge in the project top bar on every project page (`features/projects/project-top-bar.tsx:82-130`) once a team has two servers, a home build box included (`EdgeOverview.php:45`). Unactionable for the target user; collides with tabs at 1440 px (R4 C2). | Remove it from the project top bar. Keep the calm row on Servers, Domains → Edge server and Settings → Network. Count only servers that could take public traffic (public address, allowed to run apps). Neutral wording: "All public traffic enters through server-1." Amend docs/02 §5, docs/05 l.225, design-system l.318. | copy | 4 | S | none | W4 | R3#17 F3, R4#3 C2 E7 |
| U09 | Required variables before the build | `.env.example` keys are counted, not fillable (`new.tsx:334-348`). For a deployed service a missing required secret is found after a full build (R3 F6 `31-build-failed.png`, 3m41s). | (a) Import page lists `.env.example` keys as optional inputs, secret switch on by name (`*_KEY`, `*_SECRET`, `*_TOKEN`, `PASSWORD`), values staged as variables (W2). (b) Before queuing a build, compare the last known plan's `requiredSecrets` with defined keys and stop in 0 s with an inline "Add RAILS_MASTER_KEY" field and **Save and deploy** (W3). | onboard | 5 | M | none | W2, W3 | R3#7 F3 F6 |
| U10 | Toast covers the Apply button | "GREETING added. Deploy to apply it." covers the staged bar's **Apply** (R3 F4 `25-var-added.png`); the Toaster offsets only for the phone nav (`components/ui/sonner.tsx:28-31`). Deploy toasts of other projects cover content (R4 F4). | Floating bars publish `--floating-bar-h`; the Toaster adds it to its bottom offset. Toasts never render over open sheets. Toasts about other projects go to Activity only. | bug | 4 | S | none | W4 | R3#10, R4 F4, R5 X9 |
| U11 | "See why" explains nothing | For a not-running service "See why" opens logs that say "listening on :3000"; status reads "waiting for control plane" (R3 F6 `32-crash-logs.png`). D108 already derives `cause` and `remedy`. | One `ServiceWhy` card (`features/service-status/`): cause in a sentence, the remedy button (Start, Restart, Retry deploy), then **View logs**. Every "See why" opens it. Status words in plain language ("Its server is offline"). Logs get date separators. | bug | 5 | M | none | W3 | R3#9 F6 |
| U12 | Template sheet opens disabled | Stack template sheet: both buttons disabled, no reason; "Limits per service" shows totals; "Built from your code" with the starter selected (R4 B5 `desk-template-sheet.png`). | Preselect the starter when no repository is chosen; every disabled button says why beside it; "Total for all 5 services"; footer follows the source. | bug | 4 | S | none | W2 | R4#6 B5 |
| U13 | Blank panel while a tab loads | `features/service-panel/service-panel.tsx:404` uses `<Suspense fallback={null}>`: the Settings tab is white for seconds on a cold load (R4 E3). | Panel skeleton as the fallback. | bug | 3 | S | none | W4 | R4#10 |
| U14 | Address shows an unverified domain | After adding a custom domain, header and card show it instead of the working generated one (R3 F3 F8 `43-domain-records.png`); `CanvasGraph::primaryDomain` ignores verification. | Prefer a custom domain that serves (DNS and HTTPS done), else the generated one. Pending domains only in Domains. | bug | 4 | S | none | W4 | R3#16 |
| U15 | "Not deployed" while a live app redeploys | Applying a variable flips the environment switcher to "production ○ Not deployed" (R3 F4 `27-apply-click.png`). | Keep "Live" with a deploying spinner while the previous deployment serves. | bug | 3 | S | none | W4 | R3#14 |

### P1: clarity, info-dump redesigns, consistency, docs links, mobile (29)

| ID | Title | Problem (evidence) | Change | Cat | Imp | Eff | Deps | WS | Src |
|---|---|---|---|---|---|---|---|---|---|
| U20 | Build settings: ~90 missing-variable warnings | `build-section.tsx:361-388` prints one warning per `plan.missingVariables` entry, about 90 rows for stock Laravel; almost all have defaults in code (`DetectedPlanData.php:180`). | One summary card: "Your code reads 92 settings that aren't set. Most have defaults." Groups as chips: Required, Common (APP_URL, MAIL_*), Optional (collapsed). **Add the common ones** opens Variables with keys prefilled. launchroomd's reference scan records `hasDefault` (`env('X', 'y')`, `process.env.X ?? 'y'`, `os.getenv('X', 'y')`) and only references without one warn. "from railpack default" becomes "default". | dump | 4 | M | none | W7 | R4#1 E4, R4 pattern 2 |
| U21 | One vocabulary: status, roles, numbers | Offline / Unreachable / down / isn't online for one state (R5 X1); edge/runtime leak from `pages/servers/enrollment.tsx` `roleLabels` and `features/servers/server-roles.tsx` (X2); the same disk in five numbers (X3); green summaries over red details on Health, Network, Updates, System (X4). | A words table in design-system §3.3 (W4 writes it first): Offline; Run apps / Serve traffic / Build (never "edge", "runtime", "control plane" in copy); Replaced (not Superseded, `DeploymentStatus.php:157`); "N security updates"; "Internal" (not "App" group). One rounding rule in `features/servers/format.ts`, one metric shown once per page, a summary never greener than its worst row. Each WS applies it in its files. | consist | 4 | M | U22 table | W4 (table), W8 (servers), all | R5#2 #3 X1-X4, R4 pattern 1 3 |
| U22 | Security signal under one name | "Vulnerability +1" (node), "Action needed 5" (panel, `panel-signals.ts:48`), "Security updates needed" (Activity), "Action needed 38" (R3 F6). | "5 security updates" everywhere, linking to the fix group. | consist | 3 | S | U21 | W5, W6, W10 | R4#7 C1 D1, R3 F6 |
| U23 | Deployment titles and the deployment page | Every deploy is "Configuration change" (`features/deployments/format.ts:58`), first deploy too; page title is the trigger; error shown three times; "Reused image" on a failed build; 80 % error rate on 5 requests; runtime JSON in steps (R4 F1 F2, R3 F3 F9). | Titles from the change ("GREETING added", "3 variables changed", "First deploy"); commit subject fetched on clone for public URLs. Page title by outcome ("Live on server-1", "Failed at Build"), trigger as subtitle. Error once, in the card. No image line on a failed build. "Too few requests to compare" under 50 requests; "Slow requests (p95)". Runtime logs collapsed on success. One row per single-service deploy in the project list; drop the unexplained bar. | copy | 4 | M | U21 | W3 | R4#8 F1 F2, R3#18 |
| U24 | Failure fixes with buttons, and docs links | Messages name a place as text ("Settings → Scaling", "Add it as a secret variable") with no button (R3 F6 `31`, `33`); no failure screen links its troubleshooting page (13 `useDocsUrl` callers, none in deployments). Probation rollbacks risk the Kamal "silent rollback". | Every catalogue entry that names a setting gets a deep-link button ("Open Scaling", field focused); missing variables get the inline field (U09b). **Learn more** per failure class to its `troubleshooting/*` anchor; memory placement gets its own entry in `troubleshooting/builds.mdx`. Probation rollback: red on the deployment, reason first, a `deploy_failed` alert worded "rolled back", canvas "Running the previous version". Health probe answered 401/403/429 gets a hint ("your app's auth or rate limiter answered the health check"). Walk 6 beginner repos (Vite SPA, Express on 3000, Flask dev server, Next `output: export`, app in a subfolder, Python without requirements.txt) and confirm each lands on a named entry. | docs | 5 | M | U11 | W3 | R3#8 #22 F6, R4 F1, R2§1, R1#1 |
| U25 | Rollback that says what it does | Rollback hidden in each row's ⋯; dialog hides which variables disappear (R3 F9 `62-rollback-dialog.png`). | **Roll back** visible on the previous live row. Dialog shows the config diff (review sheet's renderer) and "Code and settings go back. Database contents and volumes stay as they are." A banner on Deployments while production runs an older deployment. | copy | 3 | S | U23 | W3 | R3#19 F9, R1#20 #21 |
| U26 | Projects home | "Needs you 68" pushes the grid below the fold; each card repeats the failure three times; names truncate first; App updates sits under 42 cards (R4 B2 `crop/desk-projects-0.png`). | Needs you: 3 rows plus one summary row ("63 more in Activity"), nothing older than 7 days; App updates becomes one Needs-you row. Card: one status line (icon, word, See why) and one fact line; name wraps to two lines; label or drop the footer bar chart. Phone: New project as an icon in the header, sort and view behind one control. One-time "Welcome to Dev's team" card for a new member (R3 F11). | dump | 4 | M | U06 | W2 | R4#5 B2, R3 F11 |
| U27 | Import, templates and compose pages | No progress while analysing; six database tiles when one is chosen; port static (R4 B4); template chips "Search", "versitygw", "4 CPUs" reads as a requirement, credentials in body text (B5); compose "Values for ${…}" (B6); phone repo rows without chevron (B3); sub-tabs only on two of three pages. | "Reading package.json…" state; chosen database plus "Use a different database"; editable port with "Detected"; "Uses up to …" and a warning when larger than the biggest server; template sheet says "Fits on server-1 (2.1 GB free)" or warns; credentials callout with copy buttons and "change after first sign-in"; "Settings your file asks for"; **Try an example** as an outline button; chevrons; shared sub-tabs on all three or none. | copy | 3 | M | U04 | W2 | R4#6 B3-B6, R3 F3 F15 |
| U28 | Setup, sign-in and invitations | Password rule invisible until submit; `/setup` after setup is a 404; invited user with an account must reopen the link; expired invite is a 404; OTP doesn't submit on the 6th digit (`two-factor-challenge.tsx:75`); invite email boilerplate (R3 F11). | Hint "At least 12 characters"; "launchroom is already set up. Sign in."; sign-in returns to the invitation; "This invitation has expired or was already used. Ask Mara for a new one."; auto-submit at full length; email names the team, the role and what it can do. | copy | 3 | S | none | W2 | R4#18 A2 A4 A5, R3 F11 |
| U29 | Installer and add-server words | Installer prints "control plane", "mesh key", "launchroomd" with no step count (R3 F1); four kernel prompts with no "Enter is safe"; scary backup line without a how; no cert-warning note. Wizard says "with Docker" though it installs Docker; no "what the command does / how long"; enrollment summary "Any machine" and "Runtime, Edge" (R5#2 #3). No 80/443 preflight (R2§7). | Numbered plain steps ("3/6 Starting launchroom, 2-4 minutes"), internals behind `--verbose`; one line before the first prompt ("Enter accepts the recommended choice"); "Get started sets up an off-server backup that covers these"; "If the page shows a certificate warning, wait a minute and reload". Preflight: ports 80/443 in use names the process and the fix before installing. Wizard: "Any Linux machine or Mac. The command installs what it needs.", "Need a server?" link, one line on what the command does and the time; store the picked kind; first server named after the hostname, not "control plane". | copy | 4 | M | U01 | W1 | R3#25 F1 F12, R5#16 #2 #3, R2§7, R4 C1 |
| U30 | Project top bar and canvas | Names truncate and Settings overlaps the pill at 1440 px (R4 C2); toolbar clipped under the panel ("dd", R4 C3); one-node group frames, "App" group means internal (C1); broken references invisible on the node; card says "Building · now" for a minute (R3 F3); clipped edge label, "No backup yet" not a link (R3 F7); Add sheet "Add to the canvas", "GitHub repository" (C4). | Attention phrase dropped when a pill shows, tabs to a second row below 1600 px; phone: project on line one, environment on line two. Toolbar hidden while a panel is open. Frames only for groups of 2+, "Internal". Node chip "1 broken reference". First deploy of a project: steps and last log line on the node. Edge labels as chips inside the gap; "No backup yet" links to Backups. Add sheet "Add a service", "Git repository", two columns of equal rows (icon, title, line). | consist | 3 | M | U21 | W5 | R4#4 #9 #15 C1-C4, R3#23 F3 F7 |
| U31 | Previews settings | 16 settings shown while the switch is off; nothing says previews need GitHub (R3 F10 `74-preview-settings.png`). | Off and not on GitHub: one card "Previews need GitHub connected" with **Connect**. On: 3 decisions with defaults (which PRs, hibernate after, who can open), the rest under Advanced with a one-line summary of what's inside. | dump | 4 | M | none | W5 | R3#11 F10 |
| U32 | Variables tab and dialog | Variables sit at Settings → Variables (R3 F4); dialog asks five things with template syntax, `API_KEY` stays readable config (R3 F4 `22`, `23`). | Variables becomes a panel tab after Logs (amend docs/08 l.56). Dialog: key, value, **Secret** switch (auto by name), Environments and "Available at" under More options. Whitespace or trailing newline in a value warns. Each staged variable says "needs a new build" (`NEXT_PUBLIC_*`, `VITE_*`, build variables) or "restarts with the same build". Collapsed "N variables added by launchroom" with one-line descriptions; "Trying to connect a database?" row when the project has one and the service no reference. Icons after a key get words ("from postgres"). | copy | 4 | M | none | W6 (tab), W7 | R3#12 #13 F4, R2§9, R1#8 #9, R4 E3 |
| U33 | One verb, one Apply home | Deploy (header), Apply (bar), "Deploy to apply" (toast), "Revision 2 applied" (`StagedChangesController.php:67-68`); "Stage without routing traffic" above the primary action; disabled Apply with the reason far above (R4 G1); bar covers the last settings row (CNV-4); Volumes and Source still "Save for next deploy" (`volumes-section.tsx:447`, `source-section.tsx:169`); "Discard all" twice (G2). | "Apply" everywhere; toast "Applying 1 change"; expert option under More options; "Fix the broken reference first" beside the disabled button with a link to the row; settings pages reserve the bar's height; Volumes and Source on the shared Save and apply / Save for later control; "Discard web's changes". | consist | 4 | S | U10 | W7 (+W6 for the two sections) | R3#15 F4, R4#15 #17 G1 G2 G4 |
| U34 | Compare & promote | Raw JSON in the diff, "1 change" vs "0 changes to production" with disabled buttons, unlabelled ~ + − (R4 G3). | Field-level diff (`features/staged-changes/value-diff.ts`), a sentence for the environment-specific difference, reasons on disabled buttons, words in counters. | dump | 2 | M | none | W7 | R4#13 G3 |
| U35 | Service panel and its settings pages | Four header signals (R4 D1); Analytics tab leaves the panel; phone tabs cut ("Setti") and the settings column overflows at 390 px (E1); Source shows inheritance first (E2); Advanced opens on 8 ids (E14); Hibernation reason twice, greyed cards without "unavailable" (E11); "1 replica don't fit" (`scaling-section.tsx:518`) and 30-core totals scare (E10); schedule select vs chips, 12 h vs 24 h (E6); backups UTC vs local (E13); "Slug", "Automatic" replica, "Temporary access" (E1 D5 D6). | Header: status, "5 security updates", one primary. Analytics in the panel ⋯ menu. Phone: edge fade, active tab scrolled into view, `min-w-0` on the card grid. Source: "Branch main" with Edit, **Change repository**, outbound link, root directory explained. Advanced: "Details for support" disclosure. Hibernation: reason once on the cards ("Not available: another service talks to it directly", **Why?**), plain copy. Scaling: grammar, "That's normal: services rarely use their full limit", "Where it may run" collapsed with one eligible server. Schedule select follows the chips; one time format; time zone labelled on both. "Internal name", "Replica", "Connect from your computer", console copy from R4 D5. | consist | 3 | M | U21 U22 | W6 | R4#10 #11 #16 #20, R4 D1-D6 E1-E14 |
| U36 | Server pages | Overview is 2,890 px with attention last; banners on every tab; Health "All good" beside "launchroom degraded"; "Private network: No other servers" while two exist (`features/servers/server-glance.tsx:127`); Resources repeats Usage (R5#4 #5). Offline 26 days shows stale data as current (R5#8). Network tab: 8 capability rows, "Limited" means too broad, a support fact dump (R5#6). Servers list: issues above servers, equal-weight offline actions, map and topology for 3 servers (R5#1, SRV-7). | Overview: attention under the hero, banners on Overview only, Health one line plus problems ("All 12 checks" behind), one "last report", glance names unconnected peers; Resources folded into Overview under "More charts"; phone render a 64 px thumbnail. Offline: one callout "server-3 hasn't reported for 26 days" with **Replace**, **Copy command**, **Remove**, stale numbers greyed "as of 26 days ago"; revoked: "Replaced by …", no Health. Network: "7 of 8 work fully, 1 needs a look", "Too broad" with a copy-command fix, Connection under "Technical details". List: server cards first, issues one row, primary action by offline age (under 1 h What to check, over 1 day Replace), map only from 2 places. | dump | 4 | L | U21 | W8 | R5#1 #4-#6 #8, R5 X3 X4 X6 X7 |
| U37 | Instance settings: Network, System, Updates, and smaller pages | Highest jargon density (tailnet, Headscale, platform domain, shared certificate storage, R5#31); `DeliverAlertJob: 2` and 15 check rows (#29); "Not checked" above "Update available" (#30); dashboard-domain Continue enabled while it can't pass (#32); "Registry" vs "Private registries" (#33); move checklist green check on a caveat (#35); server settings dropdown "Looks like", Labels jargon, revoke control plane (#7); move/replace copy (#9 #10). | One "what this means for you" line per section, advanced behind Advanced, one name for "your domain"; problems first, OK checks collapsed, job class names behind Details; summaries never contradict cards; offline servers "Updates when it's back"; Continue disabled with the reason; "Image storage"; info icon on caveats; visual Looks-like picker from the wizard, plain Labels hint, role cards show what each needs (SRV-15), strong framing or hide for the dashboard's own server; move blocker at the top with **Replace server** button, empty sections one line, rescue path in primary style. | copy | 3 | M | U21 | W8 | R5#7 #9 #10 #14 #18 #20, R5#29-#35 |
| U38 | Backups settings | "10 items need you. postgres, timescale, postgres, mongodb, Postgres…" as a sentence; 31 rows; reasons in red mono; green "Backed up" over a mostly red run bar; ~5,000 px (R5#23, R3 F13). | "Needs you" group on top, one row per item with project, service and the reason with its fix; healthy projects one row each ("listmonk: 2 items, all backed up"); body font, red only on the status word; "3 of the last 14 failed"; schedule text wraps. | dump | 4 | M | U21 | W9 | R5#6 #23 X6, R3 F13 |
| U39 | Git, members, tokens | Git: six black primary buttons, webhook hint per card, "Connect another place" last (R5#25). Members: role chips unexplained (R5#22). Three token pages, CLI block twice, no "which one for CI" (R5 X8 #19 #20 #24). | Git: one primary, hint once, connect first when empty. Members: role description in the invite dropdown and on hover; 2FA and last sign-in columns (R1#24). One **Tokens & CLI** page with three cards: For you (CLI), For CI (robot), For an AI agent, with signed-in agents and last use. Redirects from the old URLs. | consist | 3 | M | U03 | W9 | R5#10 #19 #22 #24 #25, R1#24 |
| U40 | Notifications | 18 rules with inline thresholds; operator rules on a team page (R5#27). | Presets Recommended / Only critical / Custom on top; thresholds behind **Adjust**; owner rules marked "For the instance owner"; **Send a test** after adding a channel with the result inline. | dump | 3 | M | none | W9 | R5#13 #27, R1#23 |
| U41 | Activity and phone shell | 51 open alerts interleaved with resolved ones, 10,500 px, one icon for everything (R5#16); phone top bar shows only the logo, no title or back (R5 X9); toast over the More sheet. | Pinned "Open (51)" group, "Open only" filter, two-line alert text, kind icons, "Load older" after 50, alerts resolved by deletion folded. Phone top bar: page title and back to the parent; More shows the open count (D114 keeps the bar). | mobile | 3 | M | U10 | W4 (shell), W10 (Activity) | R5#8 #9 #16 X9 |
| U42 | Logs, analytics and request trace | FrankenPHP/Caddy warnings dominate an app's runtime log (R4 D3 F3); blank message rows 100 px each on phone; "postgres" and "Postgres" facets; "Paste a ray" top-level (R5#11, R4 F3); 80 % error rate on 5 requests, "4xx/5xx", internal `/.well-known/launchroom/wake` in Top paths, slugs as names (R4 F4, R5#12); ray paste page assumes devtools (R5#15). | Web-server lines tagged "web server" and their warnings hidden behind "Show web server messages"; empty lines folded into the previous entry; facets with project; keep "Paste a ray" (the owner chose the ray brand, D102) and add a one-line hint "The X-Launchroom-Ray header on every response"; level visible per row on phone. Minimum-sample rule, "Not found etc." / "Server errors", launchroom paths filtered, display names, 5xx tile links to filtered Logs, "Firewall". Ray: "Find a recent request" by URL and time, "Time to first byte", next-step links on the result. | copy | 3 | M | U21 | W10 | R4#12 #14 D3 F3 F4, R5#11 #12 #15 |
| U43 | Security page and finding detail | Hero "2,502 worth knowing"; "Installed: UNKNOWN"; finding title is the raw advisory text; "Also in" 40 names; check vs cross unclear; no How to fix; `dpl_01M5C60…` (R5#13 #14, R3 F13). | Hero without the 2,502; "Attackers use this now" on known-exploited cards; per project first ("Your apps: 2 need an update"); generated title "OpenSSL bug can crash clickhouse (medium)"; **How to fix** with Redeploy; "Makes it riskier" / "Makes it safer"; "Also in 40 services" grouped and collapsed; links instead of ids; plain firewall copy; inventory bars with a label; recent blocks follow the range. | dump | 3 | M | U21 | W10 | R5#7 #17, R3 F13 |
| U44 | Domain setup and DNS | Record Name shows the full host; most providers want `www` (R3 F8); "0 of 1 live" means HTTPS pending (R4 E7); overdue renewal without a next step; no apex + www choice, no time expectation, failure not in sentence form (R1#5-#7, R2§4). | Name `www` with "(or the full name, depending on your provider)"; "HTTPS pending for 1 domain"; "launchroom retries every hour. **Retry now**"; adding `example.com` offers "Add example.com and redirect www (Recommended)"; waiting state "Usually a few minutes, can take up to a day. We'll notify you when it works." with auto-recheck time and **Check now**; "We looked up example.com and found A 1.2.3.4. It should point to 5.6.7.8."; middle-truncated domain with inline copy; **Learn more** to `projects/domains-and-tls`. | copy | 4 | M | none | W11 | R3#21 F8, R4 E7, R1#5-#7, R2§4 |
| U45 | Edge error pages and wake screen | Visitors of a shop see the launchroom mark and owner advice ("add the domain to a project"); the ray shows only on firewall blocks (`daemon/internal/ingress/caddy/errorpages.go:34-92`); wake copy talks to the owner (`deploy/images/caddy/lrwake/pages.go`). | Requested host as the heading, "Served by launchroom" small at the bottom; visitor line first, owner hint second; "Reference <ray>" on every error page; wake: "Starting up, this takes a few seconds." | copy | 3 | S | none | W11 | R5#11 #38 #39 |
| U46 | Docs links where people get stuck | UI links docs from 13 places; none from New project, Variables, failures, Logs, Previews, Backups, Rollback, Team, Updates, Hibernation (R3 docs findability). No site page for "deploy a Docker image", "get a server". | A `LearnMore` primitive (W4) on each of those screens, by its owner WS; new site pages: `getting-started/get-a-server.mdx` (W1), `projects/deploy-a-docker-image.mdx` (W2), memory placement in `troubleshooting/builds.mdx` (W3). | docs | 4 | S | U01 U04 | W4 + owners | R3#22, R3 docs findability |
| U47 | Jargon pass | slug, edge, single point of failure, p95, 4xx/5xx, railpack, control plane (not "ray": it is a deliberate brand word, explain it with a hint instead), `${…}`, Superseded, Revision, Built-in mesh words (R4 pattern 3, R5 X5). | Applied through the U21 words table in each WS's own files; internals behind a "Details" disclosure, never deleted. | copy | 3 | S | U21 | all | R4#19, R5#18 X5 |
| U48 | Backup trust on the database itself | Users need "Last backup 3 h ago, restore tested Sunday" where the data is; no storage means "not protected" only on Backups; a 0-byte snapshot can count as success (R2§5). | Database node and panel show last backup and last test restore, "Not protected yet: add backup storage" link when none; a snapshot below an engine-specific floor (an empty dump) fails the run with "The backup was empty". | dump | 4 | S | none | W5 (node), W9 (run rule) | R2§5, R1#29, R3 F7 |

### P2: capability gaps (14)

| ID | Title | Problem (evidence) | Change | Cat | Imp | Eff | Deps | WS | Src |
|---|---|---|---|---|---|---|---|---|---|
| U60 | Redirect domains | Only HTTP→HTTPS and www↔apex (`UpdateDomainData.php:11`); moving a site means writing an app. | Domain kind "Redirect to URL" (301/308, keep path toggle), a route without upstream; target validated as `https?://` URL without `{`/`}`. | cap | 4 | S | U44 | W11 | R6 B1 |
| U61 | Public images from any registry | Only `docker.io` and `ghcr.io` are mirrored (`RegistryLayout.php:30`); `lscr.io`, `quay.io`, `mcr.microsoft.com` need a saved credential. | Any dotted public host through D91's mirror with `UpstreamAuth::anonymous()`, SafeHttpClient, size cap, private-network refusal; failure says "This registry needs a sign-in" with a link to Private registries. EXPOSE detection (U04) extends to these hosts. | cap | 4 | S | U04 | W12 | R6 A1 |
| U62 | "Deployed" notifications | Alert rules cover failures only (`AlertRule.php`); teams want "web is live: <url>" in Slack. | Per-channel event subscriptions `deployment.live`, `deployment.rolled_back`, `preview.ready`, through the signed webhook payload and existing channels. | cap | 3 | S | U40 | W9 | R6 B9 |
| U63 | Cron: Run now, timeout, macros | No "Run now", no timeout, no `@daily` (docs/04 l.17). | **Run now** through D105's `run_once` with the cron's argv; `timeoutSeconds` on `ScheduleSettings` enforced by launchroomd; macros in `CronGrammar` and `cronexpr` from one test list. | cap | 3 | S | none | W12 | R6 A8 |
| U64 | Protect staging and internal tools | Protection is previews only (docs/06 l.374). | Environment protection reusing preview `forwardAuth`: "Only team members" or share link; per-domain IP allow-list as a Caddy `remote_ip` matcher with the access allow-list grammar. | cap | 3 | M | none | W11 | R6 B4 |
| U65 | `shm_size`, `tmpfs`, `user` | Docker's 64 MB `/dev/shm` breaks Chromium PDF jobs and bigger Postgres; no `ShmSize` in `daemon/internal`. | Bounded typed fields in `DeploySettings` with guard fields (R35): `shmSizeMb` ≤ memory cap (a sane default for managed Postgres), `tmpfs [{target, sizeMb}]` with volume path rules, `user` by grammar. Compose import maps them instead of a note. | cap | 2 | S | none | W12 | R6 A6 |
| U66 | Path routing on one domain | Routes match host only (docs/05 l.149); SPA + API needs CORS. | `domains.paths [{prefix, service}]` within one environment, longest prefix first, strip toggle; Caddy `path` matcher per upstream; golden-file test. | cap | 3 | M | U60 | W11 | R6 B2 |
| U67 | Domain to a second port | One routed port per service (`Domain.php:44`); MinIO console, Gitea web need two services. | `domains.target_port`, must be a declared or `EXPOSE`d port. | cap | 2 | S | U66 | W11 | R6 A2 |
| U68 | Custom response headers | Route `headers` carry only noindex/HSTS (`app/Support/Ingress/DomainRoute.php:44`). | Per-domain headers ≤ 32: name grammar, deny-list (`Set-Cookie`, hop-by-hop, `X-Launchroom-*`), values without `{`/`}`. | cap | 2 | S | U66 | W11 | R6 B3 |
| U69 | Rebuild without cache | Cache always on (docs/04 l.135). | Typed `noCache` on the build task (BuildKit `no-cache`, no cache import); **Rebuild without cache** in the deployment menu and `launchroom redeploy --no-cache`. | cap | 3 | S | none | W12 | R6 B13 |
| U70 | Deploy hooks | Headless CMS rebuilds need a URL; robot tokens exist (D111). | Per-service hook = robot token with ability `deploy` scoped to one service, URL shown once, hashed, audited, revocable, rate-limited; on the Tokens & CLI page and the service's Settings → Deploy. | cap | 2 | S | U39 | W9 | R6 B7 |
| U71 | Dockerfile build target | `BuildSettings` has no target; multi-stage files build the last stage. | `BuildSettings.target` by stage-name grammar, passed as BuildKit `target`; compose `target` mapped. | cap | 2 | S | U69 | W12 | R6 A13 |
| U72 | Webhook exceptions on protected previews | Stripe and Slack can't send the bypass header (R2§13). | Protection exceptions by path prefix (`/api/webhooks/`), explained where the 401 would appear. | cap | 2 | S | U64 | W11 | R2§13 |
| U73 | pgvector and PostGIS | No extension images; AI apps run a plain container without managed backups. | `pgvector/pgvector` and `postgis/postgis` variants pinned in `ConfiguredImages`, same backups and PITR, offered as a Postgres "flavour" in Add database. | cap | 3 | S | none | W12 | R6 B11 |

### P3: later (not scheduled)

Log drains (R6 B6); deploy from a local folder (B8; high value for beginners, M, next after this sweep); autoscaling
(B10); Postgres settings, major upgrades (B11.2-3); managed buckets (B12); team-wide variables (B14); custom wildcard
domains (B15); production approvals (B16); SSO (B17); outside uptime checks (B20); rate limits (B5); public TCP/UDP
(A3); IPv6 egress (A11); h2c upstreams (A10); submodules and LFS (A12); argv liveness for workers (A9);
cross-project connections (A7); GPUs (A5, needs a local opt-in design); host folders (A4, needs a docs/09 amendment);
redirect path rules (B1 part 2); OS reboot signal, "maintained for you" summary, disk forecast (R2§2); registrar help
and one-click DNS records (R2§4); log retention defaults (R2§6); automated template digest bumps (R2§11); variable
notes and per-environment comparison (R1#10 #11); chart event markers, hatched sleep, measured wake time (R1#16 #17,
R2§14); production checklist on the overview and first-deploy next steps (R1#3 #4); database "Get connected" cards
(R1#12 #13); will-it-fit check in Add database (R2§3); per-destination alert filters (R5#27).

---

## 2. Tier counts

P0: 15 (U01-U15). P1: 29 (U20-U48). P2: 14 (U60-U73). P3: 30 named items, not scheduled.

## 3. Workstreams

Rules for every WS: read AGENTS.md, docs/design-system.md and this file. Test only what you touched
(`make check-dashboard FILES="…" TEST_DB=launchroom_test_w<N>`, `make test-daemon PKG=…`, integration with
`ITEST=w<N>`); full suites once at the end of each wave. Screenshots to `dev/screenshots/ux-impl/w<N>/` (git-ignored),
desktop 1440 light and phone 390 light, before and after, using the `dev/screenshots/*/lib.py` helpers. One decision
row per WS in docs/README.md at its reserved number. Migrations named `2027_03_<NN>_<hhmmss>_*.php` with NN = the WS
number. Touch only the files you own; a needed change in another WS's file goes into your hand-off note. Generated
files (`make gen-types`, `gen-protocol`, `gen-openapi`, `gen-cli`) are regenerated by the WS that changed their owner,
and only one WS per wave may change each owner (named below).

### Wave 1 (P0 first, then each WS's P1 items)

**W1 Install and add server.** D116, migrations 2027_03_01.
- Items: U01, U29, U46 (get-a-server page).
- Owns: `deploy/install/**` (run `make gen-installers`), `app/Support/InstallCommands.php`, `pages/servers/create.tsx`,
  `pages/servers/enrollment.tsx`, `features/servers/add-server*.tsx`, `site/content/docs/getting-started/install.mdx`,
  new `getting-started/get-a-server.mdx`, `troubleshooting/install.mdx`, site home CTA copy.
- References: Cloudflare [create tunnel](https://mobbin.com/flows/6975b64d-4b04-4522-86ac-7977e0fc14eb) (OS chips,
  live "Waiting…" under the command), Laravel Cloud [onboarding](https://mobbin.com/flows/93a93e48-c570-4843-8780-d78b2da20a42).
- Acceptance: `test-install` (once, at the end) covers non-root with sudo, non-root without sudo (stops before any
  change with the sudo command), port 80 occupied (names the process); screenshots of the wizard steps and the expired
  enrollment; a terminal transcript of a fresh install in the docs PR showing numbered steps. No `| sh` without sudo
  left in `dashboard/`, `site/`, `deploy/` (grep in CI optional).
- Docs: docs/11 §2 (installer), site install pages.

**W2 First run, new project and Projects home.** D117, migrations 2027_03_02.
- Items: U04, U06, U07, U09a, U12, U26, U27, U28, U46 (docker image page).
- Owns: `pages/onboarding.tsx`, `app/Http/Controllers/Instance/OnboardingController.php`, `OnboardingChecklist`,
  `pages/setup.tsx` + `SetupController`, `pages/invitations/**` + `InvitationAcceptanceController` + the invite
  notification, `pages/auth/two-factor-challenge.tsx`, `pages/projects/index.tsx`, `new.tsx`, `new-compose.tsx`,
  `templates.tsx`, `features/new-project/**`, `features/templates/**`, `app/Services/Projects/RepositoryInspector.php`,
  `app/Queries/TeamAttention.php`, `site/content/docs/getting-started/first-deploy.mdx`, new
  `projects/deploy-a-docker-image.mdx`.
- References: Railway [onboarding](https://mobbin.com/flows/19b6b703-c781-4cd0-bee1-3589350e5240), Vercel
  [import](https://mobbin.com/flows/0d992538-325c-42ff-ae7f-66d1ef3dbba8), AWS Amplify
  [detected settings](https://mobbin.com/screens/4e197c45-1b5a-46e6-a886-ecc0ac8baaaf), Railway
  [template readiness](https://mobbin.com/flows/5973e16c-f6df-4e4a-bf98-839da06485e4), Render
  [empty overview](https://mobbin.com/screens/b3ff4d88-92b3-406c-b9c1-577cabdc030f), Better Stack
  [checklist](https://mobbin.com/flows/7f5901aa-8c56-4b09-9e88-05bc78d58f15), Supabase
  [why under each field](https://mobbin.com/flows/9fcac236-9dce-4991-8786-bc4a6a0502bd).
- Acceptance: screenshots of Get started in the new order (fresh, half done, all done), Projects and New project for
  a no-server team owner and a no-server Developer, `nginx:alpine` pasted on New project through to a live canvas,
  the import page with `.env.example` inputs, the stack template sheet enabled on open, Projects with 68 attention
  items (3 rows + summary). Pest: onboarding policy matrix (instance owner, team owner, member), image-ref parsing,
  env-example staging, TeamAttention cap. Vitest for the image-ref grammar.
- Docs: docs/08 §3.1 (Get started) and the Projects section (l.255), docs/04 §1 (image services entry).

**W3 Deploys and failures.** D118, migrations 2027_03_03. Changes `DeploymentStatus` labels (only WS in wave 1 that
runs `make gen-types`).
- Items: U02 (a, b), U09b, U11, U23, U24, U25.
- Owns: `app/Services/Deployments/Placer.php`, `app/Scheduling/PlacementFailed.php`,
  `app/Actions/Deployments/AdvanceDeployment.php`, `app/Actions/Variables/CheckRequiredSecrets.php`,
  `app/Support/Deployments/Failures/**`, `app/Queries/FailureExplanations.php`, `app/Enums/DeploymentStatus.php`,
  `app/Data/Services/DeploySettings.php` (short-gap option), `features/deployments/**`,
  `pages/projects/deployments/**`, `features/service-status/**`, `site/content/docs/troubleshooting/**`,
  `site/content/docs/projects/debug-a-failed-deploy.mdx`, `rollback.mdx`.
- References: Railway [diagnosis and fix button](https://mobbin.com/screens/a772bb45-e352-4362-bcb6-48ba146bd3e9),
  Vercel [failed build](https://mobbin.com/screens/ff81f1e9-25b1-46f9-8448-31fa40a77e4b), Zapier
  [help me fix it](https://mobbin.com/screens/f1f5e66a-038c-4e1a-b5e8-2a1126467840), Vercel
  [rollback](https://mobbin.com/screens/f10497e6-9a53-4d09-b1fe-e72cebede2a6) and
  [rolled-back banner](https://mobbin.com/flows/b7c3778f-ba2a-473f-8a2f-8a3ee46989c7), Replit
  [what is impacted](https://mobbin.com/screens/7f85ac6c-42a5-4440-8ea9-0b2bbcb902ea), Laravel Cloud
  [deploying](https://mobbin.com/flows/7a7a20dc-bcc4-4013-a9d9-f06531e61beb).
- Acceptance: on a dind fake server with 1 GB, applying a variable to a 1-replica app asks for the short gap and
  goes live; the failure card lists memory users; a Rails app missing `RAILS_MASTER_KEY` fails in under 5 s with the
  inline field and goes live after Save and deploy; screenshots of the deployment page (live, failed, rolled back),
  the rollback dialog with the diff, the ServiceWhy card. Pest: Placer short-gap decision table, CheckRequiredSecrets
  before build, every catalogue entry has a fix link or a docs anchor (arch-style test), title derivation. The 6-repo
  walk from U24 recorded in the hand-off.
- Docs: docs/04 §8 (rolling update and short gap), docs/08 §12 (deployments), design-system §3.3 (Replaced).

**W4 Shell, palette, shared primitives and P0 quick fixes.** D119, no migrations. Lands its primitives and the words
table first (first commit), so wave 2 can use them.
- Items: U03, U05, U08, U10, U13, U14, U15, U21 (words table only), U41 (phone shell part), U46 (`LearnMore`).
- Owns: `features/command-palette/**`, `features/app-shell/**` (incl. `phone-nav.tsx`), `components/ui/sonner.tsx`,
  new `components/patterns/learn-more.tsx`, `components/patterns/attention-summary.tsx` (count + top 3 + Show all),
  `components/patterns/reason-hint.tsx` (reason beside a disabled action), docs/design-system.md §3.3 and §4. For
  the P0 fixes only, during wave 1: `features/git/git-connection-card.tsx`, `pages/settings/git.tsx` (line 69),
  `features/projects/project-top-bar.tsx`, `app/Queries/EdgeOverview.php`, `app/Queries/CanvasGraph.php`
  (`primaryDomain`), `features/service-panel/service-panel.tsx` (Suspense only).
- References: Replit [palette](https://mobbin.com/screens/9bfad190-392c-4ad0-ba1b-6475cd1bd0d8), incident.io
  [palette](https://mobbin.com/screens/907900ee-1dca-4726-ae50-9e043eecfbe4), n8n
  [scoped verbs](https://mobbin.com/screens/28338d7a-25d5-4fd0-8357-9a770b30ac00), GitHub iOS
  [run view](https://mobbin.com/screens/a3086985-2b47-4048-af7e-81f6941cfab2).
- Acceptance: Vitest for the palette scorer ("backup" → Settings → Backups first, "domain" → Domains, "rollback" → Roll
  back <service>); Settings → Git with an HTTPS repo shows no warning and no Continue setup; a project of a 2-server
  team (second is a build box) has no badge in the top bar; toast above the staged bar (screenshot); address stays the
  generated domain until the custom one serves (Pest on `primaryDomain`); environment switcher stays Live while
  applying; phone top bar with title and back.
- Docs: docs/02 §5, docs/05 l.225, docs/08 §1 and §6 (palette), design-system l.318 and §3.3.

### Wave 2 (P1 redesigns)

Starts when wave 1 is merged (needs W4's primitives and words, W3's status labels).

**W5 Project shell, canvas and previews.** D120, migrations 2027_03_05.
- Items: U22 (node), U30, U31, U48 (node and panel facts).
- Owns: `features/projects/**` (top bar after W4), `features/canvas/**`, `features/add-service/**`,
  `pages/projects/canvas.tsx`, `pages/projects/previews.tsx`, the Previews section of `pages/projects/settings.tsx`,
  `features/previews/**`, `app/Queries/CanvasGraph.php`.
- References: Vercel [project overview](https://mobbin.com/flows/5a5c97f3-f719-49c1-b42b-3c1dc9c9dd53), Laravel Cloud
  [environment](https://mobbin.com/screens/63204509-6daa-4fb9-ac50-c4f4bb571442), Railway
  [PR environments](https://mobbin.com/screens/a1ee572f-24ca-494c-b1f4-a3d49cbeabd1), Supabase
  [fact tiles](https://mobbin.com/screens/59920623-3a94-4343-b192-ca168e9eb900).
- Acceptance: screenshots of acme-store top bar at 1440 and 1280 with a pill (no overlap), canvas with panel open
  (no clipped toolbar), canvas with a broken reference, first deploy in progress on a node, previews settings off /
  not-on-GitHub / on; phone top bar. Pest for the previews GitHub gate prop; Vitest for group framing rules.
- Docs: docs/08 §2 (canvas) and §11 (previews), design-system §13.

**W6 Service panel and settings sections.** D121, migrations 2027_03_06.
- Items: U22 (panel), U32 (tab), U33 (Volumes and Source save control), U35, U47 in its files.
- Owns: `features/service-panel/**`, `features/service-settings/**` except `build-section.tsx`, `detected-plan.tsx`,
  `variables-section.tsx` and `domains-section.tsx`; `features/hibernation/**`, `features/commands/**`, console and
  data tab files (the panel's Logs tab content stays with W10).
- References: Laravel Cloud [settings](https://mobbin.com/screens/ac786e44-e697-4c82-ba1e-d4e3e77e2c61), Render
  [instance cards and storage note](https://mobbin.com/flows/bfdfb26f-c824-492d-9cc2-2a30d7e57865), Render
  [hibernation banner](https://mobbin.com/screens/f1a73214-011a-4e6e-9dc3-5bb76df5a5b0), Replit
  [connection string](https://mobbin.com/screens/36ed8105-df08-4a6c-ad01-25d0a484e853), v0
  [two-line options](https://mobbin.com/screens/0b3c45a5-90d5-4404-b30c-0f2d6748a633).
- Acceptance: every settings section at 390 px without horizontal scroll (Playwright check on `scrollWidth`), panel
  tabs with fade and active tab visible, Variables tab, hibernation unavailable state, scaling with "1 replica doesn't
  fit", advanced with details collapsed. Vitest for the replica wording and the schedule select/chips sync.
- Docs: docs/08 §2 (panel, tab list at l.56-57).

**W7 Variables, staged changes and build settings.** D122, migrations 2027_03_07. Changes the protocol (`hasDefault`
on env references): the only WS in wave 2 running `make gen-protocol`.
- Items: U02c, U20, U32 (dialog and content), U33, U34.
- Owns: `features/variables/**`, `features/staged-changes/**`, `features/service-settings/{variables-section,build-section,detected-plan}.tsx`,
  `components/patterns/unsaved-bar.tsx`, `service-staged-bar.tsx`, `pages/projects/changes.tsx`, `promote.tsx`,
  `app/Http/Controllers/StagedChanges/StagedChangesController.php`, `app/Data/Canvas/DetectedPlanData.php`, the env
  reference scanner in `daemon/internal/build/**` (only that file set).
- References: Vercel [add variable](https://mobbin.com/flows/71dc5ac0-12ea-4c92-8815-c6377d06b62a), Railway
  [variables](https://mobbin.com/flows/84014461-526a-4c41-89a9-f211c4606508), v0
  [add variable](https://mobbin.com/flows/bcd5fa9e-a262-45b5-ab5f-311441925b47), AWS Amplify
  [verify detected](https://mobbin.com/screens/4e197c45-1b5a-46e6-a886-ecc0ac8baaaf).
- Acceptance: stock Laravel build settings show one summary card with Required: none; adding `STRIPE_SECRET_KEY`
  defaults to Secret; pasted value with a trailing newline warns; review sheet with More options and a reason beside a
  disabled Apply; promote page with field diff; "Not live yet" after a failed apply. Go tests for `hasDefault` across
  PHP, JS, Python, Ruby fixtures; Pest for the toast copy and DetectedPlanData filtering.
- Docs: docs/06 §2-3 (variables UI), docs/04 §3 (plan warnings), docs/03 (protocol field).

**W8 Servers, instance settings and vocabulary.** D123, migrations 2027_03_08. Changes server status labels (the only
WS in wave 2 running `make gen-types`).
- Items: U21 (servers and instance pages), U36, U37, U47 in its files.
- Owns: `pages/servers/**` except `create.tsx`/`enrollment.tsx`, `features/servers/**` except `add-server*`,
  `app/Queries/Servers/**`, `app/Enums/ServerStatus.php` labels, `pages/settings/{network,system,updates,registry,dashboard-domain,move,instance-security}.tsx`
  and their `features/*` parts.
- References: Supabase [fact tiles that say what is missing](https://mobbin.com/screens/59920623-3a94-4343-b192-ca168e9eb900),
  Render [metrics with event timeline](https://mobbin.com/screens/50504a21-dc6e-4450-a235-ce809c9d3355), Postman
  [resource usage](https://mobbin.com/screens/36c098cb-d4a0-4511-8b97-c71cb378ace2), Cloudflare
  [tunnel waiting state](https://mobbin.com/flows/6975b64d-4b04-4522-86ac-7977e0fc14eb).
- Acceptance: grep shows no "edge", "runtime", "Unreachable" or "down" in server UI strings outside code identifiers;
  screenshots of Servers, Overview (online, offline 26 days, revoked), Network tab, Settings → Network/System/Updates;
  the same disk value on every surface of one server (Vitest on `format.ts`). Pest for the glance peers fix.
- Docs: docs/08 §4 (servers) and §16 (instance settings), design-system §3.3.

### Wave 3 (remaining P1 and P2)

**W9 Team settings, backups and notifications.** D124, migrations 2027_03_09.
- Items: U38, U39, U40, U48 (empty snapshot rule), U62, U70.
- Owns: `pages/settings/{backups,git,team,notifications,api-tokens,robot-tokens,ai-agents,dockerfile-generation,registries}.tsx`,
  `features/backups/**`, `features/git/**`, `features/alerts/**`, `features/account/**` token parts,
  `app/Enums/Alerts/**`, alert delivery and channel models, backup run verification, `app/Http/Controllers/Settings/**`
  for those pages, docs/16 §1 (tokens page).
- References: Customer.io [invite with role descriptions](https://mobbin.com/flows/b9a3df57-713b-49a4-8a48-ff447a311cdd),
  fal [notification matrix](https://mobbin.com/screens/c3ced450-957e-4255-aa9e-a6f99cd2bae8), incident.io
  [urgency split](https://mobbin.com/screens/995b1f09-bf60-4b5d-8cb5-e8c92d9ffd41), Better Stack
  [test alert](https://mobbin.com/flows/7f5901aa-8c56-4b09-9e88-05bc78d58f15), Neon
  [restore success](https://mobbin.com/flows/5e8b3a4a-5792-41cd-ae25-a5a5e0b00f17).
- Acceptance: Backups with 10 problems shows them grouped first and healthy projects collapsed; one Tokens & CLI page
  with redirects from the three old URLs; "Send a test" result inline; a Slack-style webhook receives
  `deployment.live` (Pest with a fake channel); an empty dump fails the run (Pest); deploy hook policy matrix and
  rate limit test.
- Docs: docs/14 §3, docs/15 §3 (events), docs/16 §1, docs/08 settings sections.

**W10 Observe, security and Activity.** D125, no migrations expected (2027_03_10 reserved).
- Items: U22 (Activity), U41 (Activity part), U42, U43.
- Owns: `pages/{logs,analytics,activity,trace}.tsx`, `pages/projects/{logs,analytics,activity}.tsx`,
  `features/{logs,log-explorer,analytics,metrics,request-trace,activity}/**`, `pages/security/**`,
  `features/security/**`, `app/Queries/TeamActivity.php`, the log line tagging in its query layer.
- References: Railway [log explorer](https://mobbin.com/screens/5d1a18b8-0500-44cb-81fc-377da4307131), Laravel Cloud
  [metrics](https://mobbin.com/screens/b1cd2fc4-7079-4628-a8fd-8afe228908ce), Cloudflare
  [observability summary](https://mobbin.com/screens/ad394819-f3c4-4409-96cc-540329602310), Better Stack
  [search history](https://mobbin.com/screens/21b8ee15-e585-4b94-a276-d10532eae129).
- Acceptance: a FrankenPHP app's runtime log opens without web-server warnings and shows them on toggle; Analytics on
  5 requests shows "Too few requests"; Activity with 51 open alerts shows the pinned group; finding detail with a
  generated title and How to fix; phone logs with levels. Pest for the minimum-sample rule and the title generator.
- Docs: docs/15 §2 (logs), docs/22 §5 (finding page), docs/23 (ray paste copy), docs/08 §12.

**W11 Domains and routing.** D126 (domain UX, redirects), D127 (paths, headers, second port), D128 (environment
protection and webhook exceptions); migrations 2027_03_11. Changes the protocol (route types).
- Items: U44, U45, U60, U64, U66, U67, U68, U72.
- Owns: `features/service-settings/domains-section.tsx`, `features/domains/**`, `app/Models/Domain.php`,
  `app/Data/Domains/**`, `app/Support/Ingress/**`, `app/Actions/Domains/**`, `daemon/internal/ingress/**`,
  `deploy/images/caddy/lrwake/pages.go`, protocol ingress types, docs/05.
- References: Mintlify [custom domain](https://mobbin.com/flows/0d93a267-d24d-4395-9c09-1ad50171817d), Canva
  [syncing expectation](https://mobbin.com/flows/d31fac4d-9bb1-42f2-83a9-14bc10dd912e), Hashnode
  [apex + www](https://mobbin.com/flows/6de89dd4-d3a8-49d0-9ce6-4a8560fb05ce), Vercel
  [TXT not found](https://mobbin.com/screens/50f72208-2525-4367-9875-bd455dcc71be), Tally
  [verifying row](https://mobbin.com/flows/1c80b812-54b6-45ff-bbc1-fbd5b699b1a4), Render
  [cold start page](https://mobbin.com/flows/a973640e-c916-499d-80c8-6b21d77918cf).
- Acceptance: Caddy golden-file tests for redirect, path, header, target-port and protection routes; grammar tests on
  both sides (dashboard Pest, daemon Go) with the deny-list; integration (`ITEST=w11`) for a redirect domain and an
  `/api` path on a dind edge; screenshots of the domain dialog (apex + www choice, waiting, mismatch sentence) and an
  edge 502 page with a reference.
- Docs: docs/05 §3-4, docs/09 (new header/redirect rules), site `projects/domains-and-tls.mdx`.

**W12 Runtime and build capabilities.** D129 (any public registry), D130 (shm, tmpfs, user), D131 (cron run now,
timeout, macros), D132 (no-cache rebuild, build target, Postgres flavours); migrations 2027_03_12. Changes the
protocol (deploy and build fields).
- Items: U61, U63, U65, U69, U71, U73.
- Owns: `app/Support/Images/**`, `app/Actions/Registry/**`, `app/Data/Services/{BuildSettings,ScheduleSettings}.php`
  and the new `DeploySettings` fields (after W3), `app/Support/Cron/**`, `ConfiguredImages`, the schedule and deploy
  settings sections' new controls (after W6), `daemon/internal/{build,docker,cron,policy}/**` for these fields,
  `features/templates/**` only for the Postgres flavour tile, docs/04, docs/17.
- References: Render [instance type cards](https://mobbin.com/flows/bfdfb26f-c824-492d-9cc2-2a30d7e57865).
- Acceptance: `lscr.io/linuxserver/nginx` deploys without a credential (integration); a private-network registry host
  is refused; Puppeteer PDF fixture works with `shmSizeMb: 256`; guard refuses a value above the memory cap (Go test);
  Run now runs the cron argv once and appears in its history; `@daily` parses identically in PHP and Go from one
  fixture list; Rebuild without cache shows no cache import in the build log.
- Docs: docs/04 §5 (registries), §8 (settings), docs/09 R35 guard fields, docs/17 (compose mapping).

### Order and conflicts

- Wave 1 runs W1-W4 together. W4 commits primitives and the words table before anything else; W1-W3 use
  `useDocsUrl` directly where W4's `LearnMore` isn't merged yet.
- W4 edits `project-top-bar.tsx`, `CanvasGraph.php`, `service-panel.tsx`, `git-connection-card.tsx` and
  `pages/settings/git.tsx` only in wave 1; W5, W6 and W9 own them afterwards.
- Generated files: wave 1 only W3 runs `gen-types`; wave 2 only W8 runs `gen-types` and only W7 runs `gen-protocol`;
  wave 3 W11 and W12 both change the protocol, so they merge one after the other and the second regenerates
  (`make gen-protocol`, commit `protocol/schema/v1` and `site/public/schema` together).
- W6 adds the Variables tab rendering `variables-section.tsx` unchanged; W7 changes its content. No shared file.
- W12 adds controls to `schedule-section.tsx` and `deploy-section.tsx` after W6 has merged, and fields to
  `DeploySettings` after W3.
- docs/08 is shared: each WS edits only the sections named above. docs/README rows go at their reserved number.
- Reserved and unused: D133-D135 for follow-ups found during implementation.

## 4. Not doing, on purpose

| Request | Why not | Instead |
|---|---|---|
| Public database ports | R27: databases are never on the internet | Temporary remote access (D61), "Not reachable from the internet" shown as a feature |
| Bind mounts / host paths from the UI | R4, R23: host paths are never user input | Volumes, SFTP (D67), archive import (D55); host folders only via a future docs/09 amendment (P3) |
| Privileged, host network/PID, Docker socket, devices, capabilities, sysctls | R23, R35, docs/01 non-goals | Better refusal notes naming the built-in replacement (R6 A14) |
| Raw Caddy/Traefik config | Rule 1 and typed state (R2) | Typed redirect, path, header and protection fields (W11) |
| Shell strings in commands, cron or health checks | Rule 1 (no shell) | argv only; the browser splits words and refuses pipes (D105) |
| SSH or "run a command on the host" for OS updates or reboots | Rule 2, docs/01 non-goals | A read-only reboot/security-update signal later (P3) |
| Silent sudo re-exec in the installer | The installer asks before changing anything outside its folder | Show `\| sudo sh`; non-root stops with the exact command (U01) |
| Shared password for staging protection | Weak, no audit | Team sign-in or share links via forwardAuth (U64) |
| Hiding the single point of failure | docs/02 §5 | Calm rows on Servers, Domains, Settings → Network (U08) |
| Activity in place of Logs in the phone bar | D114 chose daily use | Open-alert count on More (U41) |
| Remembering the last panel tab | Rejected in D74's round (docs/08 l.57) | Node hover icons and ⌘K open a tab directly |
| Showing secret values in ⌘K, MCP or notifications | Rule 4 | Names only; values stay masked |
| User-chosen names on the host for redirects, routes or hooks | Rule 5 | Generated ids; user text is display-only and validated by grammar on both sides |
| Comments on previews, CDN, edge functions | Not worth it for 1-2 server users; docs/01 non-goals | Link the preview from the PR; document "put Cloudflare in front" |
</content>
</invoke>
