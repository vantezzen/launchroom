# h-hd: basic hardening in the installer, and its status on the server page (HD)

Decision: **D164** (docs/README.md). Design: docs/11 §2.1f, docs/03 §9.1, docs/08 §14. Owner input: `hardening.md`. Nothing was committed.

## What changed

- **Installer** (`deploy/install/lib/hardening.sh`, new; `#include` in `src/install.sh` and `src/server.sh`; `make gen-installers` run):
  - `hardening_check FRESH` runs inside "Checking this server" and sets `HARDEN_TODO`. The **Basic hardening** step joins the plan (`plan_steps "Basic hardening"` / `ui_plan`) only when there is something to ask or turn on, so the e2e step counts (`[5/5]`) stay the same on Alpine and when both measures are on.
  - Measures: unattended-upgrades + `/etc/apt/apt.conf.d/52launchroom-security-updates` (daily, `#clear` of the shipped origins, security archives only, `Automatic-Reboot "false"`), fail2ban + python3-systemd + `/etc/fail2ban/jail.d/launchroom-sshd.local` (`[sshd]`, `backend = systemd`), `systemctl enable`/`restart`, up to 15 s for `fail2ban-client status sshd`.
  - Question: "Turn on both? Press c to choose each. [Y/c/n]" (new `ask_choice` in `ui.sh`, built on a shared `ui_question`; the tty answer shows "choose each"). With one measure missing it's a normal `[Y/n]`. Skipping marks the step as skipped (new `step_skipped`).
  - One line under Checking this server for: another distribution, no systemd/apt, not root, both on, no terminal without a flag.
  - Flags: `--harden`, `--harden=updates|fail2ban` (comma list), `--no-harden`, `LR_HARDEN` (1/all, 0/none, list). A flag wins over the variable.
  - **Non-interactive default: nothing changes**, and one line names `--harden` and the docs page. Reason: installing packages and changing how the host updates itself are changes outside the folder, which the installer always asks about first; this matches `--raise-inotify` and `--create-swap`.
  - Re-runs (an existing install, an enrolled server) never ask; `--harden` still works. Supervised updates and self-updates (`LR_BUNDLE_VERIFIED`/`LR_INSTALL_SUPERVISED`) skip without a word. `server.sh` only checks on Linux.
  - A failed apt install or fail2ban start warns, and the install continues.
  - Undo: `server.sh`'s last screen (`hardening_undo_lines`) and `./launchroom uninstall` (`hardening_note` in `deploy/control-plane/launchroom`) say the measures stay and print the commands.
- **launchroomd**: `state.HostHealth.Hardening *HostHardening {securityUpdates, fail2ban}` with `HardeningState` `on|off|unknown`; feature `hardeningStatus` (SupportedFeatures + AllFeatures); `hostinfo.Hardening` (new `internal/hostinfo/hardening.go`), called in `collectHealth` every 5 minutes.
  - **Choice (no-SSH / no-run-on-host):** launchroomd only reads the host's process list. It already runs with `pid: host` (port discovery), and `/proc/<pid>/cmdline` needs no ptrace rights. `unattended-upgrade-shutdown --wait-for-signal` (kept running by `unattended-upgrades.service`) means security updates are on; `fail2ban-server` means fail2ban runs (the Debian/Ubuntu packages and our jail file enable `sshd`). No host files, no new mounts, no commands.
  - Rejected: bind-mounting `/etc/apt` and `/etc/fail2ban` (Docker creates missing bind sources on other distributions, and it widens what the container sees), `/proc/1/root` (AppArmor `docker-default` refuses ptrace-read of unconfined processes, and it would mean the whole host filesystem), a check container through dockerd-guard (running things on the host).
  - Omitted (nil) when PID 1 isn't `systemd` (dind dev servers, container hosts), launchroomd is PID 1, or on a Mac (`LR_HOST_OS=darwin`). `securityUpdates` is `unknown` unless Docker's OS name starts with Debian/Ubuntu.
  - Known gap, documented: turning off apt's daily run by hand while keeping the package still shows "on".
- **Protocol**: `make gen-protocol` (report.json, vocabulary.json, site copies); fixture `protocol/fixtures/v1/report.hardening.json`; `protocol/CHANGELOG.md`.
- **Dashboard**:
  - `App\Enums\Servers\HardeningState`, `Data\Servers\Host\HostHardeningData` (in `HostHealthData`), `HostStatus::rules()` (`health.hardening` with `required_array_keys`), `DaemonFeature::HardeningStatus`.
  - `Queries\ServerHardening` → `Data\Servers\ServerHardeningData {securityUpdates, fail2ban, value, detail}`, Overview prop `hardening` (`ServerPages::show`).
  - `ServerGlance` gets a fifth fact, "Basic hardening", opening the docs page in a new tab (`Fact` now takes `external`). The grid is `lg:3 / 2xl:5` columns with the fact and `xl:4` without it.
  - Not a health check: it never turns amber and never counts in "All 12 checks".
  - Gallery: w8-servers has three At a glance states.
  - `make gen-types` run.
- **Site**: new `site/content/docs/servers/basic-hardening.mdx` (what each measure does, the question, flags, files, add later, undo, what the page shows); `servers/meta.json`; options rows in `reference/installer.mdx`; a fifth row in getting-started/install's "What the installer may ask".
- **Docs**: README D164, docs/11 (§2.1 options and output, new §2.1f, uninstall, §2.4 e2e, §3), docs/03 §9.1, docs/08 §14.

## Contracts

- `Report.host.health.hardening?`: `{securityUpdates: on|off|unknown, fail2ban: on|off|unknown}`, feature `hardeningStatus`, always announced.
- Installer: `--harden[=updates,fail2ban]`, `--no-harden`, `LR_HARDEN`; files `/etc/apt/apt.conf.d/52launchroom-security-updates`, `/etc/fail2ban/jail.d/launchroom-sshd.local`; docs URL `https://launchroom.vantezzen.io/docs/servers/basic-hardening` (installer) and `servers/basic-hardening` (dashboard `useDocsUrl`).
- Pins: `LR_E2E_DEBIAN_IMAGE`, `LR_E2E_UBUNTU_IMAGE` in `deploy/pins.env` (only for the install e2e, pulled inside the VPS).

## Tests

- `make test-daemon PKG="./cmd/launchroomd/... ./internal/hostinfo/... ./internal/state/..."`: pass (new `hardening_test.go`: Ubuntu both on, Debian both off, Fedora, OS unknown, dind, PID 1, Mac, OpenRC, missing /proc, argv parsing).
- `make lint-daemon` on those packages: 0 issues.
- `make check-dashboard … TEST_DB=launchroom_test_hd`: Pint, Rector, PHPStan, tsc pass. Pest: new `tests/Feature/Servers/ServerHardeningTest.php` (fixture, refusals, every wording, Mac, page prop), `EnumContractTest` (HardeningState rows), `ServerHealthTest`, FeatureTableContract, ProtocolVocabulary all pass. `vp check` on the changed tsx: clean.
- `make test-install-sh` (adds 15 hardening cases and `ask_choice` in ui-sh-test), `make test-server-sh` (Linux accept-all with undo lines, self-update, Mac), `make lint-deploy` (adds `deploy/test/hardening-real.sh` to the shellcheck list), `make lint-site`: pass.
- Real distributions: `deploy/test/hardening-real.sh` ran in debian:12 and ubuntu:24.04. Both packages installed. `unattended-upgrade --dry-run` allowed only `…-security` / `Debian-Security` origins. fail2ban's `sshd` jail ran with the systemd backend. A second check asked nothing.
- `make test-install` (one run, covers `--harden` on the Alpine VPS, `--no-harden` on the restore run, and hardening-real.sh in Debian 12 and Ubuntu 24.04 inside the VPS): **PASS** on the first run. The output had "skipped basic hardening: it is offered on Debian and Ubuntu, and this server runs Alpine Linux v3.24." and still `[5/5]`. The restore run said nothing about hardening. Debian 12 and Ubuntu 24.04 both reported "ok" with security-only origins.

## Screenshots

`dev/screenshots/hd/` (git-ignored; `shots.py` there): `desk-*`, `desk-dark-*`, `phone-*` for `on`, `partial`, `old`. Looked at: the fact reads well in both themes and on 390 px. At 1440 px it lays out as 3 + 2 columns.

## Unverified

- A real systemd host end to end: unattended-upgrades' service and fail2ban started by systemd, and launchroomd's process scan seeing them on a VPS. Containers have no systemd, so the e2e uses a `systemctl` shim. The `/proc` approach is covered by unit tests with fake trees only. On dev, servers are dind (PID 1 `docker-init`), so the page shows "launchroom can't see this server's services".
- The tty progress view with the `[Y/c/n]` question was not captured in a pty. The plain mode and `ask_choice` are tested, and the renderer draws any suffix.
- Ubuntu's `fail2ban` on 22.04 (0.11) with `backend = systemd`: expected to work, not run.

## Cleanup

- Dropped `launchroom_test_hd`. No extras started. The e2e VPS was removed by the test. Throwaway check containers ran with `--rm`. `debian:12` and `ubuntu:24.04` may have been pulled onto the host Docker by the ad hoc checks (left in place: they may have been there before).

## Final `make dev-status`

Core stack only, 5.9 % CPU in total. No optional parts. Heavy lock free. 5 test databases (149 MB), none of them mine. The fake server is unchanged (3 containers).
