# Carry-over for the integration pass

- CR: `ServerMoveTest` "a bucket whose files live at a provider…" fails at line 642 (D150 path, possibly timing): root-cause it.
- CR: the cron run-pairing fix in launchroomd (`exitSeen` reports the start first) is unit-tested but not tried in dev (server-1 not rebuilt): rebuild and verify a short cron run shows one row.
- CR: no "Add a cron" in an image node's context menu; schedule settings say "app's image" for image crons.
- CR: the CPU hint's 24-hour Needs-you clock resets on one missed check; the hint isn't in the API or CLI.
- CR: retake the cron panel screenshot (it still shows the duplicate run row).
- Owner decision (2026-12-13): PHP version resolution picks the **newest PHP with a FrankenPHP image that fits the app's constraint** (e.g. `^8.1` builds with the newest supported 8.x), stated in the build plan; only a constraint with no supported version fails with a clear message. Fixes the `laravel10-stock` case; add a preset test and re-run `make test-apps APPS=laravel10-stock`.
- NC: decide whether to bump the `nextjs` preset version (a bump rebuilds every Next.js app); add a `next-cache` row to dev/fixtures/README.md.
- NC: not built from RS's design: 32 MB cache for previews, a "Shared cache: off" setting kept after Discard, a "Remove" offer on the node at one replica, filling the cache from the build output.
- DNS: `CanvasQueryBudgetTest` over by one query (DNS says likely NC's; NC says budgets unchanged): root-cause at integration.
- EX: `RouteCoverageTest`: the DNS routes `dns/plan` and `dns/apply` never authorize: add authorization (D156).
- EX: `ProjectsTest` still expects the old "Workers and crons" message after D152 (CR).
- EX: BP's migration `add_bot_check` is still pending on the dev DB.
- IN: the helper/uninstall script `deploy/control-plane/launchroom` is untouched by the installer rebuild (separate file); the pty harness used for captures isn't committed.
- Decision numbers: D152–D159, R59–R60 were taken concurrently: check order and uniqueness in docs/README.md and docs/09.
- BS: check the 'Use the copy' confirm popover placement on the real page (gallery screenshot shows it away from its button); end-to-end with two dev servers not run.
- MS: a server without the `meilisearch` feature silently runs the service without launchroom's keys: fail closed (refuse placement/deploy with "update the server", like other features).
- MS: two `ConfigFileValidatorTest` failures and a Rector unused import in `ImportPlanner.php` (from EX/NC changes).
- MS: changing the master key by hand doesn't regenerate the derived keys; server moves of a Meilisearch untested end to end.
