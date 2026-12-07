# Fly.io fixtures

Built from Fly.io's documented API shapes, not a live account (Fly has no dev install and
`fly tokens create readonly` needs a real organization). The reader only calls the documented
Machines API at `https://api.machines.dev` (`Authorization: Bearer <token>`; a `FlyV1 fm2_…`
token is sent whole after `Bearer`, which the docs allow). Fly's GraphQL API is not documented
for public use, so the reader doesn't call it.

| Request | Fixture | Documented at |
|---|---|---|
| `GET /v1/apps?org_slug=` | `apps.json` | https://docs.fly.io/api/machines/apps/list-apps.md |
| `GET /v1/apps/{app}/machines` | `machines.<app>.json` | https://docs.fly.io/machines/api/machines-resource |
| `GET /v1/apps/{app}/volumes` | `volumes.<app>.json` | https://docs.fly.io/machines/api/volumes-resource |
| `GET /v1/apps/{app}/secrets` (names and digests; values only from the app's own Machines) | `secrets.<app>.json` | https://docs.fly.io/api/machines/secrets/list-app-secrets-belonging-to-an-app.md |
| `GET /v1/apps/{app}/certificates` | `certificates.<app>.json` | https://docs.fly.io/machines/api/certificates-resource |
| `GET /v1/postgres?org_slug=` (Managed Postgres clusters) | `postgres.json` | https://docs.fly.io/api/machines/postgres-clusters/list-postgres-clusters.md |
| `GET /v1/postgres/{id}` | `postgres.<name>.json` | https://docs.fly.io/api/machines/postgres-clusters/get-postgres-cluster.md |

Machine config fields used (`image`, `env`, `init.cmd`, `services[].internal_port`, `checks`,
`mounts`, `schedule`, `metadata.fly_process_group`) follow the machines resource page; rate limits
(1 request a second per action, burst 3) are from
https://docs.fly.io/machines/api/working-with-machines-api. `repo/acme/web/fly.toml` follows
https://docs.fly.io/reference/configuration.

The organization `acme` ("Acme Inc"):

- `acme-web`: process groups `app` (2 Machines, port 8080, `/healthz` check) and `worker`, a
  scheduled Machine `nightly-report` (`daily`), `[env]` values, the secrets `DATABASE_URL`
  (set by `fly mpg attach`), `SECRET_KEY_BASE`, `STRIPE_SECRET_KEY`, certificates for
  `acme.example.com`, `www.acme.example.com` and `*.acme.example.com`. Built on Fly from a
  Dockerfile (`registry.fly.io/acme-web:deployment-…`), so the repository is picked in launchroom.
- `acme-uploads`: one Machine with the volume `uploads_data` (5 GB) at `/data`, a custom
  certificate for `files.acme.example.com`, the secret `S3_ACCESS_KEY`.
- `acme-pg`: a Fly Postgres app (`flyio/postgres-flex:16.4`, two Machines, `pg_data` volumes).
- `acme-status`: `louislam/uptime-kuma:1.23.16` from Docker Hub with the volume `kuma_data`.
- Managed Postgres cluster `acme-db` (`gjpkdon3nkerylw0`, Postgres 17) attached to `acme-web`.

`GET /v1/apps?org_slug=personal` answers 404 (an organization the token doesn't reach).
