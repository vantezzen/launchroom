package servertest

import (
	"context"
	"crypto/rand"
	"errors"
	"io"
	"math"
	mrand "math/rand/v2"
	"os"
	"path/filepath"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// disk measures the data directory's filesystem; the files are removed
// afterwards.
func (t *Tester) disk(ctx context.Context) (*state.ServerTestDisk, state.ServerTestSkip) {
	size, ok := t.fileBytes()
	if !ok {
		return nil, state.ServerTestLowSpace
	}
	dir, err := os.MkdirTemp(t.o.Dir, "server-test-")
	if err != nil {
		t.o.Log.Warn("server test: no test directory", "err", err)
		return nil, state.ServerTestDiskFailed
	}
	defer func() { _ = os.RemoveAll(dir) }()
	path := filepath.Join(dir, "seq")
	written, write, err := t.seqWrite(ctx, path, size)
	if err != nil {
		t.o.Log.Warn("server test: write failed", "err", err)
		return nil, state.ServerTestDiskFailed
	}
	out := &state.ServerTestDisk{WriteMBps: write}
	if ctx.Err() != nil {
		return out, ""
	}
	out.ReadMBps, out.RandomReadIops = t.directReads(ctx, path, written)
	if ctx.Err() != nil {
		return out, ""
	}
	out.FsyncP50Ms, out.FsyncP99Ms = t.fsyncLatency(ctx, filepath.Join(dir, "sync"))
	return out, ""
}

// Disk runs only the disk part in dir (a storage, D170).
func Disk(ctx context.Context, dir string, free func(string) (int64, bool), phases Phases) (*state.ServerTestDisk, state.ServerTestSkip) {
	return New(Options{Dir: dir, Free: free, Phases: phases}).disk(ctx)
}

// fileBytes is the sequential file's size: at most Phases.FileBytes and a
// tenth of the free space above spareBytes; ok=false below minFileBytes.
func (t *Tester) fileBytes() (int64, bool) {
	if t.o.Free == nil || t.o.Dir == "" {
		return 0, false
	}
	free, ok := t.o.Free(t.o.Dir)
	if !ok {
		return 0, false
	}
	size := min(t.o.Phases.FileBytes, (free-spareBytes)/10)
	size -= size % blockBytes
	return size, size >= min(minFileBytes, t.o.Phases.FileBytes)
}

// seqWrite writes up to size bytes of random data in 1 MiB blocks and
// fsyncs; the rate includes the fsync. It returns the bytes written.
func (t *Tester) seqWrite(ctx context.Context, path string, size int64) (int64, *float64, error) {
	f, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600) //nolint:gosec // our own temp dir
	if err != nil {
		return 0, nil, err
	}
	defer func() { _ = f.Close() }()
	block := make([]byte, blockBytes)
	_, _ = rand.Read(block) // incompressible, so compressing filesystems can't shortcut
	start := time.Now()
	end := start.Add(t.o.Phases.Write)
	var n int64
	for n < size && ctx.Err() == nil && time.Now().Before(end) {
		w, err := f.Write(block)
		n += int64(w)
		if err != nil {
			return n, nil, err
		}
	}
	if err := f.Sync(); err != nil {
		return n, nil, err
	}
	secs := time.Since(start).Seconds()
	if n == 0 || secs <= 0 {
		return n, nil, errors.New("nothing written")
	}
	return n, ptr(round(float64(n)/secs/1e6, 10)), nil
}

// directReads reads the file sequentially, then 4 KiB pages at random
// offsets, both past the page cache. nil where O_DIRECT isn't available.
func (t *Tester) directReads(ctx context.Context, path string, size int64) (seq, iops *float64) {
	f, buf, release, err := openDirect(path, blockBytes)
	if err != nil {
		t.o.Log.Info("server test: no direct reads", "err", err)
		return nil, nil
	}
	defer release()
	defer func() { _ = f.Close() }()

	start := time.Now()
	end := start.Add(t.o.Phases.Read)
	var n int64
	for ctx.Err() == nil && time.Now().Before(end) {
		r, err := f.ReadAt(buf, n)
		n += int64(r)
		if errors.Is(err, io.EOF) || n >= size {
			break
		}
		if err != nil {
			return nil, nil
		}
	}
	if secs := time.Since(start).Seconds(); n > 0 && secs > 0 {
		seq = ptr(round(float64(n)/secs/1e6, 10))
	}

	pages := size / pageBytes
	if pages < 1 || ctx.Err() != nil {
		return seq, nil
	}
	page := buf[:pageBytes]
	r := mrand.New(mrand.NewPCG(uint64(time.Now().UnixNano()), 168)) //nolint:gosec // offsets, not secrets
	start = time.Now()
	end = start.Add(t.o.Phases.Random)
	ops := 0
	for ctx.Err() == nil && time.Now().Before(end) {
		if _, err := f.ReadAt(page, r.Int64N(pages)*pageBytes); err != nil && !errors.Is(err, io.EOF) {
			return seq, nil
		}
		ops++
	}
	if secs := time.Since(start).Seconds(); ops > 0 && secs > 0 {
		iops = ptr(math.Round(float64(ops) / secs))
	}
	return seq, iops
}

// fsyncLatency writes 4 KiB and fsyncs, over and over, and returns the
// median and 99th percentile in milliseconds.
func (t *Tester) fsyncLatency(ctx context.Context, path string) (p50, p99 *float64) {
	f, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600) //nolint:gosec // our own temp dir
	if err != nil {
		return nil, nil
	}
	defer func() { _ = f.Close() }()
	page := make([]byte, pageBytes)
	_, _ = rand.Read(page)
	end := time.Now().Add(t.o.Phases.Fsync)
	var lat []float64
	for i := 0; i < maxFsyncs && ctx.Err() == nil && time.Now().Before(end); i++ {
		start := time.Now()
		if _, err := f.WriteAt(page, int64(i%256)*pageBytes); err != nil {
			return nil, nil
		}
		if err := f.Sync(); err != nil {
			return nil, nil
		}
		lat = append(lat, float64(time.Since(start).Microseconds())/1000)
	}
	if len(lat) == 0 {
		return nil, nil
	}
	slices.Sort(lat)
	return ptr(round(percentile(lat, 0.5), 100)), ptr(round(percentile(lat, 0.99), 100))
}

// percentile of sorted values (nearest rank).
func percentile(sorted []float64, q float64) float64 {
	i := int(math.Ceil(q*float64(len(sorted)))) - 1
	return sorted[min(max(i, 0), len(sorted)-1)]
}

func ptr(v float64) *float64 { return &v }
