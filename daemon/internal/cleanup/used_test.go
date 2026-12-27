package cleanup

import (
	"context"
	"log/slog"
	"os"
	"path/filepath"
	"slices"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// An old image with two newer unused ones survives 24 hours after a run_once
// used it, across restarts and under disk pressure. Everything else goes
// exactly as without the record.
func TestUsedImageStaysADay(t *testing.T) {
	a := reg + "apps/svc_a@sha256:"
	list := func() []docker.Image {
		return []docker.Image{img("a0", a+"0", 110, 0), img("a1", a+"1", 100, 0), img("a2", a+"2", 90, 0), img("a3", a+"3", 80, 0), img("a4", a+"4", 70, 0)}
	}
	for _, trigger := range []state.CleanupTrigger{state.CleanupScheduled, state.CleanupDiskPressure, state.CleanupManual} {
		t.Run(string(trigger), func(t *testing.T) {
			at, file := now, filepath.Join(t.TempDir(), "used.json")
			clock := func() time.Time { return at }
			NewUsedImages(file, clock, slog.New(slog.DiscardHandler)).Mark(a + "1")
			host := &fakeHost{images: list()}
			var pruned int
			run := func(want ...string) {
				t.Helper()
				// Every run is after a restart.
				c := New(Options{
					Docker: dockerfake.New(server), Host: host, RegistryPrefix: reg, Now: clock, Used: NewUsedImages(file, clock, slog.New(slog.DiscardHandler)),
					PruneBuildCache: func(context.Context) BuildCachePrune {
						return func(context.Context, time.Duration, int64) (int64, error) { pruned++; return 0, nil }
					},
				})
				c.Run(t.Context(), trigger)
				if got := ids(host.images); !slices.Equal(got, want) {
					t.Fatalf("left %v, want %v", got, want)
				}
			}
			run("a1", "a3", "a4") // a0 and a2 go as they always did
			at = at.Add(keepUsed - time.Second)
			run("a1", "a3", "a4")
			at = at.Add(time.Second)
			run("a3", "a4")
			if pruned != 3 {
				t.Fatalf("build cache pruned %d times", pruned)
			}
		})
	}
}

func TestUsedImagesRecordIsBounded(t *testing.T) {
	at, file := now, filepath.Join(t.TempDir(), "used.json")
	clock, log := func() time.Time { return at }, slog.New(slog.DiscardHandler)
	u := NewUsedImages(file, clock, log)
	u.Mark("gone")
	u.Mark("here")
	if got := u.recent([]docker.Image{{Refs: []string{"here"}}}); len(got) != 1 || !got["here"] {
		t.Fatalf("%v", got)
	}
	if again := NewUsedImages(file, clock, log); len(again.at) != 1 {
		t.Fatalf("the image that is gone stays on disk: %v", again.at)
	}
	at = at.Add(keepUsed)
	u.Mark("new") // expires the others without a cleanup
	if len(u.at) != 1 {
		t.Fatalf("%v", u.at)
	}
	at = at.Add(-10 * keepUsed) // the clock was wrong before
	if got := u.recent([]docker.Image{{Refs: []string{"new"}}}); len(got) != 0 {
		t.Fatalf("%v", got)
	}
	for _, bad := range []string{"", "{", "null", `{"x":1}`, `[]`} {
		if err := os.WriteFile(file, []byte(bad), 0o600); err != nil {
			t.Fatal(err)
		}
		v := NewUsedImages(file, clock, log)
		if len(v.at) != 0 {
			t.Fatalf("%q: %v", bad, v.at)
		}
		v.Mark("x") // usable again
		if len(NewUsedImages(file, clock, log).at) != 1 {
			t.Fatalf("%q: not written", bad)
		}
	}
}
