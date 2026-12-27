package reconcile

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// deleteVolumes carries out NodeState.deleteVolumes (docs/05 §1.1). Volumes
// are only ever deleted when the dashboard asks for them explicitly, never
// because they left the desired state. A volume is deleted only if it is
// managed by this server, its id, service and environment labels match the
// request, it is not declared in the NodeState and no container uses it;
// Docker's own in-use check (removal is never forced) is the last line. A
// volume created before its workload records no service and environment at
// all: its id, which is never used again, is enough then.
// Final outcomes (deleted, absent) are kept while the request stays; refused
// and failed ones are retried on later passes.
func (r *Reconciler) deleteVolumes(ctx context.Context, ns *state.NodeState) error {
	requested := make(map[state.HostName]bool, len(ns.DeleteVolumes))
	for _, d := range ns.DeleteVolumes {
		requested[d.Name] = true
	}
	r.mu.Lock()
	for name := range r.deletions {
		if !requested[name] {
			delete(r.deletions, name)
		}
	}
	for name := range r.emptied {
		if !requested[state.HostName(name)] {
			delete(r.emptied, name)
		}
	}
	pending := slices.DeleteFunc(slices.Clone(ns.DeleteVolumes), func(d state.VolumeDeletion) bool {
		res, ok := r.deletions[d.Name]
		return ok && res.ID == d.ID && (res.Outcome == state.VolumeDeleted || res.Outcome == state.VolumeAbsent)
	})
	r.mu.Unlock()
	if len(pending) == 0 {
		return nil
	}

	vols, err := r.o.Docker.ListVolumes(ctx)
	if err != nil {
		return fmt.Errorf("delete volumes: list volumes: %w", err)
	}
	cs, err := r.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return fmt.Errorf("delete volumes: list containers: %w", err)
	}
	have := make(map[string]docker.Volume, len(vols))
	for _, v := range vols {
		have[v.Name] = v
	}

	var errs []error
	for _, d := range pending {
		res := state.VolumeDeletionResult{ID: d.ID, Name: d.Name, At: r.o.Now().UTC()}
		var done bool
		if res.Outcome, res.Message, done = r.deleteVolume(ctx, ns, d, have, cs); !done {
			continue // a folder is being emptied in the background
		}
		res.Message = state.Clip(res.Message, state.MaxStatusLen)
		switch res.Outcome {
		case state.VolumeDeleted:
			r.o.Log.Info("volume deleted on request", "volume", d.Name, "id", d.ID, "service", d.Service, "environment", d.Environment)
		case state.VolumeAbsent:
			r.o.Log.Info("volume requested for deletion does not exist", "volume", d.Name, "id", d.ID)
		default:
			r.o.Log.Warn("volume not deleted", "volume", d.Name, "id", d.ID, "outcome", res.Outcome, "reason", res.Message)
			if res.Outcome == state.VolumeDeleteFailed {
				errs = append(errs, fmt.Errorf("delete volume %s: %s", d.Name, res.Message))
			}
		}
		r.mu.Lock()
		r.deletions[d.Name] = res
		r.mu.Unlock()
	}
	return errors.Join(errs...)
}

func (r *Reconciler) deleteVolume(ctx context.Context, ns *state.NodeState, d state.VolumeDeletion, have map[string]docker.Volume, cs []docker.Container) (state.VolumeDeletionOutcome, string, bool) {
	if err := policy.CheckVolumeName(d.Name); err != nil {
		return state.VolumeRefused, err.Error(), true
	}
	// The name decides. Only an old copy (D170) may have the id of a volume
	// that is still declared.
	if slices.ContainsFunc(ns.Volumes, func(v state.VolumeSpec) bool { return v.Name == d.Name || v.ID == d.ID && !d.Copy }) {
		return state.VolumeRefused, "the volume is still declared in the desired state", true
	}
	v, ok := have[string(d.Name)]
	if !ok {
		if d.Storage != "" {
			return r.deleteStorage(ctx, d, false)
		}
		return state.VolumeAbsent, "", true
	}
	if v.Storage() != d.Storage {
		return state.VolumeRefused, "the volume is on another disk than the request says", true
	}
	if err := docker.CheckServiceVolume(v, d.ID, docker.VolumeOwner{Service: d.Service, Environment: d.Environment}); err != nil {
		return state.VolumeRefused, err.Error(), true
	}
	var users []string
	helper := false
	for _, c := range docker.VolumeUsers(cs, string(d.Name)) {
		if c.Labels[names.LabelHelper] == names.HelperStorageData {
			helper = true
			continue
		}
		users = append(users, c.Name)
	}
	if len(users) > 0 {
		slices.Sort(users)
		return state.VolumeRefused, "the volume is in use by " + strings.Join(users, ", "), true
	}
	if d.Storage != "" {
		return r.deleteStorage(ctx, d, v.Ownerless())
	}
	if helper || r.o.Storages != nil && r.o.Storages.Working(string(d.Name)) {
		return "", "", false // it is measured or was just copied: a later pass deletes it
	}
	if v.Ownerless() {
		r.logOwnerless(d)
	}
	err := r.o.Docker.RemoveVolume(ctx, string(d.Name))
	switch {
	case err == nil:
		return state.VolumeDeleted, "", true
	case errors.Is(err, docker.ErrNotFound):
		return state.VolumeAbsent, "", true
	default:
		return state.VolumeDeleteFailed, err.Error(), true
	}
}

func (r *Reconciler) logOwnerless(d state.VolumeDeletion) {
	r.o.Log.Info("the volume to delete records no owner, its id matches", "volume", d.Name, "id", d.ID, "service", d.Service, "environment", d.Environment)
}

func (r *Reconciler) deleteStorage(ctx context.Context, d state.VolumeDeletion, ownerless bool) (state.VolumeDeletionOutcome, string, bool) {
	if r.o.Storages == nil {
		return state.VolumeRefused, errNoStorages.Message, true
	}
	res, ok := r.deleteOnStorage(ctx, d, ownerless)
	return res.Outcome, res.Message, ok
}

// VolumeDeletions returns the outcomes of the current NodeState's deleteVolumes, sorted by id and name.
func (r *Reconciler) VolumeDeletions() []state.VolumeDeletionResult {
	r.mu.Lock()
	defer r.mu.Unlock()
	if len(r.deletions) == 0 {
		return nil
	}
	out := make([]state.VolumeDeletionResult, 0, len(r.deletions))
	for _, res := range r.deletions {
		out = append(out, res)
	}
	slices.SortFunc(out, func(a, b state.VolumeDeletionResult) int {
		return cmp.Or(cmp.Compare(a.ID, b.ID), cmp.Compare(a.Name, b.Name))
	})
	return out
}
