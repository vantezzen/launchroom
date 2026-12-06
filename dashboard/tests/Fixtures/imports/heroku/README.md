# Heroku Platform API fixtures

**Built from Heroku's documented Platform API v3 shapes, not recorded from a live account**
(launchroom has no Heroku account in dev). Sources, read on 2026-12-06:

- https://devcenter.heroku.com/articles/platform-api-reference (App, Formation, Buildpack
  Installation, Config Vars, Add-on, Add-on Attachment, Domain, Build, Pipeline, Pipeline
  Coupling, Pipeline Config Var, Review App, Review App Configuration, Team; `Accept:
  application/vnd.heroku+json; version=3`, `Range`/`Next-Range` paging, `RateLimit-Remaining`)
- https://devcenter.heroku.com/articles/oauth (scopes: `read-protected` reads config vars;
  it doesn't include account information, so `GET /account` answers 403 here)
- https://devcenter.heroku.com/articles/heroku-postgres-backups (backups have no documented
  API; the reader asks the user to run the CLI instead)

`manifest.json` maps each `GET` path to the file holding Heroku's answer (`status` when it
isn't 200). `tests/Support/RecordedSource.php` replays them; a request the manifest doesn't
know fails the test.

Seeded topology (team `acme`, the token has `read-protected`):

- Pipeline `acme`: production `acme-web` (web ×2, worker, a `clock` process scaled to 0,
  Heroku Postgres `standard-0` as `DATABASE`, Heroku Key-Value Store as `REDIS`, Papertrail,
  Heroku Scheduler, `www.acme.dev` with its `herokudns.com` target, builds from
  `api.github.com/repos/acme/acme-web/tarball/…`), staging `acme-staging` (its own Postgres),
  review apps on with one review app `acme-web-pr-12` (never read further) and review config
  vars (`RAILS_ENV`, `STRIPE_SECRET_KEY`).
- `side-project` (personal, in a Private Space): web only, Postgres `private-0`, a custom
  domain, built from an uploaded source (no repository named).

All values are made up. When a Heroku account is available, record real answers for the
same paths and replace these files; the contract test keys off `manifest.json`.
