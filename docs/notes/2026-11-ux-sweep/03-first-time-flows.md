# R3: First-time flows, walked as a newcomer (2026-11-21)

Pass R3 of the UX sweep (brief: scratchpad `sweep-brief.md`). Persona: someone who has deployed to a SaaS platform once,
can follow a copy-paste terminal command, and has never run a server. Walked in the dev stack (dashboard
`localhost:8000`, owner `intf-owner@example.test`, team "Dev's team") with Playwright; screenshots are in
`dev/screenshots/ux-sweep/r3/` (git-ignored; names below without the folder). The installer and setup screen were read
in code (`deploy/install/install.sh`, `dashboard/resources/js/pages/setup.tsx`), because the dev instance already has
an owner.

Builds on the November UX round (`docs/notes/2026-11-ux-round/`, D87). Things that round fixed and that held up here:
the import plan page, the add-database sheet, the domain dialog with live DNS check, the rollback dialog, the
"what happens" review sheet, the add-server wizard. Still open from that round: copy that explains *why* on errors
without an action (DPL-), and the onboarding order (PRJ-).

Left behind in dev: project `r3-first-app` (Express app + Postgres, domain `www.r3-example.com` waiting for DNS), member
`r3-newbie@example.test` (Developer). The server enrollment I created was removed.

Severity: **S1** a newcomer gets stuck or loses trust, **S2** clear friction or confusion, **S3** polish.

---

## 1. Flow list

Priority: **P0** every newcomer does it in the first hour; **P1** first week; **P2** later or for some users.
"Walked" = walked in the browser (section 2); "Read" = reviewed in code or docs only.

| # | Flow | Priority | Walked |
|---|---|---|---|
| 1 | Rent a VPS and SSH in (before launchroom) | P0 | Read (docs) |
| 2 | Install launchroom on the VPS | P0 | Read |
| 3 | Open the setup link, create the owner account | P0 | Read |
| 4 | Follow Get started (server, GitHub, address, first app, backup) | P0 | Yes |
| 5 | Deploy a public GitHub repository by URL | P0 | Yes |
| 6 | Deploy a repository from a connected GitHub account | P0 | Partly (GitHub not connectable in dev) |
| 7 | Deploy from a template (Umami, n8n, Ghost …) | P0 | Yes (up to the sheet) |
| 8 | Deploy a Docker image (nginx, a vendor image) | P0 | Yes |
| 9 | Watch the first deploy, see it live, open the URL | P0 | Yes |
| 10 | Find the app's address later | P0 | Yes |
| 11 | Add environment variables | P0 | Yes |
| 12 | Add a secret (API key) | P0 | Yes |
| 13 | Import a .env file | P1 | Read |
| 14 | Add a database and connect it to the app | P0 | Yes |
| 15 | Deploy fails during build: understand and fix | P0 | Yes (existing failures) |
| 16 | App crashes after deploy: read logs | P0 | Yes |
| 17 | Deploy fails before build (no room, wrong platform) | P1 | Yes (hit it live) |
| 18 | Add a custom domain | P0 | Yes |
| 19 | Set a platform domain for all apps | P1 | Read (onboarding step) |
| 20 | Roll back to the previous version | P1 | Yes |
| 21 | Redeploy / restart a service | P1 | Yes |
| 22 | Push to the branch and see it deploy | P1 | No (needs GitHub webhook) |
| 23 | Turn on pull-request previews | P1 | Yes |
| 24 | Invite a teammate; teammate accepts | P1 | Yes (both sides) |
| 25 | Change a teammate's role / remove them | P2 | Read |
| 26 | Turn on backups (S3) for launchroom itself | P1 | Yes (page) |
| 27 | Back up a database now; restore a snapshot | P1 | Yes (page) |
| 28 | Import data into a database | P2 | Read |
| 29 | Add a second server (more room, or a home build box) | P1 | Yes |
| 30 | Remove a server | P2 | Yes (pending one) |
| 31 | Update launchroom | P1 | Yes (page) |
| 32 | Move launchroom to another server | P2 | Yes (page) |
| 33 | Restore after the server died (`--restore`) | P2 | Read |
| 34 | Check security findings, update a vulnerable package | P1 | Yes (page) |
| 35 | Web firewall on/off, false positive exception | P2 | Read |
| 36 | Hibernate an idle app | P1 | Yes |
| 37 | Scale up (more memory, more replicas) | P2 | Read |
| 38 | Run a one-off command (migrations, artisan, rails c) | P1 | Read |
| 39 | Open a database's data browser | P2 | Read |
| 40 | Add a cron job | P2 | Read |
| 41 | Add a worker for a queue | P2 | Read |
| 42 | Use the CLI from a laptop | P2 | Read |
| 43 | Connect an AI coding agent (MCP) | P2 | Yes (page) |
| 44 | Deploy from CI | P2 | Read |
| 45 | Staging environment, compare and promote | P2 | Read |
| 46 | Search anything with Ctrl K | P1 | Yes |
| 47 | Read the team activity feed / alerts | P1 | Read |
| 48 | Set up notifications (email, Slack) | P1 | Read |
| 49 | Look at request analytics | P2 | Read |
| 50 | Change the dashboard domain | P2 | Read |
| 51 | Enable two-factor | P1 | Read |
| 52 | Delete a project | P2 | Read |
| 53 | Migrate from another platform | P1 | Read (docs) |
| 54 | Private registry image | P2 | Read |
| 55 | Uninstall launchroom | P2 | Read |
| 56 | The dashboard is down: what now | P2 | Read (docs) |

---

## 2. Walked flows

### F1. Rent a VPS and install (terminal), flows 1–2

Read as a newcomer: `site/content/docs/getting-started/install.mdx`, `deploy/install/install.sh` (prompts, `die`
messages, `finish()` at 1277–1312).

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Find a server | Install doc starts at "On the server". Requirements table: Linux, Docker 24, 2 vCPU / 2 GB, ports 80/443 | Nothing on renting a VPS, picking a size, or SSHing in. The target user stops before the first command | S1 | A "Before you start" box: a 2 vCPU / 4 GB VPS from any provider, Ubuntu 24.04, `ssh root@<ip>`. Link from the site's home CTA |
| Run the one-liner | `curl -fsSL https://launchroom.vantezzen.io/install \| sh` | Run as the default `ubuntu` user: Docker is missing, installing it "needs root" (`install.sh:301`), stop. Then after install as root: "Your user can't use it yet: run 'sudo usermod -aG docker …', log out and back in" (`install.sh:321`). The design gallery's move command uses `\| sudo sh` (`move-states.tsx:24`), the docs do not | S1 | Document `\| sudo sh` as the default command, or re-exec with sudo when not root, after asking |
| Prompts | Docker install `[Y/n]`, inotify limits, AppArmor "user namespaces for launchroom's build container", 2 GB swap | Four kernel/OS words the user can't judge. Defaults are right (Enter = yes) but nothing says "the default is safe, press Enter" | S2 | Prefix the first prompt with one line: "launchroom asks before it changes anything outside its folder. Enter accepts the recommended choice." |
| Wait | `say` lines: "downloading the release bundle", "bundle signature verified: …", "creating keys", "starting the control plane (first start runs database migrations)", "handing the dashboard its first mesh key", "starting the local launchroomd" | Jargon (control plane, mesh key, launchroomd, migrations) and no step count or time estimate; a 3–5 minute silent pull looks hung | S2 | Number the steps ("3/6 Starting launchroom, this takes 2–4 minutes") and keep internal words in a `--verbose` mode |
| Finish | Dashboard URL, one-time setup link (60 min), "Back up $DIR/.env and data/keys/ now: they decrypt every secret", helper commands list | The scariest line has no how. A newcomer doesn't know how to copy files off a server | S2 | Say "Get started sets up an off-server backup that covers these" and drop the imperative, or give the `scp` line |
| Open the link | `https://<ip>.sslip.io/setup?token=…` | First HTTPS certificate may still be issuing; no note what to do on a certificate warning | S3 | Print "If the page shows a certificate warning, wait a minute and reload" |

### F2. Create the owner, Get started (flows 3–4). Screens: `01-onboarding.png`; code `pages/setup.tsx`, `pages/onboarding.tsx`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Setup | "Your launchroom is installed." with the server device; name, email, password | Good. Token field only when the link token is wrong | – | – |
| Get started order | server → **Connect GitHub** → **address (DNS)** → first app → backup (`onboarding.tsx:101–533`) | The quickest win (deploy something on the free sslip address) is step 4 behind a GitHub App manifest flow and a DNS step. A newcomer meets "create a GitHub App" and "wildcard A record" before seeing anything run | S1 | Order: server → first app (public URL or template) → make it yours (GitHub, domain) → backup. The docs (`first-deploy.mdx`) follow the same order and should change with it |
| Done state | "Your launchroom is ready. 3 of 5 done, 2 optional left" while the team selector says "2 servers down" (`01-onboarding.png`) | "Ready" next to a red "2 servers down" | S3 | Let the hero reflect open server problems |
| Skipped GitHub | "Connect GitHub / Skipped" card | Fine | – | – |

### F3. Deploy a public repository by URL (flows 5, 9, 10). Screens `02`, `04`, `10`, `12`, `13`, `14-*`, `15`, `17`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| New project | "Deploy something new": URL field, Your repositories, 6 templates, "Other ways to start: Blank canvas, Compose file" (`02-new-project.png`) | Clean. No "Docker image" here (see F5) | S2 | – |
| Paste an `http://` git URL | "Use the https:// address of the repository." | Fine | – | – |
| Analyse | ~4 s, then "We looked at node-js-getting-started. We found 1 app." Express, npm, Node 22, port 3000, a database grid (`12-plan.png`, `04-import-url.png`) | No visible progress while analysing (the page just waits). Six database tiles shown even when the app asks for none | S3 | A one-line "Reading package.json…" state; collapse the grid under "Add a database" when none is detected |
| Variables at import | `.env.example: N variables` is a count only (`pages/projects/new.tsx:334–348`) | Can't fill them here. The only route is "Create without deploying", then Settings → Variables. Missing variables are the most common first-deploy failure (see F6) | S1 | List the `.env.example` keys as inputs on this page (values optional, secrets marked), like the template sheet's generated `APP_SECRET` |
| Create and deploy | Canvas with one card "Queued → Building now", toast "r3-first-app is deploying." with a green check, second toast "Deploying … Building" (`13-after-create.png`, `14-deploying-40s.png`) | Card says "Building · now" for 50 s, no log or step progress on the canvas; the success-check icon on a "deploying" toast reads as done. (The first-live card that fixes this shows only for the instance's first app.) | S2 | Show build steps and the last log line on the card (or the first-live card for every first deploy of a project) |
| Live | "Live · now", toast "node-js-getting-started is live · Open" (`15-canvas-after.png`). App answered at the edge | Good | – | – |
| Top bar | "⚠ Single point of failure" on every project page (`16-spof.png`) | Shown as soon as a team has >1 server (`app/Queries/EdgeOverview.php:45`), e.g. after adding a home build box. Popover: "edge role", "health-checked DNS or a floating IP". Alarming and unactionable for the target user | S2 | Move to the Servers page as a calm tip; never in the project top bar |
| Service panel | Deployments tab: "Configuration change · Live · d33649d", 4 green steps (`17-service-panel.png`) | First deploy titled "Configuration change"; public-URL repos show no commit message | S2 | "First deploy" for the first one; fetch the commit subject on clone |
| Find the address | Header link, card, Settings → General → Domains | After adding a custom domain, header and card show the **unverified** custom domain instead of the working generated one (`43-domain-records.png`, `56-db-after.png`) | S2 | Show the first *live* domain; pending ones only in Domains |

### F4. Add variables and a secret, apply (flows 11–12). Screens `21`, `22`, `23`, `25`, `26`, `27`, `28`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Find variables | Service panel tabs: Deployments, Logs, Commands, Console, Settings, Analytics. Variables is under Settings → Build & deploy → Variables | Two levels deep for the most common day-1 task | S2 | Make Variables a panel tab (Railway and Vercel both do) |
| Add variable dialog | Key; Value with placeholder `Value, ${{service.KEY}} or ${{ secret(32) }}`; Type "Config: readable by members"; Environments; "Available at: Automatic: runtime, unless the key is a known build variable" (`22-add-variable.png`) | Five decisions and template syntax for "KEY=value". `API_KEY` stays "Config" (no secret suggestion by name) (`23-var-type.png`) | S2 | Key + value + a "Secret" switch, auto-on for `*_KEY`, `*_SECRET`, `*_TOKEN`, `PASSWORD`; Environments and "Available at" under "More options" |
| Staged | Row "New (staged)", bottom bar "1 change · will restart · Review · Discard · Apply", toast "GREETING added. Deploy to apply it." (`25-var-added.png`) | The toast covers the **Apply** button. Three verbs for one action: Deploy (header), Apply (bar), "Deploy to apply" (toast) | S1 | Toasts must not overlap the staged bar (offset above it); one verb |
| Review sheet | "1 staged change … variable GREETING added", optional message, "Stage without routing traffic" checkbox (`26-review.png`) | Blue-green staging option shown to everyone on every apply | S3 | Under "More options" |
| Apply | Env switcher flips to "production ○ Not deployed" while queued (`27-apply-click.png`); toast "Revision 2 applied. Deploying 1 service." | The app is live; "Not deployed" is wrong and frightening. "Revision" is jargon | S2 | Keep "Live" with a deploying spinner; toast "Applying 1 change" |
| Result | **Failed** in 0 s: "There isn't enough free memory for this service right now. A replica needs about 128 MB, and the most any server has left is 126 MB. Stop services you don't need or add a server, then deploy again." (`28-failed-list.png`) | Adding one variable to a running 1-replica app failed because the rolling deploy needs room for a second copy. Variables page then shows GREETING without "staged", as if in effect. No button; "stop services you don't need" with no list of what uses memory. On a 2 GB VPS this is a likely first-week dead end | S1 | (a) for a 1-replica service with no room, fall back to stop-then-start after asking ("Apply with a few seconds of downtime"); (b) a "See what uses memory" link to the server page; (c) mark variables "not live yet" while the last deploy failed |
| Retry | A later apply succeeded (memory had freed up) | Intermittent: a user can't tell why it works now | – | – |

### F5. Deploy a Docker image (flow 8). Screens `70`, `71`, `73`, `50`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| New project | Paste `nginx:alpine` in the only field | "That doesn't look like a repository URL, for example github.com/owner/app." Dead end on the main entry point (`70-new-image-enter.png`) | S1 | Recognise image references and offer "Deploy the image nginx:alpine"; add "Docker image" to "Other ways to start" |
| Real path | Blank canvas → Add → "Docker image" (`50-add-menu.png`) | Discoverable only if you know to start blank | S2 | As above |
| Dialog | Image, Service name (filled "nginx"), Port "Leave empty for a background process" (`73-image-typed.png`) | Port stays empty for nginx (no EXPOSE detection). Left empty, a web server becomes a background process with no URL | S2 | Read the image's exposed port; default to it and say where it came from |

### F6. A deploy fails: build error, crash, platform (flows 15–17). Screens `31`, `32`, `33`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Project card | "1 service failed · See why" (home) | Good | – | – |
| Missing variable (Rails) | "Configuration error: rails8-new needs RAILS_MASTER_KEY (… Paste the contents of config/master.key.). Add it as a secret variable, then deploy again." in monospace; filler "Fix the configuration named in the message and deploy again."; "Stopped at Build" while the Build step reads "Done" (`31-build-failed.png`) | Clear cause, but no button: the user must find Settings → Variables. Found after a 3m41s build. Header/step contradiction | S1 | Inline "Add RAILS_MASTER_KEY" field with Save and redeploy; plan-time check that asks for it before building (the planner already knows) |
| Wrong platform | "No online build server can build for linux/arm64 … restrict the service … (Settings → Scaling)." (`33-unplannable.png`) | Text names the place but doesn't link it | S2 | Link the named setting |
| Crash / not running | Status "Not running · waiting for control plane 27d ago", "Action needed 38" pill, "See why" opens runtime logs that say "node-hello listening on :3000" (`32-crash-logs.png`) | "See why" lands on logs that don't say why; status jargon ("control plane"); "Action needed 38" unexplained (it is vulnerabilities); log rows show times without dates across several days | S1 | "See why" opens an explanation card like the deployment one; plain status ("Its server is offline"); date separators in logs; label the pill "38 vulnerabilities" |
| Docs | `projects/debug-a-failed-deploy.mdx`, `troubleshooting/builds.mdx`, `troubleshooting/health-checks.mdx` (placement_error) exist | None of these failure screens links them (UI docs links: 13 call sites, none in deployments, variables, logs; `grep useDocsUrl`) | S2 | "Learn more" on each failure class to its troubleshooting anchor |

### F7. Add a database and connect it (flow 14). Screens `51`, `52`, `53`, `54`, `56`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Add → Database | Engine tiles, Version "PostgreSQL 18 recommended", name `postgres`, "Connect it to…" with the app preselected (`52-add-db-pg.png`) | Very good. Doesn't say which variable the app gets | S3 | "node-js-getting-started gets DATABASE_URL" under the chip |
| Staged | Toast "postgres added and connected. Deploy to start it."; bar "3 changes in 2 services" | Fine | – | – |
| Review | "connection variable DATABASE_URL added … new database service" (`54`) | Clear | – | – |
| Result | Canvas: Public group (app), Data group (postgres "Running · No backup yet"), edge label "TABASE_" clipped between groups (`56-db-after.png`) | Clipped label; "No backup yet" isn't a link to turn backups on | S3 | Keep edge labels inside the gap or as a chip; link "No backup yet" to Backups |
| Backups page | "No backup yet · Daily at 06:09 UTC · Back up now · Stored in Dev S3" (`101-db-backups.png`) | Good once instance backups exist. On a fresh install without storage this is where users learn they need S3 | – | – |

### F8. Custom domain (flow 18). Screens `40`–`43`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Domains page | Generated domain card with DNS → HTTPS → Traffic; "Renewal overdue, expires in 12 hours" on the generated name (dev artefact) | – | – | – |
| Add domain | One field; live hint "A subdomain: one A record at your DNS provider is enough." | Good | – | – |
| Records | "Point your DNS here": A, Name `www.r3-example.com`, Value IP, "Not found yet", re-check every 20 s, Cloudflare note (`43-domain-records.png`) | Most DNS panels want the host part (`www`) in Name and append the zone; pasting the full name gives `www.r3-example.com.r3-example.com`. No link to the domains doc | S2 | Show Name as `www` with "(or the full name, depending on your provider)"; "Learn more" to `projects/domains-and-tls` |

### F9. Roll back (flow 20). Screens `60`, `61`, `62`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Find it | Project → Deployments list; every entry "Configuration change"; statuses Live / Failed / **Superseded**; rollback under each row's ⋯ (`60`, `61`) | Rollback hidden in a menu; titles don't say what changed; "Superseded" is jargon | S2 | "Roll back" as a visible action on the previous live row; titles from the change ("GREETING added", commit subject); "Replaced" |
| Dialog | "Roll back node-js-getting-started to d33649d? … image and configuration … Database migrations are not reverted. In production, new pushes stop going live until you resume auto-deploy." (`62-rollback-dialog.png`) | Good. Doesn't list which variables go away (here GREETING and DATABASE_URL would vanish) | S2 | Show the config diff (the review sheet already renders one) |

### F10. Previews (flow 23). Screens `72`, `74`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Previews tab | "Off for this project … Preview settings" | Fine | – | – |
| Settings | 16 settings on one page (which PRs, branches, label, running at once, inactivity, hibernation ×3, forks, access ×2, databases, bypass secret) while the main switch is off (`74-preview-settings.png`) | Info-dump for a switch that is off. The project comes from a public URL (no webhooks) and the page doesn't say previews need GitHub connected | S1 | One card: "Previews need GitHub connected → Connect"; once on, show 2–3 decisions with good defaults, rest under "Advanced" |

### F11. Invite a teammate (flow 24). Screens `80`, `88`, `89`, `90`; email from Mailpit

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Members | Email, role select with descriptions, Send invite; member list; "Console recording" below (`80-team.png`) | Good | – | – |
| Email | Subject "You've been invited to Dev's team on launchroom"; body "# Hello!", "Accept invitation: <link>", Laravel boilerplate "If you're having trouble clicking…", "© 2026 launchroom" | Doesn't say what launchroom is, the role, or who to ask; a raw markdown "# Hello!" header in the text part | S3 | Name the role and one sentence about what they can do |
| Accept | "Join Dev's team · Mara Lindqvist invited r3-newbie@… · Developer: Deploys and edits projects", name, password ×2 (`89-invite-accept.png`) | Clean | – | – |
| Landing | Straight into the full projects list (`90-member-landing.png`) | No welcome or pointer for a new member | S3 | One-time "Welcome to Dev's team" card with 2–3 starting points |

### F12. Add a second server (flow 29). Screens `05`, `81`, `81b`, `81c`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Servers page | Hero with load, "2 network issues", "All public traffic goes through one server…", "launchroom can't manage the private network right now", server cards, topology diagram (`05-servers.png`) | Dense; several warnings without priority | S2 | Covered by the screens pass; one "needs you" summary first |
| Wizard | 1 What is it (Cloud server, Dedicated, Home, Mac, Small board) → 2 What it does (Run apps / Serve traffic / Build with hints) → 3 Connect (one command, "Waiting for your server…") (`81*.png`) | Very good. Command runs with `\| sh` (same sudo issue as F1); dev shows `http://localhost:8000` | S3 | `\| sudo sh` |

### F13. Updates, move, backups, security, AI agents (flows 26, 31, 32, 34, 43). Screens `82`–`86`

| Flow | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Backups | "10 items need you. postgres, timescale, postgres, mongodb, Postgres, orders-db, …" then a long list (`82-backups.png`) | A sentence of 10 names, several identical; no project shown | S2 | Group by project; one row per problem with its fix |
| Updates | "Not checked for updates yet", Check now, servers with "Update available", channel, auto-install | Clear | – | – |
| Move | 3-step checklist with ready/note rows (`84-move.png`) | Good; long but it is a rare, high-stakes flow | – | – |
| Security | "6 things to fix … 2,506 worth knowing", CVSS numbers, "Known exploited since Oct 27", GHSA ids (`86-security.png`) | Numbers and ids first; a newcomer can't tell whether their app is at risk | S2 | Lead with "Your apps: 2 need an update" per project |
| AI agents | 3 steps: install CLI, `launchroom login --abilities …`, editor tabs with the MCP command (`85-ai-agents.png`) | Good | – | – |

### F14. Git connections after a public-URL import (flow 5 follow-up). Screen `87b-git-hostkey.png`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Settings → Git | Each HTTPS public repo (heroku, vercel, laravel-demo) shows "⚠ Host key changed: builds wait for you" and a primary **Continue setup** button | Bug: `git-connection-card.tsx:37–45` flags every `git` connection without confirmed host keys, which HTTPS connections never have. The deploy worked; the page says builds are blocked and asks to continue a setup that doesn't exist | S1 | Only show the host-key state for SSH URLs; HTTPS public repos read "Checking for pushes every minute" |

### F15. Template (flow 7). Screen `100-template-umami.png`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Sheet | Description with first login (admin / umami), "What you get" mini canvas, APP_SECRET generated, Resources CPU 2 / Memory 1 GB / Volumes 1, project name, optional domain, import hint | Strong. Doesn't say whether 1 GB fits on the server (F4 shows it may not) | S2 | "Fits on control plane (2.1 GB free)" or a warning before deploying |

### F16. Hibernation (flow 36). Screen `102-hibernation.png`

| Step | What the user sees | Friction | Sev | Suggestion |
|---|---|---|---|---|
| Service → Settings → Hibernation | Three preview tiles (Off / wake screen / requests wait), Hibernate after, Checks list with Passes/Note | Good. Hidden in Settings; the memory failure in F4 never points here | S3 | Link hibernation from the out-of-memory explanation |

### F17. Ctrl K for intents (flow 46). Screens `110`, `111`

| Query | Result | Friction | Sev | Suggestion |
|---|---|---|---|---|
| "env vars" | ~40 rows "Variables of postgres", "Variables of web" … without project names | Can't tell which postgres | S2 | Show the project beside each row; current project first |
| "rollback" | Fuzzy unrelated rows (Redeploy uvicorn-dockerfile …) | No "Roll back" command | S2 | Add rollback; synonyms |
| "custom domain" | "Nothing found." | – | S2 | Synonyms (domain, DNS, env, secrets) and a docs search fallback |

### Docs findability

Every walked flow has a site page (`site/content/docs/…`: first-deploy, variables, domains-and-tls, managed-databases,
debug-a-failed-deploy, rollback, previews, teams-and-roles, add-a-server, backups, updates, move-to-a-new-server,
hibernation, ai-agents). Gaps:

- No page for "deploy a Docker image" (only mentions in `projects/canvas-and-services.mdx`, `getting-started/concepts.mdx`).
- No "get a server" prerequisite before `getting-started/install.mdx`.
- The out-of-memory placement failure is only in `troubleshooting/health-checks.mdx` under `placement_error`, not where
  users look (deploy failures).
- The UI links docs from 13 places (`useDocsUrl` users: servers hints, git, network, registry, dashboard domain,
  commands, AI agents, config file, DNS check, security how-it-works). None from New project, Variables, deployment
  failures, Logs, Previews, Backups, Rollback, Team, Updates or Hibernation. The sidebar "Docs ↗" is the only route.

---

## 3. Top 25 frictions, ranked

Ranked by how likely a newcomer hits it and whether they can recover alone.

| # | Friction | Flow | Sev | Fix in one line |
|---|---|---|---|---|
| 1 | Install one-liner without `sudo` fails for non-root users and the docker-group dance follows | F1 | S1 | `\| sudo sh` everywhere, or re-exec with sudo |
| 2 | No "get a server first" guidance before the install command | F1 | S1 | Short prerequisite box with VPS size, OS and `ssh` |
| 3 | Adding a variable to a running app fails with "not enough free memory" on a small server; no fallback, no list of memory users, variable looks applied | F4 | S1 | Ask to apply with brief downtime; link memory users; mark config not live |
| 4 | Pasting a Docker image on New project is rejected as a bad repository URL | F5 | S1 | Detect image refs; add "Docker image" to start options |
| 5 | Settings → Git says "Host key changed: builds wait for you" for every HTTPS public repo (bug) | F14 | S1 | Host-key state only for SSH connections |
| 6 | Get started puts GitHub App creation and wildcard DNS before the first deploy | F2 | S1 | First app right after the server |
| 7 | `.env.example` variables only counted at import; required ones discovered after a full build | F3, F6 | S1 | Inputs for detected keys on the plan page; plan-time required-variable check |
| 8 | Failure cards name the fix (add RAILS_MASTER_KEY, Settings → Scaling) without a button or link | F6 | S1 | Inline field / deep link per failure class |
| 9 | "See why" for a not-running service opens logs that don't explain anything; status "waiting for control plane" | F6 | S1 | Explanation card in plain words before the logs |
| 10 | Toast covers the staged bar's Apply button | F4 | S1 | Lift toasts above the bar |
| 11 | Preview settings show 16 options while off, and don't say previews need GitHub | F10 | S1 | Gate on GitHub; progressive settings |
| 12 | Variables live two levels deep (Settings → Variables) | F4 | S2 | Variables as a panel tab |
| 13 | Add-variable dialog asks five things and shows template syntax; `API_KEY` defaults to readable config | F4 | S2 | Key, value, secret switch (auto by name); rest under More options |
| 14 | Environment shows "Not deployed" while a live app redeploys; "Revision 2 applied" | F4 | S2 | Keep Live + spinner; plain toast |
| 15 | Three verbs (Deploy / Apply / "Deploy to apply") for one action | F4 | S2 | One verb |
| 16 | Card and header show an unverified custom domain instead of the working address | F3, F8 | S2 | First live domain wins |
| 17 | "Single point of failure" in every project top bar once a team has two servers | F3 | S2 | Move to Servers as a tip |
| 18 | Every deployment is "Configuration change"; first deploy too; "Superseded" | F3, F9 | S2 | Titles from the change; "First deploy"; "Replaced" |
| 19 | Rollback hidden in ⋯ and its dialog hides the config diff | F9 | S2 | Visible action; show what changes |
| 20 | Docker image dialog doesn't detect the port; empty port silently means "background process" | F5 | S2 | Read EXPOSE; say so |
| 21 | DNS record Name shows the full host; most providers want `www` | F8 | S2 | Show the host part with a note |
| 22 | No docs links from failure cards, variables, import, previews, backups | all | S2 | "Learn more" per surface |
| 23 | Canvas shows only "Building · now" during a 1-minute build | F3 | S2 | Steps and last log line on the card |
| 24 | Ctrl K misses intents (domain, rollback) and repeats "Variables of postgres" without project | F17 | S2 | Synonyms, project context, docs fallback |
| 25 | Installer and finish output use internal words (control plane, mesh key, launchroomd) and no progress count | F1 | S2 | Numbered plain steps; internals in `--verbose` |

Also seen, lower: backups "10 items need you" as a sentence of names (F13), security leads with CVSS and GHSA ids
(F13), invite email boilerplate (F11), clipped "DATABASE_URL" edge label (F7), logs without date separators (F6),
"Action needed 38" without a noun (F6), no template fit check (F15), deploy toast with a success icon (F3).
