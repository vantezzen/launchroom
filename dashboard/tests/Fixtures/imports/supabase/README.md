# Supabase fixtures

Built from Supabase's Management API reference (`https://api.supabase.com/api/v1-json`, read
2026-12-07), not from a live account. One organization `acme-org` with two projects:

- `acme-backend` (`qwkzrtbnvxlmhpjdfgsa`, Postgres 17, running): legacy JWT secret readable through
  `GET /postgrest` (`jwt_secret`), legacy `anon` and `service_role` keys (real HS256 JWTs signed
  with that secret, so the dev e2e can call the imported gateway with them) and a publishable key,
  Auth with a custom SMTP server and GitHub sign-in (secrets `null`: launchroom treats them as
  unreadable), a Storage bucket `avatars`, an Edge Function `send-welcome` with a secret, the
  session pooler on `aws-0-eu-central-1.pooler.supabase.com`, network restrictions open to all,
  no custom hostname (404).
- `old-prototype` (`plmoknijbuhvygctfxrd`): paused (`INACTIVE`), only a warning.

`POST /cli/login-role` answers a temporary role `cli_login_postgres`; the reader logs in as
`cli_login_postgres.<ref>` on the pooler's port 5432 (session mode). In dev the replay server
rewrites the pooler host to the dev "cloud" database (`dev/import-sources/README.md`), which has
that role. `POST /database/query/read-only` answers the sizes query.

Everything here is fake and dev-only; never reuse these values.
