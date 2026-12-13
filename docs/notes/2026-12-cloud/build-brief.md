# launchroom x cloud: build brief

Repo /Users/bennett/Projects/vantezzen/launchroom, main at 97d85b7, clean. The design and the owner's decisions are in `docs/notes/2026-12-cloud/05-proposal.md` (binding), with the research in 01–04 (04-review.md corrected several claims against the code: read it).

Read first: `AGENTS.md` (binding; its Tooling section has the load rules: at most two Docker-heavy agents at once, `make dev-status` before heavy steps, e2e projects named `e2e-*`, `make dev-clean` and `make down-dev-extras` when done, never restart Docker, never migrate:fresh the dev DB, never touch git), `docs/README.md` (decision log), and the docs for your area.

## Workstreams

| ID | Wave | Item (05-proposal.md) |
|---|---|---|
| CF | 1 | 1 Cloudflare in front + 5 rate limiting |
| DBU | 1 | 3 Major database upgrades |
| ST | 2 | 2 Static sites without a container (default) |
| BK | 2 | 4 Bucket backing per environment |
| ND | 3 | 6 Public entry for home servers behind NAT |
| INT | 4 | integration, full gates, commit proposal |

Wave 2 starts after wave 1 reports. Decision numbers: take the next free D-number in docs/README.md at the time you add it, and say which in your hand-off.

## Rules

- Targeted checks only (`make check-dashboard FILES=… TEST_DB=launchroom_test_<id>`, `make test-daemon PKG=…`, `make lint-daemon PKG=…`, integration `ITEST=<id> ARGS='-test.run …'`). INT runs full gates.
- One heavy step at a time; clean up what you create; stop and report if Docker stalls.
- Code: docs/10 conventions, final Actions with Data in/out, status enums with transition tables, PHPStan max, arch tests, typed protocol with fixtures and feature flags (older servers refuse cleanly), docs updated in the same change.
- UI: docs/design-system.md; compact, no info dumps; screenshots of new UI (desktop light/dark, phone) and look at them.
- Writing: no em dashes, no just/easy/simple/very/really/quick, no rhetorical questions, no "·" in UI copy, lowercase launchroom, never "agent"/"daemon" in UI.
- Hand-off: `docs/notes/2026-12-cloud/h-<id>.md` (files, contracts, decisions, tests, unverified, `make dev-status` at the end). Final reply: a 12-line summary.
