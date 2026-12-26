package servertest

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

var short = Phases{
	CPUSingle: 300 * time.Millisecond, CPUAll: 300 * time.Millisecond,
	Write: time.Second, Read: 300 * time.Millisecond, Random: 200 * time.Millisecond,
	Fsync: 200 * time.Millisecond, FileBytes: 4 << 20, Slice: 50 * time.Millisecond,
}

func plenty(string) (int64, bool) { return 100 << 30, true }

func writeStat(t *testing.T, dir, line string) {
	t.Helper()
	if err := os.WriteFile(filepath.Join(dir, "stat"), []byte(line), 0o600); err != nil {
		t.Fatal(err)
	}
}

func TestRunMeasuresAndCleansUp(t *testing.T) {
	dir, proc := t.TempDir(), t.TempDir()
	writeStat(t, proc, "cpu  100 0 0 800 0 0 0 100 0 0\n")
	tester := New(Options{Dir: dir, ProcRoot: proc, CgroupRoot: t.TempDir(), Free: plenty, Phases: short})
	res, err := tester.Run(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if res.CPU == nil || res.CPU.SingleMBps <= 0 || res.CPU.AllMBps <= 0 || res.CPU.Cores < 1 {
		t.Fatalf("cpu %+v", res.CPU)
	}
	// The fake /proc/stat doesn't move: the shares can't be computed.
	if res.CPU.StealPct != nil {
		t.Errorf("steal %v", *res.CPU.StealPct)
	}
	if res.Disk == nil || res.Disk.WriteMBps == nil || res.Disk.FsyncP50Ms == nil || res.Disk.FsyncP99Ms == nil || res.DiskSkipped != "" {
		t.Fatalf("disk %+v skipped %q", res.Disk, res.DiskSkipped)
	}
	if *res.Disk.FsyncP99Ms < *res.Disk.FsyncP50Ms {
		t.Errorf("p99 %v below p50 %v", *res.Disk.FsyncP99Ms, *res.Disk.FsyncP50Ms)
	}
	if res.Arch == "" || res.StartedAt.IsZero() || res.DurationMs <= 0 {
		t.Errorf("%+v", res)
	}
	entries, err := os.ReadDir(dir)
	if err != nil || len(entries) != 0 {
		t.Fatalf("test files left behind: %v %v", entries, err)
	}
	c := state.TaskCompletion{TypeMeta: state.NewTypeMeta(state.KindTaskCompletion), Attempt: 1, Outcome: state.OutcomeSucceeded, TaskResults: state.TaskResults{ServerTest: res}}
	if err := c.Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestDiskSkippedOnLowSpace(t *testing.T) {
	tester := New(Options{Dir: t.TempDir(), ProcRoot: t.TempDir(), Free: func(string) (int64, bool) { return 1 << 30, true }, Phases: short})
	res, err := tester.Run(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if res.Disk != nil || res.DiskSkipped != state.ServerTestLowSpace || res.CPU == nil {
		t.Fatalf("%+v", res)
	}
}

func TestDiskFailedWithoutDirectory(t *testing.T) {
	tester := New(Options{Dir: filepath.Join(t.TempDir(), "missing"), Free: plenty, Phases: short})
	disk, skip := tester.disk(context.Background())
	if disk != nil || skip != state.ServerTestDiskFailed {
		t.Fatalf("%+v %q", disk, skip)
	}
}

func TestStealDuringTheAllCorePhase(t *testing.T) {
	proc := t.TempDir()
	writeStat(t, proc, "cpu  100 0 0 800 0 0 0 100 0 0\n")
	tester := New(Options{ProcRoot: proc, Phases: short})
	var once sync.Once
	// Move the counters while the all-core phase runs: +1000 jiffies, 250 of them steal.
	go func() {
		time.Sleep(short.CPUSingle + short.CPUAll/2)
		once.Do(func() { writeStat(t, proc, "cpu  600 0 0 1050 0 0 0 350 0 0\n") })
	}()
	res, err := tester.Run(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if res.CPU == nil || res.CPU.StealPct == nil || *res.CPU.StealPct != 25 {
		t.Fatalf("cpu %+v", res.CPU)
	}
}

func TestOneTestAtATimeAndCancel(t *testing.T) {
	tester := New(Options{ProcRoot: t.TempDir(), Phases: Phases{CPUSingle: 5 * time.Second, CPUAll: time.Second, Slice: 100 * time.Millisecond, FileBytes: 1}})
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() {
		_, err := tester.Run(ctx)
		done <- err
	}()
	time.Sleep(100 * time.Millisecond)
	if _, err := tester.Run(context.Background()); !errors.Is(err, ErrBusy) {
		t.Fatalf("second run: %v", err)
	}
	cancel()
	select {
	case err := <-done:
		if err == nil {
			t.Fatal("a cancelled test must not report a result")
		}
	case <-time.After(3 * time.Second):
		t.Fatal("cancel didn't stop the test")
	}
}

func TestSpread(t *testing.T) {
	cases := []struct {
		rates []float64
		want  float64
	}{
		{nil, 0},
		{[]float64{10}, 0},
		// The warm-up slice is left out.
		{[]float64{1, 10, 10, 10, 10}, 0},
		{[]float64{10, 10, 8, 10, 10}, 20},
	}
	for _, c := range cases {
		if got := Spread(c.rates); got != c.want {
			t.Errorf("Spread(%v) = %v, want %v", c.rates, got, c.want)
		}
	}
}

func TestDefaultPhasesStayWithinAMinute(t *testing.T) {
	if DefaultPhases.Total() > time.Minute {
		t.Fatalf("%v", DefaultPhases.Total())
	}
}
