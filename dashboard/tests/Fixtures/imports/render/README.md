# Render API fixtures

**Built from Render's documented REST API shapes, not recorded from a live account**
(launchroom has no Render account in dev). Sources, read on 2026-12-06:

- https://api-docs.render.com/reference (List workspaces `GET /owners`, projects,
  environments, services, Postgres with `ipAllowList`, Postgres connection info, Key Value and
  its connection info, environment groups and Retrieve environment group, service env vars,
  secret files, custom domains, redirect/rewrite rules; `[{cursor, <resource>}]` paging with
  `limit` ≤ 100)
- https://render.com/docs/blueprint-spec (render.yaml, used by the reader tests that add a
  Blueprint through the team's git connection)

`manifest.json` maps each `GET` path with its query to the file holding Render's answer.
`tests/Support/RecordedSource.php` replays them; a request the manifest doesn't know fails the
test. The list of environment groups is documented without the cursor wrapper and is
recorded that way.

Seeded topology (workspace `Acme`):

- Project `shop`, environment `Production`: `shop-web` (node web service, pre-deploy
  command, 2 instances, a 10 GB disk, a secret file, `shop.acme.dev` and
  `www.shop.acme.dev` redirecting to it, previews on), `shop-search` (private Docker service
  on port 7700, autoscaling 1 to 3), `shop-nightly` (cron job `0 3 * * *` from the same
  repository), Postgres `shop-db` behind an IP allow list (`198.51.100.0/24` only), Key Value
  `shop-cache` (Valkey 8), environment group `shop-shared` linked to `shop-web` and
  `shop-nightly` (two variables).
- Outside any project: static site `docs-site` with a redirect rule and a custom domain.

All values are made up. When a Render account is available, record real answers for the
same paths and replace these files; the contract test keys off `manifest.json`.
