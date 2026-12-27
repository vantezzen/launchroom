package storage

import (
	"context"
	"errors"
	"fmt"
	"runtime"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// SetupTask handles storage_setup.
func (m *Manager) SetupTask(ctx context.Context, t state.Task) (state.TaskResults, error) {
	spec, ok := t.Spec.(*state.StorageSetupSpec)
	if !ok {
		return state.TaskResults{}, fmt.Errorf("unexpected task spec %T", t.Spec)
	}
	res, err := m.Setup(ctx, spec)
	return state.TaskResults{StorageSetup: res}, err
}

// CopyTask handles volume_copy: its lines go to the task's log, how far it
// is goes with the heartbeats.
func (m *Manager) CopyTask(client tasks.Client) tasks.Handler {
	return func(ctx context.Context, t state.Task) (state.TaskResults, error) {
		spec, ok := t.Spec.(*state.VolumeCopySpec)
		if !ok {
			return state.TaskResults{}, fmt.Errorf("unexpected task spec %T", t.Spec)
		}
		ship := tasks.NewTaskLogShipper(ctx, client, t.ID, t.Attempt)
		defer ship.Close()
		res, err := m.Copy(ctx, spec, func(format string, args ...any) {
			ship.Line("copy", state.StreamSystem, fmt.Sprintf(format, args...))
		}, func(p state.CopyProgress) { tasks.SetCopyProgress(ctx, p) })
		return state.TaskResults{VolumeCopy: res}, err
	}
}

// ServerTest measures a storage for a server_test task that names one, and
// leaves every other to next.
func (m *Manager) ServerTest(next tasks.Handler) tasks.Handler {
	return func(ctx context.Context, t state.Task) (state.TaskResults, error) {
		spec, ok := t.Spec.(*state.ServerTestSpec)
		if !ok || spec.Storage == "" {
			return next(ctx, t)
		}
		if m == nil {
			return state.TaskResults{}, errors.New("this server has no storages")
		}
		start := m.o.Now()
		disk, skipped, err := m.Speed(ctx, spec.Storage)
		if err != nil {
			return state.TaskResults{}, err
		}
		return state.TaskResults{ServerTest: &state.ServerTestResult{
			StartedAt: start.UTC().Truncate(time.Second), DurationMs: m.o.Now().Sub(start).Milliseconds(), Arch: runtime.GOARCH,
			Disk: disk, DiskSkipped: skipped,
		}}, nil
	}
}
