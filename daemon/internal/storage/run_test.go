package storage

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"github.com/moby/moby/api/types/container"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/names"
)

type runnerDocker struct{ *dockerfake.Fake }

func (runnerDocker) HelperOutput(context.Context, string, func([]byte)) error { return nil }
func (runnerDocker) HelperAttached(context.Context, string, io.Reader, func([]byte) error) error {
	return nil
}
func (runnerDocker) CopyAsRoot(context.Context, string, string, io.Reader) error { return nil }

// A registry that refuses the image is named as the reason, and isn't asked
// again for every disk.
func TestToolsImageCantBePulled(t *testing.T) {
	d := dockerfake.New(server)
	digest := "sha256:" + strings.Repeat("a", 64)
	ref := names.StorageToolsImage + "@" + digest
	d.PullErr[ref] = errors.New("denied")
	r := &Runner{Docker: runnerDocker{d}, Server: server, Digest: digest, Log: slog.New(slog.DiscardHandler)}
	m := New(Options{Docker: d, Tools: r, Server: server, Dir: t.TempDir()})
	for range 3 {
		if err := m.PrepareAttributes(t.Context()); err == nil || !strings.Contains(err.Error(), "storage tools can't be downloaded") {
			t.Fatal(err)
		}
	}
	pulls := 0
	for _, a := range d.Calls() {
		if a == "pull "+ref {
			pulls++
		}
	}
	if pulls != 1 {
		t.Errorf("%d pulls", pulls)
	}
	r.failed.at = r.failed.at.Add(-pullRetry)
	delete(d.PullErr, ref)
	if err := m.PrepareAttributes(t.Context()); err != nil {
		t.Errorf("not tried again: %v", err)
	}
}

// The guard's own probes are removed once they are there for longer than it
// uses one, by the clock of this process and not by when Docker says they
// were created.
func TestLeftoverProbesAreRemoved(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		ctx, stop := context.WithCancel(t.Context())
		d := dockerfake.New(server)
		d.AddImage("x")
		r := &Runner{Docker: runnerDocker{d}, Server: server, Log: slog.New(slog.DiscardHandler)}
		m := New(Options{Docker: d, Tools: r, Server: server, Dir: t.TempDir()})
		years := 4
		add := func(name, helper string) string {
			t.Helper()
			id, err := d.CreateContainer(ctx, &docker.ContainerCreate{Name: name, HostConfig: &container.HostConfig{}, Config: &container.Config{
				Image: "x", Labels: map[string]string{names.LabelManaged: "true", names.LabelServer: string(server), names.LabelHelper: helper},
			}})
			if err != nil {
				t.Fatal(err)
			}
			// A clock that jumped: it looks years old, or not created yet.
			years = -years
			d.Update(id, func(c *docker.Container) { c.Created = time.Now().AddDate(years, 0, 0) })
			return id
		}
		there := func(id string) bool {
			_, err := d.InspectContainer(ctx, id)
			return err == nil
		}
		old := add("lr-stp-000000000001", names.HelperStorageProbe)
		own := add("lr-stp-000000000002", names.HelperStorageProbe)
		r.active = map[string]bool{"lr-stp-000000000002": true}
		odd := add("lr-stp-by-hand", names.HelperStorageProbe)
		copying := add("lr-std-000000000003", names.HelperStorageData)
		foreign := d.AddUnmanagedContainer("lr-stp-000000000004", map[string]string{names.LabelHelper: names.HelperStorageProbe})

		r.Sweep(ctx) // at the start: every other helper goes, a probe may be in use
		if !there(old) || there(copying) {
			t.Fatalf("after the start: probe %t, copy %t", there(old), there(copying))
		}
		data := add("lr-std-000000000005", names.HelperStorageData)
		done := make(chan struct{})
		go func() { defer close(done); m.sweepLoop(ctx) }()
		time.Sleep(probeLeftover - 30*time.Second)
		fresh := add("lr-stp-000000000006", names.HelperStorageProbe)
		synctest.Wait()
		if !there(old) {
			t.Fatal("removed while the guard may still use it")
		}
		time.Sleep(time.Minute)
		synctest.Wait()
		if there(old) {
			t.Error("the leftover stays")
		}
		for what, id := range map[string]string{"a fresh probe": fresh, "a probe of this launchroomd": own, "another name": odd, "a running copy": data} {
			if !there(id) {
				t.Errorf("%s was removed", what)
			}
		}
		for _, c := range d.Calls() {
			if strings.Contains(c, foreign) || strings.Contains(c, "lr-stp-000000000004") {
				t.Errorf("somebody else's container: %s", c)
			}
		}
		stop()
		<-done
	})
}
