package policy

import (
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestRuntimeOptionsStayWithinMemory(t *testing.T) {
	cfg := DefaultConfig()
	spec := func(mutate func(*state.WorkloadSpec)) state.WorkloadSpec {
		w := state.WorkloadSpec{
			Image:     state.ImageRef(cfg.AllowedRegistries[0] + "apps/svc@sha256:" + strings.Repeat("a", 64)),
			Resources: state.Resources{CPUs: 1, MemoryMB: 512, Pids: 256},
			Mounts:    []state.Mount{{Volume: "vol_01JB7Z6X9Q3T8M5N2P4R6S8V0W", Target: "/data"}},
		}
		mutate(&w)
		return w
	}
	ok := spec(func(w *state.WorkloadSpec) {
		w.ShmSizeMB = 256
		w.Tmpfs = []state.TmpfsMount{{Target: "/tmp", SizeMB: 128}}
		w.User = "1000:1000"
	})
	if err := Check(ok, cfg); err != nil {
		t.Fatalf("Check = %v", err)
	}
	for name, bad := range map[string]state.WorkloadSpec{
		"shm above memory": spec(func(w *state.WorkloadSpec) { w.ShmSizeMB = 1024 }),
		"tmpfs above memory": spec(func(w *state.WorkloadSpec) {
			w.Tmpfs = []state.TmpfsMount{{Target: "/a", SizeMB: 300}, {Target: "/b", SizeMB: 300}}
		}),
		"tmpfs on a volume": spec(func(w *state.WorkloadSpec) { w.Tmpfs = []state.TmpfsMount{{Target: "/data/cache", SizeMB: 16}} }),
		"tmpfs in /proc":    spec(func(w *state.WorkloadSpec) { w.Tmpfs = []state.TmpfsMount{{Target: "/proc/x", SizeMB: 16}} }),
		"user with a shell": spec(func(w *state.WorkloadSpec) { w.User = "root;id" }),
	} {
		if err := Check(bad, cfg); err == nil {
			t.Errorf("%s: Check accepted it", name)
		}
	}
}

func TestTmpfsOptionsRoundTrip(t *testing.T) {
	if size, ok := TmpfsSize(TmpfsOptions(64)); !ok || size != 64<<20 {
		t.Fatalf("TmpfsSize = %d, %v", size, ok)
	}
	for _, opts := range []string{"size=64m", "size=64m,mode=1777,nosuid,nodev,exec", "size=64m,mode=1777,nosuid,nodev,uid=0"} {
		if _, ok := TmpfsSize(opts); ok {
			t.Errorf("TmpfsSize(%q) accepted", opts)
		}
	}
}
