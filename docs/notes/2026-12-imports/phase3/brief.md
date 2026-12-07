# Imports, phase 3: shared brief

Repo /Users/bennett/Projects/vantezzen/launchroom, main at 00ce262, clean. Phases 1 and 2 are committed (84c660a, 00ce262).

Read first:
1. `AGENTS.md` (binding: no shell strings, no SSH, authorization by construction, secrets never serialized or logged, fail closed, all execution in Docker, never touch Docker objects you didn't create, never restart Docker/OrbStack, never `migrate:fresh` the dev DB, never touch git).
2. `docs/25-imports.md` (the system as built, binding), D134, D139 in `docs/README.md`, `docs/notes/2026-12-imports/05-proposal.md` (§3, §4, §5, §10 phase 3, §11).
3. Research: `02-hosted-platforms.md` (Supabase §5, Fly §7), `03-self-hosted-platforms.md` (CapRover §3, Portainer §4, plain Docker §5, same server §7, dependencies §8).
4. How phases 1 and 2 did it: the readers in `dashboard/app/Services/Imports/Readers/**`, `RecordedSource` fixtures, the dev sources in `dev/import-sources/` (Dokploy, Coolify in dind; the replay server for hosted platforms).

## Phase 3 work

| ID | Wave | Scope |
|---|---|---|
| P3R | A | Readers for Fly, CapRover and Portainer. CapRover and Portainer run in the dev stack like Dokploy/Coolify (`dev/import-sources/`); Fly through the replay server with fixtures from its docs |
| P3S | A | Supabase: reader, mapping onto the self-hosted Supabase template, database restore including the `auth` and `storage` schemas with the Supabase roles present, Edge Functions and Storage objects as notes until object storage lands |
| P3D | A | Redis/Valkey data import (RDB) in launchroomd and D55, used by the import planner instead of "starts empty" when a source dump or RDB is available |
| P3H | A | Design only, no code: same-server installs, plain Docker hosts (read-only inspection), object storage, Postgres logical replication. A proposal with options and a recommendation each, for the owner to decide |

Later waves (after the owner's decisions on P3H): the same-server and Docker-host implementation, object storage, replication, then the integration pass.

## Ownership

- Readers: only `Readers/<Platform>/**`, `ConfigFiles/<file>*` for their files, their fixtures and tests, one line in `ImportsServiceProvider::READERS`.
- Shared Data (`SourceInventory` and its parts, `DataUnlock`, `NeedsYouType`): additive changes only, listed in your hand-off.
- The planner (`app/Support/Imports/**`): P3S and P3D may change it for their mapping; keep changes small and listed. Others write requests into the hand-off.

## Rules

- Testing: targeted only (`make check-dashboard FILES=… TEST_DB=launchroom_test_<id>`, `make test-daemon PKG=…`, `make lint-daemon PKG=…`, integration with `ITEST=<id> ARGS='-test.run …'`). The integration pass runs full gates.
- Docker: one heavy thing at a time per agent; if Docker hangs, stop and report. Check `docker system df` before pulling large images; never prune what you didn't create.
- Code quality: final Actions, Data in/out, pure Support classes, status enums with transition tables, PHPStan max, arch tests green, match the surrounding code. Only documented APIs.
- Writing: no em dashes, no just/easy/simple/very/really/quick, no rhetorical questions, no "·" in UI copy, lowercase launchroom, never "agent"/"daemon" in UI, no competitor names in launchroom's own voice (source platform names are fine as import source labels).
- Hand-off: `docs/notes/2026-12-imports/phase3/h-<id>.md` (files, contracts, decisions, tests, unverified, requests). Final reply: a 12-line summary.
