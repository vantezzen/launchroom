# Dokploy API fixtures

Recorded, scrubbed responses of a real Dokploy **v0.31.8** (`settings.getDokployVersion.json`),
seeded by `make seed-import-sources SRC=dokploy` (topology: `dev/import-sources/README.md`). The
reader contract tests replay them.

- `manifest.json` maps every request to its file: `{method, path, file}`, `path` relative to
  `<base>/api` with the exact query string (ids as recorded). Auth was `x-api-key` with an owner key.
- All calls are tRPC queries over Dokploy's REST mapping: `GET /api/<router>.<procedure>?<input>`.
- File names use the seeded names: `application.one.shop-web.json` is
  `GET /application.one?applicationId=<shop-web's id>`.

| Need | Files |
|---|---|
| Version, organization, servers | `settings.getDokployVersion`, `organization.all`, `server.all` (empty: everything runs on the Dokploy host) |
| Projects | `project.all` (with project `env`, environments and service ids), `project.one.<project>` |
| Environments | `environment.byProjectId.<project>`, `environment.one.<project>.<environment>` |
| Applications | `application.one.<app>` (env, build args, redirects, security, ports, mounts, domains included) |
| Compose | `compose.one.tools-stack` (raw `composeFile`, `env`), `compose.loadServices.tools-stack`, `compose.loadMountsByService.tools-stack.<service>` |
| Databases | `postgres.one.shop-db`, `redis.one.shop-cache`, `mysql.one.crm-mysql`, `mariadb.one.wiki-mariadb`, `mongo.one.events-mongo` (the last three never deployed) |
| Domains | `domain.byApplicationId.<app>`, `domain.byComposeId.tools-stack` |
| Mounts | `mounts.listByServiceId.<service>` |
| Schedules | `schedule.list.<app or compose>` |
| Backups | `backup.one.shop-db`, `destination.all`, `destination.one.dev-s3`, `backup.listBackupFiles.shop-db` (the dump of the manual run), `backup.listBackupFiles.dev-s3` (prefix `daily/`) |

What to know when reading them:

- Passwords and variable values are the seed's fake values (`dev/import-sources/topology.sh`) and
  appear in clear text, as Dokploy returns them: `databasePassword` on `postgres.one` is the same
  string as in `shop-web`'s `DATABASE_URL`, so credential matching is testable.
- Dokploy-generated secrets became `scrubbed-<n>` (the same `<n>` for the same value in every
  file): the webhook `refreshToken`s. Public IPv4 addresses would become `203.0.113.x`; the
  private `192.168.147.x` (the dev network) stay.
- `shop-db` holds two logical databases (`shop` and `blog`, with a second role `blog`); the API
  only knows `shop`. `blog-web` reaches it by the internal hostname (`appName`).
- `destination.one` returns `secretAccessKey` in clear text (the dev versitygw key).

Re-record: `make up && make up-backups && make up-import-sources SRC=dokploy && make seed-import-sources SRC=dokploy`.
A second `seed-import-sources` re-records without seeding again. Ids and the `appName` suffixes
change with every fresh seed, so a fresh recording changes most files.
