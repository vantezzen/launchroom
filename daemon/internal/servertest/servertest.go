// Package servertest runs the server_test task ("Test this server", D168):
// about a minute of CPU and disk measurements in Go code, no external tools
// and no containers.
//
//   - CPU: DEFLATE compression of a fixed, generated input, first on one
//     core, then on every usable core at once (UsableCores: affinity and
//     cgroup quota; one goroutine per core, each locked to its thread). The rate is MB of input per second. /proc/stat is
//     read around the all-core phase for the steal during the run.
//   - Disk, on the filesystem of the data directory: a sequential write of
//     up to 256 MiB including the final fsync, a sequential read and 4 KiB
//     random reads past the page cache (O_DIRECT, Linux), and the latency of
//     a 4 KiB write plus fsync. The test files are removed afterwards, also
//     on cancel.
//
// Every phase stops at its own time limit, so the whole test takes at most
// Phases.Total(); one test runs at a time per process.
package servertest

import (
	"compress/flate"
	"context"
	"errors"
	"io"
	"log/slog"
	"math/rand/v2"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"sync"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/metrics"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// ErrBusy is returned while another test runs.
var ErrBusy = errors.New("a server test is already running on this server")

// Phases are the time limits and sizes (tests shorten them).
type Phases struct {
	CPUSingle, CPUAll   time.Duration
	Write, Read, Random time.Duration
	Fsync               time.Duration
	// FileBytes is the largest sequential test file.
	FileBytes int64
	// Slice is the length of one single-core slice for the spread.
	Slice time.Duration
}

// DefaultPhases add up to 55 s.
var DefaultPhases = Phases{
	CPUSingle: 8 * time.Second, CPUAll: 8 * time.Second,
	Write: 15 * time.Second, Read: 10 * time.Second, Random: 8 * time.Second,
	Fsync:     6 * time.Second,
	FileBytes: 256 << 20,
	Slice:     500 * time.Millisecond,
}

// Total is the longest a test with these phases takes, without setup.
func (p Phases) Total() time.Duration {
	return p.CPUSingle + p.CPUAll + p.Write + p.Read + p.Random + p.Fsync
}

const (
	// minFileBytes: below this a sequential rate means little.
	minFileBytes = 32 << 20
	// spareBytes is the free space the disk part leaves untouched.
	spareBytes = 1 << 30
	blockBytes = 1 << 20
	pageBytes  = 4096
	maxFsyncs  = 2000
	maxCores   = 1024
	inputBytes = 256 << 10
)

// Options configures a Tester.
type Options struct {
	// Dir is where the test files go (launchroomd's data directory).
	Dir string
	// ProcRoot is /proc (tests use a fake tree).
	ProcRoot string
	// CgroupRoot is /sys/fs/cgroup (tests use a fake tree).
	CgroupRoot string
	// Affinity is the CPU count of the affinity mask (0: runtime.NumCPU,
	// which reads it at start).
	Affinity int
	// Free returns the free bytes of Dir's filesystem (ok=false: unknown,
	// the disk part is skipped).
	Free   func(dir string) (int64, bool)
	Phases Phases
	Now    func() time.Time
	Log    *slog.Logger
}

// Tester runs server tests one at a time.
type Tester struct {
	o  Options
	mu sync.Mutex
}

// New returns a Tester.
func New(o Options) *Tester {
	if o.ProcRoot == "" {
		o.ProcRoot = "/proc"
	}
	if o.CgroupRoot == "" {
		o.CgroupRoot = "/sys/fs/cgroup"
	}
	if o.Affinity <= 0 {
		o.Affinity = runtime.NumCPU()
	}
	if o.Phases == (Phases{}) {
		o.Phases = DefaultPhases
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	return &Tester{o: o}
}

// Handler returns the server_test task handler.
func (t *Tester) Handler() func(context.Context, state.Task) (state.TaskResults, error) {
	return func(ctx context.Context, _ state.Task) (state.TaskResults, error) {
		res, err := t.Run(ctx)
		if err != nil {
			return state.TaskResults{}, err
		}
		return state.TaskResults{ServerTest: res}, nil
	}
}

// Run measures CPU, then disk.
func (t *Tester) Run(ctx context.Context) (*state.ServerTestResult, error) {
	if !t.mu.TryLock() {
		return nil, ErrBusy
	}
	defer t.mu.Unlock()
	start := t.o.Now()
	res := &state.ServerTestResult{StartedAt: start.UTC().Truncate(time.Second), Arch: runtime.GOARCH}
	res.CPU = t.cpu(ctx)
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	res.Disk, res.DiskSkipped = t.disk(ctx)
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	res.DurationMs = t.o.Now().Sub(start).Milliseconds()
	t.o.Log.Info("server test finished", "durationMs", res.DurationMs, "diskSkipped", res.DiskSkipped)
	return res, nil
}

// ---- CPU ----

// input is the compression input: words from a small vocabulary in a
// pseudo-random order with a fixed seed, so every server compresses the
// same bytes (roughly 3:1, like text and JSON).
var input = sync.OnceValue(func() []byte {
	words := []string{"launchroom ", "server ", "deploy ", "request ", "200 ", "GET ", "/api/v1/", "user_id=", "{\"ok\":true} ", "cache ", "\n"}
	r := rand.New(rand.NewPCG(168, 2026)) //nolint:gosec // deterministic test input, not a secret
	b := make([]byte, 0, inputBytes+16)
	for len(b) < inputBytes {
		b = append(b, words[r.IntN(len(words))]...)
		if r.IntN(4) == 0 {
			b = append(b, byte('a'+r.IntN(26)), byte('0'+r.IntN(10)))
		}
	}
	return b[:inputBytes]
})

// compressor compresses input over and over.
type compressor struct{ w *flate.Writer }

func newCompressor() *compressor {
	w, _ := flate.NewWriter(io.Discard, flate.DefaultCompression) // the level is valid
	return &compressor{w: w}
}

// once compresses input one time and returns its size.
func (c *compressor) once() int64 {
	in := input()
	c.w.Reset(io.Discard)
	_, _ = c.w.Write(in) // io.Discard doesn't fail
	_ = c.w.Close()
	return int64(len(in))
}

func (t *Tester) cpu(ctx context.Context) *state.ServerTestCPU {
	single, parts := t.singleCore(ctx)
	if ctx.Err() != nil || single <= 0 {
		return nil
	}
	cores := UsableCores(t.o.Affinity, t.o.ProcRoot, t.o.CgroupRoot)
	before, okBefore := t.cpuTimes()
	all := t.allCores(ctx, cores)
	after, okAfter := t.cpuTimes()
	if ctx.Err() != nil || all <= 0 {
		return nil
	}
	out := &state.ServerTestCPU{Cores: cores, SingleMBps: round(single, 10), AllMBps: round(all, 10), SingleSpreadPct: round(Spread(parts), 10)}
	if okBefore && okAfter {
		if sh, ok := after.Since(before); ok {
			v := round(sh.Steal, 10)
			out.StealPct = &v
		}
	}
	return out
}

// singleCore returns the one-core rate (MB/s) and the rate of each slice.
func (t *Tester) singleCore(ctx context.Context) (float64, []float64) {
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()
	c := newCompressor()
	c.once() // warm up
	slice := t.o.Phases.Slice
	var rates []float64
	var total int64
	start := time.Now()
	end := start.Add(t.o.Phases.CPUSingle)
	for sliceStart := start; sliceStart.Before(end) && ctx.Err() == nil; {
		var n int64
		sliceEnd := earlier(sliceStart.Add(slice), end)
		for time.Now().Before(sliceEnd) {
			n += c.once()
		}
		now := time.Now()
		if secs := now.Sub(sliceStart).Seconds(); secs > 0 {
			rates = append(rates, float64(n)/secs/1e6)
		}
		total += n
		sliceStart = now
	}
	secs := time.Since(start).Seconds()
	if secs <= 0 {
		return 0, nil
	}
	return float64(total) / secs / 1e6, rates
}

// allCores runs one compressor per core and returns the combined rate.
func (t *Tester) allCores(ctx context.Context, cores int) float64 {
	var total atomic.Int64
	var wg sync.WaitGroup
	start := time.Now()
	end := start.Add(t.o.Phases.CPUAll)
	for range cores {
		wg.Go(func() {
			runtime.LockOSThread()
			defer runtime.UnlockOSThread()
			c := newCompressor()
			var n int64
			for ctx.Err() == nil && time.Now().Before(end) {
				n += c.once()
			}
			total.Add(n)
		})
	}
	wg.Wait()
	secs := time.Since(start).Seconds()
	if secs <= 0 {
		return 0
	}
	return float64(total.Load()) / secs / 1e6
}

func (t *Tester) cpuTimes() (metrics.CPUTimes, bool) {
	data, err := os.ReadFile(filepath.Join(t.o.ProcRoot, "stat"))
	if err != nil {
		return metrics.CPUTimes{}, false
	}
	return metrics.ParseCPUTimes(data)
}

// Spread is how far the slowest slice fell below the median, in percent of
// the median (the first slice, a warm-up, is left out when there are more
// than two).
func Spread(rates []float64) float64 {
	if len(rates) > 2 {
		rates = rates[1:]
	}
	if len(rates) == 0 {
		return 0
	}
	s := slices.Clone(rates)
	slices.Sort(s)
	med := s[len(s)/2]
	if med <= 0 {
		return 0
	}
	return min(100, max(0, (med-s[0])/med*100))
}

// ---- helpers ----

func round(v, digits float64) float64 {
	return float64(int64(v*digits+0.5)) / digits
}

func earlier(a, b time.Time) time.Time {
	if a.Before(b) {
		return a
	}
	return b
}
