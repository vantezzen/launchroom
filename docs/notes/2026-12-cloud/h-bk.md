# Hand-off BK: Bucket backing per environment (D150)

Item 4 of 05-proposal.md. Decision **D150** (docs/README.md), security note **R58** (docs/09). Per environment, a Bucket service's files live on this server (versitygw, D144) or at an S3-compatible provider (presets R2, S3, B2, Hetzner, other). Same node, same variable names; nothing runs on the server while the files are at a provider; the provider keeps them (no launchroom backups). Previews stay on the server by default.

## Decisions

- **No new service kind or node concept**: one `bucket_backings` row per instance plus `service_instances.storage_provider` (set only while `active`, so status, canvas, deploys and backups need no extra query).
- **Variables carry the switch**: the service's own env rows `S3_ENDPOINT`, `S3_REGION`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY` (secrets), `S3_FORCE_PATH_STYLE` are rewritten for that environment (`BucketBackings::pointAtProvider/pointAtServer`; ROOT keys untouched). `S3_BUCKET` stays a system variable and follows `ServiceSpec.backing` (mapped bucket name). Connections are unchanged, so apps keep their names. It is a staged change.
- **Keys stored twice, both encrypted**: sealed in the row (`SealedColumns`, for checks and copy tasks) and as secret variables (what apps get). Never in props (only the last 4 chars), audit meta or task specs.
- **`ServiceSpec.backing`** (`BucketBackingSpec`, `Promotion::Never`, `ChangeAffects::Restart`): `runsNothing()` makes `DeployEnvironment` tear the workload down (volume kept) instead of deploying; `DeploymentFactory::assertRunsSomething` refuses every other deployment path. `returning=true` while moving back: the bucket on the server runs again but apps keep the provider until the copy is done.
- **Move flow**: to a provider with copy: `copying` (tasks: source `workload`, target `s3`) → `active` (staged). Back with copy: `returning` (waits for a deploy, then copies `s3` → workload) → row deleted, variables back (staged). Failures `copy_failed`/`return_failed` with Retry/Stop. Without copy: switch at once. Nothing is ever deleted.
- **Preview default**: provisioner gives previews the engine's variables; `previews_inherit` (opt-in, on a lasting environment's backing) copies the backing into new previews; refused/ignored while "production secrets must differ from preview" is on.
- **Promotion**: backing variables are `never` in Compare & promote.
- **Refusals**: custom domain on an external bucket (both ways), backups (tick, Back up all, manual), deployments.
- **Imports**: `bucket_home` question (default `copy`, alt `use_at_provider`) for S3 buckets without prefix/path whose name is a valid bucket name; production backed at create (`CreateImportedProject::keepAtProvider` → `BucketBackings::adopt`), bucket item finishes without copying.
- Wording is provider-neutral where the provider is "other" ("The provider keeps these files", status "At the provider").

## Files

dashboard (new)
- Migration `database/migrations/2027_05_26_100000_add_bucket_backings.php`.
- `app/Enums/Buckets/{StorageProvider,BucketBackingStatus}.php`, `app/Models/Buckets/BucketBacking.php` (SealedRow, listed in `SealedColumns::MODELS`), `app/Policies/Buckets/BucketBackingPolicy.php`, `ServiceInstancePolicy::manageStorage` (projects.manage + variables.write).
- `app/Data/Buckets/*` (inputs `ExternalStorageInput`, `RemoteBucketInput`, `UpdateExternalStorageInput`, `MoveStorageHereInput`; props `BucketStorageSettingsData`, `BucketBackingData`, `BucketStorageData`, `EnvironmentStorageData`, `RemoteBucketData`, `CopyTotalsData`), `app/Data/Specs/BucketBackingSpec.php`.
- `app/Services/Buckets/{BucketBackings,ExternalBucketCheck,BackingCopyTasks}.php`, `app/Support/Buckets/BackingVariables.php`, `app/Queries/Buckets/BucketStorageView.php`.
- `app/Actions/Buckets/{UseExternalStorage,UpdateExternalStorage,MoveStorageHere,CancelStorageMove,RetryStorageCopy,AdvanceBucketBackings}.php`, `app/Jobs/Buckets/AdvanceBucketBackingsJob.php`, `app/Listeners/Buckets/{AdvanceBackingsOnTask,AdvanceBackingsOnDeployment}.php`, `app/Http/Controllers/Buckets/BucketStorageController.php`; routes `projects.services.storage.{store,update,destroy,retry,cancel}` in `routes/projects.php`.
- UI: `resources/js/features/buckets/{storage-card,external-storage-sheet}.tsx`.
- Tests: `tests/Feature/Buckets/BucketBackingTest.php` (6).

dashboard (touched)
- `ServiceInstance` (`storage_provider`, `bucketBacking`, `storedAtProvider`), `ServiceSpec` (`backing`, `runsNothing`), `CurrentEnvironmentSpec` (one query, only with a Bucket service), `SystemVariables` (S3_BUCKET mapping), `DeployEnvironment`, `DeploymentFactory`, `PromotionSnapshots`, `NodeStatus` + `NodeStatusReason::AtProvider`, `CanvasNodeData.storage` + `CanvasGraph` (no backup line, no private address), `ServiceSettingsData.storage` + `ServiceSettings`, `ServiceProvisioner` (preview inherit), `AddDomain`, backups (`RunBackupTick`, `StartAllBackups`, `StartServiceBackup`, `EvaluateBackupAlerts`), `TransfersTickCommand`, `AuditAction` (`service.storage_moved`, `service.storage_changed`).
- Imports: `NeedsYouType::BucketHome`, `NeedsYouChoice::UseAtProvider`, `PlannedBucketItem.atProvider`, `ImportPlanner` (`bucket_home`, `providerEndpoint()`), `CreateImportedProject`, `AdvanceBucketItem`; UI `features/imports/needs-you.tsx`; tests in `tests/Unit/Imports/ImportPlannerBucketsTest.php` (+1, one expectation updated: an S3 bucket now has the defaulted `bucket_home` question) and `tests/Feature/Imports/ImportBucketRunTest.php` (+1).
- UI: `features/service-settings/buckets-source.tsx`, `features/canvas/service-node.tsx` (provider mark / "On this server", 0 MB), design gallery node helpers got `storage: null` (`w5-canvas-states.tsx`, ST's `st-static-states.tsx`).
- Generated: `generated.d.ts`, `vocabulary.generated.ts`, wayfinder routes, `resources/api/openapi.json`, `cli/internal/api/enums_gen.go` (also picked up DBU's pending `ImportSourceKind.workload`).

launchroomd / protocol (sub-agent)
- `daemon/internal/state/objectcopy.go` (source kind `workload`, `ObjectTargetKind` `workload`/`s3`, feature `objectCopyBackings`), `vocabulary.go`, `cmd/launchroomd/backup.go` (announced with `objectCopy`/`dataTransfer`), `internal/objectcopy/{copy,s3source,objectcopy,urls}.go` (shared workload dialing, s3 target via remote rules, `TARGET_*` sealed keys, no disk check for s3 targets, bucket must exist).
- PHP mirror: `Data/Protocol/V1/Tasks/{ObjectSource,ObjectTarget,ObjectCopySpec}.php`, `DaemonFeature::ObjectCopyBackings`; `tests/Feature/Contract/FeatureTableContractTest.php`.
- `protocol/schema/v1/*` + `site/public/schema`, fixture `protocol/fixtures/v1/task-lease.object-copy-backing.json`, `protocol/CHANGELOG.md`.
- Tests: `internal/objectcopy/objectcopy_test.go`, `internal/state/objectcopy_test.go`, integration `daemon/test/integration/object_copy_backing_test.go`.

docs: README D150, 09 R58, 14 §16 (new), 06 §3.8 (new), 04 §10 (one line), 03 §13.7 + features (sub-agent), 25 §4.5, 12 roadmap; site `content/docs/databases/buckets.mdx` ("Files at a provider", previews, imports), `migrate/import-projects.mdx`.

## Contracts

- `POST/PATCH/DELETE p/{project}/{environment}/s/{service}/storage`, `POST …/storage/retry`, `…/storage/cancel` (manageStorage; editable instance).
- Protocol: `object_copy` source `{kind: workload, workload, port, path?, region, accessKeyEnv, secretKeyEnv, bucket, prefix?}`, target `{kind: s3, endpoint, region, bucket, prefix?, pathStyle?, credentials}`; `requiredFeatures` adds `objectCopyBackings`. Older servers: the move with copy is refused with "Update launchroom on … first … Or switch without copying"; nothing is stored.

## Tests run

- Pest: `tests/Feature/Buckets/BucketBackingTest.php` 6/6; broad targeted run (Buckets, Imports, Unit, Services, Canvas, Environments, Backups, Deployments, NodeStates, Domains, Arch, Contract, Crypto, Previews, Variables): 3254 passed, 8 skipped, 1 failed = `CanvasQueryBudgetTest` service panel 82 vs 81, the same pre-existing failure DBU reported (the test has no Bucket service; my spec query only runs with one).
- PHPStan, Pint, Rector clean on every touched PHP file; `tsc` clean; `vp check` clean on touched TS files.
- launchroomd: `make test-daemon PKG="./internal/objectcopy/... ./internal/state/..."` ok; lint 0 issues (sub-agent); integration `ITEST=bk ARGS='-test.run TestObjectCopyBacking'` PASS (121 objects incl. a 70 MiB multipart to a versitygw "provider", resumed run skips all, source untouched, provider back into an empty workload bucket, plain http refused without the private allowance, missing provider bucket refused).
- Dev e2e `e2e-bucket-backing` (through the UI form and Move button, deploys through the action): bucket on the server deployed → "Use a provider" (other, the dev versitygw `e2e-bk-a` with 3 files, private network) without copy → deploy: workload gone, node "At the provider", 0 MB → "Move to this server" with copy → deploy → 3 files copied provider → server → apps switched → "Use a provider" `e2e-bk-b` with copy → 3 files copied server → provider (verified by listing at the provider) → deploy. Screenshots `dev/screenshots/bk-d150/` (git-ignored): `{desk,desk-dark,phone}-{local,active,copying}.png` (the copy finished before the "copying" shot: it shows the active state with "3 files came from this server"), `desk-returning-wait.png`, `desk-move-here.png`, `desk-sheet-use.png`, `{desk,desk-dark,phone}-canvas.png` (the first desk canvas shot predates two fixes: no backup line and no private address for an external bucket). Looked at all; wording fixed after review.

## Unverified / for INT

- Real providers (R2, S3, B2, Hetzner) not tried: ETag/metadata behaviour for the resume check, virtual-host addressing for AWS (`pathStyle` false) only in unit form.
- The "app reads and writes" integration step uses the test process with the injected values, not an app container (no pinned image signs S3 requests).
- UI screenshots after the last two canvas fixes and the sheet spacing fix weren't retaken; sheet with an R2 preset not screenshotted.
- Hibernation and server moves of an external bucket instance (nothing placed) not exercised; restore into an external instance not guarded beyond backups being refused.
- I ran `make migrate` on the dev DB: it applied ND's pending `2027_05_28_100000_add_public_entry` (the dev dashboard 500'd on `servers.behind_nat` without it). `make dev-daemon` rebuilt launchroomd on server-1 from the shared tree.
- Shared tree: `generated.d.ts`/OpenAPI/CLI enums also carry other workstreams' pending enum values.

## make dev-status (end)

Core stack only; optional parts: none (I removed only the dev versitygw I started; ND's container was left alone). e2e project and its volume deleted through launchroom (`launchroom:dev:clean`, which listed only mine); the e2e buckets removed from the dev S3; my test DB `launchroom_test_bk` dropped (6 other test DBs, 166 MB, left); heavy lock free; server-1: 3 containers, 4 images (one unused versitygw image, 107 MB reclaimable, left for the next `make dev-clean`).
