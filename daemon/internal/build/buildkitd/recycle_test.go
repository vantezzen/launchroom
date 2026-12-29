package buildkitd

import (
	"slices"
	"strings"
	"testing"
	"time"
)

func TestKeepSmallRestartsAnIdleBuildkitdOnce(t *testing.T) {
	r := newReadyRig(t, 5*time.Second)
	id := r.container(t)
	slots := make(chan struct{}, 2)
	go r.m.keepSmall(t.Context(), slots, 5*time.Millisecond, 60*time.Millisecond)
	n := 0
	stops := func() int { // Calls clears its list
		for _, c := range r.d.Calls() {
			if strings.HasPrefix(c, "stop") {
				n++
			}
		}
		return n
	}

	time.Sleep(150 * time.Millisecond)
	if stops() != 0 {
		t.Fatal("restarted without any work")
	}
	slots <- struct{}{}
	time.Sleep(150 * time.Millisecond)
	if stops() != 0 {
		t.Fatal("restarted during a build")
	}
	<-slots
	deadline := time.Now().Add(5 * time.Second)
	for stops() == 0 && time.Now().Before(deadline) {
		time.Sleep(5 * time.Millisecond)
	}
	time.Sleep(150 * time.Millisecond)
	if stops() != 1 {
		t.Fatalf("%d restarts", stops())
	}
	c, err := r.d.InspectContainer(t.Context(), id)
	if err != nil || !c.Running() || len(slots) != 0 {
		t.Fatalf("container %+v, %d slots taken, err %v", c, len(slots), err)
	}
}

func TestTakeAll(t *testing.T) {
	slots := make(chan struct{}, 3)
	slots <- struct{}{}
	if _, ok := takeAll(slots); ok || len(slots) != 1 {
		t.Fatalf("took slots beside a build: %d", len(slots))
	}
	<-slots
	release, ok := takeAll(slots)
	if !ok || len(slots) != 3 {
		t.Fatalf("%v %d", ok, len(slots))
	}
	release()
	if len(slots) != 0 {
		t.Fatal("slots kept")
	}
}

func TestRestartWithoutBuildkitd(t *testing.T) {
	r := newReadyRig(t, time.Second)
	if err := r.m.restart(t.Context()); err != nil || slices.ContainsFunc(r.d.Calls(), func(c string) bool { return strings.HasPrefix(c, "stop") }) {
		t.Fatalf("%v %q", err, r.d.Calls())
	}
}
