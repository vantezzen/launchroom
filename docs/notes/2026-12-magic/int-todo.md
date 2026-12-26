# Integration to-do (lead's review of the wave A results)

## ST (h-st.md)
- [x] (INT: `servertest.UsableCores`, h-int.md) Server test counts host cores, not the cores this server may use: "All 12 cores" warns in dev (fake server capped at 2 CPUs). Count usable cores (sched affinity, cgroup `cpu.max` quota) in `internal/servertest`; LXC- or cgroup-limited VPSs would show the same false warning.
- Reference numbers are estimates: say so in the hand-off to the owner; calibrate on real VPSs later.

## QC (h-qc.md)
- [x] (INT) Wire ST's CPU line: `HandledForYou::cpu(Server)` from `App\Queries\Metrics\HostSteal::forServers()` (`line`), remove the placeholders.
- [x] (INT: "security updates in 30 days") Verdict facts: "4 applied in 30 days" has no noun ("4 security updates in 30 days").
- [x] (INT: the alert title names what fails) Needs-you row "launchroom has trouble on control plane" is vague: name what fails (it comes from an existing attention row; check its source wording).
- [x] (INT: no facts while something needs you) The needs-you verdict shows "4 servers" alone under the subtitle; drop it there or keep the full facts line.
- [ ] (INT: still open, Docker hung, see h-int.md) Not yet looked at: the Activity recovery row on screen, realtime refresh through Reverb.
- Screenshots: `dev/screenshots/qc-d167/run.sh` (the gallery step scrolls so lazy device renders load).

## Cross-workstream
- Contract tests fail until PV's `screenshot` task type and feature reach the PHP enums (PV in progress).
- ST's steal migration still pending on the dev DB; run migrations once PV is done.
- `tsc` fails on `DeploymentSummaryData.preview` until PV finishes.

## Done during wave B

- QC arch-rule failures fixed: `TrackRecoveries::watch()` sets the initial status on the instance (no mass-assigned `status`, removed from `Recovery`'s fillable); `RecoveryStories` uses `Server::controlPlane()`. SourceRulesTest and RecoveryStoriesTest pass.
- Import relay network (found by PV): `importrelay.EnsureNetwork` now labels `lr-system-import` with `launchroom.system=import` (`names.SystemImport`), so the reconciler no longer removes it between create and the import container joining. Test `internal/importrelay/network_test.go`; importrelay/reconcile tests and lint green. Existing unlabelled networks get replaced on the next import after the reconciler removes them.
- Note: `server-2` and `headscale` containers are running as compose orphans; check before `make down-dev-extras` whether they are the owner's.
