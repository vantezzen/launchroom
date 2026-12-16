# launchroom design system

The dashboard should feel like a **product, not a dashboard**: calm and precise in its chrome, visual and alive in its content (D32). The reasoning, references and page targets are in [design/direction.md](design/direction.md), the user journeys in [design/flows.md](design/flows.md).

We remain **inspired by Vercel's design language** (Geist typography, monochrome chrome, hierarchy through type and spacing), as described in Vercel's public guide <https://vercel.com/design.md> (local copy `references/vercel-design.md`, git-ignored), and by Umbrel's guided, visual setup flows. **We are not Vercel or Umbrel.** We never use their wordmarks, logos or anything that could read as made by them. launchroom has its own mark (the "Doorway" cloud, `components/app-logo-icon.tsx`; `branding/README.md`). We borrow principles, not brand assets.

This doc complements [08-dashboard-ux.md](08-dashboard-ux.md) (what screens exist) with **how they look and behave**. It's binding for UI work; when a page needs something this doc doesn't cover, extend this doc in the same change.

## 1. Principles

1. **Picture → number → words.** Each object leads with something you can see (a device, a mini canvas, a preview, a logo) or a number (34%, 1m 12s), then its name, then supporting text. Explanations are one sentence; anything longer becomes a hint or a "Learn more" link.
2. **Objects are cards, settings are rows.** Things the user owns (servers, projects, deployments, environments, previews, destinations, infrastructure groups) are cards with a status and a place for their numbers. Forms, long lists and logs stay flat.
3. **Monochrome chrome, honest colour in content.** Navigation, buttons and text are neutral. Colour appears for status, data and identity (logos), always with a non-colour cue, never to decorate or to make a number look good.
4. **One focal object per view.** The canvas on a project, the card grid on a list, the step list on a deployment, the open step on a wizard.
5. **Default forward.** Every view has one obvious next action, pointing at the most likely choice. Detect first, ask only for what we couldn't detect. Detected values show with an **Override** toggle.
6. **Every wait is live.** Waiting states show what's happening, roughly how long it takes, update by themselves, and offer a "not working?" path after a timeout.
7. **Continuity over stillness, never decoration.** Motion explains state changes and keeps your place between views (cross-fades, shared elements, panels). Nothing loops, pulses or celebrates.
8. **Every gap has one owner.** Spacing comes from the layout container (stack/grid gap), not from ad-hoc margins on children.
9. **Hard no:** gradients on chrome, gradient text, glows, glassmorphism, decorative patterns (the canvas dot grid is the one functional pattern), coloured side rails as decoration, stock illustrations or mascots, emoji in UI chrome, ALL-CAPS eyebrows.

## 2. Typography

- **Geist Sans** for all UI text, including numbers. **Geist Mono** for code, commands, paths, hostnames, env keys, SHAs, image digests, log lines and IDs.
- Fonts are **self-hosted** (`@fontsource-variable/geist`, `@fontsource-variable/geist-mono`). Self-hosted installs don't call Google Fonts.
- Type roles (defined once as utilities in `resources/css/app.css`; don't invent sizes per page):

| Role | Size / line height | Weight | Tracking | Use |
|---|---|---|---|---|
| `display` | 32/38 | 600 | −0.03em | Heroes only: Get started, server detail name, setup |
| `title` | 28/34 | 600 | −0.025em | Page title (one per page) |
| `stat` | 24/30 | 600 | −0.02em | Metric values in stat tiles (tabular) |
| `heading` | 16/24 | 600 | 0 | Section and card titles |
| `body` | 14/20 | 400 | 0 | Default UI text |
| `label` | 13/18 | 500 | 0 | Form labels, tabs, table headers, chips |
| `small` | 12/16 | 400 | 0 | Meta text, legends, helper text. Never to cram content. |
| `mono` | 13/20 | 400 | 0 | Technical values |
| `mono-small` | 12/16 | 400 | 0 | Log lines, inline IDs |

- Weights 400/500/600 only. Sentence case everywhere. Numbers in tables, metrics and durations use tabular figures.
- Descriptions under titles: one line, ≤ 80 characters, may carry live counts ("6 servers in 4 places · 5 online").
- Body prose is limited to ~65 characters per line.

## 3. Colour & tokens

Tokens are CSS variables in `resources/css/app.css` with the shadcn names (`--background`, `--foreground`, `--card`, `--muted`, `--border`, `--primary`, `--ring`…) plus the launchroom tokens below. Values follow a Geist-like neutral scale.

### 3.1 Neutrals and surfaces

| Token | Light | Dark | Use |
|---|---|---|---|
| `--frame` | `#fafafa` | `#000000` | App frame behind the inset (sidebar background) |
| `--background` | `#ffffff` | `#0a0a0a` | Page surface (elevation 0) |
| `--card` | `#ffffff` | `#111111` | Cards, tiles, nodes, sheets (elevation 1–2) |
| `--recessed` | `#fafafa` | `#0d0d0d` | Recessed areas inside cards: device stage, log excerpts, code |
| `--foreground` | `#171717` | `#ededed` | Primary text |
| `--muted-foreground` | `#4d4d4d` | `#a1a1a1` | Secondary text (AA on every surface) |
| `--faint` | `#8f8f8f` | `#707070` | Tertiary meta (timestamps beside other text only; never alone for meaning) |
| `--border` | `#ebebeb` | `#1f1f1f` | Card borders, hairlines |
| `--border-strong` | `#e0e0e0` | `#2e2e2e` | Inputs, hover borders, dark float ring |
| `--hover` | `#f5f5f5` | `#1a1a1a` | Hover and selected backgrounds, segmented control track |
| `--primary` | `#171717` | `#ededed` | Primary buttons (inverted fill) |

### 3.2 Functional colours

| Token | Light | Dark | Use |
|---|---|---|---|
| `--signal` | `#0062d1` | `#47a8ff` | Links, focus ring, selection, the staged state (always dashed), single-series charts, map bubbles |
| `--signal-soft` | `#e9f2fe` | `#0d2440` | Selected and staged backgrounds |
| `--status-ok` / `-soft` | `#107d32` / `#e8f6ec` | `#62c073` / `#0f2a17` | Healthy, live, online, succeeded |
| `--status-progress` / `-soft` | `#a35200` / `#fff4e0` | `#ffb224` / `#2e1f05` | Building, deploying, waiting, warnings |
| `--status-error` / `-soft` | `#c4211b` / `#fdecec` | `#ff6166` / `#331314` | Failed, unreachable, destructive |
| `--status-idle` | `#666666` | `#8f8f8f` | Stopped, superseded, skipped, off |
| `--device-led-*` | ok `#22c55e`, busy `#f59e0b`, error `#ef4444`, off `#9ca3af` | same | Only inside device illustrations |

Diff views keep low-intensity red/green backgrounds with `+`/`−` gutters; edits use `~` with a signal-soft background.

### 3.3 Status vocabulary

One word per state, the same on canvas nodes, cards, panel headers, lists and ⌘K. A service's word comes from one place (`NodeStatus`, read through the live-status store, D108, [08](08-dashboard-ux.md) §23), so two surfaces never say different things:

| State | Word | Cue |
|---|---|---|
| Serving the current version | **Live** | filled green dot |
| Running, no public traffic (workers, databases) | **Running** | filled green dot |
| Server connected | **Online** | filled green dot / green device LED |
| Queued, building, releasing, rolling out, health checking | **Deploying** (detail: "Building · 41s", "Health check · 1 of 2") | amber spinner + progress |
| Staged deployment waiting for promotion | **Ready to promote** | hollow signal dot |
| Failed with the previous version still serving | **Last deploy failed** + "still serving 3b7d5e1" | red ✕ |
| Failed with nothing serving | **Failed** | red ✕ |
| Server not reporting (any length) | **Offline** for 8 min, one phrase (`Status` `since`); the enum keeps `unreachable` and `offline`, the word is one (D123) | red dot / red LED |
| Service: containers being created after a deploy, start or restart | **Starting** | amber spinner |
| Service: should run, no container does, launchroom didn't stop it | **Not running** + the cause and age ("exited 2h ago", "waiting for fra-1") | amber ⚠ |
| Service: its container stopped with an error or keeps crashing | **Crashed** + what the exit means ("ran out of memory 5m ago") | red ✕ |
| Service: runs but fails its health check | **Unhealthy** | amber ⚠ |
| Service: its server stopped reporting / is offline | **Server offline** + which server | amber ⚠ / red ✕ |
| Service: stopped by someone in launchroom (D68) | **Stopped** | hollow grey dot |
| Service: stopped by hibernation, wakes on the next request (D115) | **Hibernating** + since when | moon icon, idle grey |
| Service: starting after hibernation | **Waking up** | amber spinner |
| Service: its wake was refused, its server is short on memory | **Can't wake** + cause, fix **Wake anyway** | amber ⚠ |
| Stopped, replaced by a newer deployment, skipped | **Stopped** / **Replaced** / **Skipped** | hollow grey dot |
| A version launchroom rolled back from (probation, D118) | **Rolled back** + the reason on its page | red ✕ |
| Has staged changes | **Changed** / **New** / **Removed** chip | dashed signal outline |
| Stale backup, degraded | **Warning** text specific to the case | amber ⚠ |
| All public traffic through one server (D119) | A calm sentence on Servers, a service's Domains and Settings → Network, never a badge in the project bar | neutral, no colour |

**Live** is a service word and the live deployment's word only while the service serves: when the service is Not running, Crashed, Unhealthy, Paused or its server is down, the live deployment's row shows the service's word instead ("Live deployment, not running: exited 2 hours ago."), and Stopped when it is stopped. A status that needs the user carries its cause after a divider (`Status` `detail`) and offers its one fix where it shows (`ServiceRemedy`: Start, Restart, Retry deploy, Wake anyway). Hibernating is not a problem: its live deployment reads "hibernating since 14:02" and wakes on the next request.

Never a bare coloured dot without the word, except where the word sits in the same row (e.g. a legend) or the dot's meaning is labelled once nearby (a card header with "Online" in the tooltip and status text below).

#### Words (U21, D119)

One word per thing, on every surface: pages, cards, toasts, emails, ⌘K, the CLI's human output and the user docs. Each workstream applies this table in its own files; a new screen checks it before inventing a word. Internal names (enum values, class names, ids) stay in code, logs and under a **Details** disclosure, never in a sentence.

| Concept | Say | Never in UI copy |
|---|---|---|
| A server that stopped reporting (any length) | **Offline** + since when ("Offline for 26 days") | Unreachable, down, isn't online, dead |
| A server's roles | **Run apps** / **Serve traffic** / **Build** (chips and sentences: "server-1 serves traffic") | edge, runtime, ingress, control plane |
| The server the dashboard runs on | **the dashboard's server** (or its name) | control plane, CP, primary |
| The per-server program | **the server** ("This server is connected", "Server version") | agent, daemon (`launchroomd` only in troubleshooting and log lines) |
| An older deployment that a newer one replaced | **Replaced** | Superseded |
| Vulnerable packages with a fix | **N security updates** ("5 security updates", linking to the fix group) | Action needed, Vulnerability +1, CVEs |
| The three security outcomes (D140) | **Act now** (needs you), **Fixed for you** / **Fixing automatically** (a security update handles it), **Worth knowing** | Action needed, auto-remediated, patched (in sentences) |
| Services without a public address | **Internal** (the canvas group) | App (as a group name), private, backend |
| One deploy's set of changes | **Apply** (button), "Applying 1 change" (toast) | Revision, Deploy to apply, commit (for config) |
| All public traffic through one server | "All public traffic enters through server-1." (a calm row, never a badge) | single point of failure (in titles), SPOF |
| The address launchroom made for a service | **generated address** (`*.sslip.io` or the app domain) | platform domain, default host |
| A service's short name used in addresses | **Internal name** | slug |
| Request latency at the 95th percentile | **Slow requests (p95)** | p95 alone |
| HTTP 4xx / 5xx | **Not found etc.** / **Server errors** | 4xx, 5xx alone |
| The `X-Launchroom-Ray` value | **ray** (owner's brand decision, D102): "Paste a ray", "Open ray", with a one-line hint where it first appears ("The X-Launchroom-Ray header on every response") | trace id, request trace token |
| The build tool | **build** ("Detected by the build", "default") | railpack, nixpacks, buildpack |
| Variable references | "from postgres" (words beside the key) | `${{…}}` in prose; template syntax only in the input |
| Help in the docs | **Learn more** (`LearnMore`, §13.3) | Documentation, Read the docs, ↗ alone |

**Numbers.** One rounding rule per unit: sizes with one decimal under 10 and none from 10 ("4.1 GB", "287 GB"), percentages without decimals ("73%"), counts as digits; a page shows a metric once (the same disk never appears as "287 GB" and "287.5 GB" on one page). Servers format through `features/servers/format.ts`, everything else through `lib/format.ts`.

**Servers (D123).** A server page uses `features/servers/format.ts` for every size (`formatSize`, `formatFreeOf`, `formatOf`) and the host check uses the same rule server-side, so one disk reads "278 GB" on the hero, the Usage tile and the checks. The Disk section doesn't repeat the Usage tile's total. "Host check" (the server's health report) and "Last report" (its last contact) are two names for two times. An offline server's numbers say "As of 26d ago" and are greyed, never shown as current. Role chips, cards, move and replace targets, the map legend ("Serves public traffic") and the topology read the card words from the `ServerRole` labels.

**Summaries.** A summary is never greener than its worst row: "All good" only when every row is; otherwise it counts the problems ("7 of 8 work fully, 1 needs a look") and the problems come first (`AttentionSummary`, §13.3).

### 3.4 Data palette

Categorical, fixed order, never cycled. Validated with the dataviz validator (CVD separation, normal-vision floor, contrast) on `#ffffff` and `#111111`; all checks pass. Slots 3–5 are below 3:1 on white, so those series always carry a visible label or legend value.

| Slot | Light | Dark |
|---|---|---|
| 1 blue | `#2a78d6` | `#3987e5` |
| 2 orange | `#eb6834` | `#d95926` |
| 3 aqua | `#1baf7a` | `#199e70` |
| 4 yellow | `#eda100` | `#c98500` |
| 5 magenta | `#e87ba4` | `#d55181` |
| 6 green | `#008300` | `#008300` |
| 7 violet | `#4a3aa7` | `#9085e9` |
| 8 red | `#e34948` | `#e66767` |

- A project gets a slot at creation (stored, `projects.color_slot`) and keeps it everywhere. More than 8 projects reuse slots in order, and charts fold anything past 4 series into "other" (grey).
- Single-series charts use `--signal`. Status colours are never used as series colours.
- Sequential (heat) scales use one hue (blue) light → dark; diverging scales are blue ↔ red with a grey midpoint.

### 3.5 Identity (logos)

Framework, database, provider and git-host logos (simple-icons) are **monochrome** (D32): the mark takes the foreground colour inside a neutral `Logo` tile (card background, 1 px border). No brand colours on tiles. Unknown kinds fall back to a monogram on the same tile. Logos identify the user's own stack (nominative use); they're never used as decoration.

### 3.6 Restraint

Pages must not be stuffed (D32): fewer elements per card, more whitespace, colour sparingly. At most one data colour per small chart (the signal blue); the multi-colour palette only where comparing series is the point, limited to the top few items with the rest in grey (`--chart-other`). When in doubt, remove an element. The primitives below default to the calm version (neutral chips, outline-red destructive buttons, soft status pills only in headers).

## 4. Layout

### 4.1 Shell
- Left sidebar (D114): team switcher (its second line is the servers' state, icon plus words), a visible **Search ⌘K** field (`Ctrl K` off Apple keyboards) and Get started (until complete); then the daily pages Projects, Servers, Logs (owners and admins), Analytics, Security (vulnerabilities that need action as a count); pinned to the bottom a quiet group Activity (open alerts as a count), MCP, Docs (↗, a new tab) and Settings (Backups is a Settings page); attention notices between that group and the account row, then the account row and the version line. No group headings and no dividers: the space between the two groups is the separation. Counts are quiet `type-small` numbers that stop at "99+"; on the icon rail a count or dot becomes a 6 px corner mark on the icon (foreground for counts, signal for the update dot) and the tooltip names it. The main area is the inset surface (`md:m-2 rounded-xl`, 1 px border).
- **One top bar on every page**: 52 px, `px-6` (`px-4` on phones), hairline bottom border. Team pages: breadcrumb left, page-level secondary actions right. Project pages: `project ▾` / `environment ▾` (the environment's status icon and words after its name only when it needs you), the project tabs as an inline segmented row (Canvas · Deployments · Logs · Analytics · Previews · Settings; a tab may carry a live indicator, icon plus screen-reader words), and the staged-changes button right.
- **Phones**: the launchroom mark (44 px target) opens the navigation sheet in place of the sidebar toggle; the breadcrumb becomes an app bar: the page's name in `type-label`, after a 44 px back link to its parent (chevron and the parent's name, muted) when the page sits inside another one (U41). A fixed bottom bar (56 px + safe-area inset, hairline top border, page background) holds Projects, Servers, Logs (Analytics without Logs), Search and More; icon above a `type-small` word, the current one in foreground. More opens a bottom sheet (16 px top radius, 48 px rows: icon, name, count or dot, ↗ for Docs) with the other pages in sidebar order; it shows the open-alert count like a bar item's count, else a signal dot while one of them has a count or dot. Floating bars, toasts and page content sit above the bar (`--phone-nav-h`); sheets cover it.

### 4.2 Page container
All pages render in `<Page size>`:

| Size | Content width | Padding (desktop / tablet / phone) | Use |
|---|---|---|---|
| `wide` | max 1280 px, centred | 32·32·64 / 24·24·48 / 20·16·48 (top·sides·bottom) | Lists, overviews, detail pages (projects, servers, server detail, deployments, deployment detail, previews, activity) |
| `narrow` | max 768 px, centred | same | Guided flows and wizards (get started, import repository, add server, replace server, recovery, setup) |
| `settings` | max 1040 px, centred, holding a `SettingsShell` (208 px sidebar + 40 px gap + max 760 px page) | same | Account, team and launchroom settings and project settings (§13.9 "Settings shell") |
| `full` | edge to edge under the top bar | none | **Only** the project canvas and the logs explorer |

- Every block on a page shares the page's container. Never a full-width header above a capped body.
- Page header: title (`title`), one-line description, actions right-aligned (bottom-aligned with the title), at most one primary action.
- Spacing scale: 4, 8, 12, 16, 20, 24, 32, 40, 48, 64. Section gap 40, section header → content 14, grid gap 16, card padding 18–20, card header row 14×18.
- Grids: object cards in 3 columns ≥ 1100 px content width, 2 ≥ 720 px, 1 below. Stat tiles 4 → 2 → 1.

### 4.3 Responsiveness
Phone (390 px) is a supported layout: the bottom bar (§4.1) for the main places and search, 16 px gutters, no horizontal page scroll, grids stack, sheets go full screen, project tabs collapse into a select, wide tables become stacked rows, the canvas becomes a grouped list of node cards, the server map is hidden (its list stays). Touch targets ≥ 44 px on phones, ≥ 32 px in desktop chrome.

## 5. Surfaces, elevation, radius

| Level | Light | Dark | For |
|---|---|---|---|
| 0 page | `--background` | `--background` | Page surface |
| 1 card | `--card`, 1 px `--border`, `0 1px 2px rgb(0 0 0 / .04)` | `--card`, 1 px `--border`, no shadow | Cards, tiles, canvas nodes and groups |
| 2 float | `--card`, `0 8px 30px rgb(0 0 0 / .10), 0 1px 3px rgb(0 0 0 / .06)` | `--card`, `0 8px 30px rgb(0 0 0 / .6)` + 1 px `--border-strong` ring | Sheets, panels, popovers, menus, toolbars, toasts, floating bars, dragged nodes |

- No nested cards; inside a card use `--recessed` areas or hairline-separated rows.
- **Radius**: 8 px controls, inputs, chips (pills `full`); 14 px cards, tiles, canvas nodes; 16 px sheets, panels, dialogs; 18 px canvas group frames; `full` for status dots and avatars. One radius per element class.
- Card hover: border to `--border-strong` (no shadow change). Selected: 1.5 px foreground ring (tiles) or 2 px (canvas nodes). Staged: dashed `--signal` outline offset 3 px.
- Tables: borderless with hairline row separators, only for genuinely tabular data with many rows (variables, log lines, snapshots). Never a table for 1–5 objects; use cards or rows.

## 6. Components

Primitives in `resources/js/components/`, composites in `components/patterns/`. Full anatomy in [design/direction.md](design/direction.md) §5.

| Component | Rules |
|---|---|
| `Page`, `PageHeader`, `Section`, `TopBar` | The only way to lay out a page (§4). |
| Buttons | One primary (inverted fill) per region. Secondary outline, tertiary ghost. Destructive actions are outline-red inside a confirm popover or the Danger zone, never a solid red button in a list. Labels are verbs. |
| Inputs | Visible labels, one-line helper only when needed, inline validation preserving input, mono for technical values. Numeric quantities with a small range use a `Stepper` (− value +). |
| Detected + Override | Detected value in muted mono with an "Override" switch; on, the field is editable with "Reset". Used everywhere we auto-detect. |
| `Status`, `StatusPill` | Icon/dot + word from §3.3. Pill variant (soft background) for headers and cards. |
| `Logo` | Monochrome logo tile (§3.5), 20/32/44 px. |
| `DeviceImage`, `DeviceStage` | Server art by device key and status (§7); `DeviceStage` stands replicas or a volume on the device's top edge. |
| `ObjectCard` | Media stage on top (150 px, `--recessed`), header (name, status, meta top-right), chips, body, facts footer. Whole card is a link with one tab stop. |
| `InfraGroup` | Titled group frame with status rows (icon, label, value right). |
| `StatTile`, `Sparkline`, `MiniBars`, `UsageMeter`, `Donut`, `TimeRangeSelect`, `RangeSelect` | Data viz rules in §9. |
| `StepList`, `RunStrip` | Steps with status icons and right-aligned durations; failing step auto-expands to ±5 lines with the error line highlighted (red left rule + soft background). |
| `LogExplorer` | Query bar, histogram with deploy markers (markers within 8 px share one tick with a hollow cap and a count, labels that would touch another tick or label are left out; hover, focus or tap lists the events), filter rail with counts, the virtualized mono table in a bordered container that splits into list, message pane and "Log details" when a line is selected. Logs are text, never rendered as HTML; ANSI colours toned to the palette. |
| `ChoiceTiles`, `OptionCards`, `Wizard`, `LiveWait` | Guided setup: "choose your X" tiles, mode cards with a check, numbered steps with collapsed summaries, live waiting states. |
| `Sheet`, `ServicePanel` | Right sheets at elevation 2, 480/560/720 px, 12 px inset on desktop, full screen on phones; sections with headings; toggles right-aligned. |
| `UnsavedBar`, `StagedBar` | Floating, centred at the bottom of the sheet/page, inverse colours. Replace per-section Save buttons: "Unsaved changes · Reset · Save" (instant settings; the service settings name what changed, and their Save is a "Save and apply / Save for later" split button where saving stages), "2 changes", "api will restart", Review, Discard and Apply (staged); when several services have changes the count names them ("4 changes in 2 services"), and Discard leaves the bar for the review, where you see what it drops (D109). Content under a bar must stay reachable: a surface that hosts one leaves room under its last row. |
| `EmptyState` | Icon (48 px muted) or a ghost of the object that will appear, one line (what will be here + how it gets here), one action. |
| `ServerMap` | Dotted land map (static SVG from public-domain Natural Earth data), location bubbles, edge markers, mesh arcs (solid direct, dashed relayed), region list. |
| Toasts | sonner, bottom-right (on phones above the bottom bar), icon + one line + optional action (Undo, Open). Only for async outcomes, undo, and the in-progress toast of a deployment you started (Open, Cancel; replaced by its outcome). |
| Callouts | `Callout` (`components/patterns/callout.tsx`): `tone="info|warning|error"`, `title`, children (one or two sentences, optional numbered steps), `actions?` (links, one button), `icon?`. A bordered card with a 28 px recessed icon tile (muted ⓘ, amber ⚠, red ✕) and a screen-reader prefix for the tone; the frame stays neutral. Amber when something needs action, red only when it's broken. Never a red border around a whole section. |
| Confirmation | Reversible-but-consequential: confirm popover with the consequence in one sentence. Irreversible data loss: dialog with typed confirmation. |
| Command palette | cmdk; sections Actions (context first), Create (New project, Add a service, Add domain with a service open, Add server, Invite people; each only for people who may), Navigate (exactly the sidebar's pages, one list, plus Paste a ray), Projects, Services, Deployments, Servers, and while typing the settings pages with their group after the name and a Trace group first (Paste a ray; a pasted ray, `X-Launchroom-Ray`, offers Open this ray instead of "Nothing found."); rich rows (logo, status, environment); shortcut hints in `mono-small`. The project and environment switchers are small palettes of the same rows. |
| Canvas | Node: 264 px, logo tile, name, subtitle, status line (+ progress while deploying) with open alerts as an `AttentionChip` on its right, one key fact, footer strip: for services with public traffic the last hour's requests (signal sparkline, req/min) and the error rate (amber with ⚠ from 5 %, red from 25 %, the number always shown), else the CPU sparkline and memory; then replicas and servers. Hover, keyboard focus or selection fades in a small float toolbar above the node's top-right corner: 28 px icon-only buttons for the panel's Deployments (Rocket), Logs (ScrollText), Console (SquareTerminal, only with console access) and Settings (Settings) tabs, Open ↗ (the live URL, only with a domain), ⋯ (the node menu), each with an `aria-label` and a tooltip naming it; the node menu adds Logs, Analytics and Restart, and Redeploy and Restart ask in a confirm popover. Right click opens the same node menu at the pointer; on empty canvas it opens the canvas menu (`PointerMenu`, w-56): a muted "Add a service" label, the Add sheet's choices with their 20 px logo tiles, a hairline, then Fit to screen and Tidy up layout with the toolbar's icons in the same 20 px column. Under the status: "1 broken reference" (amber ⚠, opens the variables), a first deploy's `FirstDeployStrip` (current step and time, "1 of 4", four 6 px segments, the newest log line in a recessed mono row) and the backup line `BackupFact` ("Backed up 3h ago | Restore tested 5d ago", or "Not protected yet | Add backup storage"). One chip on the status line (`nodeSignals`): alerts the status or backup line don't say, findings as "5 security updates". Groups: Public / Internal / Data, a frame from two services, a heading alone for one. Edges: 1.5 px, label pill `DB_* · 6` kept inside the gap between the nodes (truncated, names in the tooltip), staged dashed signal, shared-with-production red dashed + chip, a worker's or cron's inherited connection (from its app) muted long dashes with a quieter pill. Floating toolbar bottom-centre (hidden while a service panel is open), minimap bottom-right only when the canvas overflows (or by the toolbar's map button). Staged nodes say what is staged ("1 variable and 2 settings"); a staged removal is dimmed, struck through, "Removed when applied". |

## 7. Illustration & iconography

- **Icons**: lucide-react, 16 px at 1.75 stroke in UI, 20 px in tiles, 48 px muted in empty states.
- No stock illustrations, characters or decorative art anywhere. Devices are the only illustrations.

### 7.1 Device art

- **Source**: true 3D renders in `docs/design/devices/` (`server`, `mac`, `nuc`, `raspberry-pi`, `laptop`, `tower`, `nas`). Don't add device art in a different style; a new device type needs a new render of the same kind.
- **Kinds**: ten device kinds (`cloud`, `dedicated`, `tower`, `minipc`, `compact`, `sbc`, `nas`, `laptop`, `vm`, `unknown`). Kinds without their own render use the closest one (`DEVICE_RENDER`, §13.8). Detection mapping: [design/direction.md](design/direction.md) §7.3.
- **Processing** (`make device-art`, details in §13.8): one transparent 16:10 canvas, consistent crop, scale and baseline, the same contact shadow under every device, vendor marks and logos painted out, exported as 2× WebP with a 1× WebP and a PNG fallback. The same art serves both themes on the recessed stage.
- **Status LED**: an overlay driven by `--device-led-*`, positioned per render.
- **States** (applied by the component): online (green LED), busy (amber), unreachable (red LED, desaturated), offline/revoked (greyscale, 55 % opacity, LED off), pending (`unknown`).
- No vendor logos or text on any device.

## 8. Motion

| Token | Duration | Use |
|---|---|---|
| `fast` | 120 ms | Hover, press, toggles, tab indicator |
| `base` | 180 ms | Cross-fades, popovers, menus, status changes, card enter |
| `slow` | 240 ms | Sheets, panels, page-level shared-element morphs |

- Easing: enter `cubic-bezier(.2,.8,.2,1)`, exit `cubic-bezier(.4,0,1,1)`. Nothing over 300 ms except edge draw-on (300 ms) and number tickers (400 ms).
- **Motion never waits for the network.** It starts on the click and overlaps the request: the service panel slides in (and the node logo morphs into its header) when the node is clicked, drawn from what the canvas knows; a deployment opened from its row shows at once. Never run an animation only after a response arrives.
- **Page changes**: the old page content goes at once and the new one settles in (fade with a 4 px settle, `base`) via the View Transitions API around Inertia visits (CSS fade fallback); no fade-out of the old page, so motion adds nothing to the wait. Sidebar and top bar never animate. Shared elements: canvas node logo → panel header, deployment row → deployment header.
- **Allowed**: panels and sheets, status cross-fades, progress bars, the building spinner, edge draw-on when connecting, new card/node scale-in (8 px), toasts, the staged count change, skeleton fade-in after 300 ms.
- **Not allowed**: pulsing or breathing dots, shimmer skeletons, parallax, marquees, typing effects, confetti.
- **One exception**: the ray page's flying dot ([23](23-request-trace.md) §7) loops along the path a request took, slowly and one dot at a time, because showing the way a request travelled is the page's content. It pauses while the tab is hidden and is off with reduced motion.
- `prefers-reduced-motion`: everything becomes instant (also the panel slide and the logo morph on click); spinners become a static icon.

## 9. Data visualisation

- A chart appears only when it has data; otherwise show the current value or hide the tile. No empty chart frames.
- Single series in `--signal`; multi-series in the data palette (§3.4) in fixed order, max 4 series + "other". Colour follows the entity (a project's slot), never its rank.
- Lines 1.75 px, area fill 22 % → 0 % of the series colour, segmented meters with 2 px gaps, rounded bar ends at the baseline, one y-axis only, recessive axes (11 px muted), no gridlines in sparklines.
- Every chart: hover crosshair or per-mark tooltip (time + value), the current value as text beside it, and a table view for full-size charts. Legends always present for ≥ 2 series, with values.
- Deltas: green/red only when the direction has a clear good/bad meaning (errors down = green); otherwise neutral ("avg 29%").
- Deploy markers (signal-blue ticks with the short SHA, red for failed deploys) on every time chart of a service or project, bar charts included; each opens a list that links to the deployment.
- **Drill-down**: a bucket of a time chart about a service or environment opens the logs of that moment ("Logs from 14:00 to 15:00", "Errors only"), so a spike is one click from its cause.
- **Request breakdown**: requests are named and coloured by `REQUEST_CLASS` on every page (§13.8); requests the web firewall refused are their own class, "Blocked by firewall", never part of 4xx.
- **Observe scope**: every page with a time range (Logs, Analytics Traffic and Resources, Security, Servers and a server's page) uses one control, `RangeSelect`, with the same four ranges in the same order: **Hour, Day, Week, Month** (`SHARED_RANGES`; default Day). A page adds a range only where its job needs one; today that is Logs with **15 min** (what just happened). The range is kept in the URL with the service filter; a page without the asked-for range snaps to its nearest one and says so in one quiet line (`lib/observe-scope.ts`, `useObserveScope`). Charts name their bucket from the data ("Requests per 10 minutes" for an hour, `bucketWords`).
- **Gaps** (D109): a chart of what a server reports (host CPU, memory, disk, network, the system load) draws a stretch without any report as a neutral `--hover` band with the word "Offline" when it fits; hovering or arrowing into it reads "No reports 18:30 to 09:00" ("No reports since 18:30" while it lasts), and the chart's accessible name lists the gaps. Leading empty buckets are no gap (the server wasn't there yet); a gap between reports needs two empty buckets, one that runs to now three (`components/charts/gaps.ts`, `findGaps`). Sparklines draw the same band without the word; a stat tile's readout says it.
- **Histogram zoom** (D109): when the lines of a search sit in less than a third of the range, the log histogram shows the part with lines (padded, round buckets of at most 60) and says so in the count line ("chart zoomed to 08:00 to 10:20, where the lines are") with **Show the last 30 days** as the way back; the range control keeps its value (`features/log-explorer/zoom.ts`). With only the newest 5,000 lines loaded it trims the server's own counts instead, when that leaves at least six buckets.
- All charts are small dedicated SVG components (`components/charts`), full-size `TimeSeriesChart` included: one look, keyboard crosshair and table view built in (§13.8).

<a id="voice-and-copy"></a>

## 10. Voice and copy

**Positioning.** launchroom is one place to deploy: an open-source platform you run on your own servers, where every app, database, preview and environment lives together and goes live together. Every server joins with one command, and launchroom connects servers, services, credentials and networks itself.

**Brand line:** *One place to deploy.* Never use it alone in a headline; a subhead with the specifics (servers joining, connections, previews) goes under it.

**Voice: confident host.** Proud of the experience, matter-of-fact about the engineering, never apologetic about being self-hosted.

- Put the magic first, then one sentence of how: "It connects out, so there's nothing to open." Name the magic once per page, not in every line.
- Talk about choosing servers: "the servers you choose", "any Linux server". Never imply spare capacity ("put idle machines to work", "already own").
- Never frame launchroom as a compromise: no "simple", "easy", "made easy", "a lighter version of", "cheaper".
- Never define launchroom by another product: no competitor names, no "alternative to", "self-hosted version of", "X on your server". Exception: the site's comparison, import and calculator pages ([21](21-website.md) §8, D146) name other products, factually and with what they do better.
- No "cloud" for launchroom itself; where a category word is needed, say "deploy platform".
- Avoid "breeze", "superpowers", "Docker dashboard", "panel", "cluster".
- Always lowercase `launchroom`, including at the start of a sentence.
- Words we use: one place, deploy, ship, go live, connect, join, servers you choose, your servers, preview, promote, roll back, yours, end to end, open source.

**UI copy**

- Sentence case everywhere. Plain, specific language: "Build failed: pnpm lockfile is out of date", not "Something went wrong".
- Lead with the outcome, then the reassurance, then the detail: "Build failed: pnpm lockfile is out of date. Your site is still serving the previous version."
- App vocabulary (service, deployment, variable, domain, server, environment, preview), never Docker internals in primary UI ([01](01-vision-and-principles.md)). Raw Docker details only under Advanced.
- The per-server program is invisible: talk about **servers** ("Run this on your server", "This server is connected", "Server version"), never "agent" or "daemon" (D27). Say `launchroomd` only where a technical name is unavoidable (troubleshooting, log lines).
- One sentence per description. Explanations longer than that go into a hint, "Learn more" or the docs.
- Times relative in lists ("2m ago") with absolute on hover; durations compact ("1m 42s"); sizes with one decimal under 10 ("4.1 GB").
- No em dashes in UI copy; use a colon or a new sentence.
- No "·" between facts. Use layout (gap, a second line, an icon that carries meaning) or `MetaLine`/`MetaDivider` (§13.3). In plain strings (toasts, titles, tooltips) write a phrase instead: "2 replicas on fra-1", "4 cores, 8 GB".
- Each sentence states something the reader needs. No descriptions that only restate the title ("Appearance: How this server shows up"), no contrast clauses nobody asked for ("…, never the other way round"), no clipped two-beat slogans ("A happens. B follows."): write the plain sentence ("DNS points at all edge servers.").

## 11. Themes & accessibility

- Light and dark from day one; system preference with a manual override. Every screen is checked in both. Dark mode is designed (elevation through `--card` vs `--background`), not inverted.
- WCAG AA text contrast (including muted text on `--recessed`), visible 2 px focus rings with 2 px offset, full keyboard support (canvas included: arrow-key focus, Enter opens the panel), ARIA live regions for deployment status and wait states.
- Colour never alone: status words, legends with values, icons.
- Charts have text alternatives; the canvas has the phone list view as an accessible alternative.

## 12. Review checklist (before merging UI)

1. Squint test: is the focal object obvious, does each object lead with a picture or number?
2. Does the page use `Page` with the right size, sharing one container from top to bottom? Same top bar?
3. Any prose longer than one sentence that should be a hint? Any table with fewer than 6 rows that should be cards or rows?
4. Colour: status, data or identity only, each with a non-colour cue? Data palette in fixed order?
5. Empty, loading (skeleton after 300 ms), waiting, error and phone states designed?
6. Light, dark, reduced motion, keyboard and 390 px checked with screenshots?
7. Copy in sentence case, specific, app vocabulary, unified status words, no "agent", voice rules from §10?

## 13. Component reference

The components in `dashboard/resources/js` and their APIs. Every primitive renders on **`/dev/design`** (local environment only). To add a section there without touching the page, add a `components/**/*.design.tsx` whose default export is a component (title from `export const title`).

### 13.1 Tokens (`resources/css/app.css`)

- Colours as utilities: `bg-frame`, `bg-background`, `bg-card`, `bg-recessed`, `bg-hover`, `text-foreground`, `text-muted-foreground`, `text-faint`, `border-border`, `border-border-strong`, `text-signal`/`bg-signal`/`bg-signal-soft`, `text-status-{ok,progress,error,idle}` + `bg-status-{ok,progress,error}-soft`, data palette `chart-1…8` + `chart-other` (e.g. `bg-chart-3`, `var(--chart-3)`), `--device-led-{ok,busy,error,off}` (device art only), `--map-land` / `text-map-land` (the server map's land dots: `#b3b3b3` light, `#4d4d4d` dark, clearly visible and still quieter than text; never opacity on a border token).
- Type roles: `type-display`, `type-title`, `type-stat` (tabular), `type-heading`, `type-body`, `type-label`, `type-small`, `type-mono`, `type-mono-small`.
- Radius: `rounded-md` 8 (controls, chips), `rounded-xl` 14 (cards, tiles, nodes), `rounded-2xl` 16 (sheets, dialogs), `rounded-3xl` 18 (canvas groups); named aliases `rounded-control|card|sheet|group`.
- Elevation: `shadow-card` (level 1; none in dark), `shadow-float` (level 2; includes the dark ring).
- Motion: `duration-fast|base|slow` (120/180/240 ms, also drive tw-animate), `ease-enter`, `ease-exit`, `animate-enter` (fade + scale-in for new cards/nodes), `animate-skeleton-in` (fade in after 300 ms). `lib/motion.ts` exports the same values for JS (`motion.fast` …) and `prefersReducedMotion()`. Reduced motion makes every animation and transition instant globally. Lucide icons render at 1.75 stroke.

### 13.2 Layout

| Component | File | API |
|---|---|---|
| `Page` | `components/patterns/page.tsx` | `<Page size="wide|narrow|settings|full" className?>`. Children stack with a 40 px gap (`className` merges onto the stack, e.g. `gap-6`). `settings` is the 1040 px container for a `SettingsShell` (no stack; the shell lays out its sidebar and page). `full` is a flex column filling the viewport under the top bar (canvas, logs explorer only). Carries the `lr-page` view-transition name; render exactly one per page. `pageGutters` exports the padding classes. |
| `PageHeader` | same | `title`, `description?` (one line), `actions?` (right, ≤ 1 primary), `media?` (logo/device before the title), `variant="title|display"`, `children?` (chips under the description). Renders the page's `h1`. |
| `Section` | `components/patterns/section.tsx` | `title?`, `description?` (one line under the title), `actions?`, `level=2|3`, children 14 px below. |
| `TopBar` | `components/patterns/top-bar.tsx` | Rendered by the layouts, not pages: `<TopBar actions? below?>{left}</TopBar>`, 52 px, sidebar trigger first, `@container` so children can use `@4xl:` etc. |
| `TopBarActions` | same | Pages put secondary actions into the right of the top bar: `<TopBarActions><Button variant="ghost" size="sm">…</Button></TopBarActions>` (portal; works in team and project layouts). |
| `TopBarBreadcrumbs` | same | Team pages: driven by `Page.layout = { breadcrumbs: [...] }` as before; phones keep the last two crumbs. |
| `SettingsShell` | `components/settings/settings-shell.tsx` | The one settings layout (§13.9 "Settings shell"): `/settings/*` via `features/settings/settings-layout.tsx`, project settings, the service panel's Settings tab. |
| `ProjectTopBar` | `features/projects/project-top-bar.tsx` | One row: `project ▾ / environment ▾`, tabs Canvas · Deployments · Logs · Analytics · Previews (count) · Settings as a segmented row with a sliding pill (re-measured on resize and font load): inline from a 64rem bar (80rem while the staged pill shows), else a second row under the switchers, a menu below 42rem (`project-top-bar.css` container queries, D120); names capped so they never collide with the tabs, right: the staged-changes pill (§13.9; not on a canvas with services, whose toolbar carries it), then `TopBarActions`. No Add button here: adding lives in the canvas' floating toolbar (and the phone list's "Add a service"). Phones get one switcher with the project (icon + name) over the environment, opening one menu with both lists, and the page menu names the page (Canvas, Activity, Promote, Changes); the staged pill shows the count only. The project switcher shows `ProjectIcon`s. Project activity is in the project menu. |
| Floating bars | `components/patterns/unsaved-bar.tsx` | Layouts provide `FloatingBarProvider` + `FloatingBarOutlet`; see 13.4. |

Layouts (`features/app-shell`, they compose features: ⌘K, banners, the project top bar): `app-layout.tsx` (team pages, the default), `project-layout.tsx` (project pages declare `Page.layout = ProjectLayout`; `projects/canvas` and `projects/logs` are full-bleed, every other project page scrolls the window like team pages; it also mounts the one `ProjectDeployToasts`, §13.9), `features/settings/settings-layout.tsx` (account, team and launchroom settings in a `SettingsShell` inside the app layout; settings pages declare it, and their title and breadcrumbs come from its page list). Signed-out pages (`auth/*`, `setup`, `invitations/*`, `cli/*`, `moved`) declare `Page.layout = noLayout` (`lib/pages.ts`): each draws the shared `AuthFrame` (§13.9). `GET /dev/design` is local only.

Sidebar (`features/app-shell/app-sidebar.tsx`, `nav-main.tsx`, `nav-items.ts`; header and footer in §13.9): Search field opening ⌘K and Get started with `n/5`; the main group Projects, Servers, Logs, Analytics, Security; the bottom group in the footer Activity, Docs, Settings (quiet signal dot when `updateAvailable`, a shared prop for instance owners from the cached release check). `NavMainItem` supports `meta`, `dot`, `signal` (the meta is a count worth a corner mark on the rail), `activePrefix` and `external` (a new tab with ↗, never current). `teamNavItems` gives each item a `placement` (start, main, bottom); `phoneNav` splits the same list into the phone bar and More.

### 13.3 Status, logos, empty states

- `Status` (`components/status.tsx`): `<Status state label detail? />` with `state: active | progress | failed | warning | idle | staged` (filled green dot, amber spinner, red ✕, amber ⚠, hollow grey dot, hollow signal dot). `StatusPill`: same props, soft background, for page headers and card headers only. `StatusIcon` alone for legends. Words and states come from the PHP enums (`label()`, `tone()`), generated into `types/vocabulary.generated.ts` by `make gen-types`; `components/status.tsx` maps them (`deploymentStatus`, `serverStatus`, `dnsCheckStatus`, …) and `lib/vocabulary.ts` (`labels`, `labelOf`) reads plain words. Never a local label table for an enum value.
- `MetaLine` (`components/patterns/meta-line.tsx`): `<MetaLine>{sha}{branch}{author}{age}</MetaLine>` for a line of quiet facts. Children are separated by `MetaDivider`, a 12 px vertical hairline in `--border` with 8 px gap on each side (screen readers hear a comma); empty children are skipped and the line wraps. `MetaDivider` alone goes between two inline elements. Never type "·" as a separator in the UI (§10). `Status`/`StatusPill` put a `MetaDivider` before `detail`.
- Enum mappings (use these instead of local tables): `deploymentStatus`, `serverStatus`, `stepStatus`, `backupRunStatus`, `previewStatus`, `healthCheckState` → `{ state, label }`. Backend words: canvas nodes say **Live** (web kinds) or **Running** (workers, databases); environment summaries **Live** / "n of m running"; `DeploymentStatus::Active` is **Live**.
- `Logo` (`components/logo.tsx`): `<Logo kind size={20|32|44} name? decorative? />`. Covers the glyph keys (`nextjs`, `laravel`, `node`, `python`, `django`, `fastapi`, `flask`, `vite`, `postgres`, `mysql`, `redis`, `valkey`, `mongodb`, `nginx`, `docker`, `github`, `static`, `worker`, `cron`, `app`) plus providers/tools (`hetzner`, `digitalocean`, `googlecloud`, `vultr`, `ovh`, `scaleway`, `akamai`, `cloudflare`, `backblaze`, `raspberrypi`, `ubuntu`, `debian`, `tailscale`, `gitlab`, `astro`, `nuxt`, `remix`, `svelte`, `bun`, `deno`, `php`, `ruby`, `rails`, `go`, `rust`, `caddy`, `mariadb`, `clickhouse`, `rabbitmq`, `meilisearch`, `minio`, `server`, `cloud`, `s3`, and for templates `umami`, `plausible`, `uptimekuma`, `n8n`, `ghost`, `gitea`, `forgejo`, `pocketbase`, `metabase`, `wordpress`, `grafana`, `nextcloud`, `celery`, `sidekiq`). Unknown → monogram from `name`. `logoLabel(kind)`, `hasLogo(kind)`. Monochrome always.
- `ProjectIcon` (`components/project-icon.tsx`): `<ProjectIcon name iconUrl? size={20|32|44} fallback="monogram|none" />`: the project's favicon/upload on the `Logo` tile (border, card background, small inset); no icon or a failed load → `Logo` monogram, or nothing with `fallback="none"` (project cards). Decorative: the name is always next to it.
- `CommitAvatar` (`components/commit-avatar.tsx`): `<CommitAvatar name avatarUrl? size={16|20|24} />`: round GitHub avatar beside a commit message (URLs only from `avatars.githubusercontent.com`, built server-side), initials on the hover-grey disc otherwise (one letter below 24 px). Decorative.
- `EmptyState` (`components/patterns/empty-state.tsx`): `icon` (lucide, 48 px faint) or `ghost` (node), `title?`, children = the one line, `action?`, `secondary?`, `variant="framed|plain"`.
- `AttentionChip` (`components/attention-chip.tsx`): the one chip for "something here needs you" (open alerts, Action needed, a failing certificate, a stale backup). `label` (a word or two: "Unhealthy", "Errors 8%", "Disk 93%"), `tone="error|warning|info"`, `count?` ("Action needed 3"), `more?` ("+2"), `href?` (the filtered view; then it is a link), `title?` (the full sentence, tooltip and screen readers), `size="sm|md"` (sm on canvas nodes and cards), `stopPropagation?` (inside a clickable node or card). A neutral chip (card background, hairline border); only the icon carries the tone (red ✕ critical, amber ⚠ warning) with a screen-reader prefix, so a card with a problem never turns red. `AlertsChip alerts={OpenAlertData[]}` shows the most severe alert's label with the others as "+n" and links to its view (`linked={false}` inside a whole-card button).
- `AttentionSummary` (`components/patterns/attention-summary.tsx`, D119): what needs the reader, first, as rows. `title` ("Needs you"), `items: AttentionItem[]` (`id`, `tone="error|warning|info"`, `title` with a name the reader knows, `detail?` one line, `action?` the one fix on the right, `href?` makes the row a link), `total?` (when `items` is a server-capped page), `limit=3`, `more?: { href, label? }` (where the rest is listed: "63 more in Activity"; without it the rest opens in place with "Show all 12"), `summary?` (one line for the healthy part: "11 of 12 backed up"). A card with the count beside the title, hairline rows (tone icon with a screen-reader prefix, never a red row), then one row for the rest. Renders nothing at `total` 0. Use it wherever a list mixes problems with healthy items (Projects' Needs you, Backups, server Overview, Activity, System checks): problems on top, healthy things folded.
- `ReasonHint` (`components/patterns/reason-hint.tsx`, D119): a disabled action says why beside it. Wraps the one action (`children`, disabled by the caller), `reason?` (one short sentence; nothing shows while empty), `fix?: { label, href }` (the way out, a link after the reason), `align="start|end"` (`end` for right-aligned footers: the reason sits left of the button, below it on phones). The action never moves or disappears; the reason is its `aria-describedby`. Never explain a disabled button only in a tooltip or in a line far above it.
- `LearnMore` (`components/patterns/learn-more.tsx`, D119): "Learn more ↗" to the user docs in a new tab. `page` (a docs path with an optional anchor: `troubleshooting/builds#memory`) or `href` (a URL the server resolved), `children?` (a more specific label: "How pushes arrive"). `useDocsUrl()` returns the same URL builder for other links. Every screen where people get stuck links its docs page with it (U46): New project, Variables, failures, Logs, Previews, Backups, Rollback, Team, Updates, Hibernation. (`components/settings/settings-card` re-exports both for older imports.)

### 13.4 Sheets, floating bars, confirmation, toasts

- `SidePanel` (`components/patterns/sheet.tsx`; "Sheet" in §6): `open`, `onOpenChange`, `title`, `description?`, `media?`, `status?`, `size="sm|md|lg"` (480/560/720), `footer?`. Float level, 12 px inset, 16 px radius, full screen on phones. Body sections: `<SheetSection title description? control?>` separated by hairlines. `ui/sheet` stays for the mobile sidebar and existing sheets.
- `UnsavedBar`: `open`, `onReset`, `onSave`, `saving?`, `message?`, `placement="page|inline"`. `FloatingSaveSplit`: `choices` (`id`, `label`, `hint`, `disabled?`, `onSelect`), `defaultId`, `busy?`; the menu lists every choice with its line, a disabled one with its reason. `StagedBar`: `count`, `summary?` ("api will restart"), `onDiscard`, `discardLabel?`, `onDetails?`, `onDeploy`, `deploying?`, `deployLabel?`, `disabledReason?`, `placement`. `page` placement portals into the layout outlet (sticky to the bottom of the content area; floats over full-bleed pages); `inline` floats at the bottom of the nearest positioned parent (inside a `SidePanel` that is the sheet). `FloatingBar` + `FloatingBarButton` build other inverse bars. `DialogSave` (`features/service-settings/section.tsx`, D121): the footer of a dialog that stages a change, the same two choices as a split button (Save and apply / Save for later, or Add …), the leading choice's consequence on the left, Enter picks it; never a lone "Save for next deploy".
- `ConfirmPopover` (`components/patterns/confirm-popover.tsx`): wraps a trigger; `title?`, `consequence` (one sentence), `confirmLabel`, `onConfirm` (may return a promise), `tone="default|destructive"`, `tooltip?` (names an icon-only trigger), and controlled `open` + `onOpenChange`, where the children are only its anchor (a menu item opens it, the popover points at the button the menu came from).
- **Service lifecycle actions** (`features/service-panel/service-controls.tsx`, copy and icons in `lifecycle.ts`). One icon and one consequence sentence per action everywhere they appear (panel header, canvas node menu, ⌘K, deployment page): Deploy `Rocket`, Redeploy `RefreshCw`, Restart `RotateCw`, Stop `Square`, Start `Play`. Labels are the bare verb; a menu item that confirms ends in "…". Every one confirms in a popover and is optimistic. In the service panel they are one cluster right of the title (`ServiceControls`): the one primary, `h-8` like the window buttons (filled Deploy, Review & apply with staged changes, Start while stopped; databases, workers and crons end with an outline Redeploy), then a 32 px outline `⋯` ("More actions") whose menu holds Redeploy… (apps and images), Restart… and Stop… (destructive), each with one muted line: what it does, or, disabled, why it can't run now. The confirm popover anchors to the cluster. A hairline separates the cluster from expand/close. Below 560 px of header width the cluster moves under the meta line. The shape never changes with state: nothing appears or disappears, a blocked primary stays in place with `aria-disabled` and a two-line tooltip (the action and why), blocked menu items stay listed with their reason. `ServiceControlsPlaceholder` holds its place while the panel loads.
- **Service panel header** (`features/service-panel/service-panel.tsx`, `panel-signals.ts`): a grid of the 44 px logo, the title row (name, one `StatusPill`, staged chip, at most one `AlertsChip` for what the status doesn't say), the actions and the window buttons, then one meta line across the full width: the source as a link (repository to its provider at the deployed branch, image to its registry page in mono, engine or parent app) and the domain as a mono link with ↗ (else the private address), a hairline between, each truncated with an ellipsis and the full value as its tooltip, stacked on two lines below 560 px. A failed deploy's status pill links to that deployment. One state has one indicator: alerts that repeat the status are dropped (the same rule on canvas nodes), and Action needed findings join the one chip as "5 security updates" instead of adding a second. The tab row (`PanelTabs`): Deployments, Logs, Variables, then Commands, Console, Data, Settings; it scrolls sideways when narrow, fades only the edge with more tabs past it and scrolls the open tab into view. Analytics is the last item of the `⋯` menu, under a hairline (a viewer's `⋯` holds only it), never a tab that leaves the panel (D121).
- Toasts: `toast.success|error|warning|info|message(text, { action: { label: 'Open', onClick } })` from `sonner`; styled and iconed by `components/ui/sonner.tsx`. Async outcomes and undo only. Toasts sit at z-45: above page content, floating bars and the phone bar, below sheets and dialogs (z-50), so a toast never covers an open sheet. Every `FloatingBar` (both placements) registers its element with `useFloatingBarSpace()` (`components/patterns/floating-bar-space.ts`, a callback ref), which publishes `--floating-bar-space` (from the highest bar's top edge to the viewport bottom); the Toaster's bottom offset is the larger of its usual inset and that plus 12 px, so a toast never covers Apply or Save (U10, D119). Another bottom-anchored float (the canvas toolbar) uses the same hook.

### 13.5 Guided setup

- `ChoiceTiles` (`choice-tiles.tsx`): `label`, `options: { value, label, description?, media?, disabled?, badge? }[]`, `value`, `onChange`, `columns=2|3|4`, `other?: { label, description?, media?, onSelect }` (full-width row). Native radio group.
- `OptionCards` (`option-cards.tsx`): `label`, `options: { value, title, description, media?, disabled? }[]`, `value`, `onChange`.
- `Stepper` (`stepper.tsx`): `label`, `value`, `onChange`, `min`, `max`, `step`, `unit?`, `helper?`, `consequence?` (live, announced).
- `Wizard` (`wizard.tsx`): `steps: { id, title, summary? }[]`, `current`, `onStepSelect?` (Edit on done steps), children = open step, `footer?` (actions). The page keeps the step in the URL.
- `LiveWait` (`live-wait.tsx`): `media?`, `status`, `hint?`, `timeoutSeconds=90`, `fallback?` (shown after the timeout).

### 13.6 Controls (`components/ui`)

- `Button` variants: `default` (inverted fill, one per region), `outline`, `secondary`, `ghost`, `link` (signal), `destructive` (**outline red**), `destructive-solid` (typed-confirmation dialogs only); sizes `default`, `sm`, `lg`, `icon`, `icon-sm`. Focus: 2 px signal ring, 2 px offset.
- `Badge` (chips): `default` (neutral), `secondary`, `outline`, `ok`, `progress`, `destructive`, `signal`, `staged` (dashed signal), `solid`.
- `Card`: 14 px radius, level-1 shadow, 20 px padding (`CardHeader/Title/Description/Content/Footer`).
- Added: `Tabs` (segmented track: also the Hour/Day/Week look), `Popover`, `Switch`, `ScrollArea`, `Progress` (`tone="default|progress|signal|ok|error"`), `Textarea`. Dialogs 16 px radius with float shadow; menus and popovers float shadow; overlays lighter (30 % / 60 %).

### 13.7 Motion

- Page changes: `app.tsx` sets `defaults.visitOptions = pageVisitOptions` (`lib/motion.ts`): plain GET navigations (and instant visits, which swap on the click) run in `document.startViewTransition`; partial reloads, `preserveState` visits (panels), forms, prefetches and reduced motion swap instantly. CSS in `app.css`: the sidebar (`lr-sidebar`) and top bar (`lr-top-bar`) never animate, the old page (`lr-page`) is gone at once and the new one settles in 180 ms with 4 px; browsers without View Transitions fade the page in.
- Motion on click: `withViewTransition(update)` (`lib/motion.ts`) runs a client-side state change in a view transition (with `flushSync`), e.g. the canvas drawing the service panel; the panel's own visit then passes `viewTransition: false`. Reduced motion or no API: the change just applies.
- Shared elements: `style={sharedElement('svc', id)}` on both ends (e.g. node logo and panel header logo). Names must be unique on the page.

### 13.8 Visual primitives: charts, steps, logs, devices, map, cards

All render with sample data in the "Visual primitives" section of `/dev/design` (`features/design-gallery/visual-primitives.tsx`) and alone on `/dev/design/visuals` (local only; `?theme=dark|light` forces a theme). Every chart renders **nothing** when it has no data (fewer than two points, no buckets, all-zero bars), so pages show the current value or an `EmptyState` instead of an empty frame. Colours: one series is `var(--signal)`; comparisons use `colorForSlot(slot)` (`var(--chart-N)`), at most 4 coloured items, the rest folded into grey `var(--chart-other)`.

**Charts** (`components/charts`, imported per file)

| Component | API | Notes |
|---|---|---|
| `colorForSlot`, `foldToOther` | `colorForSlot(slot: number) → 'var(--chart-N)'` (wraps past 8); `foldToOther(items: Breakdown[], max = 4)` → sorted, top `max` in their slot colour (or position), rest plus every item marked `other` as one grey `{ key: '__other', other: true }` item. `Breakdown = { key, label, value, slot?, other? }` (`other: true` = always grey, e.g. the backend's "Other" usage row). Constants `SIGNAL`, `OTHER`, `TRACK`, `MAX_SERIES`. | Colour follows the entity's stored slot. |
| `Sparkline` | `values: (number\|null)[]`, `label` (aria), `height=24`, `color=SIGNAL`, `area?`, `min?`/`max?` (fixed scale, e.g. 0–100), `gaps?` (`findGaps` result: quiet bands behind the line), `onActiveChange?(index\|null)` (enables hover + ←/→ crosshair). | `null` = gap. Put the current value beside it as text. |
| `StatTile` | `label`, `value: string\|null`, `unit?`, `delta?: { label, tone?: 'good'\|'bad'\|'neutral' }`, `hint?`, `series?: { values, times?, min?, max?, format?, markGaps? }`, `action?`. | The sparkline fills the tile's free height (48 to 120 px), so tiles in a row line up, and starts at the first value (a server that joined partway through the range fills the tile). Hovering it swaps the hint for "13:47: 32%" (or "No reports 18:30 to 09:00" in a gap, with `markGaps`). No series → just the number. |
| `MiniBars` | `bars: { key, label, value, failed?, current? }[]`, `label`, `height=28`, `unit='deploys'`. | Neutral bars, failures red at the base, current period signal, 2 px stubs for zero. |
| `UsageMeter` | `items: Breakdown[]`, `total`, `label`, `format?`, `max=4`, `legend=true`, `height=8`. | Segmented, 2 px gaps, free space = track; one item without slot → signal, no legend. |
| `Meter` | `value`, `max=100`, `label`, `warnAt?`, `criticalAt?` (percent), `height=6`. | Signal unless past a threshold (amber/red only then). `role="meter"`. |
| `Donut` | `items`, `total?` (capacity), `label`, `centerValue?`, `centerLabel?`, `format?`, `size=132`, `thickness=12`, `max=4`, `legend=true`. | Legend with values beside it for ≥ 2 items. |
| `TimeRangeSelect` | `value`, `onChange`, `options`, `label`. | The segmented radio group (one tab stop, arrow keys) behind every range control, also used for small filters ("Absolute / Share"). |
| `RangeSelect` | `page` (`'logs' \| 'analytics' \| 'resources'`), `value`, `onChange`. | The time range of every observe page: Hour, Day, Week, Month (`SHARED_RANGES`) plus the page's own (Logs: 15 min first). Pages never build range options themselves. |
| `TimeSeriesChart` | `series: { key, label, points: { t, v\|null }[], slot? }[]`, `title`, `height=200`, `yMax?`, `formatValue?`, `markers?: ChartMarker[]` (`{ t, label, tone?: 'signal'\|'error', detail?, href? }`), `drill?: ChartDrill`, `table=true`, `empty?`, `markGaps?` (server metrics: offline bands, §9 "Gaps"). | One series = signal area; 2–4 = palette lines + legend with values at the crosshair; > 4 fold into "Other (n)". Gridlines at 0/half/max. Focus the chart and use ←/→/Home/End; Esc clears. "Table" toggles a data table (text alternative). Series share timestamps. Markers are grouped with `groupMarkers` (one tick with a hollow cap and "3 deploys" when they'd touch) and opened through `MarkerLayer`. With `drill`, a click or Enter on a point opens its drill-down popover. |
| `StackedBars` | `times` (bucket starts, ms), `bucketMs`, `series: { key, label, color, hatched?, values }[]` (stacked bottom to top), `title`, `height=220`, `formatValue?`, `markers?: ChartMarker[]`, `drill?: ChartDrill`, `table=true`. | Counts per bucket by category, e.g. requests per hour by status class (2xx signal, 3xx grey, 4xx amber, 5xx red and **hatched**: status colours only where the class is a status) or by project (palette slots of the top four, the rest folded into grey "Other (n)" by the caller, `projectSeries`). Legend with totals (the bucket's values while reading one), readout per series plus total, ←/→/Home/End, table view. Series without counts are hidden; renders nothing when all are zero. Markers and `drill` work as on `TimeSeriesChart` (a marker row of 14 px is added above the bars only when a marker is in range). |
| `MarkerLayer` | `groups` (from `groupMarkers`), `offset` (plot left), `top` (label row), `span`, `onActiveChange?`. | The interactive half of chart markers, shared by the three charts that draw ticks: a hit area per tick, hover previews the list, click, tap or Enter keeps it open; each marker with an `href` is a row linking to its deployment ("did my deploy cause this?" is one click from any chart). |
| `ChartDrill`, `ChartDrillPopover` | `ChartDrill = (window: { from, to }) => { label, href, icon? }[]`; pages build it, usually with `logsDrill({ project, environment, service?, inPanel? })` from `lib/links.ts`: "Logs from 14:00 to 15:00" and "Errors only" (a one-minute point opens ten minutes around it). | A small float popover beside the selected bucket, one link per action; Esc or a click outside closes it. |
| `REQUEST_CLASS` | `components/charts/request-breakdown.ts`: `success` (signal), `redirect` (grey), `clientError` (amber), `blocked` ("Blocked by firewall", violet `--chart-7`, hatched), `detected` ("Would have been blocked", grey hatched), `serverError` (red, hatched), `upgrade`. | One name and colour per request class wherever requests are broken down (Analytics, the server pages, the Security firewall chart), so a blocked request looks the same on every page and never reads as the app's own 4xx. |
| `Histogram` | `buckets: { start, end, total, errors? }[]`, `label`, `markers?`, `height=72`, `onSelect?(bucket)`, `highlight?: number` (epoch ms), `unit='lines'`. | Errors stacked red at the base; deploy markers signal (through `MarkerLayer`, linking to their deployment); hover/arrow readout, Enter selects (the log explorer narrows to that bucket). |
| `formatCompact`, `formatTick`, `formatTooltipTime`, `niceMax` | `components/charts/format.ts` | "1.6K". Sizes, durations, ages and plurals for every page are in `lib/format.ts` (`formatBytes` "4.1 GB" in binary units, `formatDuration` "1m 42s", `compactAge` "2m", `shortAge` "2m ago", `plural`, `dayLabel`, `listNames`). |

```tsx
<StatTile label="CPU" value="34" unit="%" hint="avg 29%"
    series={{ values: cpu, times, min: 0, max: 100, format: (v) => `${v}%` }} />
<UsageMeter label="Memory by project" total={server.memoryBytes} format={formatBytes}
    items={projects.map((p) => ({ key: p.id, label: p.name, value: p.memoryBytes, slot: p.colorSlot }))} />
<TimeSeriesChart title="CPU, last hour" yMax={100} formatValue={(v) => `${Math.round(v)}%`}
    series={[{ key: 'cpu', label: 'CPU', points }]} markers={deploys.map((d) => ({ t: d.at, label: d.sha }))}
    empty={<p className="type-body text-muted-foreground">No metrics yet.</p>} />
```

**Steps** (`components/steps`)

| Component | API |
|---|---|
| `StepIcon` | `status: 'succeeded'\|'failed'\|'running'\|'pending'\|'skipped'\|'canceled'`, `size=18`. Pair with text (`STEP_STATUS_LABEL`). Spinner is static under reduced motion. |
| `ProgressRing` | `components/progress-ring.tsx`, the one spinner: an amber arc on a faint amber ring (`tone="current"`: the text colour, for busy buttons). `StepIcon` running, `StatusIcon` progress, `Spinner`, toasts and banners all draw it. One spinner per thing in progress: a deployment row with a step track shows it on the running step only. Static under reduced motion. |
| `StepList` | `steps: { id, name, status, summary?, duration?, chips?, content? }[]`, `defaultOpen?: string[]` (default: failed steps with content). Rows with content are buttons (`aria-expanded`); others are static rows. `StepChip` (`tone='neutral'\|'error'\|'warning'`) for "1 error". |
| `RunStrip` | `runs: { key, status: 'ok'\|'failed'\|'none', label }[]`, `label`, `height=20`. |

**Log explorer core** (`features/log-explorer`; the page is in §13.9)

| Piece | API |
|---|---|
| `LogEntry` | `{ id, time (ISO), level: 'error'\|'warning'\|'info'\|'debug', service, replica?, server?, deployment?, stream?, message (raw, ANSI ok) }`. |
| `parseLogQuery`, `serializeLogQuery`, `toggleFilter`, `matchesQuery` | Query grammar: `service:api -level:debug server:"fra 1" "connection refused" timeout`. Keys `service`, `level` (aliases warn/err/fatal), `deployment`, `server`, `stream`; `-` negates; same key OR'd, different keys AND'd, text terms must all appear (case-insensitive). Unknown keys stay text. The server-side search (`LogSearch`) applies the same semantics. |
| `QueryBar` | `value`, `onChange`, `placeholder?`. Parsed filters as removable chips; `/` focuses, Esc clears. |
| `Histogram` | from charts (above); `bucketEntries(entries, from, to, count)` buckets loaded lines. |
| `FilterRail` | `groups: { key, label, options: { value, label, count, mono? }[] }[]`, `selected: Record<key, string[]>`, `onToggle(group, value)`, `collapseAfter=6`. `countFacets(entries)` builds groups from loaded lines. |
| `LogTable` | `entries`, `selectedId?`, `onSelect?`, `highlight?` (lowercase terms), `live?`, `hideService?`, `context?`, `empty?`. Virtualized fixed 28 px rows (100k lines scroll at ~60 fps) under a fixed header row (Time, Level, Source or Where, Message); columns follow the table's own width (container query: the day from 672 px, milliseconds from 448 px, the source from 512 px). Selected row grey; error rows red text on a faint red wash and keep their level chip. A JSON line shows its `msg`/`message` (`structuredLine`, `structured.ts`); search and copy use the raw line. One tab stop, ↑/↓/PgUp/PgDn/Home/End move the selection and keep it in view. |
| `LogDetail`, `LogMessagePane` | `LogDetail`: `entry`, `hrefs?: { deployment?, server? }`, `title?` ("Log details"; `null` in a sheet, which shows the level and service instead), `onClose?`, `onPrevious?`, `onNext?`, `footer?`, `messageClassName?`. Header with previous, next, copy, close; facts in titled groups of label/value rows (Line: time, level, stream; Source: service, replica, server; Deployment: deployment, environment, project); its body scrolls on its own. `LogMessagePane`: "Message" with a collapse chevron over the full message, wrapped, JSON pretty-printed. |
| `LevelBadge`, `AnsiText` | `AnsiText` (`features/logs/ansi-text.tsx`): `text`, `highlight?`. Text nodes only, ANSI toned to the palette; also used by the deployment `LogViewer`. |

**Devices** (`components/devices`)

- `DeviceImage`: `device: DeviceKind`, `status: 'online'\|'busy'\|'unreachable'\|'offline'\|'pending' = 'online'`, `size` (rendered width: 64 lists, 120 tiles, 200–232 card stage, 300 hero; height = width × 10/16), `alt=''` (decorative by default; the name and status are next to it). LED overlay green/amber/red/grey, unreachable desaturated, offline greyscale 55 %, pending 55 % without LED; `unknown` is the server as a flat silhouette.
- Kind → render (`DEVICE_RENDER`): `cloud`, `dedicated`, `vm`, `unknown` → server; `compact` → mac; `minipc` → nuc; `sbc` → raspberry-pi; `laptop` → laptop; `tower` → tower; `nas` → nas. `DEVICE_LABEL` gives the words ("Mini PC"). LEDs: the laptop's is the camera light in the notch, the tower's sits on the top band above the grille, the NAS uses its top status light.
- Assets: `public/images/devices/{server,mac,nuc,raspberry-pi,laptop,tower,nas}@{1x,2x}.webp` + `@2x.png` fallback, 320 × 200 canvas at 1×, baseline y = 162. Regenerate with `make device-art` (Docker tool image `launchroom-dev-device-art`, offline; `dashboard/scripts/device-art/process.py`): keeps the render's alpha (flood-fills an opaque background if a render arrives on white), drops the render's own floor shadow and specks, paints out vendor marks (apple, raspberry), repaints a display (`screen=`, the laptop's wallpaper) as a calm switched-off screen, scales to equal visual weight, stands every device on the baseline with the same two-ellipse contact shadow, exports WebP/PNG and `device-art.generated.ts` (LED positions). `scripts/device-art/sheet.py` renders a contact sheet. Add a render: drop the PNG into `docs/design/devices/`, add a `Device(...)` row (marks, LED, optional `screen`/`screen_keep`, `max_h` for tall devices) and map kinds in `DEVICE_RENDER`. `sheet.py <out> <dest>` draws the contact sheet with the LED positions.

**Map** (`components/map`)

- `ServerMap`: `locations: { id, label, sublabel?, lat, lon, servers, status?: 'ok'\|'unreachable', edge? }[]`, `links?: { from, to, relayed? }[]`, `height=360`, `legend=true`. Region list (sorted by servers) left, dotted map right (hidden below `md`), bubbles sized by servers, square ring = edge, solid/dashed signal arcs, hover links list ↔ map, greedy label placement. Land dots use the `--map-land` token (§13.1). `variant="split"` (default: list left, map right) or `"stacked"` (map on top, list below; one-column slots such as the Servers overview, which shows it from one place on).
- Land dots: `land-dots.generated.ts` (Natural Earth 110 m land, public domain, 2° grid, 3751 dots as one path). `project(lat, lon)` maps onto the grid. Regenerate with `make world-map` (downloads the GeoJSON once).

**Cards** (`components/cards`): presentational, page streams wire data.

| Component | API |
|---|---|
| `ObjectCard` | `title`, `href?` (whole card clickable via a stretched title link; inner actions need `relative z-10`), `media?` (150 px recessed stage), `mediaLabel?` (chip top-left), `mediaMeta?` (top-right), `titleMedia?` (a 20 px mark before the title, e.g. `ProjectIcon`), `status?`, `meta?`, `chips?`, children, `footer?` (facts row), `staged?` (dashed signal outline), `tone?`. `CardChip` (`outline?`), `ObjectCardSkeleton` (fades in after 300 ms, no shimmer). |

### 13.9 Page patterns

Composites for whole pages. Reuse them instead of re-deriving a page's look.

**Sidebar header and footer** (`features/app-shell/app-sidebar.tsx`, `team-switcher.tsx`, `features/teams/create-team-dialog.tsx`): the header is **one row**, the mark alone (28 px in a 40 px hit area, no wordmark, links home) then the team selector (name, the servers' line under it, chevron; no tile next to the mark). The servers' line is a status icon plus words ("2 servers online", "1 server down", "Disk almost full on fra-1"); without access to servers it shows the role. The team menu starts with the team's name and "You're an owner", then the servers' line as an item that opens Servers. On the icon rail the two stack: mark (24 px) above the team's initial in a bordered neutral 32 px tile; the team menu opens to the right there. The team menu ends with a separator and **+ Create team** (owners/admins, `teams.canCreateTeam`), which opens a small dialog: title "Create a team", one sentence, a "Team name" field, Cancel / Create team. The footer is the bottom group (Activity, Docs, Settings), attention notices such as the heavy-load card, the account row, then one muted `type-small` line "launchroom v0.1.0" (the shared `version` prop), hidden on the icon rail. The account menu holds Profile, Theme (a submenu: System, Light, Dark), Keyboard shortcuts (`?`), Release notes ↗ and Log out. Phones get the same layout in the sidebar sheet.

**Recommendations** (`features/onboarding/two-factor-recommendation.tsx`, `features/git/webhook-reachability-note.tsx`): a calm, non-blocking card or callout: neutral icon tile, one bold line, one sentence, a quiet "Not now" and an outline action. Never a modal, never a redirect. Used for "Add two-factor sign-in" on Get started (D33) and "GitHub can't reach this dashboard" before connecting GitHub.

**Settings** (`components/settings/settings-card.tsx`): every settings page (team, instance, personal, project, the settings part of a server) is a stack of `SettingsCard`s under the page title, 40 px apart.

| Piece | API / rule |
|---|---|
| `SettingsCard` | `title?`, `description?` (one sentence), `actions?`, `footer?` (quiet recessed strip: a hint, `[skip preview]`), children = rows. One card per topic; no card titled like the page. |
| `SettingsRow` | `label`, `description?` (one line), `media?`, `htmlFor?`, `inline?` (keep the control right on phones: switches, chips, ⋯), `align`. Label left, control right (inputs `sm:w-72`, numbers `w-24`). |
| `SettingsBody` | A block inside a card that isn't a row (a password form, recovery codes, option cards). |
| Saving | Instant settings (name, switches in a form) save through the floating `UnsavedBar`, never a Save button per section. Switches that are their own action (secrets policy) apply on toggle. Endpoints that save one object (a preview database strategy) keep a small outline Save in the card footer. |
| Modes | A choice between 2–3 behaviours is `OptionCards` under a `Section`, not a select (fork previews, preview databases, restore mode). |
| Danger | A `SettingsCard` row with an outline-red button; the typed confirmation lives in the dialog. Never a red-bordered box. Only for the page's own subject (the project, your account); items in a list (a git connection, an invitation) are removed from their row or `⋯` menu with a confirm popover. |

**Typed confirm** (`components/patterns/typed-confirm-dialog.tsx`, `TypedConfirmDialog`): the one dialog for steps that can't be taken back (delete project, delete account, the moves' hand-over and server steps; server removal next). Title as a question ("Delete shop?"), the object as a chip (name, optional muted detail), **Deleted** (`goes`, a red − per line) and **Kept** (`kept`, a ✓ per line: "Every snapshot in your backup destination"), extra fields (`children`: the final-backup checkbox, a password), then "Type `shop` to confirm" (`expected`; left out when a password confirms). The confirm button is the solid red `destructive-solid`, enabled only when the text matches and `ready`; the server's error shows under the field. Controlled (`open`, `onOpenChange`), so the trigger stays with the page. Reversible actions keep `ConfirmPopover`.

**Guided checklist** (`features/onboarding/step-card.tsx`; get started, recovery): `StepCard` (`status: done|pending|skipped`, collapsed = one row with `StepMarker` (`components/steps/step-marker.tsx`, the numbered 32 px marker the dashboard-domain steps also use), title and result; the open step is the one card with a ring) and `ProgressRing` (done/total, monochrome) in the `display` header. One step open at a time; finishing a step opens the next.

**Auth frame** (`features/auth/auth-frame.tsx`): `AuthFrame` (`title`, `description?`, `media?`, `footer?`) is the whole page for login, 2FA challenge, password reset, verify email, confirm password and invitations: plain background, the mark at 48 px (the cloud is wider than tall, so it needs the larger box to weigh as much as a 40 px tile), one title, one sentence, the form (max 360 px), the instance host in `mono-small` muted at the bottom. `PasskeySignIn` first, then `OrDivider` ("or", sentence case), then email. `AuthNotice` for "We sent a link". These pages render without a layout (§13.2); setup uses its own wider frame with the connected server.

**Two-factor enrolment** (`features/account/two-factor-setup-modal.tsx`): one calm full-height step, not a dialog stack: title, one sentence, a 240 px QR on a white tile (both themes), the setup key in mono with copy, the 6-digit field and one primary "Turn on two-factor".

**Canvas** (`features/canvas`): groups are derived (`groups.ts`: Public = has an address, Internal = workers, crons and services without an address, Data = databases) and drawn as `GroupFrame`s: two or more services get the frame (18 px radius, 3 % wash, label + icon + count), one service only the label; nothing with one group or when the user's arrangement makes frames overlap (`framesFor`, tested). "Tidy" (`autoLayout` with `partition`) lays groups out as columns Public → App → Data. Nodes and lists use `ServiceGlyph`, which is the `Logo` tile (monochrome) behind the canvas' glyph keys. Adding: the floating toolbar's Add (desktop) and the list view's "Add a service" (phones) open the **Add a service** sheet: two columns of equal rows (32 px logo, title, one line), one on phones. Phones get `CanvasList` (grouped cards with the same chip, broken references and first-deploy strip). **Previews settings** (`features/previews`): `PullRequestsNeeded` (recessed stage with the pull request icon and the GitHub, GitLab and Gitea marks, one heading, one sentence, Connect GitHub, Learn more) replaces the settings without a connected repository; with one, the switch, three decision cards and a collapsed **Advanced** whose trigger is a one-line summary of its values (`advancedSummary`).

**Staged changes** (`features/staged-changes`): on the canvas the primary affordance is `StagedToolbarButton` at the end of the floating toolbar, bottom centre where changes are made: a dashed signal dot, "4 changes" in signal, then the toolbar's only filled button "Review & apply →" (signal fill); it renders nothing when nothing is staged, so the toolbar is unchanged. Phones show it as a one-button floating bar under the service list. It is the toolbar's last tab stop, and Shift+D opens the review (`aria-keyshortcuts`). The top-bar pill is hidden on a canvas with services (no duplicate) and stays on every other project page, where there is no toolbar. The top-bar pill (dashed signal) reads "4 changes" with a filled "Review & apply" (or "3 new services" with "Deploy" before the first deploy), count only on phones, and is hidden when nothing is staged, including an environment without services. It opens `StagedChangesSheet` (grouped by service, `+`/`~`/`−` gutters, one effect per service, the description naming what applying does: "Applying rebuilds web, and restarts api and worker." from `effectSummary`, per-item discard, blockers as a callout with in-place Fix, and the primary "Apply 4 changes"). Staged changes are applied, never "deployed" or "saved" (D75): only services deploy, and applying can restart running ones. Inside the service panel `ServiceStagedBar` floats at the bottom of the sheet ("2 changes", "api will restart", Review, Discard, Apply; "4 changes in 2 services", "api will restart", Review, Apply when other services have changes too, from `stagedCountLabel`; `placement="inline"`), and the panel header's "Review & apply" steps aside while it shows; page-level forms use `UnsavedBar` (`placement="page"`). One bar at a time per surface.

**The review before Apply** (D122): a short gap goes first as an amber `Callout` ("web updates with a short gap", the server and the few seconds offline) and turns the primary into **Apply with a short gap**; services whose settings allow the gap get one quiet line. Staging without traffic is an expert choice under **More options**. A disabled Apply sits in a `ReasonHint` ("Fix the broken reference first." with **Open its variables**); the panel's `StagedBar` shows its `disabledReason` in place of the summary. Discard names its scope ("Discard web's changes", "Discard all 4 changes"), and its confirm button says Discard. Words live in `features/staged-changes/review-words.ts`.

**Settings the code reads** (`features/variables/unset-variables-card.tsx`, D122): Build's one card for unset references: a 36 px recessed icon tile (amber ⚠ only when something is required), one sentence with the count and what it means ("Your code reads 86 settings that aren't set." / "Most have a default in your code. 22 don't."), the groups as count chips (Required with a check when none), then hairline-separated groups: Required rows with **Add as a secret**, Common keys as mono chips with **Add the common ones** (`CommonVariablesDialog`: one field per key, prefilled suggestion, secret by name), Optional folded (no default first, then "Have a default in your code (N)" as its own closed disclosure of quiet chips), every chip group capped at 12 with a **Show all N** chip and a search field when it holds more than 20 (`visibleKeys`), and a recessed footer with Learn more. Never one warning per variable.

**Variables tab** (D122): words beside each key instead of bare icons (Secret, from postgres, Build, launchroom.json; the sentence in the tooltip), a staged row's effect after its chip ("Changed, restarts with the same build"), "Not live yet" with an amber ⚠ and one callout, the folded "N variables added by launchroom" list with a line each, and the "Trying to connect a database?" row (recessed icon tile, one line, **Connect postgres**).

**Deploy outcome toasts** (`features/deployments/deploy-toasts.tsx`): `ProjectDeployToasts`, mounted once by the project layout, watches the project's persistent environments (and the open preview) and toasts "web is live · Open" / "web failed to deploy · See why". Pages don't mount their own.

**Deployments list** (`features/deployments/commit-group.tsx`): days as headings, one `CommitGroupCard` per commit (message, sha, who, environment, age), one row per service (status word, logo, name, failure line, neutral duration bar against the service median, duration, ⋯).

**Activity rows** (`features/activity/activity-feed.tsx`): the kind icon, the sentence block (one or two lines) and the time column are centred on one axis (`items-center`, rows at least 64 px), so one-line and two-line rows read the same. Commit cards and history rows put `CommitAvatar` before the commit message.

**Deployment detail** (`features/deployments`), one `wide` column: header (logo, commit message as title, service · environment · who; Logs + Redeploy/Promote right) → `FailureCard` first when failed → `OverviewCard` (stage left while under way: `DeploymentStage`; finished: a summary strip with the segmented `StepBar` and full-width facts; status, duration, environment, built on, source, domains; footer: created, revision, raw id with copy) (outcome title, the reassurance "still serving …", cause, fix, the quoted error line, actions: the one-click fix, jump to line, copy command; no red frame) → Steps (`LogViewer`, one virtualized list of collapsible step headers and log lines; running step followed, failed step open at its first error with error lines highlighted, successful deploys collapsed with durations; search, expand all, wrap, timestamps, copy and download in its toolbar) → `RelatedCards` (runtime logs, configuration, previous deployment, build history). Steps is the complete log; there is no separate Full log section.

**Deployment stage** (`features/deployments/deployment-stage.tsx`): a recessed, bordered column (`rounded-[10px]`, at least 240 px tall on wide screens) in three bands. (1) Caption: a 12 px `StatusIcon` and one medium `small` line of what happened, the count right in muted. (2) The picture, only when there is something physical: the replicas' servers side by side (`DeviceStage` with a transparent background, render 168 / 136 / 104 px for one / two / three servers; replica tiles are the service `Logo` at 32 px for up to three per server on one or two servers, else 20 px; states: solid with `shadow-card` running, dashed `status-progress` with its soft fill starting, `status-error` border and soft fill plus a 14 px red ✕ dot failing, dashed at 50 % draining; name and "2 running" under the device; each server links to its page), or the build server (148 px) with a 32 px dashed amber hammer tile while building or a red ✕ tile after its build failed, or a dashed hourglass slot while queued. (3) The rollout timeline: one lane per step (`grid-cols-[92px_1fr_48px]`: label, a `bg-hover` track 4 px (6 px when it is the whole stage), duration or the waiting word right); bars sit at the step's start offset with its length (at least 4 px), done `foreground/40`, running `status-progress` (grows on the shared clock against max(elapsed × 1.15, the service's median deploy)), failed `status-error`, canceled `status-idle`. Without a picture the timeline fills the stage, centred. (4) Footer on `--card` with a hairline: a `MetaLine` of the outcome ("Took 2m 50s", "Running for 41s", "usually 45s", "Still serving c663a95", "Served for 3 days"; shas link to their deployment). Colour only for status, always next to a word or icon.

**Service panel Deployments** (`features/deployments/deployments-tab.tsx`): the current deployment pinned in its own card (`rounded-xl border bg-card shadow-card`) with a recessed action row (View logs, Redeploy), then a "History" label and a second card of rows divided by hairlines, newest first, five until "Show all N". Every row is the same three-column grid (`24px | 1fr | auto`, `px-4`): the 24 px `CommitAvatar`; the commit message (`body` medium, truncated, the row's link) over a `small` muted `MetaLine` that starts with the status (12 px `StatusIcon` + word; while running the step word and a ticking `Elapsed`) then sha (mono), who, age, duration, and the failure's first line in red under it; the `⋯` menu (Open, Roll back to this, Redeploy this version, Cancel). Compact rows are `py-3` with hover; Roll back appears on hover on wide panels and lives in `⋯` on phones. The **current deployment** (in progress, else live) is the pinned card's row, expanded (`py-4`, `aria-current`): the same columns plus the branch in its meta line and, under the text column, the step track (step icon, short name, time; the running step medium with a ticking time, failed red, waiting muted; 16 px apart, no connectors, so a wrapped line starts clean), or the stopped line. No buttons in rows: the title's link covers the whole row (`after:absolute inset-0`), so every row, the expanded one included, is one click target with `hover:bg-hover` and an inset focus ring, and opens the deployment (its logs; `DeploymentLink` prefetches on hover). Actions are in `⋯` (Open deployment, Roll back to this, Redeploy this version, Cancel deployment); the rollback confirm shows Now live → Roll back to.

**Log explorer** (`features/log-explorer/log-explorer.tsx`, page `projects/logs`, full-bleed): one toolbar row (query bar, range 15m · 1h · 24h · 7d, Live; on team and project logs an outline "Trace a request" that opens `TracePastePopover` before the download menu), the histogram with deploy markers and errors stacked red, the filter rail (counts) left, the lines in one bordered, rounded container filling the height. Selecting a line splits the container (when it is at least 760 px wide, a container query): the list keeps the top with the message pane under it (about 42 %, collapsible), "Log details" runs the full height on the right (380 px, 440 px from 1100 px). List, message and details each scroll on their own; the page never does. Narrower containers (the service panel) show the details over the list, message included; phones get a sheet. Esc closes. The service panel's Logs tab is the same explorer scoped to one service (no rail, no service column). Empty state: one sentence plus "Widen the range" / "Follow live". Search is server-side: the count line reads "59 matching lines · all environments" ("newest 5,000 shown" when capped); on the project Logs tab a segmented "production · All environments" sits before Source; the team **Logs** page (owners/admins) is the same explorer, full-bleed in `Page size="full"` with a fixed height so only the table scrolls. Wide scopes put the origin in the service cell, muted ("staging / web", header "Where"), never an extra column, so the message keeps its width next to the drawer; no Live outside one environment. Settings → Logs (`features/logs/log-retention-settings.tsx`): one `SettingsCard` per environment (switch row; Keep for / Up to selects only while on), stored size in the footer with the card's outline Save.

**Request trace / Ray** (`features/request-trace`, page `trace`, [23](23-request-trace.md) §7): the title is always "Ray"; under it the identity line (`StatusPill` with the visitor's status, tone by request class; method, domain and path in mono; time ago with the exact time in a tooltip; the short request id linking to its logs, with copy) and the server's summary as a muted lead. Actions right (Open logs, Open firewall when flagged); Copy link and Paste another ray in the top bar. One card: a recessed canvas with the dot grid (`.trace-dots`) holding the path as cards (14 px radius, picture on an 88 px recessed stage, name with its state, rows of icon, label and value right, an "Answered" foot with the status pill and why on the card that answered): Visitor, Edge server (device art), Firewall (its own card with a check, ✕ or eye decision mark and word: Allowed, Blocked, Would block), Service or Dashboard ("Runs on" with a small device when another server runs it), or a dashed "No service" ghost. Not-reached cards are dashed and quieter. Straight 1.5 px lines at the stage's middle: solid where the request went, dashed beyond, red dashed with a ✕ pill on a failed connection; no timing pills on the lines (times are the cards' "Time here" rows and the TTFB bar). No entrance animation: the canvas renders in its final state at once. A 5 px flying dot travels the taken lines (1.6 s each, one at a time, rest between runs, paused while hidden, none with reduced motion) and fades where the request ended, a blocking ✕ pulsing once as it arrives. Footer: TTFB (info tooltip, total in `stat`), one segmented bar (edge `--chart-other`, the service `--signal`) with the segments named and timed above it and ticks for Received, Sent to the service, First byte below. Then "Rules that matched" (decision mark, score and mode, Allow requests like this primary; rows of rule id, CRS message and a category chip with icon). No details table. Cards side by side while they fit, else one column with the picture left and vertical lines. Paste field: `TracePasteForm` / `TracePastePopover` (`trace-paste.tsx`; label, hint, inline error, ⌘/Ctrl+Enter submits); without a ray the page shows the ghost path above the form.

**Service backups** (the service's Settings → Backups, `features/service-settings/backups-section.tsx` around `ServiceBackups` in `features/backups/backups-tab.tsx`, inspired by Umbrel's storage manager; its sections are h4 under the page title): a protection card (backup status word as the heading, the schedule in one sentence, "Back up now" outline right; recessed facts strip: next backup, keeps, stored in), the snapshot timeline (dots on a hairline rail, newest first, grouped by day under Today / Yesterday / weekday and date with only times in the rows, six shown: when, why, short id, size, and a download icon plus an outline **Restore…** at the end of each row), the restore dialog (`OptionCards` "As a new service", the default and safe, and "Into postgres"; a recessed `dl` of facts: From with zone, Size, the new service's name; a ✓ list of what happens, the in-place stop line amber with ⚠ and "A backup of <name> as it is now is taken first, so you can go back."; typed confirmation only in place), a "<copy> is ready" card on top for a day after a restore as a new service (Look at its data, Swap it in…), and one History list of restores and runs. No tables. Restore verification and point-in-time recovery (docs/14 §10): the facts strip has **Last verified** (✓/✕ + time, a quiet "Verify now" link); Postgres gets a **Point-in-time recovery** card under it (heading + one sentence + switch right; facts: status word, "Since <start>", how far back as a small select) whose body, once restorable, is "Restore to a point in time": a seconds date-time picker with "Newest" and "1 hour ago" chips, the zone and window (or an inline error) under it, and **Restore…** right; a **Trend** section (bar strip of one backup kind, height = size, failed = short red bar with ✕, then three facts) sits above History; History leads with the newest verification ("Verified restorable · snapshot …", what was restored and counted).

**Move** (`features/moves`, docs/08 §20): `TransferStrip` (two device cards, tags, `ghost` for a machine that hasn't connected, `gone` for a retired one, the step on the arrow), `MoveProgress` (grouped: Needs you, Moving now, Up next, Not moving, Moved), `DnsSwitchList` (record rows: kind, name with copy, a recessed list of type chip + value with copy, "Replaces …", status icon + word on the right, the check message; `preview` hides the checks), `ContinueCommand` (callout with the copyable command), `MoveBlockers` (amber callout, one row per service with a link), `ActionRow` (a button with its disabled reason beside it). Confirmations (Stop, Cancel) are popovers anchored to their button.

**Move data** (`features/data-transfer/`, docs/14 §12.6), a section of the service's Settings → Backups under Restore: databases get **Import data…** (outline) and **Download now** (ghost) in one row; services with volumes list each volume (mount path in mono) with **Import files…** and **Download**; engines without imports say so in one line; a server that can't do it yet shows one ⚠ status line instead of enabling the buttons. A selected snapshot gets a ghost **Download this backup** next to the restore button. Runs (imports and downloads) are one list of rows: `Status` word + "what into where", relative time, the live step line from the server while it runs ("Fetching 120 MB of 400 MB"), the outcome in one line ("14 tables · 48 MB · in 1m 13s · from PostgreSQL 15.8"), warnings as quiet lines, errors in `type-mono-small`, **Try again** on failures; a ready download is one primary **Download <file> (412 MB)** button (a fresh one-use link each click) with "Kept until 14:30". Actions use the signed-in session and check permissions without another password prompt. The **import sheet** (`SidePanel`, md) has three numbered `SheetSection`s on one scroll: *1 · Source* (`OptionCards` "From a dump file" / "From a connection URL"; a dashed drop zone that uploads at once and resumes after a reload, a progress card with percent, size of size, speed and time left, then the file with what was detected; the URL is a password-type mono input with **Check connection** and a ✓/✕ line), *2 · Target* (one sentence from the inspection: "postgres is empty" / "postgres has 14 tables (48 MB)"; then "Replace everything" or Merge / Replace contents as `OptionCards`, "Stop umami while importing" and "Leave out the top folder uploads/" checkboxes, owner "Keep from the archive" / "Set an owner" with UID:GID defaulting to the volume's owner), *3 · What will happen* (a numbered list, the missing safety snapshot as an amber ⚠ line, typed confirmation when data is replaced). The footer's primary button says **Import** or, red outline, **Replace and import**.

**Project settings** (`pages/projects/settings.tsx`): `Page size="settings"` with a `SettingsShell` (route mode): General · **Environments** (Environments, Previews) · **Configuration** (Config file, Logs) · Danger zone. General: a Project card (name, icon, slug) + Secrets card. Config file: `ConfigFileSettings`. Environments: environment cards (name, kind chip for production/preview, what deploys it, revision · age, services; ⋯ for rename/triggers, compare, resume, delete) and "New environment" as a dialog. Previews: on/off card, "Which pull requests" rows, fork policy as option cards, Access switches, one option-card group per database, Automated tests (bypass secret).

**Settings shell** (`components/settings/`): the one layout of every settings surface, so account, team and launchroom settings (`/settings/*`), project settings and the service panel's Settings tab look and behave the same. Extracted from the service settings.

| Piece | API / rule |
|---|---|
| `SettingsShell` | `label` (landmark name: "Settings", "Project settings"), `groups`, `current` (page beside the sidebar), `requested` (page in the URL; null on the list URL), `hrefFor(page \| null)`, `onNavigate?`, `index`, `onSelectOther?`, `emptyHint?`, `dirty?`, `notice?`, children = the page. An `@container/settings` grid: 208 px sidebar (sticky) + 40 px gap + page (max 760 px, `@container/page`) from 768 px of container width; below, the drill-down list on the list URL and the page with an "‹ All settings" back row otherwise. **Two modes**: with `onNavigate` pages switch client-side and the surface keeps visited pages mounted (`data-settings-page`, `hidden`), so edits survive switching (service panel, `router.push`); without it every page is its own route and the links are Inertia `Link`s (`/settings/*`, project settings). The list URL (`/settings`, `/p/{project}/settings`, `/s/{service}/settings`) shows the first page on wide screens and the list on phones. |
| Groups | `SettingsNavGroup { id, label \| null, pages: { id, label, icon, summary?, dot?, keywords? }[] }` (`components/settings/types.ts`). Every page is listed directly, no sub-menus; a group title is optional (General on top and Danger zone at the bottom have none). `summary` is the phone row's quiet line, `dot` a quiet signal dot with its screen-reader text ("Update ready"). |
| `SettingsSidebar` | Small group titles (`type-small` medium, `text-faint`) as `h3`s tied to their `ul` with `aria-labelledby`; rows 36 px: 16 px icon, label, dot right; active = `bg-hover` + medium and `aria-current="page"`; a signal dot marks unsaved edits (`dirty`). `nav` with `aria-label`; ↑/↓/Home/End move between pages. |
| `SettingsDrillDown` | Phones and narrow containers: the same groups as cards of 64 px rows (36 px recessed icon tile, label, one quiet summary, chevron). |
| `SettingsSearch` | A 36 px field (search icon, `/` key hint, clear ×) on top of the sidebar or the list; `/` anywhere in the settings and ⌘F/Ctrl+F while focus is in them (or on the page body) focus it, on a phone page after going back to the list. With a query the results replace the list: page name in muted `type-small`, then rows of title + one muted hint, the active row `bg-hover` with a faint ↵ (on phones one card per page, 56 px rows). ↑/↓ move, Enter opens, Esc clears and then leaves. Combobox + listbox semantics with `aria-activedescendant`. |
| Search index | `buildSettingsIndex(drafts, groups, { pages?, extra? })` (`components/settings/search.ts`): drafts `{ target, label, hint, keywords, anchor?, fallback?, when? }`, filtered by the same rules as the sidebar (a draft whose page isn't shown drops out); `pages: true` adds one entry per page; `extra` names targets outside the settings (none in the service settings since Variables became a page). Every query word must start a word of the title, page or keywords. Indexes: `features/service-settings/settings-index.ts`, `features/settings/settings-index.ts` (`/settings`), `pages/projects/settings.tsx`. Rows and cards carry `setting="…"` (`SettingsRow`, `SettingsCard`, `OverrideRow`) or `data-setting`; the chosen row is scrolled to the centre, gets `data-setting-flash` for 1.6 s (app.css: signal-soft tint + 2 px signal edge on rows, a 10 px signal-soft halo on cards and sections, 700 ms fade) and its first control is focused, also after a route change. |
| `SettingsPage` | `components/settings/settings-page.tsx`: `title` (20/28 semibold), `description?` (one sentence), `actions?` (≤ 1 primary), `level` (1 on full pages, 3 in the panel), then the page's cards 32 px below. Pages that open with their own intro (Move launchroom, Logs) get no description, so nothing doubles. |

**Service settings** (`features/service-settings`, docs/08 §16): the panel's Settings tab is a `SettingsShell` in client-side mode.

| Piece | API / rule |
|---|---|
| Layout | `SettingsTab {context, section}`: groups from `settingsAreas(context)`, summaries per page, the index from `settingsIndex(context, areas)`, `onNavigate` = `router.push` within the panel, dirty dots from `useDirtySections()`. The tab opens the panel full width (width transition `slow`). |
| `SettingsPage` (service) | The shared `SettingsPage` at level 3. `SaveRow` (the UnsavedBar) only shows for the open page; `stages="restart|rebuild"` when saving stages (the Save and apply / Save for later split button), `fields` + `labels` (`{ key: [label, anchor] }`) to name what changed. |
| `OverrideRow` | Detected + Override as a row: label, "Detected `value`" in mono under it (or a fallback sentence), Override switch right; on, an input replaces the line and off resets. `source` changes the word ("From the environment:", "Pinned by launchroom:"). |
| Object heroes | Source/Build start with the thing itself in a card: 44 px logo tile, mono name with copy, 24 px outline chips (branch, root, tag, toolchain), a recessed footer for state ("Up to date · main at 3b7d5e1 · 2 h ago"). |
| Domain card | Header (icon tile: lock when the certificate is issued, globe otherwise; mono hostname 15 px; status pill), then `DomainPath`: three columns DNS → HTTPS → Traffic (label, status icon + word, one line) with a faint arrow between; rows on phones. A step turning green on screen re-mounts its status row with `animate-enter` (staggered 120 ms DNS → HTTPS → Traffic, `motion-safe`). The proxy note (`ProxyNote`) under the steps when the check sees one. DNS setup in a recessed block: copyable record rows (type chip, name, value), the provider line (`CloudflareRecordHint`) and `CheckFreshness` ("Checked 4 seconds ago, checking again every 20 seconds"). Switch rows at the bottom; Remove is the last, destructive item of the ⋯ menu, confirmed in an anchored `ConfirmPopover`. |
| Server placement card | `ServerPlacementCard` on `DeviceStage` (150 px recessed stage, device 168 px; things stand on the device's top edge using the art's body box). Replicas are `ReplicaUnits`: service-logo tiles (32 px up to four, 20 px beyond), dashed signal = added by the draft, hollow dashed = going away. `CapacityBar` per resource: grey others, signal this service, track free, amber only past the total, `role="meter"`. Ineligible servers: art at 45 % greyscale and the scheduler's reason instead of the place. Rule menu in the footer. |
| `ResourceSlider` | Native range over sensible steps (CPU 0.1 … 64, memory 128 MB … 64 GB) ending at the biggest eligible server; value in `type-stat`, total for all replicas right, signal fill, amber when larger than any server. |
| Strategy pictures | Spread/Pack option cards carry a 3-server mini picture (signal replica blocks on outline servers). |
| Volume card | Left: `DeviceStage` with the volume as a 40 px drive tile standing on the server (dashed signal tile before it is placed); right: mount path, status pill, a two-fact strip (Size, Backups with a shield icon) and a footer with "Backups →". |
| Edge servers | Under the domain cards: `type-label` title, one muted sentence, then a grid of tiles (1 column, 2 from `@md/page`, 3 from `@2xl/page`): 80 px recessed well with the `DeviceImage` (size 80, never scaled on one axis, LED from the art), name in `type-body` medium, `ServerStatus` below. Never inline device art in running text. |
| Platform domain | `AppsDomainPicker` (`features/domains/apps-domain-setup.tsx`), the same on Get started and Settings → Network: "Use my domain" / "Use a free address" `ChoiceTiles`, the domain field, `PlatformDnsRecords` (the wildcard A/AAAA rows like the domain card's records, name and value copyable; a progress line while the server's address is unknown) and the live check (`DnsCheckResult`, every 10 s until green). `mode="onboarding"` ends in Continue / Continue anyway; `mode="settings"` keeps checking and records the verification itself, `framed` puts the body in a card. A Cloudflare-proxied wildcard shows `CloudflareWildcardCallout` (amber) instead of the general `ProxyNote`. |
| Guided dialogs | Add domain and Add volume: one field (large mono input, live hint below), suggestions as chips, consequences as numbered rows on `--recessed`, one primary. Add domain continues in place with the records and a `LiveWait` until DNS points here. |

**Servers and fleet** (`features/servers`)

| Piece | API / rule |
|---|---|
| Role icons | `roleIcons` (`server-status.tsx`): runtime `AppWindow`, edge `Globe`, build `Hammer`, registry `Package`; the dashboard is `LayoutDashboard`. Monochrome. `RoleCard` shows the icon in a 36 px recessed tile (foreground when on, muted when off); `RoleChipLabel` puts a 12 px muted icon before the label in role chips (fleet cards, server hero). |
| `FleetLoad` | `capacity` (summed specs, shown before metrics arrive), `serverCount`. Card with "System load", the range (`RangeSelect`), three tabs (CPU / Memory / Disk: share now, "6.6 of 36 cores" / "16 GB of 35 GB") and one signal `TimeSeriesChart` (0–100 %) of the selected tab. Data: `FleetMetricsData.totals`. |
| `FleetTopology` | `servers`, `links` (`MeshLinkData[]`). Tiers Internet → edges → the rest as small nodes (device render with LED at 60 px, name, status word only when not online, duty icons); public traffic in foreground, private network in signal (solid direct, dashed relayed, dotted idle); hover highlights a node's links; one stacked column when the tiers don't fit; legend explains the icons and line styles; a screen-reader list names every link. Measured links (`latencyMs`, `speeds`) get a `type-mono-small` pill on the line, placed along the curve where it overlaps no node or other pill (full label, else the round trip alone, else none), and a two-column "Measured links" list above the legend with the full numbers. Never shows numbers we don't measure. |
| `ServerLinks` | `serverName`, `peers` (`MeshPeerData[]` with `quality`), `measuring`. Server page section "Private network": one row per peer in a card (name links to the server, path · mesh IP, a muted footnote with the speed test age and failed checks), a 28 px signal sparkline of the 24 h round trip (hidden on phones), the round trip in `type-heading` with "round trip", ↓/↑ rates (side by side on phones). A failed latest probe is a warning icon + "No answer"; nothing measured yet is muted text. Helpers `link-format.ts` (`formatLatency`, `formatRate`, `linkLabel`). |
| At a glance | Four rows with a 28 px recessed icon tile, label and one sentence (running replicas, where traffic enters, where builds run, the private network). Amber ⚠ only for a real gap (no edge, no build server), never for the server count. |
| Pending servers | `PendingCardMenu` (⋯ in the card's title row: "Remove server"), `RemovePendingButton`, `RemovePendingDialog` (`remove-pending.tsx`): `target: { kind: 'enrollment' \| 'server', id, name }`; one sentence of consequence, outline-red confirm. |
| One server | Never a warning. The ghost card and the topology carry the positive hint ("Use a second server to improve reliability"). |
| Spacing | Servers and a server's page breathe more than the 40 px default: `Page className="gap-12"` (48 px between sections), 24 px between fleet cards and overview tiles, 24 px card padding (`FleetLoad`, `FleetTopology`, At a glance, health, connection), 16 px between role cards, 16 px rows in At a glance. Widths stay the default `Page` size. |
| Server tabs | The server page is hero → `PillTabs` (`components/patterns/pill-tabs.tsx`, the same segmented row and sliding pill as the project top-bar tabs) on a hairline → the tab's sections. Hero, callout and tab bar are 32 px apart; tab content keeps the 48 px rhythm, Settings cards 40 px. `PillTabs`: `tabs` (`label`, `href`, `active`, `count?`), `label` (landmark name), `scroll` (sideways scroll on narrow screens, edge fade only while tabs are hidden, the selected tab scrolled into view), `preserve` (keep scroll + state). Links with `aria-current="page"`, focus ring, ←/→/Home/End move focus. The project top bar keeps its menu below `@4xl`. |
| `ServerGlance` | Overview "At a glance": one card of four facts (`sm` 2, `xl` 4 columns), each a link with a 28 px recessed icon tile, muted label, one value line and a muted detail, chevron on hover; then attention rows (retired volumes needing an OK, amber ⚠) and `RoleHints`. |
| Role hints | `RoleHints` (`role-hints.tsx`): `hints: RoleHintData[]` (`id`, `tone: info\|warning`, `title`, `body`, `docs?`), rendered under the role cards in Add server ("What should it do?", picked from the `roleHints` map by `roleHintKey(machine, roles)`, e.g. `home:build,edge`) and on the server page ("What this server does", `roleHints` for its current roles). Each is a quiet bordered row: 28 px recessed icon tile (lightbulb, muted; ⚠ in amber only for a real risk), one bold line, one sentence and an optional "Learn more ↗" to the docs. At most two, risks first; the region is `aria-live="polite"` and stays mounted. Rules live in one pure PHP function, `App\Support\Servers\RoleHints` (Pest unit tests), fed by `App\Queries\ServerRoleHints`; the page never derives hints itself. |


**Analytics and resources** ([15](15-observability.md) §2, §5.4, D75; `features/analytics`, `features/metrics`)

| Piece | API / rule |
|---|---|
| `deployMarkers(deploys, serviceId?)` | `format.ts`: `DeployMarkerData[]` → `ChartMarker[]` labelled with the short SHA, red for failed deploys, `detail` "web · 3b7d5e1 · live" as the hover title. Every time chart of a service, project or server uses it. `ChartMarker.detail` (optional) renders as the marker's SVG `<title>`. |
| Formatters | `formatRate` ("12.4", "0.03", "1.2K"), `formatMs` ("38 ms", "1.2 s", "> 30 s"), `formatErrorRate`, `formatBandwidth` ("1.2 MB/s"), `formatCores` ("120m"), `formatMemory`; `delta(current, previous, 'neutral' \| 'lowerIsBetter')` → a `StatDelta` (coloured only for lower-is-better metrics and changes ≥ 5 %, hidden without a previous value). |
| `MetricCard` | `label`, `value`, `unit?`, `delta?`, `rows: { key, label, logo?, values, value }[]` (≤ 3 + "Other"), `min?`/`max?`, `selected`, `onSelect`, `hint?` (shown without rows). The whole card is a toggle button (`aria-pressed`) that picks the big chart; selected = 1.5 px foreground ring. Rows: 20 px logo tile, name, a 20 px signal sparkline, the value; all signal, never a colour per service. |
| `AnalyticsHeader` | `features/analytics/analytics-header.tsx`, shared by both views of the project's Analytics tab: breadcrumbs (All projects / project / service), "Analytics" with one line (what, where, which range, the snap note), then `PillTabs` "Traffic" and "Resources" under the title (links that carry `range` and `service` from the address bar), the service select (more than one service) and the range select right. `useAnalyticsService` reads `?service=` (id or slug) and writes it back. |
| `ProjectResources` | The Resources view body (`features/analytics/project-resources.tsx`): CPU and Memory cards, plus p95 latency and Bandwidth with public traffic (4 → 2 → 1, else 2 → 1), the selected card's `TimeSeriesChart` (240 px, deploy markers, logs drill-down, table toggle; one line per replica for one service with several) in a card, then service rows that filter the view (more than one service, none selected). Requests and error rate are Traffic's (`ProjectAnalytics`), never repeated here. |
| `ServerCharts` | Server page Resources tab: one card per chart (CPU %, memory %, disk %, network rx/tx, public traffic for edges), 2 → 1 columns, title + current value right, charts without data left out; `actions` puts the range select in the header; skeleton cards while loading, an `EmptyState` before the first samples. |

**Templates and Compose import** ([17](17-templates-and-compose.md) §4, `features/blueprints`, `features/templates`)

| Piece | API / rule |
|---|---|
| New project start (`features/new-project`) | `NewProjectStart` lays out the start screen (docs/08 §13): centred `display` title, `RepositoryUrlField` (64 px, 14 px radius, `border-strong`, 32 px provider `Logo` that re-enters on change, mono 16 px value, `/` key hint while empty, primary **Continue** once something is typed; focus = 2 px `signal` ring at 35 %; errors turn the border and status line red with `StatusIcon`; one `aria-live` status line), the template recommendation card, `DockerImageCard`, `BlankCanvasCard` and `ComposeCard` (compact cards: on phones a 116 px recessed stage left, from `sm` a tile with an 88 px stage on top, `label` title and one `small` line; the image card's stage is an image name chip with Docker's mark; the blank canvas stage is the one place outside the canvas with the dot grid, because it pictures the canvas), `RepositoryList` and `TemplateTile` (96 px recessed stage, 76 px on phones: the template's 44 px mark with `shadow-card`, hairlines to up to two 32 px marks of the services it brings; name, category right in `faint`, one line). |
| `NoServerNotice`, `DetectedPort`, `EnvExampleInputs` (`features/new-project`, D117) | `NoServerNotice readiness` (`ServerReadinessData`): a card with the ghost server on a dashed recessed stage, one title, one sentence and the fix (Add a server / Open Servers, nothing for people who can't); `needsServer()` and `noServerReason()` give pages the check and the reason line beside a disabled Create and deploy. `DetectedPort id detected source value onChange`: the Detected + Override row for a port (mono value, source, Change; then the field with "Use 3000"). `EnvExampleInputs`: `.env.example` keys as optional mono rows on a recessed list with a Secret switch each, five then "Show N more". |
| `BlueprintCanvas` | `preview` (`BlueprintPreviewData`), `onSelect?`, `selected?`: the canvas a blueprint becomes, before it exists: the real canvas' Public · App · Data frames (18 px radius, 3 % wash, label + count) side by side (stacked on phones), a 32 px logo tile + name + subtitle per service, quiet `--border-strong` curves (dashed for a worker's link to its app), a red `✕ n` only when lines were refused. Picture only; `role="img"` names the services. `resourcesLine()` → "2 CPUs · 1 GB · 1 volume". |
| `NoteList` | `notes` (`BlueprintNote[]`): one row per line of the source: ✓ translated and – ignored muted, ✕ refused the only red, ⚠ amber "check this"; the line number right in `mono-small`. |
| `TemplateGallery` | `templates`, `categories`, `onOpen`, `compact?`: search + category pills (filled = selected) over a 3/2/1 grid of app cards (44 px logo tile, name, category, two-line tagline, a hairline footer "2 services using up to 1 GB", with "Needs more memory than your biggest server" and an amber ⚠ when `room` says so); `room?` (`ServerRoomData`); `compact` is the two-column version in the canvas add sheet (no logo stack). |
| `TemplateSetup` | `template`, `url`, `askName`, `submitLabel`, `onDone?`, `room?`: the detail sheet's sections: description, **What you get** (`BlueprintCanvas` + which secrets are generated), the first sign-in `Callout` (copy buttons), **Resources** (recessed three-fact strip, "The most all N services together can use", a **Per service** disclosure, the room line from `features/templates/fit.ts`: a green status line "Fits on fra-1 (2.1 GB free)" / "Starts on …", or a warning `Callout`), **Set it up** (project name, `RepositoryField` for stacks with the starter preselected, the template's few inputs), then licence/website or the source ("Built from the Laravel starter") and the one primary (Deploy / Add to canvas) with the reason beside it while disabled. |
| `RepositoryField` | Compact repository search → picked row with a branch select and Change. With `starter` and `useStarter` the starter is the picked row ("The Laravel starter", **Use my own**); the list then offers "Use the Laravel starter" first. |
| Compose import page | `Page size="narrow"`: Your file (option cards Paste or upload / From a repository, mono textarea capped at 480 px with Upload and drop, Try an example as an outline button beside Upload while empty, a collapsed "Settings your file asks for" listing the names the file reads), Here's your project (`BlueprintCanvas`, clicking a tile scrolls to its card), Line by line (one card per service: 44 px logo, what it becomes, `n refused` chip, database option cards Managed / Keep as a container, "Convert to volumes" switch, `NoteList`), Settings to fill in (generated names as chips, missing ones as fields, pasted env files), Name and deploy (the reason beside a disabled Create). No sub-tabs on New project, Templates or Compose: the breadcrumbs lead back to the start screen. |

**Updates** (`features/updates`): a guided flow is a hero card (`HeroCard`: 44 px soft icon disc, `type-stat` title, one meta line, actions right, a body indented to the title, a recessed footer) whose body says **What happens** as numbered rows (20 px hollow numerals, title + one quiet sentence) before the one primary action; while it runs the same steps are a `StepList` under a hero with a spinner disc. After something didn't go through, an attention hero (amber disc, never a red frame) gives one summary sentence, **What you can do** as bullets and **What happened** as the step list; the dashboard being up is itself the reassurance. A Stable/Beta choice is the segmented `TimeRangeSelect` with custom options; a switch that is its own action applies on change.

**Generate a Dockerfile** (D48, [20](20-dockerfile-generation.md) §7, `features/dockerfile-generation`)

| Piece | API / rule |
|---|---|
| `DockerfileGenerationSheet` | `open`, `onOpenChange`, `route`, `panel` (`DockerfileGenerationPanelData`), `trigger`. One `SidePanel` lg through intro → live `StepList` → verified / failed; polls the generation every 2 s while it runs (`useGeneration`). One primary per state (Generate a Dockerfile, Use this Dockerfile, Try again). |
| `SharingNotice` | `providerLabel`, `model`: three recessed rows (file names, manifests and entry files, never secrets) + one sentence naming the provider, model and cost. Also on the settings page. |
| `DockerfileDiff` | `previous`, `next`: mono table with line numbers and a `+`/`−` gutter (sr-only "Added:"/"Removed:"), tints only together with the gutter sign; caption "12 lines" or "3 added · 1 removed"; max 480 px, scrolls. |
| States | Verified: green check disc + "Your app builds and starts" + a recessed facts strip. Failed: amber ⚠ disc (never red), the reason in one sentence, Try again. Cancelled returns to the intro. |

**Status hero** (`features/security/security-hero.tsx`; the pattern for an overview page whose first question is "am I okay?"): one card at the top of the page. Top band: a 56 px tile in the status tone (soft background, the icon in the status colour: ok shield / error shield), the verdict in large type ("Nothing needs you", "2 vulnerabilities need you"), a `MetaLine` of facts under it, and on ≥ 1024 px a hairline-separated list of what is running, one `StatusIcon` + label + word row each ("Web firewall  On"). Bottom band: three metrics separated by hairlines (label, `stat` value with a quiet unit or delta, a small `Sparkline` or `Meter` right of the value, one hint line that may carry a status cue). The verdict counts things the reader acts on (vulnerabilities, not findings). It replaces a row of four separate `StatTile`s where the tiles would only restate one state.

**Grouped issue card** (`features/security/action-needed.tsx`): one card per problem with every place it occurs, instead of one card per place. Header: a quiet `MetaLine` (severity word with its cue, score, identifier in mono), the title, the concrete fix in mono, and the one primary action at the right. Body: hairline rows per affected object (logo, name, `MetaLine` context, then the result for that object as a verdict: status icon + a short sentence, time in `--faint`, detail on a second line), each opening the object's detail; secondary per-row actions are ghost icon buttons with a tooltip, hidden on phones when the detail offers them too. No chips: words with icons carry severity and state.

**Catalogue rows** (`features/security/inventory-section.tsx`): a list of things with a lifecycle is one card of rows (logo, name and version, usage count, a 4 px `Meter` from start to end, the end date right-aligned with ⚠ once it has passed), not a grid of cards; the bar is the visual and the rows line up so ages can be compared at a glance. On phones the bar and the dates go under the name.

### 13.10 Console & Data (`features/sessions`)

Service-panel tabs for interactive sessions (docs/08 §15, transport docs/03 §11). Both open only when the user asks, end with the tab/panel/page, and show the same calm states: an "Open …" card (one primary), a `LiveWait` while connecting, a one-line status row (green dot "Connected", what/where, elapsed, ghost "End session"), and an ended row (hollow dot "Session ended", the reason, outline "Open a new console").

| Piece | API / rule |
|---|---|
| `ConsoleTab` / `DataTab` | `{project, environment, service}`; data from `GET sessions/p/…/{console\|data}` via `useTabData`. |
| `Terminal` | xterm.js on the recessed surface, Geist Mono 13 px, colours from tokens (`--foreground`, `--recessed`, `--ansi-*`, selection `--signal-soft`), re-themed on scheme change; fit addon, resize reported only on real size changes. `ref`: `write`, `focus`, `size`. |
| Replica picker | Bordered radio chips "Replica 1 · server"; one replica = a plain line; unhealthy replicas say so in amber text. |
| `ResultGrid` | `columns`, `rows`, `offset`: sticky header on recessed, sticky row numbers, mono cells, `NullChip`, cells over 80 chars cut with the full value in a popover. Pages of 50 with Previous/Next. |
| Data workspace | `@container`: schema/key sidebar (220 px) beside the Browse · Query tabs from `@3xl`, stacked (sidebar capped at 224 px) below. Query: mono textarea (⌘↵), `Read-only` chip ↔ amber "Writes allowed" after a `ConfirmPopover`, History popover, Run. Result line "25 rows · 67 ms" / "3 rows affected" / the error in one red line. |
| `RecentSessions` | Rows: you/name on replica · server · shell, duration · end reason, age; End (canEnd) and Recording (opens a `SidePanel` with `AnsiText` lines). |
| Team access | Settings → Members: the member `⋯` menu gets an "Access" group (Console, Data checkboxes) for developers; granted access shows as "+ Console & Data" before the role chip. "Console recording" `SettingsCard` with one switch (owners). |
| `RemoteAccessButton` | `features/remote-access/remote-access.tsx`: `{serviceRef, kind: 'ssh' \| 'volume' \| 'database', volume?, variant?, size?}`. Outline button beside "Open console"/"Open data", ghost "Connect with SFTP" on volume cards and rows. Opens one dialog (docs/08 §15): icon-tile header with a `MetaLine` of the target; start form as one card of rows (radio tiles, address chips, switches, `TimeRangeSelect` for the duration); live state as a session card (status word, `stat` countdowns, 2 px time bar, End now), a credentials card of copy rows (`CopyValue`, mono, reveal for secrets) and client snippets in `Tabs` over a recessed `CodeBlock`; ended and unavailable states centred. Snippets come from `connection.ts` (`snippets()`). D61, D67. |

Frames are signed with WebCrypto, or a small pure HMAC-SHA256 (`hmac.ts`) where `crypto.subtle` is missing (plain-HTTP dashboards on a LAN address).
