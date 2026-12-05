# Coolify API fixtures

Recorded, scrubbed responses of a real Coolify **4.7.10** (`version.txt`), seeded by
`make seed-import-sources SRC=coolify` (topology: `dev/import-sources/README.md`). The reader
contract tests replay them.

- `manifest.json` maps every request to its file: `{method, path, file}`, `path` relative to
  `<base>/api/v1` (uuids as recorded). Auth was `Authorization: Bearer <token>` with the abilities
  the importer asks for: `read` and `read:sensitive`, from the root user (owner).
- `GET /version` answers plain text, recorded as `version.txt`; everything else is JSON.
- File names use the seeded names: `databases.acme-db.envs.json` is `GET /databases/<acme-db's uuid>/envs`.

| Need | Files |
|---|---|
| Version, team, servers | `version.txt`, `team`, `teams`, `servers`, `servers.localhost`, `servers.localhost.resources`, `servers.localhost.domains` |
| Everything at once | `resources` |
| Projects and environments | `projects`, `projects.acme`, `projects.acme.environments`, `projects.acme.<environment>` |
| Shared variables | `projects.acme.envs` (project scope), `projects.acme.<environment>.envs` |
| Applications | `applications`, `applications.<app>`, `.envs`, `.storages`, `.scheduled-tasks` |
| Databases | `databases`, `databases.<db>`, `.envs`, `.storages`, `.backups`, `databases.acme-db.backups.executions` |
| Services (compose) | `services`, `services.analytics` (`docker_compose_raw`, child applications and databases), `.envs`, `.storages`, `.scheduled-tasks` |
| Backup storage | `s3-storages`, `s3-storages.dev-s3` |

What to know when reading them:

- Passwords and variable values are the seed's fake values (`dev/import-sources/topology.sh`):
  `postgres_password` and `internal_db_url` on `databases.acme-db` match `acme-web`'s
  `DATABASE_URL`, whose host is the database uuid.
- The locked variable `STRIPE_SECRET_KEY` (`is_shown_once: true`) has `value` and `real_value`
  `null`, even with `read:sensitive`.
- `{{project.SUPPORT_EMAIL}}` is returned unresolved in `value` and resolved in `real_value`.
- The analytics service's `SERVICE_PASSWORD_POSTGRES` is the seed's value; `POSTGRES_PASSWORD`
  is the reference `${SERVICE_PASSWORD_POSTGRES}`. `SERVICE_FQDN_*`/`SERVICE_URL_*` are
  Coolify's generated sslip.io domains.
- Coolify-generated secrets became `scrubbed-<n>` (the same `<n>` for the same value in every
  file): the `manual_webhook_secret_*` and `sentinel_token`. The host's public IPv4 address (in
  `external_db_url` and the sslip.io domains) became `203.0.113.10`; private addresses stay. The
  server's `ip` is `host.docker.internal`, as on every Coolify host managing itself.
- `s3-storages.dev-s3` returns `key` and `secret` (the dev versitygw keys) with `read:sensitive`;
  its endpoint is versitygw's private address on the dev network.

Re-record: `make up && make up-backups && make up-import-sources SRC=coolify && make seed-import-sources SRC=coolify`.
A second `seed-import-sources` re-records without seeding again. Uuids change with every fresh
seed, so a fresh recording changes most files.
