package reconcile

import (
	"context"
	"fmt"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Docker is too busy to answer a create in time and finishes it later: the
// workload waits, the late container (without its files) never starts, and
// a complete one replaces it.
func TestCreateDockerFinishesLate(t *testing.T) {
	h := newHarness(t)
	h.d.AddImage(string(imgA))
	ns := h.nodeState(t, 1, h.workload(t, wlA, nil))
	name := names.WorkloadContainer(wlA)
	h.d.CreateErr[name] = fmt.Errorf("docker: create container %s: %w", name, context.DeadlineExceeded)

	_ = h.r.Reconcile(t.Context(), ns)
	if w := phaseOf(h.r, wlA); w.Phase != state.PhasePending {
		t.Fatalf("after one late answer: %+v", w)
	}

	// Docker finished the create after all.
	delete(h.d.CreateErr, name)
	late := func() docker.Container {
		cs, err := h.d.ListContainers(t.Context(), nil)
		if err != nil {
			t.Fatal(err)
		}
		return docker.WorkloadContainers(cs)[wlA]
	}
	_, creates := h.r.desired(t.Context(), ns)
	id, err := h.d.CreateContainer(t.Context(), creates[wlA])
	if err != nil {
		t.Fatal(err)
	}
	_ = h.r.Reconcile(t.Context(), ns)
	if c := late(); c.ID == id {
		t.Fatalf("the unfinished container is still there: %+v", c)
	}
	if err := h.r.Reconcile(t.Context(), ns); err != nil {
		t.Fatal(err)
	}
	if c := late(); !c.Running() {
		t.Fatalf("not running: %+v", c)
	}
}

func TestDockerStaysSilent(t *testing.T) {
	h := newHarness(t)
	h.d.AddImage(string(imgA))
	ns := h.nodeState(t, 1, h.workload(t, wlA, nil))
	name := names.WorkloadContainer(wlA)
	h.d.CreateErr[name] = fmt.Errorf("docker: create container %s: %w", name, context.DeadlineExceeded)
	for i := 1; i <= slowTries; i++ {
		_ = h.r.Reconcile(t.Context(), ns)
		want := state.PhasePending
		if i == slowTries {
			want = state.PhaseFailed
		}
		if w := phaseOf(h.r, wlA); w.Phase != want {
			t.Fatalf("pass %d: %+v, want %s", i, w, want)
		}
	}
}
