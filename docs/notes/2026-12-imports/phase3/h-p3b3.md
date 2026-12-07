# Hand-off P3B3: Bucket service and object storage imports

Status: **done** (2026-12-07), resumed after the pause for machine load. Nothing in git was touched.

## 1. Decisions

1. **D144** in docs/README.md (D141 to D143 are taken by same-server, Docker hosts and the relay).
2. **A new service kind `bucket`, not a database engine.** A Bucket's backups are volume backups (D97), it has no dumps, restores, PITR, remote access or Data tab, and "Add database" would list it next to Postgres. `ServiceKind::isManaged()` (database or bucket) replaces `=== Database` where the rule is "an engine owns image, command, volume and credentials". Source `BucketSource {engine: StorageEngine::Versitygw, version: '1.9', buckets[]}`, driver `App\Drivers\StorageEngines\Versitygw` (interface `StorageEngineDriver`, registry `StorageEngines`), image pinned in `config/launchroom.php` `storage_engines`.
3. **Public read per bucket**: launchroomd writes a fixed policy (anonymous `s3:GetObject` on `<name>/*` only) from the validated name, never user JSON. Verified in dev (§4).
4. **No minio-go**: launchroomd has its own SigV4 client (`internal/s3`), because S3 APIs under a path (Supabase `/storage/v1/s3`, storage-api `/s3`) and the remote-file dial rules don't fit it. **Fixed this session**: an IP or `localhost` endpoint is addressed path-style (it can't carry a bucket subdomain); the unit tests failed on it.
5. **By-URL copies read the URLs themselves** from the imported database (`source.kind: urls`), no URL list is uploaded.
6. **Buckets are found two ways**: readers can list them on `SourceEnvironment::$buckets` (Supabase does), and the planner finds S3 settings in every imported service's variables (`Support\Imports\EnvBuckets`: `S3_*`, `AWS_*`, `R2_*`, the bare Railway names `BUCKET`/`ENDPOINT`/`ACCESS_KEY_ID`/`SECRET_ACCESS_KEY`/`REGION` only next to keys, `bucket/prefix` values, plain AWS without an endpoint, and `BLOB_READ_WRITE_TOKEN` for Vercel Blob). So every platform's apps get it, not only Railway.
7. **The app moves with its bucket**: the variables that configured the source bucket become references to the Bucket service (`${{storage.S3_ENDPOINT}}`, keys, region; the bucket name as a literal). A plain-AWS app gets `AWS_ENDPOINT_URL_S3` added. Keep at source leaves them as they were.
8. **Copy after the deploy**, not before: the Bucket service (or Supabase's storage) must run; Supabase and by-URL copies also wait for their database item.
9. **Supabase target**: the template's `storage` service, port 5000, path `/s3`, region `stub`, keys `S3_PROTOCOL_ACCESS_KEY_ID`/`_SECRET`, same bucket names, no bucket creation (the rows come with the dump).

## 2. Files

### launchroomd (written earlier by a sub-agent, compiled and fixed now)

- `internal/state/objectcopy.go` (+test): `WorkloadSpec.buckets`, `object_copy`, results, features `objectCopy` and `bucketService`, issue `bucket_setup`.
- `internal/s3` (client, SigV4, transport, `s3test` fake), `internal/objectcopy` (copy, inspect, scan, URL fetch, disk check, progress), `internal/reconcile/buckets.go` (+test), `cmd/launchroomd` wiring, `test/integration/object_copy_test.go`.
- Fixed this session: path-style for IP endpoints (above), response bodies closed (`call()` helper, bodyclose), errcheck, noctx, staticcheck, revive comment form, gofmt (`objectcopy_test.go`, `copy.go`, `state/objectcopy_test.go`, and `reconcile/reconciler.go`, which gofmt reformatted too).
- Protocol: no change since P3B1's `make gen-protocol` (fixtures `task-lease.object-copy.json`, `task-completion.object-*.json`, `node-state.bucket-service.json`; CHANGELOG section exists).

### Dashboard: the Bucket service

- `Drivers/StorageEngines/{StorageEngineDriver,Versitygw,StorageEngines}.php`, singleton in `AppServiceProvider`, config `launchroom.storage_engines`.
- `Data/Services/{BucketSource (assertUsable, bucket()), BucketSettings, ChangeBucketsData}`, `Enums/StorageEngine`, `ServiceKind::Bucket` + `isManaged()`.
- `Services/Projects/ServiceProvisioner`: deploy settings (port 7070, `posix /data`, TCP health), volume `/data`, variables (`ROOT_ACCESS_KEY` 20, `ROOT_SECRET_KEY` 40, `S3_ENDPOINT`, `S3_REGION`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`, `S3_FORCE_PATH_STYLE`), **no generated domain**.
- `Support/Variables/SystemVariables`: `S3_BUCKET` (the first bucket) for Bucket services.
- `Actions/Services/CreateService` (version and bucket checks), `Actions/Canvas/AddService` + `AddServiceData::$buckets` (connectTo also for buckets), `DeploymentFactory::knownImage`, `NodeStateContent` (capabilities, no initOwner, `buckets` spec; `FeatureGate` drops it for old servers).
- `Support/Connections/ConnectionVariables`: private only; S3_* and AWS_* (`AWS_ENDPOINT_URL_S3`, `AWS_REGION`, keys).
- Settings: `ServiceSourceData::$storageEngine/$buckets`, `ServiceSettings` source mapping, `Actions/Services/ChangeServiceBuckets` (staged, audit `service.buckets_changed`, never deletes), route `PATCH p/{project}/{environment}/s/{service}/buckets` (`projects.services.buckets`), `ServiceSettingsController::changeBuckets`.
- Blueprints: `BlueprintService::$buckets`, validator, preview, `ApplyBlueprint` (created after databases, configure skipped). Canvas glyph `s3`, subtitle "Bucket uploads" / "N buckets".
- `UpdateServiceSettings` and `CanvasController` use `isManaged()` (no config files, tmpfs, user or commands for buckets).
- Migration `2027_05_10_100000_add_bucket_services.php`: service kind `bucket`, import item kind `bucket`, steps `list_files`, `copy_files`, `files_copied`.
- UI: `features/buckets/bucket-list.tsx` (shared editor), `features/add-service/bucket-form.tsx` + the "Bucket" choice in the add sheet (the catalog entry), `features/service-settings/buckets-source.tsx` (Source page; Deploy page hidden for buckets).

### Dashboard: imports

- Data: `SourceBucket`, `SourceBucketKind`, `SourceEnvironment::$buckets`, `PlannedBucketItem` (carries the `SourceBucket`: addresses and key refs only), `ImportPlan::$buckets` + `bucket()`, `ImportItemState` (`objects`, `presentObjects`, `copiedObjects`, `failedObjects`, `urlColumns`), `ImportItemKind::Bucket`, three `ImportItemStep`s, `NeedsYouType::BucketKeys` (wait `copy`), `NeedsYouChoice::ProvideKeys`, page data `ImportRunProjectData::$buckets`, `ImportDoneData::$urlMap`, `ImportUrlMapData`, `ImportUrlColumnData`.
- Planner (`ImportPlanner`, listed per the brief): `objectStorage()` (one Bucket service `storage` per project, bucket_keys questions, Supabase into the template storage, by-URL needs a copied relational database), the variable rewrite in `variables()`, `fromTemplate()` records the rename map in `ProjectState::$templateServices`, `answer()` accepts `provide_keys`. `ProjectState` gained `templateServices`, `bucketVariables`, `bucketExtras`. New pure classes `EnvBuckets`, `BucketUrls`.
- Supabase reader: Storage buckets become `SourceBucket`s (endpoint `https://<ref>.storage.supabase.co`, path `/storage/v1/s3`, public URL prefix, totals on the first bucket); the "files stay" note is gone.
- Engine: `Actions/Imports/AdvanceBucketItem` (wired in `AdvanceImportRuns` and `StartImportRun`, depends on the project and the data item), `Services/Imports/ImportObjectTasks` (keys sealed per task id; refuses servers without `objectCopy`), `AnswerImportQuestion` seals `{id, secret}` for `provide_keys` (`text` = key id, `value` = secret).
- Run page: bucket rows; done screen "Links to your files" (old prefixes, the new prefix from the Bucket service's or Supabase gateway's domain, or a hint, and the scanned columns with row counts). `needs-you.tsx`: `BucketKeys` form.
- Config: `launchroom.imports.object_copy_max_bytes` (100 GiB) and `object_copy_max_objects` (1,000,000).

### Generated

`make gen-types` (generated.d.ts, vocabulary), `make gen-openapi`, `make gen-cli` (enums_gen.go; CLI builds). Design-gallery samples got `buckets: []` and `urlMap: []`.

### Docs (written by a docs fork, reviewed facts only)

docs/README.md D144; docs/25 §4.6 Object storage, §2.3 Vercel Blob / Netlify Blobs, §2.4 Supabase Storage (with the V7 caveat), §5 `bucket_keys`, §6.1 item kinds, §8, §10; docs/03 §5.1 `buckets`, task table, §10 features, §13.7 `object_copy`; docs/09 R55 (R54 still free); docs/04 §10 Bucket services; docs/14 §9.12. Site: new `databases/buckets.mdx` (+ meta.json), `migrate/import-projects.mdx` "Files in buckets", `migrate/from-another-platform.mdx` (Railway Storage Buckets, Vercel Blob, Netlify Blobs, Supabase files).

## 3. Contracts

- `object_copy` inspect → `{objects, bytes, largest, overLimit, sampleKeys, present}`; copy → `{copied, copiedBytes, present, failed, failures}`; scan → `{columns[{table, column, prefix, rows, capped}], columnsScanned, columnsSkipped}`.
- The engine sends `maxBytes`/`maxObjects` from config; `overLimit` fails the item before anything moves ("Raise LAUNCHROOM_IMPORT_OBJECT_COPY_MAX_BYTES").
- Scan prefixes (`BucketUrls::oldPrefixes`): the source's public URL, the blob prefixes, and for S3 both `<endpoint>/<bucket>/` and `https://<bucket>.<host>/`. The scan reads the project's first copied Postgres/MySQL/MariaDB data item (engine from the item, so Supabase's template `db` works); a failed scan doesn't fail the item.

## 4. Tests run (targeted)

- **Go unit** `make test-daemon` for state, s3, objectcopy, reconcile, backup, cmd/launchroomd: ok (backup's `TestDownloadRemoteRefusals` passed this time).
- **Go lint** `make lint-daemon` on the same packages and `./test/integration/...`: 0 issues.
- **Integration** `ITEST=p3b3 ARGS='-test.run TestObjectCopy'`: `TestObjectCopyBucket` PASS (12.0 s), `TestObjectCopyBucketServiceAndURLs` PASS (23.7 s). Nothing left behind.
- **Pest**, `TEST_DB=launchroom_test_p3b3` (dropped afterwards):
  - new `Services/BucketServiceTest` (4): add, deploy and NodeState, connections, settings change.
  - new `Unit/Imports/ImportPlannerBucketsTest` (5): detection, rewrite, keys question, keep at source, blob by URL.
  - new `Imports/ImportBucketRunTest` (1): list, failed copy, retry, done.
  - `SupabaseImportRunTest` extended: keys answered while running, list/copy/scan tasks, URL map props.
  - `SupabaseReaderTest` gained a Storage test.
  - Also green: `tests/Arch`, `tests/Feature/Contract`, `tests/Unit/Imports`, `tests/Feature/Imports`, `tests/Feature/Blueprints`, `Canvas/ServicesTest`, `Canvas/ConnectionsTest`. That is 593 tests, 8 skipped.
- **Static checks**: Pint, Rector and PHPStan are clean on every changed PHP file, and a full PHPStan run of `app/` is clean too. `tsc` and `vp check` pass on my frontend files.
- **Dev e2e** (server-1 rebuilt with `make dev-daemon`, dev DB migrated):
  - Project `e2e-buckets`: a Bucket service (`uploads`, `public-files` public) and a curl app connected to it.
    - The app waited until launchroomd had created the buckets, then wrote `hello.txt` and read it back.
    - Anonymous requests: GET on a public file 200, anonymous list 403, GET on a private file 403.
  - Import `e2e-import-buckets`: a synthetic Railway inventory (app with `S3_*` variables pointing at the dev versitygw, real source bucket with 2 objects, 293 KB) started through `StartImportRun`.
    - The real engine and launchroomd ran it: the project deployed with a Bucket service, then list, then copy: "2 files copied, 293.0 KB.", run finished.
  - Cleanup: `dev/bin/dev-clean.sh` deleted both projects, the run, the source and the test DB, and I stopped the versitygw I started.
  - I ran the script, not `make dev-clean`, because the target first runs `down-dev-extras`, and that would have stopped `launchroom-dev-src-caprover`, which isn't mine and was running.

## 5. Not done, unverified, requests

- **Unverified**:
  - **V7**: writing through Supabase's S3 endpoint over a restored `storage.objects` row. The Supabase e2e needs P3S's unfinished run. Docs/25 §2.4 says so.
  - Supabase's S3 endpoint with keys from its dashboard, and Railway's real bucket variable names. Both are from the docs and research notes, with no live account.
  - The Vercel Blob store host from the token format.
  - The browser UI flows. Pest asserts the props, and tsc and lint pass.
  - versitygw rename-based writes while a live snapshot runs (V6 remainder).
  - The scan against Supabase's template `db` (the image service's env) wasn't run in dev.
- **Gaps for later**:
  - **Config-as-code**: a `bucket` kind in a config file can't create a service (`StageConfigFile` has no bucket source). The exporter may write one.
  - **Public API and CLI**: no bucket create or settings endpoints.
  - Per-consumer keys through versitygw IAM. Every app shares the root keys per environment.
  - Disk room check before a copy: launchroomd checks free disk, the dashboard doesn't.
  - "Copy latest files" before the switch: Retry re-runs the copy and skips what is there, but there is no button on done items.
  - Hibernation and Domains pages show for buckets (`isWeb`). Hibernating a Bucket service would make it unreachable for apps until woken.
  - Netlify Blobs and private Vercel Blob files stay at the source (notes).
- **Requests for the integration pass**: full gates; `make test-cli`; the site's sync and link checks for the new pages and anchors.
- **Not mine**: `tsc` reports errors in P3B2's in-progress `features/servers/ingress-switch-card.tsx` and `pages/servers/show.tsx` (`IngressSwitchViewData` isn't in the generated types yet: run `make gen-types` after their Data class exists). `docker-host-form.tsx` (P3B1) has a `vp` formatting issue.
- **Docker objects** (all removed):
  - ITEST project `p3b3`.
  - The `launchroom-dev-gofmt-p3b3` and `launchroom-dev-p3b3-s3seed` one-off containers (`--rm`).
  - The e2e projects (through launchroom).
- **Still there**:
  - The seeded bucket `e2e-import-src` (300 KB) on the dev versitygw volume `launchroom-dev_backups-s3`.
  - The new launchroomd binary on the fake servers.
