# Phase 3 carry-over for the integration pass (from the lead)

- P3R: drop the Compose translator's "labels aren't applied" domain note when the reader already imported that domain.
- P3R: don't offer Check again for `fly_proxy` databases (it can never succeed).
- P3R: show the git mark, not GitHub, for plain git repository URLs.
- P3D: `ImportApiTest` "platform list" failure, `tsc` in design-gallery, gofmt in `supabase_test.go` (check they are resolved).
- P3D: `persistent_redis` still defaults to "start empty" because defaults are per question type: check the default is right when the data is reachable.
- P3S: finish the Supabase UI e2e (run irn_01M97XTWS8N7GVC3AW6NANAVHD or a fresh one): retry until ready, copy/verify, sign in as ada@example.com / Dev-supa-pass-1 with the fixture anon key, `/rest/v1/todos` returns 3 rows.
- P3S: the Supabase template's services don't wait for `db` to be healthy on a slow host (Auth, Storage, Realtime, Meta failed): add proper start ordering / health dependencies in the template or the platform's depends-on handling.
- P3S: `TestDownloadRemoteRefusals/server_stops_sending` fails in daemon/internal/backup (remote file download, not P3S code): root-cause it (flaky timing vs real bug).
- P3S/P3R: docs/25 section numbering collisions.

## Paused work (stopped 2026-12-07 for machine load)
- P3B1 (proofs, H1, host inspection): finished 2026-12-07, see h-p3b1.md. Open for the integration pass: a host-inspection e2e (dev fake servers run without dockerd-guard), proofs V3, V4, V5, V7 and the IAM/rename part of V6. `make gen-protocol` is done (P3B3 fixtures validate; P3B3 object-copy integration tests pass under ITEST=p3b1). P3B3 lint leftovers: gofmt `internal/state/objectcopy_test.go`, revive comment `objectcopy.go:477`.
- P3B3 (Buckets): finished 2026-12-07, see h-p3b3.md. Open: V7 (Supabase S3 over restored rows) with P3S's e2e, config-as-code/API for Bucket services, IAM per-consumer keys.
- P3S: Supabase UI e2e unfinished (see above).

## From P3B1/P3B4 for the integration pass
- Dev fake servers run launchroomd without dockerd-guard, so host inspection, the relay and foreign volume copies have no dev e2e: add a `make test-install` scenario (install with the guard, a foreign compose stack with Postgres and a volume, host switch on, Docker host import with relay copy and a stopped-source volume copy, row counts and checksums).
- P3B4: link `same-server.mdx` §4 to the Docker host data and volume sections.
- P3B4 deviation (owner told): persistent Redis on the same host uses the relay (live snapshot), not a stopped volume copy.
- P3B4 unverified: MongoDB through the relay, a swarm task through docker_gwbridge, the "container started during the copy" race.

## From P3B2 for the integration pass
- Not built: `server.sh` side-by-side for additional servers; certificate retry after the switch. Decide whether phase 3 needs them (likely: certificate retry yes).
- Unverified: Easypanel's proxy steps; the ingress switch card in a browser.
- Security-relevant change to review: plain-http loopback requests (SSH tunnel) get `loopback-<name>` cookies without `Secure` (WebKit drops Secure cookies on http://localhost); every other origin keeps `Secure`/`__Host-`. Check the condition can't be triggered from a non-loopback origin (Host header spoofing, X-Forwarded-*, trusted proxies).
- Link `same-server.mdx` §4 to the Docker host data and volume sections (P3B4).
