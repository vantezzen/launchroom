# New project: notes for the proposal

`design.html` shows the proposal. This file holds the reasons and the build plan.

## Owner decisions (2026-12-28)

These win over anything below or in `design.html`.

- Build direction 1. The "After Create and deploy" part is exactly right as drawn.
- The one field also searches the templates: typing "listmonk" shows that template and selects it directly.
- No separate interface for New project. Variables, databases, build settings and schedules use the same components as the project's own pages, so an improvement to one reaches both.
- Previews are **off** by default, also for connected repositories. It is a feature for those who want it. The connected repository case is therefore 4 clicks with previews.
- The example website is `https://github.com/vantezzen/launchroom-example`.

## Problems today

Walked on the dev dashboard at 1440, 1024 and 390 px. Files are in `screenshots/`.

**Confusing**

| Problem | Where |
|---|---|
| Up to 11 starting points of about equal weight. Repository search and the URL field are two separate fields. | `now-start-nogit-1440`, `now-start-1440` |
| "Import" means a repository, a Compose file and moving from another platform. | `now-start-1440` |
| The URL field isn't focused when the page opens. | `now-start-1440` |
| Text that is no URL gets no reaction, and Continue stays active. Enter then blames "a query, fragment or credentials". | `now-url-garbage-1440`, `now-url-garbage-enter-1440` |
| A private or wrong URL names "Settings → Git" as plain text, without a link. | `now-url-wrong-1440` |
| Connect GitHub leaves for Settings → Git. The GitHub option is at the bottom of that page, below every existing connection, and the way back ends there too. | `now-connect-github-1440` |
| An app without a database still gets eight large database tiles. The deploy button ends about 1,155 px down on desktop and about 1,540 px down on a phone. | `now-import-node-1440`, `now-import-node-390` |
| Two names are asked, both filled with the repository name. That name then appears twice in the free address. | `now-import-node-1440` |
| Laravel is described as "composer, Node 24" and PHP is missing. | `now-import-laravel-1440` |
| Detection errors are shown raw (`config_error (clone): …`). | `now-import-monorepo-1440` |

**Missing**

- The free address, the server, and what build and start will do.
- Results launchroom already has: warnings, generated secrets, folders to keep, build and start commands, the health check path. None of them is used on this page.
- Variables, unless the repository has an `.env.example`. There is no way to paste an `.env`, and Docker images get no variables at all.
- Previews for pull requests. They are off by default and only found in the project later.
- An example to try, and cron jobs.
- A folder field. A public repository with several apps, added by URL, is treated as one app at its root.
- A warning that serverless functions in a static website won't run.

**Worth keeping:** the template match for known repositories, the template sheet, detection of several apps, the question for required secrets, outside services, the "no server" notice and the "Site is live" card.

## Clicks until the site deploys

Counted from the New project button. Typing and pasting are not clicks. "Today" comes from the screens and code, "New" from the design.

| Case | Today | New | New path |
|---|---|---|---|
| Public repository URL | 4 | 3 | New project, Continue, Create and deploy |
| With a pasted `.env` | 9 | 5 | New project, Continue, Paste .env, Add variables, Create and deploy |
| Connected repository with previews | 7 | 3 | New project, repository, Create and deploy (previews already on) |
| Example website | none | 3 | New project, Use the example, Create and deploy |

If previews start switched off, the third case takes 4.

## Directions

**1. One page that shows what will run (recommended).** Choose a source, then check one page. The server picture on the right gains a tile for each app and database, with the address and deploy button below it.

- Better: everything that can stop the first deploy is visible, the button never moves, and most of today's parts can stay.
- Worse: a repository with many apps becomes a long page. Apps after the first start folded to limit this. The canvas is still a new place afterwards.

**2. Draft canvas.** The repository opens on the canvas as a draft, with settings in a side panel.

- Better: same place before and after, and large projects are clear at a glance.
- Worse: a missing variable hides behind a click, new people meet the canvas before their first site, and phones need a second layout. It also needs a draft state for projects, which doesn't exist.

The first fits the common case, one repository with one app. Its server picture takes the best part of the second.

## Decisions

- **One field** for search, git URL and Docker image, focused on load (not on touch, where the keyboard would cover the page).
- **Deploying isn't blocked by a warning.** It is blocked by a missing required variable, a missing server or unfinished detection, and the reason is shown under the button.
- **Names.** The project takes the repository name and is edited in the title. A single app is called `web`, so the address becomes `web-production-shop…`. Several apps keep their folder names.
- **Address** comes from the server, because the rules for long and taken names live in `GeneratedDomains` and `Hostname`. It is a prediction until the project exists.
- **Pasted `.env`.** It fills known keys and adds the rest. A database address on localhost gives way to the database launchroom creates, and "Keep pasted value" reverses that. Values stay in page memory: never in the URL, session storage or logs.
- **Previews** are on for connected repositories, with today's defaults (at most 3, asleep after 30 minutes, sign-in required, forks off, new empty database). A repository added by URL shows Connect GitHub there instead.
- **Connecting GitHub** from the start screen returns to New project with the same repository. From the second step it opens in a new tab, so entered values stay.
- **Cron jobs** ask for a schedule in the same form that adds them, here and in the Add sheet on the canvas.
- **After the button** the canvas opens as today. A "First deployment" card shows the steps, then becomes "Site is live" or shows why it failed.
- **Narrow windows** (under about 900 px of content) put the picture on top and the button in a bar at the bottom. On phones the bar sits above the navigation.

## Build plan

Paths are under `dashboard/` unless noted. S is up to half a day of focused work for one developer, M about a day, L two to three days. These are estimates. Each stage can ship alone.

### Stage 1: start screen (M)

| File | Change |
|---|---|
| `resources/js/features/new-project/new-project-start.tsx`, `start-cards.tsx` | New order: field, repositories or GitHub and example cards, templates, other sources |
| `…/repository-url-field.tsx`, `repository-list.tsx` | Merge into one `source-field.tsx` with the list attached |
| `…/repository-url.ts` and its test | Tell search text, URL, image and unreadable input apart |
| `config/launchroom.php` | Address of the example repository |

### Stage 2: check and deploy page (L)

| File | Change |
|---|---|
| `resources/js/pages/projects/new.tsx` (1,190 lines) | Keep only the page and form state. Move `AppCard` and `ImportRepository` out |
| New in `resources/js/features/new-project/`: `project-setup.tsx`, `setup-app.tsx`, `setup-summary.tsx` | Page layout, app card in plain words, picture with address and button. The image page uses them too |
| `…/database-picker.tsx` | Show found databases, open the tiles from Add |
| `app/Data/Canvas/DetectedPlanData.php` | Fix the runtime for Laravel (PHP before Node) |
| `app/Http/Controllers/Projects/ImportController.php`, `app/Services/Domains/GeneratedDomains.php`, `routes/web.php` | Authorized, read-only endpoint for the predicted address |

### Stage 3: variables (M)

| File | Change |
|---|---|
| `resources/js/features/new-project/setup-variables.tsx` (new) | One list of found, generated, connected and added variables |
| `resources/js/features/variables/env-paste.ts` | Reuse for Paste .env |
| `app/Data/Projects/ImportImageData.php` and the action behind `ImageImportController` | Accept variables, with the redaction `ImportAppData` has |
| `app/Actions/Projects/ImportRepository.php` | Decide what wins when a pasted key is also set by a database connection. Variables are created first today, so this order needs a test |

`ImportAppData.variables` already accepts up to 100 keys, so repositories need no new field.

### Stage 4: previews and GitHub (M)

| File | Change |
|---|---|
| `app/Data/Projects/ImportRepositoryData.php`, `app/Actions/Projects/ImportRepository.php` | `previews` and `deployOnPush`. Apply previews through `UpdatePreviewSettings`, with its authorization |
| `app/Support/Git/GitHubReturnTo.php` | Add `new-project` to the allowed return places |
| `resources/js/features/git/create-github-app-form.tsx`, `github-setup-steps.tsx` | Open as a dialog on New project |

### Stage 5: first deployment card (M)

| File | Change |
|---|---|
| `resources/js/features/canvas/first-deploy-strip.tsx`, `resources/js/features/projects/live-moment.tsx` | One card for building, failed and live |

### Stage 6: cron jobs, build settings, functions (L)

| File | Change |
|---|---|
| `resources/js/features/add-service/simple-forms.tsx` | Schedule choice with `ScheduleBuilder` |
| `app/Data/Canvas/AddServiceData.php`, `app/Data/Projects/ImportProcessData.php` and the actions behind them | Carry a schedule |
| `app/Data/Projects/ImportAppData.php`, `ImportRepository.php` | Install, build and start command, folder. The first two exist in `BuildSettings` |
| `daemon/internal/build/presets/frameworks_static.go` | New warning for function folders in a static website, then `make gen-protocol` and its label |

Stages 1 to 3 remove most of the confusion. The function warning in stage 6 stands alone and can move forward.

### Reused as they are

`DeviceStage` and `DeviceImage`, `ScheduleBuilder`, `NoServerNotice`, the template sheet, `OutsideServices`, the required secret questions in `import-plan-asks.tsx`, `Callout`, `OptionCards`, `SidePanel`, framework and database logos, `SitePreview`.

### Tests and docs

- Extend `tests/Feature/Projects/{ImportRepositoryTest,ImageImportTest,PublicRepositoryTest,SecretExposureTest,PolicyMatrixTest}.php`, and add tests for the address endpoint and the GitHub return.
- Update `docs/08-dashboard-ux.md` §13, `docs/design-system.md` §13.9, `docs/19-git-providers.md`, `docs/03-daemon-protocol.md` if the warning codes are listed there, and add a decision row in `docs/README.md`.
- Check at 1440, 1024 and 390 px, light and dark, with the keyboard only.

## Limits of this review

- "No GitHub" and "several apps" were shown by changing page data in the browser, because the dev team has connections. The red errors in the `monorepo` screenshots come from that.
- The GitHub round trip and a real first deploy were read in the code, not walked.
- Address, repositories and log lines in `design.html` are made up.
