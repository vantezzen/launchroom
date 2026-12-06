# Vercel API fixtures

**Built from Vercel's documented REST API shapes, not recorded from a live account** (launchroom
has no Vercel account in dev). Sources, read on 2026-12-06:

- https://vercel.com/docs/rest-api (base address, `teamId` on every call, pagination with `until`)
- https://vercel.com/docs/rest-api/teams/list-all-teams, `.../user/get-the-user`
- https://vercel.com/docs/rest-api/projects/find-a-project-by-id-or-name (`framework`,
  `rootDirectory`, `link`, `crons.definitions`, `targets.production`, `customEnvironments`)
- https://vercel.com/docs/rest-api/projects/retrieve-the-environment-variables-of-a-project-by-id-or-name
  (`envs[]` with `type`, `target`, `gitBranch`, `customEnvironmentIds`, `contentHint {type, storeId}`,
  `decrypted`, `visibility`)
- https://vercel.com/docs/rest-api/projects/retrieve-project-domains-by-project-id-or-name
  (`redirect`, `gitBranch`, `customEnvironmentId`, `apexName`)
- https://vercel.com/docs/rest-api/domains/list-all-the-domains (`serviceType: zeit.world` = Vercel DNS)
- https://vercel.com/docs/rest-api/dns/list-existing-dns-records
- https://vercel.com/docs/rest-api/deployments/get-a-deployment-by-id-or-url (`lambdas[].output[].path`)
- https://vercel.com/docs/environment-variables/sensitive-environment-variables (Secret values are
  write-only: the API returns them without a readable value)

`manifest.json` maps each request (method, path with its query) to a file holding the whole
answer; the contract tests replay it through `Tests\Support\RecordedSource::vercel()` and fail on
any request it doesn't list. `repo/<owner>/<name>/…` holds repository files the tests serve through
`RecordedSource::repository('vercel')` (the team's git connection in a real import).

Seeded topology (team `Acme`):

- `storefront`: Next.js in `apps/web` of `acme/storefront` (branch `main`), `pnpm install`,
  Node 22. Variables: a Neon Marketplace store (`DATABASE_URL` pooled and `DATABASE_URL_UNPOOLED`,
  `contentHint.storeId` `store_N3onA1`), a Secret `STRIPE_SECRET_KEY` (production and preview), a
  preview-only `NEXT_PUBLIC_API_URL`, `CRON_SECRET`, a branch value (`checkout-v2`), a
  development-only value, a Blob store token and Vercel's system `VERCEL_URL`. Two crons. Domains
  `acme.dev` (zone on Vercel DNS, records in `records.acme.dev.json`), `www.acme.dev` redirecting to
  it, a branch domain, the generated `*.vercel.app` and `staging.acme.dev` of the custom
  environment `staging` (branch `staging`, its own Neon branch). `vercel.json` in the repository has
  a path redirect, a rewrite to another address and headers for every path and for `/assets`.
- `docs`: Vite with output `site-dist`, no functions in its production deployment, a domain on an
  external zone.
- `webhooks-api`: no framework, two Vercel Functions (`api/stripe`, `api/github`) and nothing else:
  refused as serverless-only.

All values are made up. When a Vercel account is available, record real answers for the same paths
and replace these files; the contract test keys off `manifest.json`.
