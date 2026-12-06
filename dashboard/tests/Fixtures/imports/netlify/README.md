# Netlify API fixtures

**Built from Netlify's documented REST API shapes, not recorded from a live account** (launchroom
has no Netlify account in dev). Sources, read on 2026-12-06:

- https://open-api.netlify.com (the OpenAPI document: `getCurrentUser`, `listAccountsForUser`,
  `listSitesForAccount` with `page`/`per_page`, `getSite` with `build_settings`, `custom_domain`,
  `domain_aliases`, `managed_dns`, `published_deploy` (`framework`, `function_schedules`),
  `getEnvVars` (`/accounts/{account_id}/env`, optional `site_id`; `values[]` with `context` and
  `context_parameter`, `is_secret`), `listSiteForms`, `getDnsZones` (`account_slug`),
  `getDnsRecords`)
- Netlify Database API (`GET /sites/{site_id}/database?role=netlifydb_owner|netlifydb_readonly`
  answering `{connection_string}`, 404 when the site has none)
- https://docs.netlify.com/build/environment-variables/secrets-controller/ (secret values are
  write-only; only the `dev` context stays readable)
- https://docs.netlify.com/manage/routing/redirects/overview/ and `.../headers/` (`_redirects`,
  `_headers`), https://docs.netlify.com/build/configure-builds/file-based-configuration/
  (`netlify.toml`)

Assumed where the docs are thin (verify against a live account): `published_deploy.available_functions`
lists the deploy's functions by name in `n` (seen in Netlify's answers, not in the OpenAPI
document) and `edge_functions_present` says whether it has Edge Functions; a secret's values come
back with an empty `value`.

`manifest.json` maps each request (method, path with its query, optional `status`) to a file holding
the whole answer; the contract tests replay it through `Tests\Support\RecordedSource::netlify()` and
fail on any request it doesn't list. `repo/<owner>/<name>/…` holds repository files served through
`RecordedSource::repository('netlify')`.

Seeded topology (team `Acme`):

- `acme-marketing`: Hugo static site from `acme/marketing`, custom domain `acme.io` with aliases
  `www.acme.io` and `acme-old.com`, the zone on Netlify DNS, a `contact` form, a secret
  `CONTACT_API_KEY` (readable only in `dev`), a value per deploy context. Its `netlify.toml` sends
  `acme-old.com` to `acme.io`, has a path redirect, headers for every path and for `/assets`, a
  build plugin and build environment values; `public/_redirects` proxies `/docs/*` to another
  address and redirects one path, `public/_headers` sets a header for every path and Basic-Auth on
  `/internal/*`. No Netlify Database (404).
- `acme-shop`: Next.js with the Netlify server handler, one Netlify Function, Edge Functions (the
  Next.js middleware), a scheduled function `nightly-report`, Netlify Database (owner connection),
  a secret `STRIPE_SECRET_KEY`, and `@netlify/blobs` in `package.json`.
- The team shares `SENTRY_DSN` with every site.

All values are made up.
