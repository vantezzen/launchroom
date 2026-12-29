package main

import (
	"context"
	"errors"
	"os"
	"path/filepath"

	"github.com/vantezzen/launchroom/daemon/internal/hibernate"
	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// Hibernation (D115, docs/24): the controller is created before the edge
// Manager (it names the group routes) and the reconciler (which starts and
// stops members for it).

// Files in the data dir (docs/24 §4.4).
const (
	hibernationFile = "hibernation.json"
	wakeTokenFile   = "wake-token"
)

func (rt *daemonRuntime) setupHibernation(admin caddy.Admin) {
	edge, _ := admin.(hibernate.Edge)
	if rt.cfg.HibernationOff {
		rt.log.Info("hibernation is off on this server (LR_HIBERNATION=off): every group stays awake")
	}
	rt.hib = hibernate.New(hibernate.Options{
		Edge: edge,
		EdgeApplied: func() bool {
			return rt.ingress != nil && rt.ingress.WakeApplied()
		},
		File: filepath.Join(rt.cfg.DataDir, hibernationFile),
		Memory: func(id state.WorkloadID) (int, bool) {
			return rt.metrics.LastMemory(id)
		},
		MemInfo:  procMemInfo,
		OnChange: rt.kickReport,
		OnWake:   rt.kickReconcile,
		Off:      rt.cfg.HibernationOff,
		Log:      rt.log.With("component", "hibernation"),
		Now:      rt.now,
	})
	if err := rt.hib.LoadToken(filepath.Join(rt.cfg.DataDir, wakeTokenFile)); err != nil {
		// Without a token the module can't be rendered: group routes are
		// served without it and the groups stay awake (edge_unavailable).
		rt.log.Warn("cannot create the wake token; hibernating services stay awake", "err", err)
	}
}

// procMemInfo reads the room for new processes and MemTotal from the host's /proc
// (launchroomd shares the host's PID namespace).
func procMemInfo() (availableMB, totalMB int64, ok bool) {
	raw, err := os.ReadFile("/proc/meminfo")
	if err != nil {
		return 0, 0, false
	}
	m, ok := hostinfo.ParseMemInfo(raw)
	if !ok || m.AvailableMB < 0 || m.TotalMB <= 0 {
		return 0, 0, false
	}
	return m.RoomMB(), m.TotalMB, true
}

// hibernationFeatures announces "hibernation" while the running Caddy
// carries the wake module and LR_HIBERNATION isn't off (docs/24 §9).
func (rt *daemonRuntime) hibernationFeatures() []state.DaemonFeature {
	if rt.hib.Off() || rt.ingress == nil || !rt.ingress.WakeSupported() {
		return nil
	}
	return []state.DaemonFeature{state.FeatureHibernation}
}

// startupFollowed are the starting workloads whose startup lines are
// shipped (D68); a wake isn't a deployment (docs/24 §4.6).
func (rt *daemonRuntime) startupFollowed() []state.WorkloadID {
	starting := rt.rec.Starting()
	out := starting[:0]
	for _, id := range starting {
		if !rt.hib.Waking(id) {
			out = append(out, id)
		}
	}
	return out
}

// addHibernationHandlers adds the hibernation task and makes the tasks that
// need a member running wake it first (docs/24 §4.6).
func (rt *daemonRuntime) addHibernationHandlers(h map[state.TaskType]tasks.Handler) {
	h[state.TaskHibernation] = func(_ context.Context, t state.Task) (state.TaskResults, error) {
		spec, ok := t.Spec.(*state.HibernationTaskSpec)
		if !ok {
			return state.TaskResults{}, errors.New("hibernation: unexpected spec")
		}
		err := rt.hib.Task(spec) //nolint:contextcheck // transitions run on the controller's own long-lived context
		rt.kickReport()
		return state.TaskResults{}, err
	}
	for _, typ := range []state.TaskType{
		state.TaskRunOnce, state.TaskBackup, state.TaskDbImport, state.TaskDbExport, state.TaskInspectContainer, state.TaskObjectCopy, state.TaskDbMaintenance, state.TaskDbPassword,
	} {
		if inner, ok := h[typ]; ok {
			h[typ] = rt.wakingTask(inner)
		}
	}
}

// wakingTask wraps a task handler: when the task targets a member of a
// hibernation group, the needed stages wake first (trigger task) and the
// group stays awake while the task runs.
func (rt *daemonRuntime) wakingTask(inner tasks.Handler) tasks.Handler {
	return func(ctx context.Context, t state.Task) (state.TaskResults, error) {
		release, err := rt.wakeForTask(ctx, t)
		if err != nil {
			return state.TaskResults{}, err
		}
		defer release()
		return inner(ctx, t)
	}
}

func (rt *daemonRuntime) wakeForTask(ctx context.Context, t state.Task) (func(), error) {
	switch s := t.Spec.(type) {
	case *state.SessionSpec:
		return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
	case *state.AccessSpec:
		return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
	case *state.InspectContainerSpec:
		return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
	case *state.DbMaintenanceSpec:
		return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
	case *state.DbPasswordSpec:
		return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
	case *state.DbImportSpec:
		return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
	case *state.ObjectCopySpec:
		return rt.wakeObjectCopy(ctx, s)
	case *state.DbExportSpec:
		if s.Workload != "" {
			return rt.hib.EnsureAwake(ctx, s.Workload, state.TriggerTask, false)
		}
	case *state.BackupSpec:
		// A volume backup works on a stopped container; a database dump
		// needs the database running (docs/24 §10).
		if s.Target.Workload != "" {
			return rt.hib.EnsureAwake(ctx, s.Target.Workload, state.TriggerTask, false)
		}
	case *state.RunOnceSpec:
		// A one-off command runs in its own container: the stages below
		// its service wake (its databases).
		return rt.hib.EnsureServiceAwake(ctx, s.Environment, s.Service, state.TriggerTask)
	}
	return func() {}, nil
}

// wakeObjectCopy wakes the copy's target and the database a urls copy or
// scan reads (D144).
func (rt *daemonRuntime) wakeObjectCopy(ctx context.Context, s *state.ObjectCopySpec) (func(), error) {
	var ids []state.WorkloadID
	if s.Target != nil {
		ids = append(ids, s.Target.Workload)
	}
	if s.Source != nil && s.Source.Database != nil {
		ids = append(ids, s.Source.Database.Workload)
	}
	if s.Scan != nil {
		ids = append(ids, s.Scan.Database.Workload)
	}
	var releases []func()
	release := func() {
		for _, r := range releases {
			r()
		}
	}
	for _, id := range ids {
		r, err := rt.hib.EnsureAwake(ctx, id, state.TriggerTask, false)
		if err != nil {
			release()
			return nil, err
		}
		releases = append(releases, r)
	}
	return release, nil
}
