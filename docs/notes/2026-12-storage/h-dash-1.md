# Hand-off dashboard, part one (D170)

Built from contract sections 2, 3, 5, 9, 10 and 11. Nothing is committed. No real server has done any of this work: every move, setup and report in tests and in the browser was faked in the database.

## Built

- **Data**: migration `2027_06_24_100000_add_storage`, models, enums with transition tables, policies, audit events.
- **Reports**: storages, found disks, conflict, missing, wrong disk, read-only. Outcomes of deletions by name.
- **NodeState** with storages. A server without them gets the same bytes as before (golden test). A server that has data on a storage and loses the feature gets no new version.
- **Setup**: use, adopt, join, format, retry, disconnect, connect again, rename, remove, speed test.
- **Planner** and the storage choice for new databases, buckets, services and added volumes.
- **Moves**: start, advance, cancel, go back, old copies, holds.
- **Pages**: Storage, one storage, the Disk section of a server, Volumes settings, sidebar, alerts, forecast, gallery (`/dev/design#storage`).
- **Docs**: 05 §1.1, 07, 08 §27, 14 §19 (the contract's §16 was taken), design-system, and `site/content/docs/servers/storage.mdx`.

## Seen in the browser (local dev, faked data)

Storage index and one storage (light, dark, 390), a missing storage, the server page, Volumes settings, Add storage with pick and format, the move dialog, a move that was started, showed progress and was cancelled, deleting an old copy, a refused removal, and the picker in Add a database. Screenshots: `dev/screenshots/storage-s1/`.

Found there and fixed: the suggested name collided with an existing storage; a disk being formatted was still offered as new and could be set up twice; the picker stretched the sheet with empty space.

Not seen after their last change: the dialog for a refused removal (`remove-blocked-light.png` shows the old one) and the words "not mounted" in Add storage (the screenshots say "blank"). Both pass the type check.

## Only tested

Everything after a move's copy step (stop, last changes, switch, unhealthy, going back), adopting, joining, retry, conflict and confirming a share, disconnecting to the end, alerts, and storages for buckets and app services.

## Not verified

- Anything with launchroomd: setup, copy, stop, switch, deletion, speed test.
- The estimates. Copy time uses the slowest measured write speed or 100 MB/s, downtime 20 seconds plus a twentieth of the copy. The speed limits come from the server test and aren't calibrated.
- The user docs in a browser (type check, lint and format pass; no site build).

## Checks

- Pest on Arch, Storage, Canvas, Services, Servers, Buckets: 500 passed. Earlier in this work, before the last fixes: Backups, Moves, Transfers, Databases, VolumeRetirement, Projects, Blueprints, Daemon, Scheduling. No full suite.
- PHPStan, Pint, Rector on the changed files; tsc; 644 frontend tests; site lint.

## Review points

1. **An unmounted disk with files looks like a new one.** launchroomd reports no filesystem for it, so the page offers to format it. The format task is the only thing that refuses. The approved look at unmounted disks would fix this at the source. Until then that refusal needs an integration test before release.
2. **The move dialog moves all of a service's data.** The contract lets people leave volumes out. The endpoint takes `volumes[]`; the plan and the dialog don't.
3. **No choice means the own disk** of whichever server the first deploy picks. A choice also picks the server.
4. **Every page makes up to two more queries** (the sidebar count, the hold source). The canvas query budgets are raised by two.
5. Foreign keys to `storages` don't cascade. Deleting a team works because its rows go in the same statement; seen once in dev with storages, a move and copies.
6. Additions beyond the contract: `storage_usage_samples`, task ids of setup and test, `stopping_since` and `step_since`, `retries` and `caught_up_at`, copy reason `unfinished`, audit event `storage.attached`, route `storage.choices`, shared prop `storageAttention`.
7. `reported_at` null marks a storage the server hasn't named yet. The found-disk rule depends on it.

## For part two

- Callers of section 10: restores, Replace server, server moves, upgrades, copies, imports. `restore_runs.storage_id`, `storage_chosen` and the copy reason `restored` exist and nothing writes them yet. `backup_runs.live_bytes` is filled from new backups already.
- The check of a restored dashboard (contract 5.5), suggestions, provider guides (`guides/`), network storage launchroom mounts, taking over a disk from another server.
- Storage names in Backups, retired data and canvas nodes.
- Provider guides under the docs page: move `storage.mdx` to `storage/index.mdx`. The dialog links to `servers/storage`, which stays valid.

## Protocol

No change needed. With the approved look at unmounted disks, `found[]` can fill its existing `filesystem`, `uuid` and `marker` fields.

## Dev dashboard

The team `e2e-storage`, its user and everything in it are deleted. Seven audit rows of that team remain, because audit rows outlive their team.
