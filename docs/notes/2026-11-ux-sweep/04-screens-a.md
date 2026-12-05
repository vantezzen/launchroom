# UX sweep R4: screen audit, area A (projects, canvas, service panel, deployments)

Scope: auth and first run, Get started, Projects, new project / templates / Compose import, project canvas, Add sheet,
service panel with every tab and settings page, deployment detail, project Deployments / Logs / Analytics / Previews /
Activity / Settings, Compare & promote, staged changes, domains, variables.

Method: routes from `dashboard/routes/{web,projects,deployments,previews,environments,blueprints,commands}.php`, pages from
`resources/js/pages`, code from `resources/js/features`. Screenshots taken in the dev stack on 2026-11-21 with Playwright
(desktop 1440x900 full page, phone 390x844, light), all in `dev/screenshots/ux-sweep/r4/` (git-ignored):
`desk-*`/`phone-*` (pass 1), `tall-*` (service panel at 1440x2600 so the panel's own scroll area is visible),
`nc-*` (newcomer@example.test, a team owner with no servers and no projects), `desk-import-step`, `desk-template-*`,
`desk-review-sheet`, `crop/*` (cuts of long pages). Scripts: `shoot.py`, `shoot2.py`, `shoot3.py`, `crop.py` beside them.

Builds on `docs/notes/2026-11-ux-round/{projects,canvas,deploys}.md`. Already built since then and not repeated here:
recent-activity sort and list view (PRJ-2), "Other ways to start" footer (PRJ-4), empty project card with "+" (PRJ-8),
field-level diff in the review sheet (CNV-2), node change counts "1 setting" / "2 variables" (CNV-5), Add menu
descriptions (CNV-13), scaling presets (CNV-11), Simple | Cron schedule builder (CNV-12), Save and apply / Save for later
(CNV-1, partly: see S-17), minimap removed (CNV-8), starter templates (PRJ-3a).

Ratings: U = usability, C = clarity, V = visual design, 1 (poor) to 5 (excellent). Frequency: how often a typical
one-or-two-server user opens it.

---

## 1. Inventory

| # | Screen | Route / trigger | Page or feature file | Who, how often | U | C | V |
|---|---|---|---|---|---|---|---|
| A1 | Sign in | `/login` | `pages/auth/login.tsx` | everyone, weekly | 5 | 5 | 5 |
| A2 | Two-factor code | `/two-factor-challenge` | `pages/auth/two-factor-challenge.tsx` | 2FA users, each sign-in | 4 | 5 | 5 |
| A3 | Forgot / reset password | `/forgot-password`, `/reset-password/{t}` | `pages/auth/{forgot,reset}-password.tsx` | rare | 5 | 5 | 5 |
| A4 | Setup (owner account) | `/setup?token=` | `pages/setup.tsx` | owner, once | 4 | 4 | 5 |
| A5 | Invitation | `/invitations/{token}` | `pages/invitations/show.tsx` | new members, once | 3 | 4 | 5 |
| B1 | Get started | `/onboarding` | `pages/onboarding.tsx` | instance owner, first days | 4 | 4 | 4 |
| B2 | Projects | `/projects` | `pages/projects/index.tsx` | everyone, daily | 3 | 3 | 3 |
| B3 | New project | `/projects/new` | `pages/projects/new.tsx`, `features/new-project/*` | weekly | 4 | 4 | 4 |
| B4 | Import confirm ("We looked at…") | `/projects/new` after picking a repo | `pages/projects/new.tsx` | weekly | 4 | 4 | 4 |
| B5 | Templates gallery + sheet | `/projects/new/templates` | `pages/projects/templates.tsx`, `features/templates/*` | monthly | 3 | 3 | 4 |
| B6 | Compose import | `/projects/new/compose` | `pages/projects/new-compose.tsx` | rare | 4 | 3 | 4 |
| C1 | Project canvas | `/p/{p}/{env}` | `pages/projects/canvas.tsx`, `features/canvas/*` | daily | 4 | 3 | 4 |
| C2 | Project top bar (switchers, tabs, badges) | every project page | `features/projects/project-top-bar.tsx` | daily | 3 | 2 | 3 |
| C3 | Canvas toolbar | canvas bottom | `features/canvas/canvas-toolbar.tsx`, `features/staged-changes/staged-changes-pill.tsx` | daily | 3 | 3 | 3 |
| C4 | Add sheet | toolbar Add, `?add=1` | `features/add-service/add-service-sheet.tsx` | weekly | 4 | 4 | 3 |
| C5 | Canvas on phone (list) | `/p/{p}/{env}` < sm | `features/canvas/canvas-list.tsx` | occasional | 4 | 4 | 4 |
| D1 | Panel header | any `/s/{svc}/…` | `features/service-panel/service-panel.tsx`, `service-controls.tsx` | daily | 3 | 2 | 3 |
| D2 | Panel: Deployments | `/s/{svc}/deployments` | `features/service-panel/*`, `features/deployments/*` | daily | 4 | 4 | 4 |
| D3 | Panel: Logs | `/s/{svc}/logs` | `features/logs/*` | daily | 4 | 3 | 4 |
| D4 | Panel: Commands | `/s/{svc}/commands` | `features/commands/*` | weekly | 5 | 5 | 4 |
| D5 | Panel: Console | `/s/{svc}/console` | `features/service-panel` + console | rare | 3 | 3 | 4 |
| D6 | Panel: Data (databases) | `/s/{db}/data` | data feature | weekly | 3 | 3 | 3 |
| D7 | Panel: Analytics | tab is a link to the project Analytics page | `service-panel.tsx` | weekly | 3 | 3 | n/a |
| E1 | Settings: General overview | `/s/{svc}/settings/general` | `general-section.tsx` | weekly | 5 | 4 | 5 |
| E2 | Settings: Source | `…/settings/source` | `source-section.tsx` | rare | 3 | 3 | 4 |
| E3 | Settings: Variables | `…/settings/variables` | `variables-section.tsx` | weekly | 4 | 4 | 4 |
| E4 | Settings: Build | `…/settings/build` | `build-section.tsx`, `detected-plan.tsx` | monthly | 2 | 2 | 2 |
| E5 | Settings: Deploy | `…/settings/deploy` | `deploy-section.tsx` | monthly | 4 | 4 | 4 |
| E6 | Settings: Schedule (cron) | `…/settings/schedule` | `schedule-section.tsx`, `schedule-builder.tsx` | monthly | 4 | 4 | 5 |
| E7 | Settings: Domains | `…/settings/domains` | `domains-section.tsx` | monthly | 4 | 3 | 4 |
| E8 | Settings: Private network | `…/settings/networking` | `networking-section.tsx` | rare | 5 | 4 | 5 |
| E9 | Settings: Web firewall | `…/settings/firewall` | `firewall-section.tsx` | rare | 5 | 4 | 5 |
| E10 | Settings: Scaling | `…/settings/scaling` | `scaling-section.tsx`, `scaling-visuals.tsx` | monthly | 4 | 4 | 5 |
| E11 | Settings: Hibernation | `…/settings/hibernation` | `hibernation-section.tsx` | rare | 3 | 2 | 4 |
| E12 | Settings: Volumes | `…/settings/volumes` | `volumes-section.tsx` | rare | 4 | 5 | 4 |
| E13 | Settings: Backups (databases) | `…/settings/backups` | `backups-section.tsx` | weekly | 4 | 4 | 4 |
| E14 | Settings: Advanced | `…/settings/advanced` | `advanced-section.tsx` | rare | 3 | 3 | 3 |
| E15 | Settings: Danger zone | `…/settings/danger` | `danger-zone.tsx` | rare | 5 | 4 | 5 |
| F1 | Deployment detail | `/p/{p}/{env}/d/{dpl}` | `pages/projects/deployments/show.tsx` | daily | 3 | 3 | 4 |
| F2 | Project Deployments | `/p/{p}/deployments` | `pages/projects/deployments/index.tsx` | weekly | 3 | 3 | 3 |
| F3 | Project Logs | `/p/{p}/{env}/logs` | `pages/projects/logs.tsx` | weekly | 4 | 3 | 4 |
| F4 | Project Analytics (Traffic, Resources) | `/p/{p}/{env}/analytics[/resources]` | `pages/projects/analytics.tsx` | weekly | 4 | 3 | 4 |
| F5 | Previews | `/p/{p}/previews` | `pages/projects/previews.tsx` | weekly | 4 | 4 | 4 |
| F6 | Project Activity | `/p/{p}/activity` | `pages/projects/activity.tsx` | rare | 3 | 3 | 3 |
| F7 | Project Settings (General, Environments, Previews, Config file, Logs, Danger) | `/p/{p}/settings/{section}` | `pages/projects/settings.tsx` | monthly | 4 | 4 | 4 |
| G1 | Staged changes sheet | toolbar / header "Review & apply" | `staged-changes-sheet.tsx` | weekly | 4 | 4 | 4 |
| G2 | Staged changes page | `/p/{p}/{env}/changes` | `pages/projects/changes.tsx` | rare | 3 | 3 | 3 |
| G3 | Compare & promote | `/p/{p}/promote` | `pages/projects/promote.tsx` | rare | 2 | 2 | 3 |
| G4 | Unsaved / staged floating bars | settings pages | `components/patterns/unsaved-bar.tsx`, `service-staged-bar.tsx` | weekly | 4 | 3 | 4 |
| H1 | Error pages in this area (404/403) | any bad link | `pages/errors/show.tsx` | rare | 4 | 4 | 5 |

---

## 2. Findings per screen

### A1 Sign in (`desk-login.png`, `phone-login.png`)
Calm, one column, passkey first when the browser supports it, "Accounts are invite-only" footnote. Nothing to change.

### A2 Two-factor code (`dev/screenshots/ux-round/after/two-factor-light.png`, code)
- The 6-digit OTP does not submit on the sixth digit (`two-factor-challenge.tsx`, `onChange` only sets state). Every
  authenticator-app sign-in needs an extra click. Submit when `value.length === OTP_MAX_LENGTH`.

### A3 Forgot / reset password (`desk-forgot.png`)
Good. No findings.

### A4 Setup (`dev/screenshots/ux-round/before/setup-light.png`, `pages/setup.tsx`)
- Password rules are only passed as the browser `passwordrules` attribute (`setup.tsx`, `passwordRules`); the user sees
  no requirement until submit fails. Add one hint line under Password ("At least 12 characters", from the same rule).
- `/setup` after setup is a 404 "This page doesn't exist" (`desk-setup.png`). Someone re-opening the installer's link
  should read "launchroom is already set up. Sign in." instead of a typo message.

### A5 Invitation (`dev/screenshots/v2/ws4/invitation-light.png`, `pages/invitations/show.tsx`)
- Existing account: "You already have an account. Sign in, then open this link again." (`show.tsx:70`). Send them to
  sign-in with the invitation as the intended URL so they land back here and only press Join.
- Expired, revoked or used token: controller `abort_if(... , 404)` gives the generic "This page doesn't exist". Render a
  dedicated state: "This invitation has expired or was already used. Ask {inviter} for a new one."

### B1 Get started (`desk-onboarding.png`, `phone-onboarding.png`, `nc-desk-onboarding.png`)
- Instance-owner only (`Gate::authorize('manageInstance')`, `OnboardingController.php:48`). A team owner on a team with
  no servers (`nc-*`) gets nothing: Get started is a 403 page, and Projects/New project never mention that the team
  has no server to deploy to (see B2/B3). This is the biggest first-run gap in area A.
- Skipped rows read as states, not actions: "Your apps use a free address for now" + "Skipped" chip. On phone the title
  truncates ("Your apps use a free ad…"). Title the row by the action ("Use your own domain"), with the current state as
  the line under it.
- "What's next" holds a single card ("Find anything with Ctrl K"). Either add the two or three real next steps (custom
  domain, backups off this server, invite a teammate) or drop the heading.

### B2 Projects (`crop/desk-projects-0.png`, `crop/desk-projects-5200.png`, `crop/phone-projects-0.png`, `nc-desk-projects.png`)
- **"Needs you 68" is an inbox above the projects.** Five failure rows plus "Show 63 more" push the grid below the fold
  at 1440x900. The same failures repeat on each card ("1 service failed", "X failed to deploy", "See why"). Cap the
  section at 3 rows, collapse the rest into one summary row ("63 more in Activity"), and drop items older than 7 days or
  belonging to projects untouched for weeks.
- **Cards say the same thing three times.** Card header "1 service failed", line "laravel13-react failed to deploy See
  why", then the domain, then "postgres deployed 16h". Keep one status line (icon + word + "See why") and one fact line.
- Project names truncate first ("apps-turbo-…", "apps-laravel13-reac…") because the status phrase on the right takes the
  width. Let the name wrap to two lines or move status under the name.
- The card footer's tiny deploy bar chart and the environment word ("production") have no label or tooltip.
- "App updates" (5 apps with newer versions) sits under 42 cards at the very bottom (`desk-projects-5200`). Nobody scrolls
  there. Move it into "Needs you" as one row ("5 apps have updates") or a badge on the affected cards.
- 90 px empty gap between Needs you and Recent deployments, and again before the grid (`crop/desk-projects-0.png`).
- Phone: search, sort + view toggle and New project stack on three rows (`crop/phone-projects-0.png`). Put New project
  in the header row as an icon button and sort/view behind one control.
- Empty state for a team with no servers (`nc-desk-projects.png`): "No projects yet / Paste a Git URL or pick a template"
  with New project as primary. It should say the team has no server yet and lead to Add server first (or explain that an
  instance owner manages servers).

### B3 New project (`desk-new.png`, `phone-new.png`, `nc-desk-new.png`)
- Good: URL field first, repositories and templates side by side, other ways in the footer, first-run GitHub card.
- No-server team (`nc-desk-new.png`): nothing warns that there is nowhere to deploy. No string for this exists in
  `features/new-project`, `pages/projects/new.tsx`. Show a callout above the URL field: "This team has no server yet.
  Add a server" with the button, and disable "Create and deploy" with that reason.
- Phone: repository rows have no Import button and no chevron (`phone-new.png`); tapping the row works but nothing says so.
  Add a chevron.
- Sub-tabs "New project / Templates / Compose file" exist on the Templates and Compose pages but not on New project
  itself (`desk-templates.png`, `desk-compose.png` vs `desk-new.png`). Either the three pages share the tabs or none do.

### B4 Import confirm (`desk-import-step.png`)
- Clear: detected app with logo, service name, the database the code asks for preselected, one summary line before
  "Create and deploy".
- Six database tiles are shown even though the app asked for PostgreSQL and it is already selected. Show the selected
  one plus "Use a different database" to reveal the others; the full grid reads like a required decision.
- Port 3000 is a static label next to Service name with no way to change it here and no hint it was detected.

### B5 Templates gallery and sheet (`crop/desk-templates-0.png`, `desk-template-sheet.png`, `desk-template-umami.png`)
- **Stack template sheet opens with both buttons disabled and no reason** (`desk-template-sheet.png`): "Start from the
  Laravel starter" is a row you must click, not a default. Preselect the starter when no repository is chosen, so
  "Create and deploy" is live; show "Needs a repository" only when the user switched to their own repo and left it empty.
- "Resources: CPU 5, Memory 2.5 GB, Volumes 2" with the caption "Limits per service" contradicts itself: the numbers are
  totals. Say "Total for all 5 services" and show per-service values on hover.
- Footer "Built from your code" while the starter is selected is wrong or unclear.
- Umami description puts default credentials in body text ("Sign in with admin / umami the first time"). Make it a
  callout with copy buttons and a "change it after first sign-in" line, shown again on the first-live screen.
- Gallery: ten category chips plus a "Search" chip next to the search field (`crop/desk-templates-0.png`); the "Search"
  category reads like a button. Rename the category ("Site search"). "versitygw" is a project name a non-expert won't
  know; title it "S3 storage (versitygw)".
- Card footers "4 services, 4 CPUs, 2.0 GB, 2 volumes" are reservations, not requirements; a newcomer reads "needs 4
  CPUs". Use "Uses up to …" wording and flag when it is larger than the biggest server.

### B6 Compose import (`desk-compose.png`)
- "Values for ${…}" is shell jargon for a non-expert. Rename "Settings your file asks for" and list the detected names
  once a file is pasted.
- Empty textarea has no visible next step until a file is pasted; "Try an example" is a quiet text button. Make it the
  outline button beside Upload so the page has an obvious first action.

### C1 Project canvas (`desk-canvas.png`, `desk-canvas-acme.png`, `desk-canvas-jobs.png`)
- Nodes are good spec sheets now (status + age, change count, domain, memory sparkline, server).
- Group frames add a labelled box per role ("Public 1", "Data 1", "App 1") even with one service in it. The "App" label
  on the mailer image and on a cron (`desk-canvas-jobs.png`) means "not public", which nobody would guess. Rename to
  "Internal", and hide the frame when a group has one node (keep the small heading only).
- The node chip "Vulnerability +1" in red (`desk-canvas.png`) names a different thing than the panel ("Action needed 5",
  `desk-svc-deployments.png`) and Activity ("Security updates needed for github.com/dunglas/frankenphp", `desk-p-activity.png`).
  One name, one count everywhere: "5 security updates".
- Node footer "control plane" is the server name in dev; on a user's box it is fine, but the word "control plane" as a
  default server name is jargon. The installer's first server should default to the hostname.
- Broken references (`desk-p-changes.png`: `web.ANALYTICS_URL` points at a missing service) are not shown on the web
  node; the user only learns about it after pressing Review & apply. Mark the node ("1 broken reference").

### C2 Project top bar (`desk-canvas-acme.png`, `desk-p-changes.png`, `crop/phone-deploy-fail-0.png`)
- **Collision at 1440 px**: on acme-store the project and environment names truncate to "acme-…" and "produ…", and the
  "Settings" tab overlaps the "Single point of failure" text (`desk-canvas-acme.png`) or the "4 changes" pill
  (`desk-p-changes.png`). The attention phrase ("3 services need attention"), six tabs, the badge and the pill compete
  for one row. Drop the attention phrase when the badge or pill is shown, or move tabs to a second row below 1600 px.
- **"Single point of failure" is on every project page** (`project-top-bar.tsx:83-130`) in amber for every one-server
  setup. For the target user (1–2 servers, single server is normal) this is a permanent warning they can't act on and it
  reads as "something is broken". Show it once as a dismissible hint in project settings or on Servers, or in neutral grey
  wording "Runs on one server", never amber in the global bar.
- The staged pill moves: bottom toolbar on the canvas, top right on every other project page (`desk-p-deployments.png`).
  Fine as a pattern, but the header variant drops the "Single point of failure" text to an icon, so the same badge
  changes shape per page.
- Phone: names truncate to "firs…" / "pro…" plus an unlabelled ✕ and ⚠ (`crop/phone-deploy-fail-0.png`). Give the
  project name the full first line and the environment the second.

### C3 Canvas toolbar (`desk-canvas.png`, `desk-svc-deployments.png`)
- With the service panel open the toolbar is squeezed under it: "Add" is cut to "dd", "Ctrl K" and "1 change" wrap onto
  two lines and "Review & apply" is clipped (`desk-svc-deployments.png` bottom left). Hide the toolbar (or shrink it to the
  pill) while a panel is open; the panel header already has Review & apply.
- Fit, auto-layout and map are three icon-only buttons; a tooltip exists on hover only. "Ctrl K" in the toolbar
  duplicates the sidebar Search.

### C4 Add sheet (`desk-canvas-add.png`)
- Six big cards with one line each, half of each card empty. Title "Add to the canvas" uses our internal word; "Add a
  service" matches the phone button ("Add a service", `phone-canvas.png`).
- "GitHub repository" is the first card, but any public Git URL works (B3 hint says GitLab, Codeberg, own server). Title
  it "Git repository" with the GitHub/GitLab marks.
- Compact the cards into two columns of equal rows (icon, title, line), like the "Server certificates" cards in
  instance security.

### D1 Panel header (`desk-svc-deployments.png`, `tall-db-data.png`, `phone-svc-deployments.png`)
- Four status signals in the header: "Live 16h", "Changed", "Action needed 5", and a black "Review & apply" button, plus
  the canvas pill behind it. "Action needed 5" does not say what kind of action. Use "5 security updates" and link it.
- Primary button changes per service: "Review & apply" (staged), "Redeploy" (postgres). OK, but when there are staged
  changes the header button and the floating bar inside settings (`desk-set-general.png`, "1 change … Review Discard
  Apply") are both visible. CNV-3 is still open: one home per view.
- Phone: tabs overflow and "Settings" is cut to "Setti" with Analytics hidden, no fade or scroll cue
  (`phone-svc-deployments.png`). Add an edge fade and scroll the active tab into view.
- The Analytics tab is an outbound link (`↗`) that leaves the panel for the project page. A tab that navigates away is
  surprising; render it as a link in the panel's `…` menu or show the service's chart inside the panel.

### D2 Deployments tab (`desk-svc-deployments.png`)
- Clear: step pills with durations, View logs, Redeploy. With one deployment the rest of the panel is empty; a quiet
  "Older deployments appear here" line would explain the space.
- Title "Configuration change" says what triggered it, not what happened. Lead with the outcome and the change ("Live:
  1 variable changed").

### D3 Logs tab (`desk-svc-logs.png`, `phone-p-logs.png`)
- Good: search with example query, time range, histogram with deploy marker.
- Proxy internals dominate the runtime log of a Laravel app ("Caddyfile input is not formatted; run 'caddy fmt
  --overwrite'", "HTTP/3 skipped because it requires TLS", "admin endpoint disabled"). These warnings come from the
  FrankenPHP image and alarm a non-expert. Tag lines from the runtime wrapper as "web server" and hide warnings from it by
  default behind a "Show web server messages" toggle.
- Live and download are an icon + word and an icon-only button; download needs a label or tooltip text.

### D4 Commands tab (`desk-svc-commands.png`)
Best screen in the panel: plain-language titles, the real command under each, "Changes data" warnings, runs in a fresh
container. No findings beyond: the free-form input's grey "Run" button looks disabled when it is merely empty.

### D5 Console tab (`desk-svc-console.png`)
- "Automatic" dropdown has no label; it picks a replica. Label it "Replica".
- Copy "Opens a shell in one replica's container as the container's user" is accurate but dense. "Opens a terminal inside
  your running app. Closes after 15 minutes idle."

### D6 Data tab (`tall-db-data.png`)
- One card, then an empty panel. "Temporary access" does not say what it gives (a connection string for a desktop
  client). Rename "Connect from your computer" with a one-line description.

### E1 General overview (`desk-set-general.png`, `phone-set-general.png`)
- Good: four summary cards that link to their pages. "Slug" is jargon; call it "Internal name".
- **Phone overflow**: the cards run past the right edge, the domain text and card borders are cut
  (`phone-set-general.png`). The panel's settings column needs `min-w-0` on the card grid (horizontal page scroll at 390 px).

### E2 Source (`desk-set-source.png`)
- The source card shows the repo with two pill chips (branch, root) and no way to change the repository or open it on the
  host. Add "Change repository" and an outbound link.
- "Deploys from — From the environment: main" + "Override" toggle exposes the environment/service inheritance model on the
  first row. Show "Branch main" with an Edit button; explain inheritance only in the editor.
- "Root directory … Set when the service was added" is read-only with no explanation of how to change it.

### E3 Variables (`tall-set-variables.png`, `desk-set-variables.png`)
- **Blank panel while the tab's code loads**: `service-panel.tsx:404` wraps the lazy tabs in `<Suspense fallback={null}>`,
  so on a cold load the whole Settings tab (sidebar included) is white for seconds (`desk-set-variables.png`, taken after
  2.5 s). Use the panel skeleton as fallback.
- Toolbar "Raw .env / Import .env / Add variable" is good; "Paste a .env anywhere on this page" is a great hint.
- `DATABASE_URL` shows `${{postgres.DATABASE_URL}}` then the resolved value: good. The two tiny icons after the key
  (link, plug) have no visible meaning; give them tooltips or a word ("from postgres").

### E4 Build (`tall-set-build.png`, `desk-set-build.png`)
- **The worst info-dump in area A.** Under the detected card, a warning list prints one row per missing variable: about
  90 rows for a stock Laravel app ("APP_DEBUG is referenced in your code but not set. Add it under Variables.", …
  "MEMCACHED_HOST …", "PAPERTRAIL_PORT …"). Source: `build-section.tsx:361-388` maps every `plan.missingVariables` entry
  to a sentence. Almost all are framework config keys with defaults, so the warning is also wrong.
  Change: one summary card, "Your code reads 92 settings that aren't set. Most have defaults." with three groups as
  chips (Required: none; Common: APP_NAME, APP_URL, MAIL_*; Optional: the rest, collapsed), and an "Add the common ones"
  action that opens Variables with the keys prefilled. Filter framework keys with defaults on the detection side.
- Detected chips "composer, Node 24.22.2, from railpack default, port 8080": "from railpack default" is builder jargon.
  Say "Node version: default".

### E5 Deploy (`desk-set-deploy.png`)
- Good use of Detected + Override. The health-check timing visual is clear. "Release command" placeholder shows a
  migrate command as if set; make sure placeholder vs value is distinguishable (grey vs black).

### E6 Schedule (`crop/tall-cron-schedule-0.png`)
- Strong: summary "Every weekday at 03:30", next run, presets, Simple | Cron, next runs in both time zones.
- The frequency select says "Every day" while the weekday chips mark M–F and the summary says "Every weekday": the select
  should switch to "Weekdays" (or "Custom days") when chips differ from all seven.
- Time shows "03:30 AM" in the field and "03:30" (24 h) everywhere else on the page. Use one format.

### E7 Domains (`desk-set-domains.png`)
- "0 of 1 live" in the header while the Traffic step says "Served by control plane" in green and the browser shows the
  site: the count means "HTTPS valid", say that ("HTTPS pending for 1 domain").
- "Renewal overdue" in amber next to "Expires in 4 hours": for a generated `.localhost` dev domain that's fine, but the
  pair needs a next step ("launchroom retries every hour. Retry now").
- The long domain wraps to two lines and the copy button drops to its own line under it. Truncate in the middle and keep
  copy inline.
- "Edge server" section: "Give a second server the edge role" is the same high-availability nudge as the top-bar badge.
  Fine here (this is where it belongs), remove it from the global bar (C2).

### E8 Private network, E9 Web firewall (`desk-set-networking.png`, `desk-set-firewall.png`)
- Both follow the good pattern (diagram, three picture cards). Firewall: "Stricter rules — Default" select under Advanced
  could be the same three-card pattern if it has three levels.

### E10 Scaling (`tall-set-scaling.png`, `phone-set-scaling.png`)
- Strong: server pictures with free capacity, presets, sliders, Spread/Pack cards.
- Grammar bug: "1 replica don't fit" (`scaling-section.tsx:518`, phone shot). Use `doesn't` for one.
- "Limits of other services add up to 30 cores and 16 GB" on a 12-core box worries a newcomer. Add "That's normal:
  services rarely use their full limit."
- "Required labels" and "Production servers 2 of 2 allow it" are fleet concepts for a one-server user; collapse "Where it
  may run" when there is one eligible server.

### E11 Hibernation (`tall-set-hibernation.png`)
- Picture cards are right. But the two "On" options are greyed without saying they are unavailable, and the reason
  ("reachable over the private network between your servers … Redeploy once it runs on one server only") appears twice:
  as a banner and as the red row in Checks. Show it once, on the cards: "Not available: another service talks to it
  directly" with "Why?" expanding the explanation. The copy itself needs rewriting for a non-expert.

### E12 Volumes, E15 Danger zone (`crop/tall-set-volumes-150.png`, `crop/tall-set-danger-150.png`)
- Volumes empty state is a model empty state. Danger zone is clear. Danger zone subtitle "These changes are staged and
  apply with the next deploy" should say whether Remove is reversible before applying (it is: Discard).

### E13 Backups (`crop/tall-db-backups-150.png`)
- Good summary card. "Keeps 7 daily, 4 weekly, 3 mon…" truncates; let it wrap. "Daily at 04:11 UTC" next to the snapshot
  "04:11 AM" (local): label the time zone on both or neither.
- "Dev S3 (versitygw)" is the storage name; fine.

### E14 Advanced (`tall-set-advanced.png`)
- Capabilities with Linux names (CHOWN, DAC_OVERRIDE) are appropriately hidden under Advanced, with plain titles. The
  Identifiers / Runtime / Containers blocks (eight copyable ids) are support data; collapse them into one "Details for
  support" disclosure so the page opens on things a user changes.

### F1 Deployment detail (`desk-deploy-ok.png`, `desk-deploy-fail.png`, `crop/phone-deploy-fail-0.png`)
- Page title is the trigger ("Configuration change", "Redeploy"), not the outcome. Title with the result: "Live on
  control plane" / "Failed at Build", trigger as the subtitle.
- Failed deploy: the error text is shown three times (red card, step summary row, expanded step) and in mono in the card.
  The message names a fix location as plain text "(Settings → Scaling)"; make it a button "Open Scaling". Show it once in
  the card and keep the step row short.
- "Built on: Reused image" on a deploy that failed at Build contradicts itself.
- "Since this deploy": "Error rate –" with "80.0% the hour before" and "p95 latency" — a five-request dev app shows a
  scary 80 %. Hide percentages under a minimum request count ("Too few requests to compare") and rename p95 to
  "Slow requests (p95)".
- Runtime logs inside Steps print raw JSON lines and PHP stack traces at full width (`desk-deploy-ok.png`, lines
  3113-3149). For a successful deploy, collapse Runtime logs by default; Build and Health check carry the story.
- Previous/next deployment arrows (top right) have no label.

### F2 Project Deployments (`desk-p-deployments.png`)
- Each deploy is a card with a header row and one service row, even for single-service deploys, so five deploys take the
  full screen. Merge into one row when the group has one service.
- The "D" avatar and the thin bar before the duration are unexplained (bar = duration vs typical?). Add a tooltip or drop
  the bar.
- "Configuration change" titles hide what changed; show the first change ("APP_KEY changed").

### F3 Project Logs (`desk-p-logs.png`)
- "Paste a ray" (`command-palette.tsx:815`, logs toolbar) is internal jargon for request tracing. Call it "Trace a
  request" with a one-line tooltip "Paste a request id from a response header".
- Same proxy-noise issue as D3.

### F4 Project Analytics (`desk-p-analytics.png`, `desk-p-resources.png`)
- Good tiles and charts. Server errors "80.0%" in red on 5 requests (same minimum-sample rule as F1). Table headers "4xx",
  "5xx" need words ("Not found etc.", "Server errors").
- A deploy toast from another project ("node-js-getting-started failed to deploy") covers the Referrers block
  (`desk-p-analytics.png`). Toasts for other projects should go to Activity, not float on this project's pages.

### F5 Previews (`desk-p-previews.png`)
- Clear card with Wake now and Open preview. One card leaves the right half empty; fine.

### F6 Project Activity (`desk-p-activity.png`)
- Not in the project tabs; reachable only via ⌘K or links. Grouping is inconsistent: some days group by actor ("UI Owner
  in apps-laravel13-react"), others list rows flat. Security row "github.com/dunglas/frankenphp UNKNOWN" leaks a raw
  version string.

### F7 Project Settings (`desk-pset-general.png`, `desk-pset-environments.png`, `desk-pset-config-file.png`)
- Clean. Two pages repeat the page title as the first section title ("Environments" / "All environments", "Config file"
  / "Config file"). Drop the duplicate.

### G1 Staged changes sheet (`desk-review-sheet.png`)
- Field-level rows are in. The broken-reference banner names the variable but has no "Fix" link to Variables with the row
  focused; Apply is disabled with the reason far above it. Put "Fix the broken reference first" next to the disabled
  button and link the variable.
- "Stage without routing traffic" is an expert option shown as an unchecked checkbox above the primary action; move it
  into a "More options" disclosure.

### G2 Staged changes page (`desk-p-changes.png`)
- "Discard all" appears per service and globally with the same words. Per service: "Discard web's changes".
- History "Revert to this" is great.

### G3 Compare & promote (`desk-p-promote.png`)
- **Raw JSON in the diff**: "Deploy triggers" conflict shows `{"branch":null,"checksTimeoutMinutes":30,…}` for staging,
  production and "was". The field-level diff from G1 (`value-diff.ts`) should be reused here.
- Header says "1 change in staging that isn't in production" while the side panel says "0 changes to production" with
  both buttons disabled and no reason. Explain: "The only difference is environment-specific and isn't promoted."
- "~", "+", "−" glyphs without words in the counters.

### G4 Floating bars (`desk-set-general.png`)
- Bar "1 change | laravel13-react will rebuild | Review Discard Apply" is good copy. It still covers the last settings
  row and the settings sidebar's last items (Danger zone hidden in `desk-set-source.png`); CNV-4 is still open.
- `volumes-section.tsx:447` and `source-section.tsx:169` still say "Save for next deploy" while every other section uses
  the Save and apply / Save for later control (`section.tsx:319`). Move both onto the shared control.

---

## 3. Patterns across area A

1. **The same signal has four names.** Vulnerabilities: "Vulnerability +1" (node), "Action needed 5" (panel), "Security
   updates needed" (Activity), "Security 6" (sidebar). Failures: card header, card line, Needs-you row. Pick one noun and
   one count per signal.
2. **Lists of facts where a summary + drill-down would do**: Build warnings (E4), Needs you (B2), Advanced identifiers
   (E14), runtime logs in deploy steps (F1). Pattern to apply: a summary card with a count and the top 3, the rest behind
   one disclosure. The Server certificates cards and the Hibernation picture cards are the in-house models.
3. **Expert words in default views**: slug, edge, single point of failure, p95, 4xx/5xx, railpack, ray, control plane,
   `${…}`. Each needs either a plain word or a tooltip.
4. **Disabled primary buttons without a reason beside them**: template sheet (B5), promote (G3), review sheet (G1).
5. **Width collisions** at the common 1440 px: project top bar (C2), toolbar under the panel (C3), phone settings overflow
   (E1), phone tab overflow (D1).
6. **No-server state is unhandled** in Projects, New project and Get started for a team owner (B1–B3).

---

## 4. Top 20 improvements in area A, ranked by impact on a non-expert

| Rank | Change | Screens | Files | Effort |
|---|---|---|---|---|
| 1 | Replace the ~90-row missing-variable list with a summary card (count, Common vs Optional groups, "Add the common ones"), and stop flagging framework keys that have defaults | E4 | `features/service-settings/build-section.tsx:361-388`, plan detection (`missingVariables`) | M |
| 2 | Handle "this team has no server": callout + Add server on Projects empty state and New project, Create and deploy disabled with that reason; Get started for team owners or a redirect instead of 403 | B1, B2, B3 | `pages/projects/index.tsx`, `pages/projects/new.tsx`, `Instance/OnboardingController.php` | M |
| 3 | Take "Single point of failure" out of the global project bar (one-server is normal); keep it on Domains → Edge server and Servers as a neutral hint | C2, E7 | `features/projects/project-top-bar.tsx:83-130` | S |
| 4 | Fix project top bar collisions at 1440 px (names truncated, Settings overlapping the badge/pill) | C2 | `project-top-bar.tsx` | S |
| 5 | Cap "Needs you" at 3 rows plus one summary row; stop repeating the same failure on the card; move App updates into it | B2 | `pages/projects/index.tsx` (`NeedsYou`, `Card`) | M |
| 6 | Template sheet: preselect the starter so Create and deploy is enabled; fix "Limits per service" totals and "Built from your code" | B5 | `features/templates/template-setup.tsx`, `repository-field.tsx` | S |
| 7 | One name and count for security signals on node, panel, Activity, sidebar ("5 security updates") | C1, D1, F6 | `features/canvas/service-node.tsx`, `features/service-panel/panel-signals.ts:48` | S |
| 8 | Deployment detail: title by outcome, error shown once with a button to the fix location, no "Reused image" on a failed build, collapse runtime logs on success | F1 | `pages/projects/deployments/show.tsx` | M |
| 9 | Hide or shrink the canvas toolbar while the service panel is open (clipped "dd", wrapped "Ctrl K", cut "Review & apply") | C3 | `features/canvas/canvas-toolbar.tsx`, `service-canvas.tsx` | S |
| 10 | Panel Suspense fallback: show a skeleton instead of a blank panel while lazy tabs load | E3, all tabs | `features/service-panel/service-panel.tsx:404` | S |
| 11 | Phone: fix horizontal overflow in the settings column and the cut-off panel tabs (fade + scroll active tab into view) | E1, D1 | `features/service-settings/settings-tab.tsx`, `general-section.tsx`, `service-panel.tsx` | S |
| 12 | Minimum-sample rule for error rates and latency ("Too few requests to compare"); words for 4xx/5xx and p95 | F1, F4 | `pages/projects/deployments/show.tsx`, `features/analytics/*` | S |
| 13 | Compare & promote: reuse the field-level diff instead of JSON, explain why 0 changes are promotable, give reasons on disabled buttons | G3 | `pages/projects/promote.tsx`, `features/staged-changes/value-diff.ts` | M |
| 14 | Hide web-server (Caddy/FrankenPHP) internal warnings from runtime logs by default | D3, F3, F1 | log entry rendering in `features/logs/*` | M |
| 15 | Broken references: mark the node on the canvas, link "Fix" to the variable row, reason beside disabled Apply | C1, G1 | `service-node.tsx`, `staged-changes-sheet.tsx` | S |
| 16 | Hibernation: one unavailable reason on the cards in plain words, not a banner plus a red check row | E11 | `hibernation-section.tsx` | S |
| 17 | Move Volumes and Source onto the shared Save and apply / Save for later control; reserve space under floating bars | G4, E2, E12 | `volumes-section.tsx:447`, `source-section.tsx:169`, `components/patterns/unsaved-bar.tsx` | S |
| 18 | Invitations: return to the invite after sign-in; a real "expired or used" state instead of 404; `/setup` after setup says "already set up" | A4, A5 | `pages/invitations/show.tsx:70`, `InvitationAcceptanceController`, `SetupController` | S |
| 19 | Jargon pass in this area: "Paste a ray" → "Trace a request", "Slug" → "Internal name", "App" group → "Internal", "Values for ${…}" → "Settings your file asks for", "from railpack default", "Temporary access" → "Connect from your computer", "Add to the canvas" → "Add a service", "GitHub repository" → "Git repository" | F3, E1, C1, B6, E4, D6, C4 | `command-palette.tsx:815`, `general-section.tsx`, `features/canvas/groups.ts`, `new-compose.tsx`, `build-section.tsx`, data tab, `add-service-sheet.tsx` | S |
| 20 | Small correctness/polish: "1 replica don't fit" grammar (`scaling-section.tsx:518`), OTP auto-submit, schedule select vs weekday chips, 12 h vs 24 h, backups UTC vs local, duplicate page/section titles in project settings, phone repo rows without a chevron | E10, A2, E6, E13, F7, B3 | as listed | S |
</content>
</invoke>
