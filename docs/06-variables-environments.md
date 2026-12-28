# 06: Variables, environments & previews

## 1. Concepts

- **Project**: a canvas of **services** (identity, kind, name, icon, connections).
- **Environment**: a full copy of the project's service graph with its own configuration, variables, domains, volumes and placements. Kinds:
  - `production`: exactly one, always exists.
  - `persistent`: user-created, e.g. `staging`, `qa`.
  - `preview`: ephemeral, created from a **base environment** per PR, destroyed on close/merge or expiry.
- **Service instance**: a service *in* an environment. It holds the settings: source branch, build overrides, start/release commands, replicas, resources, healthcheck, placement. Deployments belong to service instances.
- A service can be **disabled** in an environment (e.g. the `stripe-webhook-worker` only in production).
- Adding a service on a canvas (`AddService` → `CreateService` with the environment) creates it in **that environment only**; other environments get it through Compare & promote (§6). Creating a service without an environment (dev commands, API) creates it in every non-preview environment.

## 2. Triggers

Per environment:

| Trigger | Example | Notes |
|---|---|---|
| Branch push | `main` → production, `develop` → staging | glob support (`release/*`) |
| Tag push | `v*` → production | Teams who release by tag: production ignores branch pushes |
| Pull request | open/sync → preview; close/merge → destroy | Target-branch filter, label filter (`preview`), or opt-out in the PR title (`[skip preview]`); max concurrent previews (default 3) with queueing; expiry after N days without new commits (default 7). See §5 |
| Manual | "Deploy" button / API / CLI | Any commit or branch |
| Polling fallback | Every 60 s via the GitHub API for tracked refs; a safety poll every 5 min while webhooks are healthy | When webhooks can't reach the dashboard (e.g. dashboard behind NAT) or missed a push |

### 2.1 Environment triggers

- Triggers are edited per environment in Settings → Environments (`UpdateEnvironment`): a branch glob, a tag glob, both, or neither (**manual only**). Globs are git ref names with `*`/`?` (`EnvironmentTriggers::GLOB`).
- Production may track tags only (branch empty, tags `v*`): branch pushes then never reach it.
- A new environment starts manual-only unless a branch is given.
- Trigger edits apply to the next push at once and also show as staged items with effect "none".
- A push is matched against **every** environment of the project: each matching environment deploys its own instance of the service, so `develop` → staging and `main` → production work side by side, and two environments tracking the same branch both deploy (`DeployOnGitPush`; `tests/Feature/Environments/GitTriggersTest.php`).
- **Deploy after checks pass** (`waitForChecks`, `checksTimeoutMinutes`; §2.5): a push deploys here only once the commit's CI checks passed.

### 2.5 Deploy after checks pass (D111)

**What.** A per-environment switch on the triggers (`EnvironmentTriggers.waitForChecks`, off by default; `checksTimeoutMinutes` 5 to 240, default 30), edited in the same dialog as the branch and tags. With it on, a deployment created by a push or tag (`trigger` push/tag, with a commit, of a git-sourced service) is created as usual but **waits in `queued`** until the commit's checks have passed. Manual deploys, redeploys, rollbacks, the API, promotions and previews never wait: someone chose to deploy that version.

**Why queued, not a new status.** Waiting for checks is a reason a queued deployment doesn't start yet, exactly like waiting for an import hold ([04](04-build-and-deploy.md) §6): nothing ran, it is cancellable, a newer push supersedes it (collapse to latest), and every list, filter and the CLI already understand `queued`. A new status would need a transition table edge from and to queued, a tone, a label in every surface and in the CLI's lifecycle for a state that behaves like queued in every way. The status word is "Waiting for checks" wherever a queued deployment's word shows (`DeploymentSummaryData.statusLabel`, the canvas node's label through `NodeStatus`); the detail is `deployments.checks` (`DeploymentChecksData`).

**What counts as a check.** All checks on the commit except launchroom's own reports (check runs of this GitHub App, statuses whose context starts with `launchroom`):
- GitHub: check runs (`GET /repos/{repo}/commits/{sha}/check-runs`, the latest run per name) and the combined commit status (`GET …/commits/{sha}/status`). A check run passes when it completes `success`, `neutral` or `skipped`; `failure`, `cancelled`, `timed_out`, `action_required`, `startup_failure` and `stale` fail it. A status passes with `success`, fails with `failure`/`error`. Check suites are not counted: GitHub opens a suite for every app with checks access on every push, and apps that never run anything leave theirs queued forever.
- GitLab: the commit's statuses (`GET /projects/:id/repository/commits/:sha/statuses`, the latest per name): pipeline jobs and external statuses. `success`, `skipped`, `manual` and failed jobs with `allow_failure` pass; `failed` and `canceled` fail; the rest is pending.
- Gitea/Forgejo: the commit's statuses (`GET /repos/{o}/{r}/commits/{sha}/statuses`, the latest per context): `success` and `warning` pass, `failure` and `error` fail, `pending` waits.
- A plain git server has no checks: its deployments start at once and say so ("This git server reports no checks").

**Outcomes** (`CheckGateState`):
- `waiting`: at least one check pending, or none reported yet within the grace period.
- `passed`: every check passed. The deployment starts.
- `none`: no check appeared within `launchroom.checks.grace_seconds` (120 s) of the push. The deployment starts and says "No checks reported for this commit". Why not keep waiting: a repository without CI would otherwise never deploy, and two minutes is long after CI usually registers its first job (GitHub Actions within seconds).
- `failed`: a check failed. The deployment is **cancelled**, not failed, with "Not deployed: the check “test” failed." Nothing was built or run, the old version keeps serving, and CI already reports the failure on the commit; a failed deployment would count as a broken deploy in the service's history, its alerts and the attention chip. The failed checks stay listed with links.
- `timed_out`: checks still pending after `checksTimeoutMinutes`. Cancelled with "Not deployed: checks were still running after 30 minutes."
- `unavailable` while waiting: the provider can't be reached or refuses (rate limit, a revoked installation). It keeps waiting and retrying; at the deadline it is cancelled with "launchroom couldn't read the checks from GitHub". Fail closed: the switch promises that unverified code doesn't deploy.
- `skipped`: someone with Deploy permission chose **Deploy now** on the waiting deployment (`SkipDeploymentChecks`, audited `deployment.checks_skipped`, `POST /api/v1/deployments/{d}/skip-checks`). The deployment records who.
- A newer push supersedes the waiting deployment (collapse to latest, §2.3). A force-push to another commit deploys that commit; a waiting deployment of a commit no longer on the branch keeps waiting on its own checks (rare: only when the new push deployed nothing).

**Driven by.** GitHub webhooks `check_run`, `check_suite` and `status` (`ProcessWebhookDelivery` → `ReevaluateCommitChecks`), which re-evaluate the waiting deployments of that installation, repository and commit. The evaluation always reads the checks from the API (the payload is only a nudge). Fallback: `launchroom:deployments:check-gates` runs every minute and evaluates every waiting deployment (GitLab and Gitea rely on it, timeouts end there). Each evaluation is `EvaluateDeploymentChecksJob` (unique per deployment, 3 tries, backoff 10/30 s, 30 s timeout): the provider is read before the row lock, the verdict applied under it after re-checking that the deployment still waits.

GitHub Apps created before this change don't subscribe to `check_run`, `check_suite` and `status`: their owner adds the three events in the App's settings on GitHub (the permissions, `checks` and `statuses`, were already granted). Until then the one-minute fallback covers them, so a deployment starts up to a minute after its last check passed.

**UI.** Settings → Environments → Rename and triggers: a switch "Wait for checks to pass" under the branch and tags with one sentence, and "Give up after" (15 min, 30 min, 1 h, 2 h, 4 h) while it is on. The environment row's trigger summary adds "after checks pass". The deployment detail shows a **Checks** card while waiting and after an outcome: one row per check (state icon plus word: Passed, Running, Failed; name; a link to it on the provider), the deadline ("Gives up at 14:32"), and **Deploy now** while waiting. Lists and the canvas say "Waiting for checks".

**API.** `DeploymentResource.checks` (null when the deployment didn't wait): `{state, since, deadline, checks: [{name, state, url}], skippedBy}`. `launchroom deploy` and the GitHub Action show "Waiting for checks" and the pending names.

### 2.2 Git events

- Webhooks and polling both emit `App\Events\Git\GitPushReceived` (GitHub installation or GitLab/Gitea/plain git connection, [19](19-git-providers.md) §5; numeric repository id, full ref, before/after, head commit, changed files when the payload is complete).
- Both go through `App\Actions\Git\ObserveRefHead`, which records the ref's head (`github_ref_heads`, or `git_ref_heads` for connections) under a row lock first, so a push seen by both channels is emitted once. Deleted refs and skip-marked commits are recorded but not emitted. A push payload lists at most 20 commits: with 20 or more the changed files are unknown (`App\Support\Git\PushedFiles`).
- Skip markers in the head commit message, case-insensitive: `[skip ci]`, `[skip deploy]`, `[ci skip]`, `[no ci]`, `[deploy skip]`.
- `pull_request` webhooks emit `PullRequestEventReceived` (fork = head repository id ≠ base repository id; the author's permission is looked up for fork PRs). `App\Actions\Git\SyncPullRequestPreviews` (from the listener `SyncPreviewsOnPullRequest`) syncs every project with a service of that installation + repository (`Service::sourcedFrom()`, §5).
- **Polling** runs every minute for the refs returned by the `App\Contracts\Git\TrackedRefs` contract when the app (or git connection) has unhealthy webhooks, and every `launchroom.github.safety_poll_seconds` (5 minutes) per ref while they are healthy. It uses `GET /repos/{repo}/commits/{ref}` with `If-None-Match` (a 304 costs no rate limit). The first observation of a ref only records a baseline; it doesn't deploy.
- **Webhook health** is judged on missed pushes, not on silence: a developer can go hours without pushing. When polling records a new head that no webhook delivered, the ref head gets `awaiting_webhook_since`; any webhook for that ref clears it (for plain git connections, the "poll now" webhook counts). Still set after `launchroom.github.webhook_grace_seconds` (2 minutes), the poll job records `webhook_missed_at` on the GitHub app or git connection. Webhooks are **healthy** when a verified delivery arrived and none was missed since (`webhook_last_received_at > webhook_missed_at`), **stale** after a miss until the next verified delivery, **never** before the first delivery. Stale and never poll every minute. Settings → Git says "Pushes arrive right away", "A push didn't arrive by webhook: checking every minute" (with when) or "Pushes are checked every minute until GitHub reaches this dashboard", plus the last delivery. launchroom doesn't read GitHub's delivery log (`/app/hook/deliveries`), so a miss shows up only for tracked refs.
- `TrackedRefs` (`App\Services\Git\ServiceTrackedRefs`): `refs/heads/<branch>` per (provider, account, repository, branch) of live instances with a connected git source in non-preview environments, for the branch pushes deploy them from (`App\Support\Git\DeployBranch::pushPattern()`, the same rule as §2.3). The source's own branch is not watched: it is only the default for a manual deploy, and pushes to it don't deploy. Glob branches are left to webhooks.

### 2.3 Push deploys

`App\Actions\Git\DeployPush` (from the listener `DeployOnGitPush`) → `App\Actions\Deployments\DeployCommit` deploys every live, enabled service instance that:
- has a git source of this provider, account (`github_installations.id` or `git_connections.id`) and numeric repository id (`Service::sourcedFrom()`),
- is in a non-preview environment,
- matches the ref: its branch override, or else the environment's branch glob, matches `refs/heads/<branch>`, or the environment's tag glob matches `refs/tags/<tag>` (trigger `tag`).

Skipped:
- environments with `auto_deploy_paused` (production after a rollback, [04](04-build-and-deploy.md) §8),
- instances with **watch paths** (repo-relative directory prefixes or globs) that none of the changed files match. Unknown file lists always deploy.
- **Default watch paths for workspace apps** (`App\Support\Git\WatchPaths::effective`): an app without watch paths of its own whose last build reported `summary.workspace` and that has a root directory watches its folder, each `dependsOn` folder, the workspace root's `package.json`, the manager's lockfile and config (`pnpm-lock.yaml` + `pnpm-workspace.yaml`, `package-lock.json`, `yarn.lock` + `.yarnrc.yml`, `bun.lock`/`bun.lockb`) and `turbo.json`/`nx.json` ([04](04-build-and-deploy.md) §3 Monorepos). An app at the repository root, or without a workspace, deploys on every change. The same rule decides focused previews (§5.1).

The deployment uses the environment's **last applied revision**: pushes never apply staged changes, and never-deployed instances are not deployed. It carries `trigger`, `git_ref`, `commit_sha`, `commit_message` and `commit_author`, supersedes queued deployments of the instance, and cancels + supersedes a build still running for an older commit (collapse to latest).

### 2.4 Commit status on GitHub

`App\Services\Git\Feedback\DeploymentFeedback` decides what is reported (`App\Listeners\StartQueuedDeployment` sends "queued", `App\Listeners\Git\ReportDeploymentToGitProvider` every later change, both through `ReportDeploymentStatusJob`), only for deployments that can go live (`purpose = release`, so a prebuild during a server move is never reported) with a commit of services sourced from a provider with an API:

| Deployment | GitHub state |
|---|---|
| queued (sent when the deployment is created, `DeploymentQueued`) | Queued |
| building … routing | InProgress |
| active | Success |
| failed | Failure (with the failure message) |
| cancelled / superseded | Cancelled |

Only changes of the reported state are sent. An active deployment being replaced is not reported again; its GitHub deployment goes inactive through `auto_inactive`. Previews report differently (§5.6).

## 3. Variables

Code: `App\Support\Variables`, `App\Services\Variables`.

### 3.1 Model

```
final env for (service instance S in environment E, branch B) =
     system variables                       (LAUNCHROOM_*, PORT, generated URLs, framework variables)
   < project shared variables               (only those S opted into)
   < connection-injected references         (from canvas edges; a worker's or cron's app's edges first)
   < the app's own variables                (workers and crons only, runtime ones, §3.2)
   < service variables targeted at E
   < service variables targeted at "Previews, branch B"   (branch override)
```

A key a worker or cron sets itself, as a variable or through its own connection, is never taken from its app.

- One **variable row** = key + value + type + **targets**. Targets are a set of environments: specific persistent environments, `production`, and/or "All previews" with an optional branch pattern. Targeting is described in §3.6.
- **Types**:
  - `config`: readable by anyone who can see the service.
  - `secret`: write-only after saving (replace/rotate only), masked in logs; reveal only for people with permission (developers: outside production when granted, [09](09-security.md) R9), authorized and audited.

  Imported keys matching secret patterns (`*_KEY`, `*_SECRET`, `*_TOKEN`, `*PASSWORD*`, `*_DSN`) default to `secret`, and so do imported values with a credential's shape (`EnvFileParser::looksSecret`: private keys, live API keys, tokens, URLs whose userinfo has a password such as `postgres://app:…@host` or `redis://:…@host`), from a `.env` paste, a Compose file or another platform ([25](25-imports.md) §3.1).
  **Derived credentials are secrets** (`GeneratedValues::derivesCredential`): a value that is exactly a generator signed with another variable (`jwt("service_role", KEY)`, any other role but `anon`, and both `meilisearch_key()` keys) is stored as a secret whatever type the writer asked for, since the writer never had to read `KEY` (`VariableStore::typeFor`, on create, value change and copy). It can't be turned back into config (`updateMeta` refuses), and a browser-inlined key can't hold one. `jwt("anon", …)` stays as asked: Supabase's anon key is public by design. Rows saved as config before this rule were turned into secrets by a migration, and putting back a revision that recorded one as config (Discard, revert) keeps it a secret. A browser-inlined row from before the rule stays config when it is copied or re-signed, so creating a preview or changing the master key never fails on it.
- **Shared variables** are project-level, with the same targets. They are **not** auto-injected everywhere: a service opts in ("Use in: web, api"), which injects the variable under its own key, or references it as `${{shared.KEY}}`. A shared variable a service didn't opt into is reachable only by reference. They are created with **Add shared variable** in the Shared variables section of any service's Variables tab (`variables.shared.store`, the project's `create` rule for variables; "Use in web" opts that service in; D177), by a Compose import, a template or `launchroom.json`.
- **Connection-owned variables** have no targets: they apply in every environment where both services exist.
- **Overlaps**: two non-connection rows with the same key, service and a shared target are refused (the value would be ambiguous).
- **Values are stored verbatim.** No trimming, no implicit `$VAR` interpolation (only `${{ }}` references), and multiline values are supported.

**References**:
- `${{KEY}}` (same service), `${{svc.KEY}}` (`svc` is a service slug), `${{shared.KEY}}` (`shared` is reserved and can't be a slug). Any other `${{ … }}` is rejected on save and blocks a deploy. There is no escape syntax. Substituted values are never re-scanned.
- Autocomplete appears on `${{`, the editor shows the resolved value inline (secrets masked), and **broken references block the deploy with an error naming them** (never a silent literal).
- **References are environment-relative**: `${{postgres.DATABASE_URL}}` in a preview resolves to the preview's Postgres. Previews work without per-environment edits because of this.

**Generated values** are evaluated on save and only there, then stored as secrets (not re-rolled per deploy):
- `${{ secret(n) }}`: n alphanumeric characters (URL-safe).
- `${{ secret(n, "base64"|"base64url"|"hex") }}`: n random bytes in that encoding.
- `${{ uuid() }}`: UUID v4.
- `${{ jwt("anon", JWT_SECRET) }}` (D65): an HS256 JWT `{"role": "anon", "iss": "supabase", "iat", "exp": iat + 10 years}` signed with the plaintext of `JWT_SECRET`, the row of the same key and service (or shared, without a service) that applies to every target of the new row. The role is a Postgres role name; the signing value has at least 32 characters; a `jwt()` is the whole value, never part of a longer one. Without its signing variable the save fails ("create JWT_SECRET … first"), it never stores an unsigned value. These are Supabase's `anon` and `service_role` API keys. `meilisearch_key("search"|"admin", MEILI_MASTER_KEY)` (D161) works the same way. A signed row keeps its generator, so when the signing variable's value changes, the signed rows it covers are evaluated again in the same write (`VariableStore::regenerateSigned`); a signed row whose value was replaced by hand has no generator and stays.
- n is 8–1024. The resolver treats a leftover function as a broken expression.
- **Secrets a framework needs** (D86): when a build's preset declares one (`summary.generatedSecrets`: Laravel `APP_KEY` (PHP, Rust and Go), Django `SECRET_KEY`, Rails and Phoenix `SECRET_KEY_BASE`, Symfony `APP_SECRET`, Auth.js `AUTH_SECRET`/`NEXTAUTH_SECRET`) and the service has none in the deployment's environment, the deployment creates it as a secret service variable `${{ secret(n) }}` targeted at that environment, applied at once and audited ([04](04-build-and-deploy.md) §13 "Generated secrets"). Workers and crons inherit the app's (§3.2). A variable the user set wins; a deleted one is generated again on the next deploy unless the preset decision is removed. Build-scoped keys (`scope: build`, Next.js `NEXT_SERVER_ACTIONS_ENCRYPTION_KEY`) are created for the next build and, with `shared: service`, hold one value per service across its non-fork environments, stored as a literal so copies keep it ([04](04-build-and-deploy.md) §13).
- `variables.generator` keeps the generator of a value that was exactly one generator expression; copies into another environment re-evaluate it, so generated values are fresh per environment. Rows without a recorded generator are copied as they are. Generators signed with another variable are evaluated after it: environment copies order them last, blueprints create them after the service's other variables, and Compare & promote makes such an item depend on its signing variable and applies it after it. A copy without secrets (fork previews) gets an empty value for them, like the secret they are signed with.

**System variables** (read-only, shown collapsed in the editor):
- `LAUNCHROOM`, `LAUNCHROOM_PROJECT_ID`, `LAUNCHROOM_ENVIRONMENT(_ID|_KIND)`, `LAUNCHROOM_SERVICE(_ID)`.
- `PRIVATE_HOST` (the slug), `PORT`, `PRIVATE_URL` (`http://<slug>:<port>`, web kinds), `DOMAIN`/`PUBLIC_URL` (the primary domain: the first custom domain, else the generated one), `DOMAINS`/`PUBLIC_URLS` (comma lists of every non-redirect hostname, primary first: custom, then generated, then per-deployment, by hostname within each). With no domain, nothing domain-derived is set.
- Workers and crons get their app's `DOMAIN`, `PUBLIC_URL`, `DOMAINS` and `PUBLIC_URLS` (they render the same links and run the same settings).
- `HOST`/`HOSTNAME=0.0.0.0` only for the JS server presets that need it to listen on all interfaces (node-server, nuxt, sveltekit, astro, react-router, tanstack-start, angular-ssr, gatsby; Next.js gets `HOSTNAME` from its preset). Before D88 every service got it; an existing service loses it on its next deploy, which Variables → System says ("No longer set by launchroom. The next deploy runs without it"). An image or Dockerfile app that bound through `$HOST` needs the variable; the `port_loopback` explanation offers it.
- `WEB_CONCURRENCY` for web services with provider python or ruby: `clamp(min(round(cpus × 2), memoryMb / 256), 1, 16)` from the replica size, so gunicorn and Puma start a sensible number of workers. A variable wins.
- **Framework variables** (D88, `SystemVariables::aliases`): a preset declares `summary.envAliases [{name, from}]` and the dashboard resolves them per environment from the system values, under the user's variables (a variable of that name wins), left out when there is no domain. Workers and crons resolve against their app; previews against their own domains. Variables → System lists them with a note ("Set from PUBLIC_URL for Laravel", "Replaced by your variable"). Sources:

  | `from` | Value |
  |---|---|
  | `DOMAIN`, `PUBLIC_URL`, `DOMAINS`, `PUBLIC_URLS`, `PORT` | as above |
  | `ALLOWED_HOSTS_LIST` | the domains, the service name and `localhost`, comma-separated |
  | `TRUSTED_PROXY_CIDRS` | the environment network's gateway (`.1/32`) and `100.64.0.0/10`, comma-separated without spaces |
  | `TRUSTED_PROXY_ADDRESSES` | the same proxies as single addresses (D154): the environment network's gateway (`.1`) and the mesh IP of every approved edge server of the team, comma-separated without spaces; for servers that can't read CIDRs (gunicorn below 25). Resolved at deploy, so an edge added later counts from the next deploy |

  | Preset | Aliases |
  |---|---|
  | Laravel | `APP_URL ← PUBLIC_URL` |
  | Laravel Rust, Laravel Go | `APP_URL ← PUBLIC_URL`, `SERVER_PORT ← PORT` |
  | Symfony | `DEFAULT_URI ← PUBLIC_URL`; `SYMFONY_TRUSTED_PROXIES`, `TRUSTED_PROXIES ← TRUSTED_PROXY_CIDRS` |
  | Django | `<the hosts variable the settings read> ← ALLOWED_HOSTS_LIST`, `<the CSRF variable> ← PUBLIC_URLS`, or with the settings shim `LAUNCHROOM_ALLOWED_HOSTS ← ALLOWED_HOSTS_LIST`, `LAUNCHROOM_CSRF_TRUSTED_ORIGINS ← PUBLIC_URLS`; `FORWARDED_ALLOW_IPS ← TRUSTED_PROXY_CIDRS` (`TRUSTED_PROXY_ADDRESSES` with gunicorn below 25 or uvicorn below 0.30) |
  | FastAPI / Flask / Litestar | `FORWARDED_ALLOW_IPS ← TRUSTED_PROXY_CIDRS` (`TRUSTED_PROXY_ADDRESSES` with gunicorn below 25 or uvicorn below 0.30) |
  | Phoenix | `PHX_HOST ← DOMAIN` |
  | NextAuth 4 | `NEXTAUTH_URL ← PUBLIC_URL` |
  | Rocket | `ROCKET_PORT ← PORT` |

  Presets also set plain runtime values: `AUTH_TRUST_HOST=true` with Auth.js, SvelteKit `ADDRESS_HEADER=X-Forwarded-For` and `XFF_DEPTH=1`, `NODE_OPTIONS=--import=/opt/launchroom/node/forwarded.mjs` for Node servers (a user `NODE_OPTIONS` replaces it), the Django shim's `DJANGO_SETTINGS_MODULE`/`PYTHONPATH`, Rails `RAILS_ENV`, Phoenix `PHX_SERVER`, `JAVA_TOOL_OPTIONS`, `SERVER_FORWARD_HEADERS_STRATEGY`, `ASPNETCORE_FORWARDEDHEADERS_ENABLED` ([04](04-build-and-deploy.md) §3). Aliases resolve against the system values, not a user-overridden `PUBLIC_URL`. The primary domain doesn't wait for DNS verification yet (`DomainSpec` has no verification state).
- Deployment-specific `LAUNCHROOM_DEPLOYMENT_ID` and `LAUNCHROOM_GIT_COMMIT_SHA` are added to the env snapshot but can't be referenced.

**Exported variables**: every service exports `PRIVATE_HOST`, `PRIVATE_URL`, `PUBLIC_URL`, `DOMAIN`, `PORT`. Database engines export `DATABASE_URL` plus parts (`HOST`, `PORT`, `USER`, `PASSWORD`, `DATABASE`), Redis exports `REDIS_URL`, and so on.

**Database credentials** are ordinary variables of the database service, created per environment by the engine driver (e.g. `POSTGRES_PASSWORD` = secret from `${{ secret(32) }}`, `DATABASE_URL` = a reference template). Connections inject references to them (`DB_PASSWORD=${{postgres.PGPASSWORD}}`).

### 3.2 Canvas connections

Dragging an edge from `api` to `postgres` opens a **Connect** popover that previews the variables to inject, using framework-aware naming:
- Laravel: `DB_CONNECTION=pgsql` (`mysql` for MySQL and MariaDB, `mongodb` with `MONGODB_URI`/`MONGODB_DATABASE` for MongoDB), `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`; Redis/Valkey as `REDIS_HOST`/`REDIS_PORT`/`REDIS_PASSWORD`. These are runtime variables, which Laravel's `.env` loader never overrides, so an app whose `.env.example` says `sqlite` uses the connected database. A connected database also adds its PHP driver (`pdo_pgsql`, …) to the app's Railpack build ([04](04-build-and-deploy.md) §3.1)
- Prisma/Node: `DATABASE_URL`
- Django: `DATABASE_URL` (dj-database-url)
- Redis: `REDIS_URL` or `REDIS_HOST`/`REDIS_PORT`/`REDIS_PASSWORD`
- Next.js shared cache (style `next-cache`, Valkey and Redis targets only, D155): `LAUNCHROOM_NEXT_CACHE=redis` (build and runtime) and `LAUNCHROOM_NEXT_CACHE_URL` (the target's `REDIS_URL`). launchroom adds it itself when a Next.js app goes above one replica ([04](04-build-and-deploy.md) §12.1); it is the default style from a Next.js app to a cache node. The canvas labels the edge "Next.js cache".

A service can say itself what a connection to it injects (`services.connection_variables`, D65): a list of `{key, value}` whose values reference its own variables (`${{PUBLIC_URL}}`, `${{ANON_KEY}}`), stored on the consumer as references to it (`${{supabase.ANON_KEY}}`). Templates set them (`x-launchroom.provides`, [17](17-templates-and-compose.md) §3.1); Supabase's gateway provides `NEXT_PUBLIC_SUPABASE_URL`, `NEXT_PUBLIC_SUPABASE_ANON_KEY` and `SUPABASE_SERVICE_ROLE_KEY`. The popover then offers only these (no private/public choice). At most 16, references only to the provider, no generators.

Accepting stores a **connection** row plus the injected references. These are ordinary reference variables, marked as connection-owned (deleting the edge removes them, after confirmation). An app → app edge (`web` → `api`) offers `API_URL` as private (`http://api:8000`) or public (`https://api…`). Browser-facing (`NEXT_PUBLIC_*`) variables are forced to public, with a warning explaining why.

**Workers and crons inherit their app's connections**: they run the app's code, so the variables the app's connections inject apply to them too (`SpecVariableResolver` through `EnvironmentSpec::connectionVariablesOf`), between the system/shared layers and their own variables. A key a process's own connection also injects is left to that connection (own edge wins). The rows stay owned by the app's connection: the canvas draws a quieter dashed **inherited** edge from the process to the target (none when the process has its own edge there; the popover says to change it on the app), and the process's Variables tab lists them read-only ("From api"). When the app's connections change, its processes restart with the next deploy (§4.1). Rejected: copying the connection to each process (two edges to keep in sync, and new processes would miss existing connections).

**Workers and crons inherit their app's variables** (D101): the same reasoning applies to the variables set on the app (`MAIL_HOST`, `STRIPE_SECRET`). A process gets the app's own rows in the same environment, per key the one that applies to the app (a branch override over the environment's), above the inherited connections and below its own variables (§3.1). Code: `EnvironmentSpec::inheritedVariables`, `SpecVariableResolver`.
- **Own wins**: a key the process sets as a variable or through its own connection is left to the process. An app variable also wins over the app's connection variable of the same key, as it does for the app.
- **Resolved as for the app**: an inherited key is a reference to the app's value (`${{api.KEY}}`), so `${{APP_NAME}}`, `${{PUBLIC_URL}}` or `${{postgres.PASSWORD}}` inside the app's variable resolve exactly as they do for the app. The code expects the app's values; the process's own variables don't change them.
- **Runtime only**: the process runs the app's image and never builds, so rows available only at build time are left out. Build keys don't change.
- **Secrets stay secrets**: an inherited secret is masked in the process's Variables tab, taints what references it (§3.3) and is masked in logs.
- **Never copied**: inherited values aren't rows of the process. Environment copies, previews, Compare & promote and `launchroom.json` only handle the app's rows; the process follows. Framework secrets a deployment generates (§3.1, D86) reach processes the same way, so new processes no longer get a `${{api.APP_KEY}}` row of their own (a process still gets one when the app has the key from a shared variable).
- **Restarts**: when a runtime variable of the app changes, its processes restart with the next deploy and the staged changes list them (§4.1). A key the process overrides doesn't restart it.
- **UI**: the process's Variables tab lists the app's rows read-only as "From api" (secrets masked), with **Override**, which adds the process's own variable with that key. Overridden app rows stay listed as replaced. The app's Variables tab says "Also used by queue, scheduler".
- **Before D101** processes got only the app's connections, system values and generated secrets. Existing processes get the app's variables with their next deploy. A process row with the same key keeps winning, so duplicates copied by hand keep working and can be removed.

Rejected: copying variables to each process (they drift) and an opt-in per process (the common case is the same code needing the same configuration).

### 3.3 Build vs runtime (automatic)

Each variable has an effective **exposure**: `runtime` (default), `build`, or `build+runtime`, computed automatically and overridable in the visible **Available at** field:
- **Build+runtime automatically**:
  - framework-inlined prefixes: `NEXT_PUBLIC_*`, `VITE_*`, `PUBLIC_*` (SvelteKit/Astro), `REACT_APP_*`, `EXPO_PUBLIC_*`, `GATSBY_*`
  - build tooling: `SENTRY_AUTH_TOKEN`/`SENTRY_ORG`/`SENTRY_PROJECT`, `NODE_OPTIONS`, `NPM_TOKEN`/`NPM_CONFIG_*`, `COMPOSER_AUTH`, `PIP_INDEX_URL`/`UV_INDEX_URL`, `BUNDLE_*`
  - the Next.js server-actions key (`NEXT_SERVER_ACTIONS_ENCRYPTION_KEY`; generated once per service, D86)
  - `LAUNCHROOM_NEXT_CACHE` (turns on the adapter's shared cache handlers, D155)
- `AUTH_SECRET` and `NEXTAUTH_SECRET` are runtime-only (D86 amended), so the per-environment generated value doesn't put them into the build key and every environment doesn't build its own image. An app that reads one while building fails with the `missing_variable` explanation, which offers to make it available at build time. Rows that were build+runtime before show one staged exposure change.
- `NUXT_PUBLIC_*` stays runtime (Nitro reads it at runtime).
- Inlined-prefix variables get a 🏗 badge: "baked into the browser bundle at build time, visible to anyone. Changing it requires a rebuild." They **cannot** be type `secret`.
- Everything else is runtime-only, so editing it doesn't rebuild ([04](04-build-and-deploy.md) §7).
- **Secret taint** (`App\Support\Variables\SecretTaint`): a config value that references a secret, directly or through any chain of references, is treated like a secret (never browser-inlined, never a Docker build arg, masked in logs, withheld from env exports without the reveal permission). The search follows chains of any length, like the resolver, so a long chain never comes out clean; it remembers a key as clean only after a complete search found no secret.
- Build-scoped values reach builds only as BuildKit secrets. Warnings cover cases that bake values into output anyway: prerendering with DB access, Laravel `config:cache` at build (the preset moves it to container start).

### 3.4 Editor features

- Table with key, value (masked for secrets), environment chips, an explicit Runtime only / Build only / Build + runtime badge, and secret, reference and connection cues. Missing-variable build failures read the masked build log tail and link to this editor, editing an existing key when present with Build and runtime preselected.
- **Paste a `.env` anywhere** to bulk-import (preview table with conflicts and auto-detected secrets).
- Raw `.env` mode (secrets shown as placeholders that preserve existing values). Lines are written by `EnvFileWriter` like the CLI's `env pull` ([16](16-api-and-cli.md) §3.3): a value with `$` or a backtick is single-quoted, or double-quoted with `\$` and `` \` `` escaped, so a shell that sources the file never expands it.
- Export (`.env` with references resolved; secrets only with permission, audited).
- CLI ([16](16-api-and-cli.md) §3): `launchroom env pull`, `launchroom env set`, `launchroom run -- <cmd>`, resolved server-side from the last deployed revision; secrets only with the `secrets:read` ability and the reveal permission (audited).
- System variables (read-only, collapsed as "N variables added by launchroom", each with one line saying what it is) show what launchroom injects.
- **Words beside each key** (U32, D122): Secret, "from postgres" (a connection, an inherited app variable or the service a reference reads), Build (or "Public, build" for values baked into the browser bundle), launchroom.json; the full sentence stays in each tooltip. A staged row says what applying does: "New, needs a new build" (build-time and browser values) or "Changed, restarts with the same build".
- **Not live yet** (U02c): when the service's newest deployment failed after the one that serves, rows whose applied value differs from the running version's env snapshot say so, with one callout ("2 variables not live yet") on the page. Rows with references, build-only rows and overridden rows are left out; secrets are compared on the server with `hash_equals` and never returned.
- **"Trying to connect a database?"**: an app that neither connects to nor references any database of its environment while one exists gets a row with **Connect postgres** (a canvas connection, staged like any other; `ServiceVariablesData::$databases`).
- **The variable dialog** (U32): key, value and a **Secret** switch that follows the key's name until touched (`*_KEY`, `*_SECRET`, `*_TOKEN`, `*_DSN`, `PASSWORD`, the same rule as import, `VariableType::suggestFor`; browser-inlined keys can't be secret and say why). Environments and **Available at** wait under **More options** (open when the row already differs from the defaults, with a summary otherwise). A value that starts or ends with a space or ends with a new line gets a warning under the field; it is still stored as typed.

**`.env` import** (`EnvFileParser`):
- dotenv rules without interpolation: quotes, escapes in double quotes (`\n`, `\r`, `\t`, `\"`, `\\`, `\$`, `` \` ``), multiline quoted values, `export`, inline comments only after whitespace in unquoted values, CRLF/BOM, last duplicate wins with a warning.
- A file with syntax errors is refused as a whole.
- Types are suggested from key patterns plus unmistakable value shapes (private keys, live API keys, GitHub/Slack/AWS tokens, URLs with passwords).

### 3.5 Storage

Envelope encryption ([09](09-security.md)):
- Each project has a data key wrapped by a key-encryption key (`LAUNCHROOM_KEK`, not `APP_KEY`).
- Values are encrypted with AEAD. The associated data of a value is `var|<team id>|<project id>|<variable public id>|<version>`; the leading tag domain-separates it from env snapshots (`env|<team>|<project>|<deployment public id>`). Every value change bumps `version`, so a ciphertext can't be replayed into another row or an older version.
- The deployment env snapshot is stored encrypted, and the UI shows names plus hashes.

### 3.6 Targets and per-environment rows

- Each environment created as a copy (§6.6) gets **its own rows** for the base's variables, so editing staging never changes production.
- Rows can still target several environments explicitly (chips in the editor). Editing such a row from one environment offers "**<env> only**" (default) or "every environment of this row". "Only" sends `onlyEnvironment`: the environment leaves the row and gets a row of its own with the edited key, type and value (the current value when none is entered), shared-variable opt-ins included (`UpdateVariable`). The raw `.env` editor splits the same way.
- Preview branch rows (targeted at "All previews" with a branch pattern) apply to previews of that PR branch and win over plain "All previews" rows.

### 3.7 "Production secrets must differ from preview"

`ProductionSecretPolicy`, on when the project (`projects.settings.productionSecretsMustDiffer`, Settings → General) or the team (`teams.settings.productionSecretsMustDiffer`) enables it.

- A secret row that applies to production may not have the same value (compared as keyed MACs in memory) as a row of the same key and service (or the same shared key) that applies to previews (targeted at "All previews" with any branch pattern, or at a preview environment). A row targeting both always violates it.
- Enforced:
  - on every save: new variable content is written inside `VariableStore::write()`, which runs `SecretExposureGuard` (this rule and the browser-secret check of §3.3) for the touched keys before the transaction commits, so no writer can skip it (edits, raw edit, import, shared usage, connections, blueprints, launchroom.json, promote). Rows that only reproduce existing ones (environment copies, restore into a copy, Discard) aren't new content and keep the deploy-time check,
  - on every deploy of production and previews that brings new configuration or code (`ProductionSecretPolicy::assertFor`/`violationsFor`, kinds from `EnvironmentKind::checksProductionSecrets`): Deploy in `DeployEnvironment`; push, tag and API commit deploys in `DeployCommit`, which skips and returns why (the API answers 409 with it); preview deploys in `DeployPreview`, which fails the preview with the message. Redeploy, Restart, Start, Rollback and server moves run an applied revision or a deployed snapshot again and are not refused: refusing them could leave a service down,
  - when copying an environment: a preview never gets a secret equal to production's, whatever environment it is copied from, so staging copied from production can't pass production's values on,
  - in Compare & promote: "copy value" between production and a preview is blocked.
- Turning the policy on is refused while secrets violate it. Every message names the key and service.

### 3.8 Bucket files at a provider (D150)

A Bucket service's backing variables (`S3_ENDPOINT`, `S3_REGION`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`, `S3_FORCE_PATH_STYLE`) are per-environment rows like any driver-created variable. When the environment's files move to a provider ([14](14-backup-and-restore.md) §16), launchroom replaces those rows of that environment with the provider's values (the keys as secrets); moving back writes the storage engine's values again (its root keys stay where they were). `S3_BUCKET` is a system variable and follows the backing (the bucket at the provider). Connections reference the service's variables, so apps keep the same names in every environment. The rows are never promoted, and a preview gets the engine's values (its own bucket on the server) unless the backing opted in to previews using the provider.

### 3.9 External services (D159, D162)

**Presets are data files** (D162): `dashboard/resources/external-services/<id>.yaml`, one per provider, read by `ExternalCatalog` and checked against `resources/schema/launchroom.external-service.v1.json` and the catalog's rules by its test. A file names the provider, its category and logo, the variables people fill (secret, required, placeholder, hint, an optional save-time `pattern`, `choices`, `aliases` for the Provider names style and `laravel` names), for email an `smtp` template (literals and `{VARIABLE}`s, or `builtin: ses`), an optional read-only check and the detection signals. The table below is the D159 set; the catalog has 44 (payments, AI, monitoring, sign-in, databases at a provider, messaging, content and search). For an `api` preset the Provider names style injects each key plus its aliases and the Laravel style (offered when a variable has `laravel` names) injects those names, or the key. `ExternalSource.preset` stores the id.

An external service ([04](04-build-and-deploy.md) §1) holds its values as ordinary variables of the service, one set per environment: production's token is not staging's. `ExternalPresetVariables` turns the preset's fields into the rows the service holds, so connections only reference its own rows and stay environment-relative:

| Preset | Fields (secret in bold) | Rows the service holds |
|---|---|---|
| Postmark | **server API token**, from address | `POSTMARK_API_TOKEN`, `MAIL_FROM_ADDRESS`, SMTP rows (`smtp.postmarkapp.com:587`, the token as login) |
| Resend | **API key**, from address | `RESEND_API_KEY`, `MAIL_FROM_ADDRESS`, SMTP rows (`smtp.resend.com:587`, user `resend`) |
| Amazon SES | region, **access key id**, **secret access key**, from address | `AWS_REGION`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `MAIL_FROM_ADDRESS`, SMTP rows (`email-smtp.<region>.amazonaws.com:587`, the SMTP password converted from the secret key) |
| SMTP | host, port, username, **password**, from address | SMTP rows, `MAIL_FROM_ADDRESS` |
| Postgres, MySQL, MongoDB, Redis | **connection URL** | what a managed database of that engine holds: `DATABASE_URL` (`MONGO_URL`, `REDIS_URL`) and the engine's part names (`PGHOST`, `MYSQLHOST`, …) |
| Keys and values | 1 to 16 keys, each secret or not | the keys as written |

SMTP rows: `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_SECURE` (`true` on 465, Nodemailer's `secure`), `SMTP_URL` (`smtp://` or `smtps://`, credentials URL-encoded) and `EMAIL_URL` (django-environ: `smtp+tls://`, or `smtp+ssl://` on 465). Port 465 speaks TLS from the start; other ports use STARTTLS.

The types above are the preset's defaults. A value that is stored as a secret stays one in the node's row, in what is built from it and in the settings form, whatever the preset says ([09](09-security.md) R60). Changing the SMTP host, port or username asks for the password again.

**Connection styles** (the Connect popover; the default follows the app's framework like database connections: Laravel names for Laravel, SMTP for Django and the GlitchTip template, else the first):
- **Provider names** (`api`, email providers): the provider's documented name plus what libraries read: `POSTMARK_API_TOKEN`, `POSTMARK_SERVER_TOKEN` (django-anymail), `AUTH_POSTMARK_KEY` (Auth.js); `RESEND_API_KEY`, `AUTH_RESEND_KEY`; `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_REGION`, `AWS_DEFAULT_REGION`; plus `MAIL_FROM_ADDRESS` and `EMAIL_FROM`. For keys and values: the keys.
- **Laravel names**: `MAIL_MAILER=smtp`, `MAIL_URL`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, plus the config/services.php names of Laravel 12 (`POSTMARK_API_KEY`, `RESEND_API_KEY`, `AWS_*` with `AWS_DEFAULT_REGION`) and 10/11 (`POSTMARK_TOKEN`, `RESEND_KEY`). SMTP because Laravel's Postmark, Resend and SES transports need Composer packages the app may not have; an app that sets `MAIL_MAILER=postmark` itself keeps it (its own variable wins) and finds the token under both names.
- **SMTP**: the SMTP rows under their names, `EMAIL_URL` (Django with django-environ), `EMAIL_SERVER` and `EMAIL_FROM` (Auth.js, Nodemailer), `DEFAULT_FROM_EMAIL` (Django) and `MAIL_FROM_ADDRESS`.
- **Databases**: the engine's styles (one URL, Laravel names, separate parts), so a remote Postgres connects exactly like a managed one, and PHP builds get the engine's PDO driver (§3.1 of [04](04-build-and-deploy.md), D71).

**Absent, not broken.** When the service has no values in an environment, its connections inject nothing there (`CurrentEnvironmentSpec`): a preview it is left out of deploys without them, and the canvas draws the edge dotted with "No values here". A row people wrote that references it (`${{mail.SMTP_HOST}}`) still fails the deploy like any broken reference.

**Previews** (`ExternalSource.previews`, Settings → Connection → In previews): rows targeted at all previews, rewritten whenever a lasting environment's values are saved (`ExternalValues::syncPreviews`):
- **Use staging's values** (default): the oldest persistent environment with values; without one previews get nothing. Under "production secrets must differ from preview" (§3.7), a staging secret equal to production's keeps previews without values.
- **Leave out**: nothing in previews.
- **Use production's values**: refused while §3.7 is on, like D150's previews opt-in.

Values never travel: environment copies and new previews skip the service's rows (`CopyEnvironmentIntent`), and Compare & promote marks them `never`. A new lasting environment starts with "Missing values".

**Found in variables** (D162). `ExternalMatcher` finds outside services in one app's literal variables: a provider needs a signal of its own (a name only it uses, a documented value prefix like `sk_live_` under a name no other provider uses, a URL at its host such as a database at `neon.tech` or a Sentry DSN, or an SMTP host variable naming its server); then every variable known by one of its names fills a field. Branded presets go before generic ones; private, loopback and dev hosts never match. `ExternalSuggestions` runs it per app and lasting environment and groups per provider across apps (two accounts in one environment: one suggestion per app). The canvas shows "Found 3 outside services in your variables" (a deferred prop, names only, for projects.manage plus variables.write) and a review sheet: **Put on the canvas** (`MoveVariablesToExternalService`, `POST …/external-suggestions/move` with the suggestion id only) creates the node in every lasting environment with the found values where they are complete, connects each app (the style covering most of the names it reads) and replaces the apps' rows in those environments with config rows referencing the node (`${{stripe.STRIPE_SECRET_KEY}}`, the names stay); a row shared with an environment that doesn't move keeps its value there, previews follow when the node's previews get values. One transaction, so it is reviewed and applied like any staged change. **Not now** stores the suggestion id in `projects.settings.dismissedExternalSuggestions`. Imports ([25](25-imports.md) §4.7) and **New project** (the `.env.example` names; kept services become nodes holding the values filled in on the page) use the same matcher.

**Saving** (`SaveExternalValues`, `PUT …/s/{service}/external`, `projects.manage` and `variables.write`): fields are validated per preset (an email address, a port, a URL of the engine's scheme, no `${{`, no line breaks), a secret left empty keeps its stored value, the rows are replaced for the environment (staged), and the read-only check runs ([04](04-build-and-deploy.md) §1, [09](09-security.md) R60). A failed check doesn't refuse the save: the node says "Check failed" with the provider's answer. The settings page never receives a secret, only whether it is set.

## 4. Staged changes

Staged changes work without draft tables:

- **Intent tables are the draft.** Every edit (variables, settings, domains, new services, connections, replica counts) writes immediately to the normal tables. Each environment has a `last_applied_revision`.
- **Revision** = an immutable, normalized JSON snapshot of the environment's full intent (`EnvironmentSpec`, a laravel-data object; variables only as ciphertext + version). It is created on every Deploy (D24).
- **Staged changes = diff(current intent, last_applied_revision)**, computed per environment and shown as a count pill plus a diff view grouped by service. Each change shows its effect ("api: restart", "web: rebuild", "postgres: new service").
- **Deploy** writes a new revision and creates deployments for the affected service instances. **Discard** restores the touched fields from the last revision (per item or all). An optional commit message goes to the activity feed.
- **Exceptions applied instantly** (no staging):
  - secrets a deployment generates for its framework (§3.1, D86): written into a new revision on top of the last applied one, like domains
  - domain additions and removals, including the www redirect: `ApplyDomainRoutes` writes the service's current domains into a new revision on top of the last applied one ("Added shop.example.com"), so routes change without a deployment and other staged changes stay staged. Before the environment's first deploy (or while the service itself is new) they ride the first deploy
  - domain verification checks
  - git pushes (they deploy the last revision's config plus the new commit)
  - rollbacks
  - scaling to zero
  - canvas layout and positions
- Revisions double as the **audit trail** ("who changed what, when") and the basis of `launchroom.json` export/import ([18](18-config-as-code.md), D45): a file read at push time is applied to the intent tables like any edit, so its changes are ordinary staged changes of this diff.

### 4.1 Diff, effects and discard

Code: `App\Support\Changes\SpecDiff`, `App\Queries\CurrentEnvironmentSpec`.

- The diff is pure over two `EnvironmentSpec`s. Effects come from attributes on the settings Data; the strongest wins per service:
  - `new`/`remove`: service added, removed, enabled or disabled
  - `rebuild`: build-affecting fields, build-scoped variables
  - `restart`: runtime fields, runtime variables, volumes, connections, shared-variable usage
  - `route`: domains (applied immediately by their own revision, see the exceptions above; still listed for new services and never-deployed environments)
  - `none`: name, icon, watch paths, seed command, triggers
- Never-built kinds turn `rebuild` into `restart`. A worker or cron whose inherited connection variables or inherited app variables changed (§3.2) gets at least `restart`. Services whose variables reference a changed service (`${{postgres.X}}`) or a changed shared variable get at least `restart` (`rebuild` if the referencing variable is build-scoped), transitively.
- Item paths: `services.<svc>`, `services.<svc>.<field>`, `services.<svc>.(build|deploy|scaling).<property>`, `services.<svc>.(variables|connectionVariables|sharedVariables).<var>`, `services.<svc>.domains.<hostname>`, `services.<svc>.volumes.<vol>`, `connections.<con>`, `sharedVariables.<var>`, `environment.(name|triggers)`. Items never carry variable values.
- **Removing a service** is staged (`service_instances.removed_at`); applying tears it down (workloads gone, volumes kept).
- **Discard** restores rows with their recorded ids (variables with their recorded version and ciphertext). A removed variable is restored targeted at this environment only (the revision records how it applied here, not all its targets).
- **Identity fields** (name, icon, source) are shared by all environments, so discarding them affects every environment.
- **Apply** (the UI's "Review & apply" and "Apply N changes", D75; route `staged-changes.deploy`, CLI `deploy --staged`) refuses when nothing is staged (after the first deploy; "Nothing to apply") and when any enabled service has a broken reference (every offender is listed). Applying writes a revision; the services it affects redeploy.
- **One verb** (U33, D122): every surface says **Apply** ("Applying 3 changes" as the toast, "Applied 2 changes. No service needed a restart.", "Deploying 3 services." for the first deploy; edits say "It goes live when you apply"), never "Deploy to apply" or "Revision N applied". The history on `/changes` numbers applies as `#12`. The review's expert option (stage production without routing traffic, §6.5) sits under **More options**; a disabled Apply says "Fix the broken reference first." beside it with **Open its variables** (`StagedChangesData::$blockerServiceId`), and the staged bar shows the same reason in place of its summary. Discard names what it drops ("Discard web's changes", "Discard all 4 changes").

## 5. Previews

Code: `App\Actions\Previews`, `App\Services\Previews`, `App\Models\Previews` (tables in [07](07-data-model.md) "Previews"). Summary in D28.

### 5.1 Lifecycle

Previews hibernate by default after 30 minutes without requests: the whole environment stops, databases included, and wakes on the next visit (D115, [24](24-hibernation.md)). Project settings → Previews turns it off for the project and sets the idle time (5 min to 24 h) and the mode (wake screen or requests wait); each preview can opt out in its own settings ("Off" instead of "Project default"). A preview whose services don't all run on its one edge server doesn't hibernate and says why. Expiry below is unchanged.

- **One `previews` row per pull request** (project + provider + repository + number) holds the PR's state and outlives its environment.
- `PreviewStatus`:
  - `skipped`: filters, fork policy off, base never deployed
  - `awaiting_approval`: forks (§5.3)
  - `queued`: no free slot
  - `preparing`: environment exists; databases start, clones restore
  - `running`: apps deployed for the head
  - `failed`: data preparation failed or broken references
  - `closed`/`expired`: torn down; a reopen or new push starts over
- **Slots**: a preview holds one of the project's `max_concurrent` slots (default 3) while it has an environment. Queued previews start oldest-first when a slot frees (teardown, settings change, the minute tick).
- **Gate** (`PreviewGate`, re-checked under the row lock when starting):
  - previews are enabled,
  - the target branch matches one of the comma-separated globs,
  - the required label is present,
  - the title has no `[skip preview]`/`[preview skip]`/`[no preview]`,
  - the fork policy allows it (§5.3),
  - the base environment was deployed.

  A filter that stops matching (label removed, title edited) tears the environment down (`skipped`).
- **Base**: the configured environment, else `staging` (persistent, slug `staging`) if it exists, else production.
- **Creation** (`CreatePreviewEnvironment`):
  - environment `pr-<n>` ("PR #n", `kind=preview`, `pr_number`, `pr_head_sha`, `pr_head_ref`, `base_environment_id`), its own /24, the base's canvas positions,
  - every current base instance provisioned from the base instance as template: settings, generated domains `{svc}-pr-{n}.…`, fresh database volume + credentials,
  - web services also get a **branch alias** `{svc}-git-{branch}.…` that redirects (308) to the PR URL,
  - the copy goes through `CopyEnvironmentIntent` (§6.6, recorded as the preview's Compare & promote base): the base's own variables become rows of the preview (fresh values for generated ones; **no secrets for fork PRs**, and never production secrets while "production secrets must differ" is on); "All previews" rows (and branch-pattern rows for the PR branch, which win) apply by targeting; connection-owned references apply wherever both services exist. Closing deletes the copies with the environment (`DeleteEnvironment`).
- **Resource caps**: 1 replica and at most `launchroom.previews.max_cpus` (0.5) CPU per replica by default. Memory and placement constraints follow the base, so an app needing 1 GB still gets it; raise them per preview in its settings. Previews are only placed on servers with **Allow previews** on (a server setting, [02](02-architecture.md) §2.1).
- **Deploy** (`DeployPreview`, idempotent):
  1. Snapshot a revision when the intent changed.
  2. Deploy never-deployed image-based services (databases first). The preview stays `preparing` until they run and clones are ready.
  3. Once per head commit (`data.deployedSha`), deploy the built services through `DeployCommit` with trigger `pr`.
- **Focused previews**: a service builds the PR head when its watch paths match the PR's changed files (GitHub compare `base...head`; more than 300 files or an error = unknown = everything builds), or when it is a worker/cron of such a service, or has a build-time variable referencing one. Every other service deploys the **commit its base instance runs**, so its build key equals the base deployment's and the build step reuses that image (`plan.reusedFrom`, [04](04-build-and-deploy.md) §7). The graph stays complete. Without watch paths (its own, or the workspace default of §2.3) every service builds the head.

### 5.2 Stateful services

Each stateful base instance has an "In previews" setting (Settings → Previews):

| Option | Behaviour | Default? |
|---|---|---|
| **New empty instance** (`new_empty`) | A fresh instance per preview. The app's release command runs migrations, then an optional **seed command** (`php artisan db:seed`, `prisma db seed`) runs once after its first deploy (`ReleaseRunner::seed`). | **Yes** |
| Clone from another database (`clone`) | Restores the source's latest backup snapshot into the preview's database. Details below and in [14](14-backup-and-restore.md) §6. | No |
| Share base instance (`share`) | Preview references resolve to the base environment's database. Migrations in PRs run against it, and the UI says so. | Available, never default |

Caches (Redis/Valkey) and non-database volumes default to new empty. **Fork PRs always get new empty instances**, whatever the setting (§5.3).

**Clone**:
- The user picks any database service of the project as the source (typically staging). The source DB takes no load.
- Once the preview's (empty) database runs, a `restore_runs` row (mode `new_service`) restores the source's **latest successful backup snapshot** into it through the backup machinery ([14](14-backup-and-restore.md) §6).
- Then the optional sanitize argv runs once as a `run_once` task (purpose `sanitize`) **in the database's image** on the preview network with the database's env. Only then do the apps deploy.
- **Size guard**: the dialog shows each candidate's size. The source's latest backup `size_bytes` must be ≤ the team limit (`teams.settings.previewCloneLimitMb`, default `LAUNCHROOM_PREVIEW_CLONE_LIMIT_MB` = 1024).
- A source without a successful backup is refused.
- Production sources need `preview_settings.allow_production_clone` ("Allow production data in previews", with a PII warning), which only `backups.manage` (owner/admin) can switch on.
- Failures fail the preview with the reason.

**Share**:
- The preview instance is disabled (no volume, no credentials). The revision records `sharedServices` (service → base environment), so references resolve to the base's last applied revision, and the preview's workloads also join the base environment's network (after their own, without aliases).
- The canvas edge shows a red "shared with <base>" badge; the settings page warns that PR migrations run against it.
- Sharing a **production** database needs `allow_production_clone`, checked when the strategy is saved and again when a preview is created. If it is off by then, the preview gets a new empty database, noted as `downgradeReason: production`.

### 5.3 Fork PRs

See also [09](09-security.md) R20.

- Fork = head repository id ≠ base repository id (deleted forks count as forks).
- Policy `off` (default) skips fork PRs.
- Policy `approval`:
  - authors with write/maintain/admin permission start automatically,
  - others wait until a member with `deployments.create` presses Approve, or a user with write access applies the `preview` label (the sender's permission is looked up on `labeled` events; a label by anyone else does nothing),
  - a failed permission lookup is stored as `unknown` (no write access) instead of keeping an earlier value.
- **An approval covers one head commit** (`approved_sha`). The Approve button posts the full head SHA the list showed, and `ApprovePreview` refuses (409, "new commits were pushed") when it is no longer the head under the row lock. A label approves the head in the `labeled` event. New fork commits wait again while the approved commit keeps running.
- **No secrets**: fork previews always run with `environments.secrets_withheld`. Every `secret` variable not targeted at the preview itself resolves to `""` (build-scoped ones too); only its own generated database credentials stay.
- **No base data, no base network**: `CreatePreviewEnvironment` sets every stateful instance whose base strategy is `share` or `clone` to `new_empty` (own volume and credentials, no clone source, no sanitize command) and records `previews.data.databases[<service>] = {strategy: new_empty, downgradedFrom, downgradeReason: fork}`. The previews list ("not shared with the base: forks never get base data") and the canvas ("new and empty (fork: no base data)") show it.
- Defence in depth for older revisions or a forged state: for a `secrets_withheld` environment, `CurrentEnvironmentSpec` emits no `sharedServices`, `SpecVariableResolver` never resolves against a base revision, `PreviewRoutes::sharedNetworks` never attaches a base network, and `PreviewDatabases` never starts a clone.
- Promotion into a fork preview never copies a secret value (a value must be entered), and Discard/Revert never recreate a withheld secret as a row of the preview.

### 5.4 Protection and URLs

- **Protection** ([05](05-networking-ingress.md) §4, [09](09-security.md) R20a): on by default per project. Previews require a launchroom login or a share link (`preview_share_links`, ≤ 30 days, revocable, revoked on teardown). CI bypass header (`X-Launchroom-Bypass` by default, `launchroom.previews.bypass_header`) with a per-project secret (Caddy strips the same configured header before the app). `noindex` on all non-production hosts. **Webhook exceptions** (D128): path prefixes in the preview settings (`protection_exceptions`, ≤ 16) pass without sign-in, for Stripe or Slack webhooks. **Lasting environments** can be protected the same way ("Only team members", Project settings → Environments, D128, [05](05-networking-ingress.md) §5).
- **URLs**: `{svc}-pr-{n}.{project}.{apps}` (localhost/sslip fallbacks as [05](05-networking-ingress.md) §5), the branch alias, and the immutable per-deployment URLs.

### 5.5 Cleanup

- `launchroom:previews:tick` (every minute): advance preparing previews, start queued ones, expire previews without new commits for `expiry_days` (default 7).
- `launchroom:previews:sweep-orphans` (daily 03:17): `GET /pulls/{n}` for open GitHub previews; closed → teardown. Covers missed webhooks.
- Teardown (`DestroyPreview` → `DeleteEnvironment` without the typed confirmation) goes through desired state: workloads leave the NodeStates, the edges drop the routes, the environment row is deleted (deployments, domains, volume rows and the variables that only applied there go with it).
- While a backup or restore of one of its databases runs (a clone), the removal waits (`data.pendingClose`) and the tick retries it.
- **Docker volumes stay on the servers** for `launchroom.volumes.preview_retention_hours` (default 7 days; `0` = next sweep) and are then deleted through an explicit NodeState request; backed-up ones only after a confirmation ([05](05-networking-ingress.md) §1.1).

### 5.6 GitHub feedback

`GitHubPreviews` (the shared parts, comment rows and aggregate state, are `PullRequestFeedback`, also used by GitLab and Gitea):
- One GitHub Deployment per preview environment and head commit (environment `preview/pr-<n>`, transient) whose status aggregates the preview's deployments: in progress → success with the primary URL, or failure.
- Per-service check runs and a single PR comment table (all services, status, URLs), updated in place. Per-deployment Deployments API reporting (§2.4) is off for previews (`DeploymentStatusReport.deploymentApi = false`).
- Teardown posts `inactive` and marks the comment rows.

### 5.7 Local dev

`php artisan launchroom:dev:pr open|sync|reopen|close|merge|label --project=prj_… [--number --branch --sha --files --fork --title …]` simulates PR events for plain git sources (the `git-fixtures` server publishes fixture branches, e.g. node-hello's `preview` with two commits).

## 6. Promoting changes between environments

The everyday workflow: you change things in **staging** (add Redis, connect it, add `QUEUE_CONNECTION=redis`, raise the healthcheck timeout, add a worker), test them, and then want **the same changes in production without redoing them by hand**. Code is promoted by git (merge or tag) or by promoting a deployment's image. **Configuration** is promoted with this flow.

Code: `App\Support\Promotions\PromotionDiff` (pure three-way diff), `App\Services\Promotions\{PromotionSnapshots,PromotionPlanner,PromotionRecorder}`, `App\Actions\Promotions\PromoteChanges`, `App\Actions\Environments\{CopyEnvironmentIntent,CreateEnvironment,UpdateEnvironment,DeleteEnvironment,ResumeAutoDeploy}`, `App\Services\Environments\EnvironmentIntentCopier`, `App\Queries\{PromotionComparison,ProjectActivity}`.

### 6.1 User flow

1. In a persistent environment, the environment switcher shows a hint: "staging has 6 changes that aren't in production · [Compare]". It is fetched when the switcher opens (`GET /p/{project}/{env}/-/promotion-hint`, compared with production).
2. **Compare & promote** (`/p/{project}/promote?from=<env>&to=<env>`) shows a diff grouped by service, with a checkbox per item:

```
Promote staging → production
 ☑ + redis                 new database service (fresh instance in production, new credentials)
 ☑ + api → redis           connection: injects REDIS_URL = ${{redis.REDIS_URL}}
 ☑ ~ api                   variable QUEUE_CONNECTION: database → redis
 ☑ ~ api                   healthcheck timeout: 30s → 60s
 ☑ + api-queue             new worker process (php artisan queue:work)
 ☐ ~ web                   replicas: 1 → 2               (environment-specific, unchecked by default)
 ⚠ + api                   new secret STRIPE_WEBHOOK_SECRET: enter the production value  [ ••••••• ]
 Also promote images: ☑ api (staging dpl_8f3a, same build inputs) ☐ web (build inputs differ: NEXT_PUBLIC_API_URL)
                                                              [Cancel]  [Stage in production →]
```

3. "Stage in production" applies the selected items to production's intent as **staged changes**. Nothing goes live yet.
4. Review production's staged changes (with any production-only edits mixed in) and press **Deploy**. This is the same Deploy as anywhere else: one revision, health-gated rollouts, instant rollback.

The same flow works in any direction and between any two environments: production → staging to "refresh staging's config", or staging → qa. Creating a new environment ("copy of production") and creating previews use the same copy machinery (§6.6).

**Stage in target** (`POST /p/{project}/promote`, `PromoteChanges`, policy `EnvironmentPolicy::promote` = manage projects + write variables):
- Recomputes the plan and refuses selections that are no longer offered ("changed since you opened the comparison").
- Applies, in order: services (`EnvironmentIntentCopier::copyService`: settings from the source instance, fresh credentials, empty volumes, a generated domain, the canvas position), shared variables, settings, variables (in place when the target's row applies only there, else split), opt-ins, volumes, triggers, and service removals last (staged removal).
- Save-time checks (browser-inlined secrets, the secrets policy, §3.7) run on the changed keys.
- Records a `promoted` row whose `snapshot` is the source with the **not promoted** items reset to their old base (so items left out are offered again next time) and audits `environment.changes_promoted`. Nothing is deployed.

### 6.2 What gets promoted by default

Every field in the `EnvironmentSpec` Data classes is annotated with a promotion class (`#[Promotion]`). The diff engine reads the annotation, so new settings get the right behaviour by declaring it once.

| Class | Examples | Default in the promote dialog |
|---|---|---|
| **Structural** | Services added/removed, connections, worker/cron processes, build settings and overrides, start/release/seed commands, healthcheck, drain settings, volume mount paths, variable *existence*, config-type variable values that are references or identical across environments | ☑ included |
| **Environment-specific** | Domains, replicas, CPU/memory, placement and server labels, triggers/branches, preview settings, variable values explicitly targeted at one environment | ☐ shown but unchecked |
| **Never promoted** | Secret *values* (the user enters the target's value or explicitly chooses "copy value", which is blocked when the "production secrets must differ" policy is on), generated credentials (the target gets its own), volume *data*, deployment history | Not selectable; new secrets show an input |

References like `${{redis.REDIS_URL}}` are environment-relative, so they are copied verbatim and resolve to the target's own Redis. A promoted change works in the target environment without edits because of this.

**Promotable form.** `PromotionSnapshots::of()` turns an `EnvironmentSpec` into entries keyed by paths that mean the same thing in every environment:
- `services.<svc>` (kind), `services.<svc>.(enabled|branchOverride)`, `services.<svc>.(build|deploy|scaling).<property>` (every `#[ChangeAffects]` property, class from `#[Promotion]`)
- `services.<svc>.variables.<KEY>` and `sharedVariables.<KEY>`: environment-layer rows **by key**, because each environment has its own rows
- `services.<svc>.sharedVariables.<KEY>` (opt-ins), `services.<svc>.volumes.<mount path>`, `connections.<con>`, `environment.triggers`
- A variable's fingerprint is its type, exposure and a keyed MAC of its value (`ProjectKeyring::mac`, never the value). Generated values have one fingerprint whatever their value (never promoted, never noise).
- Left out: identity (name, icon, source: project-wide), domains (hostnames are unique per install), connection-owned variables (they follow the connection) and preview branch overrides.

### 6.3 How the diff works (three-way)

A naive "make production look like staging" would wipe production's intentional differences (domains, replicas, production-only variables). So promotion uses a **three-way diff**:
- **base**: what the source looked like at the last promotion between the two environments, or when the target was created from it;
- **source**: the source's current intent;
- **target**: the target's current intent.

Only changes made in the source **since the base** are offered. Items where the target changed the same field differently since the base are shown as **conflicts** ("staging: 60s, production: 45s, was 30s"), and the user picks one side. After a promotion is staged, a row in `environment_promotions` records it ([07](07-data-model.md)), so the next comparison only shows newer changes and the activity feed tells the story ("Promoted 5 changes from staging by @bennett").

**Base.** The latest `environment_promotions` row between the two environments, in either direction: its `snapshot` (the source side) when it went from → to, its `target_snapshot` (the target right after) when it went to → from.
- Creating an environment records a row of kind `created`, which stands for "the state the target was created from". The copy uses current intent, which can include staged changes, so a revision id alone would not be exact; `source_revision_id` is kept for reference.
- Without any row the target stands in for the base: every difference is offered, no conflicts.
- Stored snapshots keep settings displays (for "was …") but never variable values.
- After a project key rotation variable fingerprints change once, so their values show up as changed in the next comparison.

**Diff rules** (`PromotionDiff`, exhaustive tests in `tests/Unit/Support/Promotions/PromotionDiffTest.php`):
- An item is offered when the source changed it since the base and the target doesn't already match. It is a conflict when the target changed it too (shown with both sides and the base, unchecked; checking it takes the source's side).
- Added services carry their settings and volumes (not listed separately). Their variables and opt-ins **depend** on them: the dialog selects dependencies along, and the action refuses a selection without them.
- Items of a service the target removed on purpose aren't offered.
- Service removals are never pre-checked, with a red warning when the service holds data.
- Volumes are added (empty) but never removed.
- Connections are informational ("follows the services").
- Variables: config values are structural (checked); new secrets are "never" class and need a value for the target or an explicit **copy**; changed secret values are offered unchecked and need a value; type/exposure changes of secrets keep the target's value unless one is entered; new generated values are generated afresh.

### 6.4 Images and code

- **Also promote images** lists built services whose source deployment is active with an image the target doesn't run yet, with the build inputs that differ (build settings, branch override, build-scoped variable values compared as MACs), and the commit range: the target's live commit and message → the source's (`PromotionImageData` `targetCommitSha`, `targetCommitMessage`, `commitMessage`), plus the provider's compare URL when it has one.
- Selected services are pinned on the promotion (`images`: deployment, commit, ref). The target's next Deploy creates a `promote` deployment of exactly that commit for them (also when nothing else changed) and marks the pins applied. The staged changes page lists pending pins.
- With equal inputs the build key matches and the source's image is reused ([04](04-build-and-deploy.md) §7), as long as the source is at least as trusted as the target: a preview's image is never reused by production or a persistent environment, and a fork preview's by no other environment ([04](04-build-and-deploy.md) §5 "Caches per trust domain"); that commit is rebuilt instead (the dialog lists `build trust`). Otherwise the same commit is rebuilt with the target's build-scoped variables, and the dialog says why.
- If production deploys from tags or `main`, the usual flow is: merge or tag in git (code), and promote config in launchroom. Promoting images directly is for teams that want "exactly what we tested in staging" (build once, promote everywhere).

### 6.5 Production safety

- **Staged production deployments**: Deploy with "Stage without routing traffic" (`stage`) sets `deployments.hold_traffic` on stateless services (databases deploy as usual). Healthy, they stop in status `ready` ("Ready to promote"): running next to the live version, not routed. `POST …/d/{dpl}/promote` (`PromoteStagedDeployment`) moves them to `routing` (no rebuild, no restart). Cancelling a ready deployment removes its workloads. A ready deployment counts as in flight, so later deployments of the instance queue behind it.
- Instant rollback and the auto-deploy pause (resumed with `ResumeAutoDeploy`) are described in [04](04-build-and-deploy.md) §8. Rolling back a deployment does not revert promoted *config*; "Revert to revision N" covers that.
- **Revert to revision N**: `POST /p/{project}/{env}/revisions/{rev}/revert` runs `DiscardChanges` against that revision, restoring its intent as staged changes. Restored values get new versions (a version number stays bound to one value). Listed on the staged changes page.

### 6.6 Copying environments and activity

- **Copying an environment.** `CopyEnvironmentIntent` (used by `CreateEnvironment` and by previews; options `secrets`, `variables`, `serviceIds`, `recordBase`) copies the current instances with their settings, volumes (empty) and canvas positions, and the variables targeted at the base as rows of their own (§3.6). Keys the target already has (e.g. new database credentials) are kept. It records the `created` promotion base (§6.3).
- **Deleting an environment.** `DeleteEnvironment` (never production; typed name; refused while a backup/restore of its databases runs; databases with backups need `confirmBackups`) tears down through desired state like `DeleteProject`, deletes rows that only applied there and services that only existed there, and retires its volumes (kept for the retention period, then deleted explicitly, [05](05-networking-ingress.md) §1.1).
- **Activity**: `/p/{project}/activity` lists deploys (with their messages), environment copies, promotions ("Promoted 5 changes from staging to production") and rollbacks from the domain tables. The audit log keeps the full trail.
