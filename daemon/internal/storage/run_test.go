package storage

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"strings"
	"testing"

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
