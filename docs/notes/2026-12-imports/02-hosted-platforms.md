# Importing from hosted platforms: what the APIs give us

Research notes, December 2026. Scope: what an importer can read from Vercel, Netlify, Heroku, Railway, Supabase Cloud, Render and Fly.io to bring projects (config, env vars, databases with data, domains, cron, workers, volumes, previews, git links) into launchroom. All facts are from the official docs and OpenAPI specs fetched on 2026-12-05; links are inline. Items marked "verify" are documented ambiguously and need a test against a real account before we rely on them.

Summary of the one thing that matters most: **every platform except Heroku and Render has at least one class of env var whose value can never be read back** (Vercel Secret/Sensitive, Netlify "contains secret values", Railway sealed, Fly secrets, Supabase Edge Function secrets). The importer must treat "value unknown" as a first-class state and ask the user to paste it, or read it from inside the running app.

---

## 1. Vercel

### Auth
- Access tokens are created at **Account Settings > Tokens** (`https://vercel.com/account/tokens`). Scope dropdown: **Full Account** (personal account plus every team), a **Team** (pick team, then "All Projects"), or a single **Project** (pick team, then the project). Expiration from 1 day to 1 year. Tokens start with `vcp_` and are shown once. ([access tokens](https://vercel.com/docs/accounts/access-tokens))
- Team and project tokens infer the team; full-account tokens need `?teamId=` or `?slug=` on every request. ([access tokens](https://vercel.com/docs/accounts/access-tokens))
- **No read-only token.** Every scope is read and write. A project-scoped token is the narrowest option but cannot see team-level things (team domains, DNS, shared env vars). For a team import we need a team-scoped token.
- OAuth: only via a Vercel Integration (marketplace app). Heavier to set up, not needed for a one-off import.

### Listing
- Teams: `GET /v2/teams`. Projects: `GET /v10/projects` (team inferred or `teamId`). Custom environments (beyond production/preview/development): `GET /v9/projects/{id}/custom-environments`. ([REST index](https://vercel.com/docs/rest-api))
- Pagination: `limit` (default 20, max 100), response `pagination.next` is a timestamp passed back as `until`. ([REST reference](https://vercel.com/docs/rest-api/reference))

### Per project
`GET /v9/projects/{idOrName}` ([doc](https://vercel.com/docs/rest-api/projects/find-a-project-by-id-or-name)) returns:
- `framework`, `buildCommand`, `installCommand`, `devCommand`, `outputDirectory`, `rootDirectory`, `sourceFilesOutsideRootDirectory`, `commandForIgnoringBuildStep`, `nodeVersion` (enum `18.x` ... `26.x`), `resourceConfig`.
- `link`: `{ type: github | github-limited | github-custom-host | gitlab | bitbucket, org, repo, repoId, productionBranch, deployHooks[] }`. Monorepo = `rootDirectory` plus `sourceFilesOutsideRootDirectory`.
- `crons`: `{ definitions: [{ schedule, path, host, description }], deploymentId, enabledAt, disabledAt }`. This is the materialised result of `vercel.json` `crons`, so we can read crons from the API even if the repo is not available.
- Null `buildCommand` etc. means "framework default", so we must map framework presets ourselves (Next.js default build is `next build`, output `.next`).
- Python/Ruby/Go runtimes are per function (from `vercel.json` `functions` or file conventions), not a project field.

### Env vars
- List: `GET /v10/projects/{id}/env?decrypt=true` with optional `gitBranch` (preview branch overrides) and `customEnvironmentId`. Single decrypted value: `GET /v1/projects/{id}/env/{envId}`. Each entry has `key`, `target[]` (`production`, `preview`, `development`), `gitBranch`, `type` (`plain`, `encrypted`, `sensitive`, `secret`, `system`), `visibility` (`config` or `secret`), `contentHint` (marks integration-provided values, for example `redis-url` with a `storeId`). ([doc](https://vercel.com/docs/rest-api/projects/retrieve-the-environment-variables-of-a-project-by-id-or-name))
- **Secret (formerly Sensitive) values are write-only**: "Secret values are write-only after saving." Existing Sensitive vars are now treated as Secret. Since late 2026 Secrets are allowed in Development too, so we cannot even fall back to `vercel env pull`. ([config and secret vars](https://vercel.com/docs/environment-variables/sensitive-environment-variables))
- Config (`encrypted`/`plain`) values decrypt fine.
- Shared (team-level) env vars exist and are linked to projects; they need a team token.
- Rate limit: env var retrieval 500/min per owner. ([limits](https://vercel.com/docs/limits))

### Databases and storage
- **Vercel Postgres and Vercel KV no longer exist as first-party products.** Storage today is Blob, Global Config (renamed from Edge Config), Runtime Cache, and Marketplace databases (Neon, Upstash, Supabase, others). Marketplace credentials are injected as env vars (`DATABASE_URL`, `POSTGRES_URL`, `KV_REST_API_URL`, `REDIS_URL` ...). ([storage overview](https://vercel.com/docs/storage))
- So a "Vercel database" is really a Neon/Upstash/Supabase resource. Path: read the connection string from the project env vars (`contentHint.storeId` tells us which store it is), then `pg_dump` directly over the public internet (Neon requires `sslmode=require`; it is reachable from anywhere unless the user enabled Neon IP allow rules). If the integration var was made Secret, the value is unreadable and the user must copy it from the provider dashboard.
- Upstash Redis: connection string `rediss://` from env; export by `SCAN` + `DUMP`/`RESTORE`, or the Upstash backup feature. Small datasets typical.
- **Blob**: no REST endpoint documented, only the `@vercel/blob` SDK and CLI. `list({ cursor, limit: 1000 })` returns `url`, `downloadUrl`, `pathname`, `size`. Needs `BLOB_READ_WRITE_TOKEN` (an env var on the project, so readable via the env API unless marked Secret). Private stores need `get()` with the token. ([blob SDK](https://vercel.com/docs/vercel-blob/using-blob-sdk)). Target: launchroom S3-compatible storage, rewriting URLs in the database is the user's job (blob URLs are often stored in rows).
- **Global Config** (Edge Config): `GET /v1/global-config` and `/v1/global-config/{id}/items` return all items as JSON. Map to plain env vars or a JSON file.

### Domains
- Project domains: `GET /v9/projects/{id}/domains`: each has `name`, `redirect`, `redirectStatusCode`, `gitBranch` (branch-bound domains), `customEnvironmentId`, `verified`.
- Team domains: `GET /v5/domains`; per domain config (is it using Vercel nameservers, misconfigured?): `GET /v6/domains/{domain}/config`.
- DNS records when Vercel is the DNS host: `GET /v5/domains/{domain}/records`.
- Project-level bulk redirects: `GET /v1/bulk-redirects`; routing rules: `GET /v1/projects/{id}/routes`. Plus `redirects`/`rewrites`/`headers` in `vercel.json` (repo).
- Apex vs subdomain: derive with the public suffix list; Vercel does not flag it.
- Cutover: if Vercel is the nameserver, the user either keeps Vercel DNS and edits the A/CNAME records (we can show exactly which), or moves NS elsewhere after we copy the zone. If the domain is registered at Vercel, a transfer needs the auth code (`GET /v1/registrar/domains/{domain}/auth-code`), which we should not automate.

### Cron
`vercel.json` `crons: [{ path, schedule }]`, also readable as `project.crons.definitions`. They are HTTP GETs to a path on the production deployment with `Authorization: Bearer $CRON_SECRET`. Map to a launchroom cron that runs `curl` against the app service, or better, an HTTP cron type. Hobby plan crons run at most once per day, so schedules may be coarser than the user wants. ([limits](https://vercel.com/docs/limits))

### Concepts that do not map
- Serverless Functions / Fluid compute and Edge Functions / Middleware: for Next.js, running `next start` (or the standalone output, or our `@vantezzen/launchroom-next-adapter`) covers API routes, middleware and ISR. Non-Next frameworks that rely on the `api/` directory convention (plain `api/*.js` handlers) have no server; we must detect them and warn, or wrap them.
- ISR and image optimisation: work in `next start` with a persistent cache volume; on-demand revalidation is per instance.
- Global Config, Runtime Cache, Feature Flags, Vercel Firewall rules, Deployment Protection, Web Analytics, Speed Insights: not imported; list them as "left behind" in the report.
- Vercel now also has "Daemons" (`GET /v1/projects/{id}/daemons`), long-running processes per project: treat as worker services if present.

### Rate limits and pagination
Per-endpoint limits, headers `X-RateLimit-Limit/Remaining/Reset` plus `Retry-After` on 429. Examples: env var get 500/min, domains get 200/min, project domain count 100/min. ([limits](https://vercel.com/docs/limits))

### Config as code
`vercel.json` (crons, redirects, rewrites, headers, functions runtime/memory/maxDuration, regions, buildCommand overrides). Build settings in the dashboard override nothing in `vercel.json`; `vercel.json` wins. Read both.

---

## 2. Netlify

### Auth
- Personal access token: **User settings > Applications > Personal access tokens > New access token**, optional "Allow access to my SAML-based Netlify team", expiration required. ([API get started](https://docs.netlify.com/api/get-started/))
- OAuth2 apps via `https://app.netlify.com/authorize`.
- **No scopes, no read-only token**: a PAT has full access to every team the user can access.
- Teams: `GET /api/v1/accounts`.

### Listing
- Sites: `GET /api/v1/sites` (user) or `GET /api/v1/{account_slug}/sites` (team). Pagination `page`/`per_page` (max 100), RFC 5988 `Link` header. ([open API](https://open-api.netlify.com/))

### Per project
`GET /api/v1/sites/{site_id}` returns `build_settings` (`repoInfo`): `provider`, `repo_url`, `repo_path`, `repo_branch` (production branch), `dir` (publish dir), `functions_dir`, `cmd` (build command), `allowed_branches` (branch deploys), `installation_id`, `stop_builds`, plus `base` (monorepo base dir; verify field name in live data), `build_image`, `custom_domain`, `domain_aliases`, `managed_dns`, `functions_region`. Node version is usually `NODE_VERSION` env var or `.nvmrc`; Netlify builds read `netlify.toml` `[build] base/command/publish` which override the UI.

### Env vars
- `GET /api/v1/accounts/{account_id}/env?site_id=...&context_name=...&scope=...`. Each var: `key`, `scopes` (`builds`, `functions`, `runtime`, `post-processing`), `is_secret`, `values[]` of `{ value, context, context_parameter }` where context is `all`, `dev`, `branch-deploy`, `deploy-preview`, `production`, or `branch` with `context_parameter` = branch name.
- **Secret values are write-only**: "Secret values are write-only. After setting a value using the UI, CLI, or API, you will no longer have access to a human-readable version of the value." Only the `dev` context value stays readable. ([secrets controller](https://docs.netlify.com/build/environment-variables/secrets-controller/))
- Team-level (shared) env vars: omit `site_id`.

### Databases and storage
- **Netlify Database** (managed Postgres on Neon). The API returns a connection string: `GET /api/v1/sites/{site_id}/database?role=netlifydb_owner|netlifydb_readonly`, branches with their own connection strings at `/database/branches`, snapshots at `/database/snapshots`. A read-only role is offered, which is ideal for `pg_dump`. (Swagger at [open-api.netlify.com](https://open-api.netlify.com/), [Netlify Database docs](https://docs.netlify.com/build/data-and-storage/netlify-database/tooling/)). Legacy `@netlify/neon` used `NETLIFY_DATABASE_URL`, current is `NETLIFY_DB_URL`.
- Netlify Blobs: key-value object store accessed via `@netlify/blobs` (site-scoped stores, deploy-scoped stores). Export requires listing stores and keys with the SDK and a token; no bulk export endpoint found.
- Forms submissions: `GET /api/v1/sites/{id}/forms`, `/submissions` (paginated). Export as CSV/JSON for the user; launchroom has no forms product.

### Domains
- `custom_domain` plus `domain_aliases` on the site; branch and preview subdomains (`branch_deploy_custom_domain`, `deploy_preview_custom_domain`).
- Netlify DNS: `GET /api/v1/dns_zones?account_slug=...`, `GET /api/v1/dns_zones/{zone_id}/dns_records` (records have `managed: true` for the ones Netlify created automatically pointing at the site; those are the ones to replace).
- Redirects/rewrites/headers: `_redirects` and `_headers` files in the publish dir, `[[redirects]]` in `netlify.toml`. Not in the API; we must read the repo (or the deployed `_redirects` file via `GET /sites/{id}/files/_redirects`).
- Cutover: if on Netlify DNS, change the `managed` NETLIFY/NETLIFYv6 records for apex and `www` to A/AAAA (or CNAME) of the launchroom server, or move NS after copying the zone.

### Cron
Scheduled functions: `export const config = { schedule: "@hourly" }` in code or `[functions."name"] schedule = "..."` in `netlify.toml`. UTC, 30 s limit, only on published deploys. ([scheduled functions](https://docs.netlify.com/build/functions/scheduled-functions/)). Not listed by the API as schedules; `GET /sites/{id}/functions` lists functions, so schedules must be parsed from the repo. Each scheduled function is code that has no server to run in on launchroom unless the app is a framework with its own server; usually needs a rewrite to an HTTP endpoint plus an HTTP cron.

### Concepts that do not map
- Most Netlify sites are static: map to a launchroom static service (build command + publish dir served by our web server). Redirect rules need translation to our router config.
- Netlify Functions (AWS Lambda style), Background Functions, Edge Functions (Deno): no direct equivalent. Framework sites (Next.js via OpenNext adapter, Astro, Remix, SvelteKit) can run with their Node adapter instead; plain `netlify/functions/*` need a wrapper or manual port. Flag as "needs work".
- Forms, Identity (GoTrue; deprecated by Netlify), Split testing, Large Media, Image CDN, prerendering: not imported; export form submissions and Identity users (Identity user list via `/sites/{id}/identity/...`, passwords are not exportable) as files.

### Rate limits
500 requests/minute general, deploys 3/min and 100/day; headers `X-RateLimit-*`. ([API get started](https://docs.netlify.com/api/get-started/))

### Config as code
`netlify.toml`: `[build] base, command, publish, functions, environment`, `[context.production]`, `[context.deploy-preview]`, `[context.<branch>]`, `[[redirects]]`, `[[headers]]`, `[functions]` schedules, `[[plugins]]`.

---

## 3. Heroku

### Auth
- Direct authorization tokens: **Account Settings > Applications > Authorizations > Create Authorization** (description, expiry 30/60/90 days or 1 year for team tokens), or `heroku authorizations:create --scope ... [--team acme]`. Tokens start with `HRKU-`. ([OAuth](https://devcenter.heroku.com/articles/oauth))
- Scopes: `global`, `identity`, `read`, `write`, `read-protected`, `write-protected`. Only `*-protected` and `global` include config vars ("runtime secrets"). **The right import token is `read-protected`**: it reads config vars without granting write. ([OAuth](https://devcenter.heroku.com/articles/oauth))
- OAuth apps can be registered for a hosted flow; the same scopes apply.
- Required header: `Accept: application/vnd.heroku+json; version=3`.

### Listing
`GET /teams`, `GET /teams/{team}/apps`, `GET /apps` (personal plus collaborated), `GET /pipelines`, `GET /pipelines/{id}/pipeline-couplings` (stage: review, development, staging, production), `GET /spaces`. ([Platform API reference](https://devcenter.heroku.com/articles/platform-api-reference))

### Per project
- `GET /apps/{app}`: `stack` / generation (Cedar or Fir), `region`, `build_stack`.
- `GET /apps/{app}/formation`: process types (`web`, `worker`, `release` is not here, custom names), `quantity`, `size`, `command`. This is the cleanest "service list" of any platform: each formation entry is a launchroom service.
- `GET /apps/{app}/buildpack-installations`: ordered buildpacks (Cedar). Fir uses Cloud Native Buildpacks with `project.toml`; `heroku.yml` Docker builds are Cedar only. ([generations](https://devcenter.heroku.com/articles/generations))
- `GET /apps/{app}/releases` and `/builds` give the current slug and commit.
- Runtime version: from repo (`.python-version`, `runtime.txt`, `package.json` `engines`), not the API.
- **Git repo link is not in the Platform API.** The GitHub integration is served by an undocumented service (`kolkrabbi.heroku.com`). The importer has to ask the user for the repo, or match by the latest build's source. ([GitHub integration](https://devcenter.heroku.com/articles/github-integration))
- Review apps: `GET /pipelines/{id}/review-app-config` and `/apps/{id}/review-app-configuration` (Platform API extension).

### Env vars
`GET /apps/{app}/config-vars` returns **all values in plain text** (with a protected scope). One flat set per app; environments are separate apps in a pipeline, so "production vs staging" means importing several apps into one launchroom project with environments. Add-on attachments inject vars like `DATABASE_URL`, `REDIS_URL`, `HEROKU_POSTGRESQL_<COLOR>_URL`: these must become references to the imported launchroom database, not copied literals.

### Databases and add-ons
- `GET /apps/{app}/addons`, `GET /addon-attachments` (shared add-ons across apps), `GET /addons/{id}/config`.
- **Heroku Postgres**: reachable from the public internet with SSL on Common Runtime, so `pg_dump $DATABASE_URL` works. Alternatively `pg:backups:capture` then `pg:backups:url`, which returns a public signed S3 URL valid 60 minutes, `pg_dump` custom format. PGBackups is "only suitable for moderately loaded databases up to 20 GB"; bigger ones need the logical backup guide. Restores need `CREATE SCHEMA heroku_ext;` on the target. ([backups](https://devcenter.heroku.com/articles/heroku-postgres-backups), [import/export](https://devcenter.heroku.com/articles/heroku-postgres-import-export))
- The backups endpoints live in the Postgres add-on's own API used by the CLI, not the Platform API; the CLI is the documented interface. Simplest import path: direct `pg_dump` with the `DATABASE_URL` we already read.
- Private Spaces / Shield databases are not internet-reachable: need the backup URL route or a run-inside-the-space dyno.
- **Heroku Key-Value Store (Redis)**: `REDIS_URL` is `rediss://` with a self-signed cert (clients must skip verification). Data usually cache, offer "skip data".
- Third-party add-ons (Papertrail, SendGrid, Bonsai, CloudAMQP ...): keep using them via their config vars, list in the report.

### Domains
`GET /apps/{app}/domains`: `hostname`, `kind` (`heroku` or `custom`), `cname` (the DNS target), `acm_status`. `GET /apps/{app}/sni-endpoints` for uploaded certs (we use ACME, skip). Heroku is never the DNS host, so cutover = user changes the CNAME/ALIAS at their DNS provider. No redirects feature.

### Cron
**Heroku Scheduler has no API or CLI for jobs.** Jobs (command, every 10 min / hourly / daily at time, dyno size) are configured only in the add-on dashboard. ([scheduler](https://devcenter.heroku.com/articles/scheduler)) The importer must ask the user to copy them, or show a form prefilled with the app's process commands. Advanced Scheduler and Cron To Go are third-party add-ons with their own APIs.

### Concepts that do not map
- Procfile: one launchroom service per process type; `release:` maps to a pre-deploy/release command.
- Buildpacks: our builder must handle the same languages; if not, recommend a Dockerfile.
- One-off dynos (`heroku run`), dyno sizes, preboot, Private Spaces, log drains: not imported.
- `app.json` describes add-ons, env defaults, `scripts.postdeploy`, formation: useful for review app setup.

### Rate limits and pagination
4500 requests/hour per account, refills about 75/min, `RateLimit-Remaining` header, 429 when exhausted. Pagination by `Range: id ..; max=1000` header, 206 with `Next-Range`. ([Platform API reference](https://devcenter.heroku.com/articles/platform-api-reference))

### Config as code
`Procfile`, `app.json`, `heroku.yml` (Docker, Cedar), `project.toml` (Fir), `runtime.txt`/`.python-version`.

---

## 4. Railway

### Auth
- API endpoint `https://backboard.railway.com/graphql/v2`. Token types: **Account** token (all workspaces) and **Workspace** token (one workspace), both created at `https://railway.com/account/tokens`, header `Authorization: Bearer`. **Project** token from project settings (one environment of one project), header `Project-Access-Token`. ([public API](https://docs.railway.com/reference/public-api))
- **No read-only token.**

### Listing
GraphQL with Relay-style `edges { node }` connections: `projects(workspaceId)`, `project(id) { services { edges ... } environments { edges ... } volumes ... }`. ([manage projects](https://docs.railway.com/guides/manage-projects))

### Per project
- A project has environments (production, staging, PR environments); each service has a `serviceInstance` per environment with `buildCommand`, `startCommand`, `rootDirectory`, `healthcheckPath`, `region`, `numReplicas`, `cronSchedule`, `builder`, `source` (repo or image), watch patterns. ([manage services](https://docs.railway.com/guides/manage-services))
- A service with `cronSchedule` is a cron job (runs the start command on schedule, must exit). A service with no domain is typically a worker.
- Databases are just services from templates (image `ghcr.io/railwayapp-templates/postgres-ssl`, mysql, redis, mongo) with a volume. Detect by image or by `DATABASE_URL`-style variables.

### Env vars
- `variables(projectId, environmentId, serviceId, unrendered)`: values are returned in plain text; `unrendered: true` keeps references like `${{Postgres.DATABASE_URL}}` or `${{shared.API_KEY}}`. Omit `serviceId` for shared variables. ([manage variables](https://docs.railway.com/guides/manage-variables))
- **Fetch both**: unrendered to rebuild references into launchroom references, rendered to have a literal fallback.
- **Sealed variables**: "its value is provided to builds and deployments but is never visible in the UI nor can it be retrieved via the API", also not via `railway variables`. ([variables](https://docs.railway.com/guides/variables))
- Railway-provided vars (`RAILWAY_PRIVATE_DOMAIN`, `RAILWAY_PUBLIC_DOMAIN`, `RAILWAY_TCP_PROXY_PORT`) must be dropped and their references rewritten to launchroom's internal DNS names.

### Databases and volumes
- Databases are private by default (reachable on `*.railway.internal` only). To dump from outside, the service needs **Public Access** (Settings > Networking), which creates a TCP proxy (`xxx.proxy.rlwy.net:port`) and a `DATABASE_PUBLIC_URL` variable. ([databases](https://docs.railway.com/databases/postgresql), [Postgres backups](https://docs.railway.com/guides/postgres-backups-restores)). Public proxy traffic is billed egress. The importer can either ask the user to enable it, or enable it via API mutation (needs a write token) and disable afterwards.
- We get superuser credentials (`PGUSER=postgres`), so `pg_dump`, MySQL `mysqldump`, `mongodump`, Redis `--rdb` all work.
- Volumes: snapshot backups exist in Railway, but there is **no download endpoint for volume contents**. For non-database volumes the only route is running a helper inside the project (for example a temporary service mounting the volume that streams a tar), which Railway allows but is invasive.
- Storage Buckets: S3-compatible, private, credentials as variables. Copy with any S3 client.

### Domains
`domains(projectId, environmentId, serviceId) { serviceDomains { domain targetPort } customDomains { domain status { dnsRecords { hostlabel requiredValue currentValue status } } } }`. Railway is never the DNS host. Cutover: user changes CNAME (or ALIAS/flattened CNAME for apex). ([manage domains](https://docs.railway.com/guides/manage-domains))

### Cron
`cronSchedule` on the service instance (standard 5-field cron, UTC). Maps 1:1 to a launchroom cron service.

### Concepts that do not map
- Private networking and reference variables map well to launchroom project networks and our variable references, if we rewrite hostnames.
- Replicas and multi-region: collapse to one server.
- Templates, PR environments (map to preview settings), Functions (Bun scripts as a service), Railway Metal regions: not imported beyond what is a service.

### Rate limits
Free 100 req/hour, Hobby 1000 req/hour (10 rps), Pro 10000 req/hour (50 rps). Headers `X-RateLimit-*`, `Retry-After`. Errors arrive as HTTP 200 with an `errors` array. ([public API](https://docs.railway.com/reference/public-api)) A Free/Trial user importing a 10-service project can hit the 100/hour limit: batch queries into few large GraphQL documents.

### Config as code
`railway.json` / `railway.toml`: build (`builder`, `buildCommand`, `watchPatterns`, `dockerfilePath`, `railpackVersion`), deploy (`startCommand`, `preDeployCommand`, `healthcheckPath`, `restartPolicyType`, `cronSchedule`, `multiRegionConfig`), per-environment overrides including `pr`. ([config as code](https://docs.railway.com/reference/config-as-code))

---

## 5. Supabase Cloud

Supabase is a backend, not an app host. The import is "database + storage + auth users + edge functions + config", and launchroom can host either plain Postgres or the full self-hosted Supabase compose stack.

### Auth
- Personal access token at **Account > Access Tokens** (`https://supabase.com/dashboard/account/tokens`). Fine-grained tokens (`sbp_fc...` prefix) can be limited to orgs or projects with **Read only** or **Read and write** per area (Project, Database, Application Services, Infrastructure, Organization). Legacy tokens have full access. ([personal access tokens](https://supabase.com/docs/guides/platform/personal-access-tokens))
- OAuth apps with scopes `projects:read`, `database:read/write`, `secrets:read`, `storage:read`, `edge_functions:read`, `auth:read`, `domains:read`, `organizations:read`, ... ([OAuth scopes](https://supabase.com/docs/guides/integrations/build-a-supabase-oauth-integration/oauth-scopes))

### Listing
`GET /v1/organizations`, `GET /v1/projects`, `GET /v1/projects/{ref}`, `GET /v1/projects/{ref}/branches` (preview branches). ([Management API](https://supabase.com/docs/reference/api/introduction))

### Per project
Postgres version and region from `GET /v1/projects/{ref}`; `GET /v1/projects/{ref}/config/database/postgres`, `/config/auth`, `/config/storage`, `/postgrest`, `/config/database/pooler`. Git link: Supabase branching GitHub integration only; usually no app build settings to import.

### Env vars / secrets
- API keys: `GET /v1/projects/{ref}/api-keys?reveal=true` (publishable/secret keys, plus legacy `anon`/`service_role` JWTs). Needs `secrets:read`.
- Edge Function secrets: `GET /v1/projects/{ref}/secrets`. The schema has a `value` field, but the Supabase CLI shows it as a digest; **treat as unreadable** (verify).
- JWT secret / signing keys: `GET /v1/projects/{ref}/config/auth/signing-keys`. Moving auth without logging every user out needs the old JWT secret or signing keys on the new stack.

### Database
- **DB password is not readable via the API** (only `PATCH /v1/projects/{ref}/database/password` to reset, which breaks every app using it). **Solution found**: `POST /v1/projects/{ref}/cli/login-role` with `{ "read_only": true }` returns `{ role, password, ttl_seconds }`, a temporary login role. This is what `supabase db dump --linked` uses. Experimental/beta, needs `database:write` scope even for read-only. (Spec: `https://api.supabase.com/api/v1-json`)
- SQL over HTTPS: `POST /v1/projects/{ref}/database/query` (experimental) and `/database/query/read-only` (beta, runs as `supabase_read_only_user`). Useful for sizing (`pg_database_size`), listing extensions and `cron.job` before the dump.
- Connection: direct `db.<ref>.supabase.co:5432` is **IPv6 only** unless the paid IPv4 add-on is enabled. The Supavisor **session mode pooler** (`aws-0-<region>.pooler.supabase.com:5432`, user `postgres.<ref>`) is IPv4 and works for `pg_dump`. Transaction mode (6543) does not. SSL `require`. ([connecting](https://supabase.com/docs/guides/database/connecting-to-postgres)). Our servers and the dashboard's import worker may be IPv4 only: default to the session pooler.
- Network restrictions (`GET /v1/projects/{ref}/network-restrictions`) can block our server's IP; check before starting and tell the user.
- Official migration recipe: `supabase db dump --role-only`, then schema, then `--data-only --use-copy`, restore with `psql --single-transaction ... SET session_replication_role = replica`. Auth users are in the `auth` schema and are carried by the data dump (bcrypt hashes portable); custom role passwords must be reset; Vault secrets need the encryption key. ([backup and restore](https://supabase.com/docs/guides/platform/migrating-within-supabase/backup-restore))
- Restoring into plain Postgres fails on Supabase-specific roles and schemas (`auth`, `storage`, `realtime`, `supabase_functions`, `extensions`, `pgsodium`). So: target the self-hosted Supabase stack for full projects, or dump only `public` (and user schemas) for "just the database".
- Daily backups are physical; `GET /v1/projects/{ref}/database/backups` lists them but there is no download URL for a logical file.

### Storage
`GET /v1/projects/{ref}/storage/buckets`. Objects are not in the DB dump (only metadata in `storage.objects`). S3-compatible endpoint `https://<ref>.storage.supabase.co/storage/v1/s3`; S3 access keys are created in **Project Settings > Storage**, no API documented. Alternative: the Storage REST API with the `service_role`/secret key we can read via `api-keys?reveal=true`. ([S3 auth](https://supabase.com/docs/guides/storage/s3/authentication))

### Domains
Custom hostname: `GET /v1/projects/{ref}/custom-hostname` (experimental), vanity subdomain: `GET /v1/projects/{ref}/vanity-subdomain`. Cutover is a CNAME change plus updating every client that hardcodes `https://<ref>.supabase.co`.

### Cron
`pg_cron` jobs live in the `cron.job` table and move with the database dump (only if the target has `pg_cron`; self-hosted Supabase image does). `pg_net` HTTP calls to `<ref>.supabase.co/functions/v1/...` must be rewritten.

### Concepts that do not map
- Auth (GoTrue), Realtime, PostgREST, Storage API, Edge Functions (Deno), Studio: all run in the self-hosted Supabase compose stack. launchroom could offer "Supabase" as a template/stack; then the import is DB dump + storage copy + function code (`GET /v1/projects/{ref}/functions/{slug}/body`) + auth config.
- OAuth provider client secrets in auth config: verify whether `GET /config/auth` returns them (likely redacted). SMTP passwords likewise.

### Rate limits
120 requests/minute per user per project/org per endpoint; some analytics endpoints 30/min. Headers `X-RateLimit-*`. ([Management API](https://supabase.com/docs/reference/api/introduction))

### Config as code
`supabase/config.toml` and `supabase/migrations/*.sql` in the repo if the user uses the CLI. Migrations alone do not contain data.

---

## 6. Render (brief)

- **Auth**: API keys at **Account Settings > API Keys > Create API key**, now scoped to a workspace with per-resource permissions and a bulk **Read only** option. ([API](https://render.com/docs/api)) Base `https://api.render.com/v1`.
- **Listing**: `GET /owners` (workspaces), `/projects`, `/environments`, `/services` (filter by type, env, `includePreviews`), `/postgres`, `/key-value`, `/disks`, `/env-groups`, `/blueprints`. Cursor pagination, `limit` max 100.
- **Per service**: `repo`, `branch`, `rootDir`, `buildFilter`, `autoDeploy`, `imagePath`, `type` (web, private, background worker, cron, static); `serviceDetails` with `runtime`, `envSpecificDetails` (`buildCommand`, `startCommand`, `preDeployCommand` or Docker `dockerfilePath`/`dockerContext`/`dockerCommand`), `healthCheckPath`, `numInstances`, `disk`, `previews`; cron `schedule`; static `publishPath`. Best-structured service model of all platforms.
- **Env vars**: `GET /services/{id}/env-vars` returns `{ key, value }` in plain text; secret files at `/secret-files`; env groups at `/env-groups`. No write-only class found.
- **Databases**: `GET /postgres/{id}/connection-info` returns `password`, `externalConnectionString`, internal string, pooler strings. External access is controlled by `ipAllowList` (default allows all, users often restrict); add our server IP. `GET /postgres/{id}/export` lists logical exports with download URLs. Key Value has `/connection-info` too. Disks: snapshots only, no file download.
- **Domains**: `GET /services/{id}/custom-domains` (`name`, `domainType` apex/subdomain, `redirectForName` for www redirects, `verificationStatus`). Redirect/rewrite rules: `GET /services/{id}/routes`. Headers: `/headers`. Render is not a DNS host.
- **Cron**: cron job services with `schedule`. 1:1 mapping.
- **Rate limits**: GET 400/min, other writes 30/min, logs 30/min. ([rate limiting](https://api-docs.render.com/reference/rate-limiting))
- **Config as code**: `render.yaml` Blueprints (services, databases, env groups, `fromDatabase` references). Read it for references, the API for actual state.

---

## 7. Fly.io (brief)

- **Auth**: `fly tokens create org | deploy | readonly | ...`. **`readonly` gives read access to one org and its resources.** Default expiry 20 years, set `--expiry`. ([tokens](https://docs.fly.io/security/tokens)) Web UI also has tokens under org settings.
- **Listing**: Machines API `https://api.machines.dev/v1`: `GET /apps?org_slug=...`, `/apps/{app}/machines`, `/apps/{app}/volumes`, plus secrets and certificates resources. GraphQL `https://api.fly.io/graphql` for orgs and older resources. ([Machines API](https://docs.fly.io/machines/api/))
- **Per app**: machine `config` has `image`, `env`, `services` (ports, handlers), `mounts`, `processes`, `schedule`, `guest` size, plus metadata `fly_process_group`. No git link (Fly deploys from CLI/CI). `fly.toml` in the repo is the readable intent (`[build]`, `[processes]`, `[[mounts]]`, `[http_service]`, `[deploy] release_command`).
- **Env vars**: plain `env` in machine config and `fly.toml` is readable. **Secrets are never readable**: "For security reasons, we do not allow read access to the plain-text values of secrets"; the API servers can only encrypt. `fly secrets list` shows names and digests. ([secrets](https://docs.fly.io/apps/secrets))
- **Databases**: Managed Postgres (`fly mpg`) lives in the org private network (6PN); dump via `fly mpg proxy` (WireGuard) or from a machine inside the org. Legacy Fly Postgres is an ordinary app with a volume, same access story (`fly proxy 5432 -a <pg-app>`). Upstash Redis via Fly is private too. ([MPG import guide](https://fly.io/docs/mpg/import/))
- **Volumes**: snapshots exist, no download API. Copy requires a machine that mounts the volume.
- **Domains**: certificates per app (`fly certs list`, Machines API certificates); Fly is not a DNS host. Cutover: A/AAAA from Fly's dedicated IPs to ours.
- **Cron**: no native cron, only coarse machine `schedule` (hourly/daily/weekly/monthly) or supercronic inside the image. Read `fly.toml`/Procfile-style processes.
- **Rate limits**: 1 req/s per action (burst 3), Get Machine 5 req/s (burst 10). ([working with the API](https://docs.fly.io/machines/api/working-with-machines-api/))

---

## 8. Legal and ToS (brief)

- All seven platforms publish these APIs for customer automation, and an import runs with the user's own token over the user's own resources. That is the intended use.
- Stay on documented endpoints. Two tempting undocumented ones should not be used: Heroku's GitHub link service (`kolkrabbi`) and the Heroku Scheduler dashboard API. Both can break without notice and are outside the API terms.
- Respect published rate limits and back off on 429; do not parallelise across a user's whole org without a limiter.
- Shipping a hosted "Connect with X" button requires registering an OAuth app (Vercel Integration, Netlify OAuth app, Heroku OAuth client, Supabase OAuth app) and accepting each platform's developer terms. For a self-hosted product, pasted personal tokens avoid that and keep the token on the user's own server.
- Data we pull (env values, DB dumps) is the customer's data; handle under our secrets rules (docs/09-security.md), and delete tokens after the import unless the user opts into ongoing sync.

---

## 9. Cross-platform mapping

Generic import model: **Project**, **Service** (kind: app, worker, cron, static), **Database** (engine, version, data source), **Variable** (scope, secret, reference), **Domain** (name, target service, redirect), **Cron**, **Volume**.

| Generic | Vercel | Netlify | Heroku | Railway | Supabase | Render | Fly.io |
|---|---|---|---|---|---|---|---|
| Project | Project (team-scoped) | Site | App, or Pipeline (apps = environments) | Project | Project | Project (or ungrouped services) | App, or several apps in an org |
| Environment | production / preview / development + custom envs; `gitBranch` overrides | Deploy contexts: production, deploy-preview, branch-deploy, dev, `branch:<name>` | Separate apps per pipeline stage | Environments (incl. PR envs) | Preview branches | Environments, preview instances | Separate apps |
| Service: app | Framework project (Next.js etc.) | Framework site with SSR adapter | `web` formation | Service with domain | n/a | Web service / private service | Process group with `http_service` |
| Service: static | Static framework output | Most sites (`cmd` + `dir`) | n/a | Static via Railpack/Caddy | n/a | Static site | n/a |
| Service: worker | (Daemons, rare) | Background Functions (needs rewrite) | Non-web formation types | Service without domain | n/a | Background worker | Non-HTTP process group |
| Service: cron | `crons[]` (HTTP GET on path) | Scheduled functions (code) | Scheduler jobs (no API) | Service with `cronSchedule` | `pg_cron` jobs (in DB) | Cron job service | Machine `schedule` / supercronic |
| Release command | n/a | n/a | Procfile `release:` | `preDeployCommand` | n/a | `preDeployCommand` | `[deploy] release_command` |
| Database: Postgres | Marketplace Neon/Supabase (env var) | Netlify Database (API connection string, readonly role) | Heroku Postgres add-on (public, SSL) | Postgres service + volume (private; TCP proxy) | The project itself (pooler, temp login role) | Render Postgres (`connection-info`, IP allowlist) | MPG / Fly Postgres (private 6PN) |
| Database: Redis | Marketplace Upstash | n/a | Heroku Key-Value (rediss, self-signed) | Redis service | n/a | Key Value | Upstash via Fly (private) |
| Database: MySQL/Mongo | Marketplace | n/a | Third-party add-ons | MySQL / Mongo services | n/a | n/a (private service) | Apps with volumes |
| Object storage | Blob (SDK + token) | Netlify Blobs (SDK) | Third-party (S3 add-ons) | Storage Buckets (S3) | Storage (S3 endpoint, keys from dashboard) | n/a | Tigris (S3) |
| Variable: plain | `encrypted`/`plain` with `decrypt=true` | Non-secret vars | Config vars | Variables | API keys (`reveal=true`) | Env vars, secret files | `env` in config |
| Variable: secret (unreadable) | `sensitive`/`secret` visibility | `is_secret` (except `dev`) | none | Sealed | Edge Function secrets, DB password | none | All secrets |
| Variable: reference | `contentHint.storeId` (integration-owned) | n/a | Add-on attachments (`DATABASE_URL`) | `${{Service.VAR}}`, `${{shared.VAR}}` (`unrendered: true`) | n/a | `fromDatabase`/`fromService` in render.yaml; env groups | n/a |
| Domain | Project domains (`redirect`, `gitBranch`) | `custom_domain` + `domain_aliases` | App domains (`cname`) | `customDomains` | Custom hostname | Custom domains (`redirectForName`) | Certificates |
| DNS hosted | Vercel DNS (`/v5/domains/{d}/records`) | Netlify DNS (`dns_zones`) | no | no | no | no | no |
| Redirect rules | `vercel.json`, bulk redirects, routes API | `_redirects`, `netlify.toml` | n/a | n/a | n/a | `/routes` API | n/a |
| Volume | n/a | n/a | n/a (ephemeral FS) | Volume (no download) | n/a | Disk (no download) | Volume (no download) |
| Preview settings | Preview env + branch domains | Deploy previews, branch deploys | Review apps (`app.json`) | PR environments | Branching | Pull request previews | n/a |
| Git link | `link` (provider, repo, productionBranch) | `build_settings` (provider, repo_url, repo_branch) | **not in API** | `source.repo` + branch | Branching integration | `repo`, `branch`, `rootDir` | none |
| Config file | `vercel.json` | `netlify.toml` | `Procfile`, `app.json`, `heroku.yml`, `project.toml` | `railway.json/toml` | `supabase/config.toml` | `render.yaml` | `fly.toml` |
| Read-only token | no | no | `read-protected` scope | no | yes (fine-grained) | yes (Read only) | yes (`readonly`) |

---

## 10. Hard problems

1. **Unrecoverable secret values.** Vercel Secret, Netlify secret (non-dev contexts), Railway sealed, Fly secrets, Supabase function secrets and DB password. Options, in order of preference: (a) mark as "needs value" and let the user paste it in the import review screen, with the key name, environments and last-updated date shown; (b) for Vercel/Netlify/Railway/Fly, offer a "read from running app" helper the user deploys temporarily (a debug endpoint or `fly ssh console -C env`), but this is user-driven and must not be automated by us; (c) for credentials we control after import (database URLs), do not import the old value at all: generate new credentials on launchroom. Many secret values are DB URLs and become references anyway.
2. **Databases behind private networking.** Railway (private until TCP proxy is enabled), Fly (WireGuard 6PN), Heroku Private Spaces, Render with a restrictive `ipAllowList`, Supabase with network restrictions or IPv6-only direct host. Strategy: probe reachability first from the launchroom server that will host the DB; give exact per-platform unlock steps (Railway "Public Access", Render allowlist entry with our IP, Supabase session pooler, Fly `mpg proxy`); fall back to platform backup files (Heroku `pg:backups:url`, Render `/postgres/{id}/export`) or a user-run `pg_dump` uploaded to us.
3. **Huge databases.** Heroku PGBackups tops out around 20 GB; Railway/Render/Supabase TCP proxies bill egress and can drop long connections. Run `pg_dump -Fd -j N` from the target server and stream straight into `pg_restore` with no intermediate copy through the dashboard; show progress from `pg_database_size`; make the copy resumable per table. Above some threshold (tens of GB), recommend logical replication.
4. **Downtime-free cutover.** A one-shot dump means writes after the dump are lost. Options: (a) maintenance window: freeze the source app (Heroku maintenance mode, scale to zero), final dump, switch DNS; (b) Postgres logical replication from source to launchroom, then switch: works where we get a role with `REPLICATION` or publication rights (Railway superuser, Supabase `postgres`, Neon with logical replication enabled; Heroku Postgres and Render need verification and are likely restricted). DNS: lower TTLs a day ahead, issue our ACME certificates before switching (HTTP-01 fails until DNS points at us, so use DNS-01 when the zone is on Vercel/Netlify DNS with an API token, or accept a short cert gap), keep the old platform running until TTLs expire.
5. **Serverless-only code.** Vercel `api/` functions without a framework, Netlify Functions, Supabase Edge Functions, Netlify Forms/Identity. There is no container equivalent; detect and flag before import instead of producing a broken app.
6. **References and generated hostnames.** Railway `${{...}}`, Heroku add-on attachments, Render `fromDatabase`, Vercel integration vars all encode another platform's topology. The importer has to rebuild the dependency graph (which service uses which DB) and rewrite to launchroom references, otherwise the imported app points back at the old platform and works "by accident" until the old account is deleted.
7. **Missing data in APIs.** Heroku git link and Scheduler jobs, Netlify scheduled function schedules and redirects, Vercel/Netlify blob contents, every platform's volume contents. Read config files from the repo where possible; ask the user for the rest.
8. **Object storage URLs embedded in data.** Vercel Blob and Supabase Storage URLs are stored in database rows; copying objects does not update those rows. Offer a URL rewrite map, never rewrite user data automatically.
