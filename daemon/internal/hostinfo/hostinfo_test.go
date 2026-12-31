package hostinfo

import (
	"context"
	"net/netip"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type fakeHost struct{ root string }

func (h fakeHost) RootDir(context.Context) (string, error) { return h.root, nil }
func (fakeHost) CountNetworks(context.Context) (int, int, error) {
	return 7, 3, nil
}

func (fakeHost) Images(context.Context) ([]docker.Image, docker.Usage, error) {
	return nil, docker.Usage{ImagesMB: 2048, ImagesReclaimableMB: 512, ContainersMB: 40}, nil
}
func (fakeHost) RemoveImage(context.Context, string, string) error { return nil }

func TestCollect(t *testing.T) {
	at := time.Date(2026, 10, 18, 12, 0, 0, 0, time.UTC)
	dir := t.TempDir()
	c := New(Options{
		DataDir: dir, Docker: fakeHost{root: dir}, ProcRoot: "testdata/proc", Now: func() time.Time { return at },
		BuildCacheMB: func(context.Context) (int64, bool) { return 3072, true },
		ClockSkew:    func() (time.Duration, bool) { return -1500 * time.Millisecond, true },
	})
	h := c.Collect(context.Background())
	if !h.CollectedAt.Equal(at) {
		t.Errorf("collectedAt %v", h.CollectedAt)
	}
	if h.Memory == nil || h.Memory.TotalMB != 7939 || h.Memory.AvailableMB != 5120 {
		t.Errorf("memory %+v", h.Memory)
	}
	if h.Load == nil || h.Load.Load1 != 0.42 || h.Load.Load15 != 0.25 {
		t.Errorf("load %+v", h.Load)
	}
	if h.Inotify == nil || *h.Inotify != (state.InotifyLimits{MaxUserWatches: 524288, MaxUserInstances: 128, MaxQueuedEvents: 16384}) {
		t.Errorf("inotify %+v", h.Inotify)
	}
	if h.Networks == nil || h.Networks.Total != 7 || h.Networks.Managed != 3 {
		t.Errorf("networks %+v", h.Networks)
	}
	if h.Docker == nil || h.Docker.ImagesMB != 2048 {
		t.Errorf("docker %+v", h.Docker)
	}
	if h.BuildCacheMB == nil || *h.BuildCacheMB != 3072 || h.ClockSkewMs == nil || *h.ClockSkewMs != -1500 {
		t.Errorf("build cache %v skew %v", h.BuildCacheMB, h.ClockSkewMs)
	}
	if h.DataDisk == nil || h.DataDisk.TotalMB <= 0 || h.DockerDisk == nil {
		t.Errorf("disks %+v %+v", h.DataDisk, h.DockerDisk)
	}
	rep := state.Report{TypeMeta: state.NewTypeMeta(state.KindReport), ServerID: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", ObservedAt: at, Seq: 1,
		Host: &state.HostStatus{CPUs: 1, DaemonVersion: "1.0.0", Health: h}}
	if err := rep.Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestCollectWithoutSources(t *testing.T) {
	h := New(Options{ProcRoot: t.TempDir(), Docker: fakeHost{root: "/does/not/exist"}}).Collect(context.Background())
	if h.Memory != nil || h.Load != nil || h.Inotify != nil || h.DataDisk != nil || h.DockerDisk != nil || h.BuildCacheMB != nil || h.ClockSkewMs != nil {
		t.Fatalf("unreadable facts were not omitted: %+v", h)
	}
}

func TestBehindNAT(t *testing.T) {
	pub := netip.MustParseAddr("203.0.113.7")
	cases := []struct {
		name  string
		local []netip.Addr
		want  bool
	}{
		{"public address on an interface", []netip.Addr{netip.MustParseAddr("10.0.0.2"), pub}, false},
		{"only private addresses (home router, cloud 1:1 NAT)", []netip.Addr{netip.MustParseAddr("192.168.1.20")}, true},
		{"v4-mapped local address", []netip.Addr{netip.AddrFrom16(pub.As16())}, false},
		{"no addresses known", nil, false},
	}
	for _, c := range cases {
		if got := behindNAT(pub, c.local); got != c.want {
			t.Errorf("%s: behindNAT = %v, want %v", c.name, got, c.want)
		}
	}
	if BehindNAT(netip.MustParseAddr("2001:db8::1")) {
		t.Error("an IPv6 address is never reported behind NAT")
	}
	if BehindNAT(netip.Addr{}) {
		t.Error("an unknown address is never reported behind NAT")
	}
}

// countingHost counts how often the images are measured.
type countingHost struct {
	fakeHost
	reads int
}

func (h *countingHost) Images(context.Context) ([]docker.Image, docker.Usage, error) {
	h.reads++
	return nil, docker.Usage{ImagesMB: int64(h.reads)}, nil
}

func TestCollectMeasuresImagesSeldom(t *testing.T) {
	now := time.Date(2026, 10, 18, 12, 0, 0, 0, time.UTC)
	var cleanup time.Time
	building := true
	host := &countingHost{}
	caches := 0
	c := New(Options{
		Docker: host, ProcRoot: t.TempDir(), Now: func() time.Time { return now },
		Building: func() bool { return building }, LastCleanup: func() time.Time { return cleanup },
		BuildCacheMB: func(context.Context) (int64, bool) { caches++; return int64(caches), true },
	})
	collect := func(what string, after time.Duration, want int64) {
		t.Helper()
		now = now.Add(after)
		h := c.Collect(t.Context())
		if want == 0 {
			if h.Docker != nil || h.BuildCacheMB != nil {
				t.Fatalf("%s: %+v, build cache %v", what, h.Docker, h.BuildCacheMB)
			}
			return
		}
		if h.Docker == nil || h.Docker.ImagesMB != want || h.BuildCacheMB == nil || *h.BuildCacheMB != want {
			t.Fatalf("%s: %+v, build cache %v, want reading %d", what, h.Docker, h.BuildCacheMB, want)
		}
	}
	collect("a build runs, nothing known yet", 0, 0)
	building = false
	collect("first reading", 5*time.Minute, 1)
	collect("reused", 5*time.Minute, 1)
	collect("due", UsageInterval, 2)

	now = now.Add(time.Minute)
	cleanup = now
	collect("after a cleanup", time.Minute, 3)
	collect("reused after the cleanup", time.Minute, 3)

	building = true
	collect("due while a build runs", UsageInterval, 3)
	building = false
	collect("after the build", 5*time.Minute, 4)
}

// A slow server fails to answer in time: asking again with every snapshot
// would keep it busy for good.
func TestAFailedReadingWaits(t *testing.T) {
	at, reads, answers := time.Date(2026, 12, 29, 12, 0, 0, 0, time.UTC), 0, false
	var m measured[int]
	read := func(after time.Duration, want int) {
		t.Helper()
		at = at.Add(after)
		m.refresh(at, time.Time{}, func() (int, bool) { reads++; return reads, answers })
		if reads != want {
			t.Fatalf("%d readings after %v, want %d", reads, after, want)
		}
	}
	read(0, 1)
	read(5*time.Minute, 1)
	read(usageRetry, 2)
	answers = true
	read(usageRetry, 3)
	read(usageRetry, 3)
	answers = false
	read(UsageInterval, 4)
	read(5*time.Minute, 4)
	if !m.ok || m.value != 3 {
		t.Fatalf("a failed reading lost the last value: %+v", m)
	}
}
