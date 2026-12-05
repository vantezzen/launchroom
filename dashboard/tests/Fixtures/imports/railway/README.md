# Railway API fixtures

**Built from Railway's documented GraphQL shapes, not recorded from a live account** (launchroom
has no Railway account in dev). Sources, read on 2026-12-05:

- https://docs.railway.com/integrations/api (endpoint, token kinds, rate limit headers, errors)
- https://docs.railway.com/integrations/api/manage-projects, `manage-environments`, `manage-services`,
  `manage-variables` (`unrendered: true`), `manage-domains`, `manage-volumes`, `api-cookbook` (`tcpProxies`)
- Railway's API collection (`gql-collection-server.up.railway.app/railway_graphql_collection.json`)
  for the field names of `apiToken`, `project`, `environment`, `serviceInstance`, `tcpProxies`
  and `volumeInstance`.

The reader sends five kinds of documents (`app/Services/Imports/Readers/Railway/RailwayQueries.php`);
`manifest.json` maps each by `operation` (the GraphQL operation name) and the `variables` that
identify it to a file holding the whole answer (`{"data": …}`).

| File | Operation |
|---|---|
| `account.json` | `account`: `apiToken.workspaces` and `me` (an account token with two workspaces) |
| `projects.acme-labs.json`, `projects.personal.json` | `projects(workspaceId)`, one page each (the second workspace is empty) |
| `project.storefront.json` | `project(id)`: services with repo triggers, environments (production, staging, a PR environment) with service instances and volume instances |
| `environment.storefront.production.json`, `.staging.json` | `environment`: shared variables and, per service (`v<n>`/`u<n>` rendered/unrendered, `d<n>` domains, `t<n>` TCP proxies) |

Seeded topology (project `storefront`, workspace `Acme Labs`):

- production: `web` (repo `acme/storefront`, branch `main`, custom domain `shop.acme.dev` and a
  generated `*.up.railway.app`, two replicas, pre-deploy command), `worker` (same repo, no domain, a
  volume), `nightly-report` (cron `0 4 * * *`), `Postgres` (template image, TCP proxy
  `maglev.proxy.rlwy.net:34521`, `DATABASE_PUBLIC_URL`), `Redis` (private).
- References: `${{Postgres.DATABASE_URL}}`, `${{Redis.REDIS_URL}}`, `${{Postgres.PGHOST}}` and its
  siblings, `${{web.RAILWAY_PRIVATE_DOMAIN}}:${{web.PORT}}`, `${{shared.SUPPORT_EMAIL}}`,
  `${{RAILWAY_PUBLIC_DOMAIN}}`, and `${{Postgres.RAILWAY_TCP_PROXY_DOMAIN}}` (no launchroom
  counterpart: kept as the rendered value).
- `STRIPE_SECRET_KEY` is sealed. Railway's docs say a sealed value "is never visible in the UI nor
  can it be retrieved via the API" without saying how it appears in `variables`; these fixtures
  assume the key comes back with a `null` value (the reader treats a missing or null value as
  sealed either way).
- staging: `web` (branch `develop`) and a private `Postgres` with other credentials. The PR
  environment (`isEphemeral`) is never read further.
- Rendered variables include Railway's own `RAILWAY_PRIVATE_DOMAIN`/`RAILWAY_PUBLIC_DOMAIN`/
  `RAILWAY_TCP_PROXY_*`; the reader drops `RAILWAY_*` keys and uses them only for hostnames.

All values are made up. When a Railway account is available, record real answers with the same
operations and replace these files; the contract test keys off `manifest.json`.
