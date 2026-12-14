# Next round: brief

Repo /Users/bennett/Projects/vantezzen/launchroom, main at ff29e5c, clean.

Read first: `AGENTS.md` (binding; Tooling has the load rules: at most two Docker-heavy agents, `make dev-status` before heavy steps, e2e projects named `e2e-*`, clean up only what you created (another agent may be running: `make dev-clean` drops all workstream test DBs, so drop only your own and delete only your own e2e projects), never restart Docker, never migrate:fresh the dev DB, never touch git), `docs/README.md` (decision log) and the docs for your area.

## Owner's list (2026-12-13)

1. The parked Django fixes (SQLite `migrate` at container start, static files via whitenoise for stock `startproject`, apps pinning gunicorn < 25 crashing on CIDRs in `FORWARDED_ALLOW_IPS`).
2. Two app test failures from the last integration: the Laravel fixture's duplicate-route build failure, one SvelteKit preview run (exit 143).
3. A shared Next.js cache: run a shared Valkey by default when a Next.js app has more than one replica (not only "when a Valkey is connected").
4. Bucket replication to multiple servers.
5. A "this service is CPU-bound, add a replica" hint.
6. Crons on image services.
7. A general "external service" node.
8. Meilisearch as a managed search engine.
9. Managed bot protection: "Bot protection: on" in the domain settings, with the edge itself showing the challenge to suspicious clients (like the Anubis template, without a separate service).
10. Easier Cloudflare DNS changes (Domain Connect or similar, without giving launchroom full account access).

## Waves

| ID | Wave | Items |
|---|---|---|
| DJ | A | 1, 2 |
| CR | A | 5, 6 |
| RS | A (research only, no Docker) | design for 3, 4, 7, 9, 10 |
| later | B, C | build from RS's design after the owner's decisions; 8 |

## Rules

- Targeted checks only; INT runs full gates at the end.
- docs/10 conventions, typed protocol with fixtures and feature flags, docs updated in the same change, next free D-number at the time you add it.
- UI per docs/design-system.md; screenshots of new UI, looked at.
- Writing: no em dashes, no just/easy/simple/very/really/quick, no rhetorical questions, no "·" in UI copy, lowercase launchroom, never "agent"/"daemon" in UI.
- Hand-off: `docs/notes/2026-12-next/h-<id>.md`. Final reply: a 12-line summary.

## Owner decisions on RS (2026-12-13)

See rs-design.md "Owner decisions". Wave B: NC (Next.js cache), DNS (Set up DNS). Wave C: EX (external service), BP (bot protection), MS (Meilisearch), BS (bucket standby), in pairs.
