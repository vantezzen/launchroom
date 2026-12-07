package objectcopy

import (
	"context"
	"strconv"
	"sync"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// Progress phases of object copies (ProgressLine.Phase, op "object_copy").
const (
	PhaseListing  = "listing"
	PhaseCopying  = "copying"
	PhaseScanning = "scanning"
	PhaseDone     = "done"
	progressOp    = "object_copy"
)

// progress emits ::progress:: lines: at every phase change and every
// ProgressGap while counters move.
type progress struct {
	ctx   context.Context
	logf  Logf
	now   func() time.Time
	start time.Time

	objects, bytes atomic.Int64

	mu           sync.Mutex
	phase        string
	totalObjects int64
	totalBytes   int64
	last         backup.ProgressLine
	stopc, donec chan struct{}
}

func newProgress(ctx context.Context, o Options, logf Logf) *progress {
	p := &progress{ctx: ctx, logf: logf, now: o.Now, start: o.Now(), stopc: make(chan struct{}), donec: make(chan struct{})}
	go func() {
		defer close(p.donec)
		t := time.NewTicker(o.ProgressGap)
		defer t.Stop()
		for {
			select {
			case <-p.stopc:
				return
			case <-ctx.Done():
				return
			case <-t.C:
				p.emit(false)
			}
		}
	}()
	return p
}

func (p *progress) stop() {
	select {
	case <-p.stopc:
	default:
		close(p.stopc)
	}
	<-p.donec
}

// set switches phase and totals, resets the counters and logs at once.
func (p *progress) set(phase string, totalObjects, totalBytes int64) {
	p.mu.Lock()
	p.phase, p.totalObjects, p.totalBytes = phase, totalObjects, totalBytes
	p.mu.Unlock()
	p.objects.Store(0)
	p.bytes.Store(0)
	p.emit(true)
}

func (p *progress) add(objects, bytes int64) {
	p.objects.Add(objects)
	p.bytes.Add(bytes)
}

func (p *progress) emit(force bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.phase == "" {
		return
	}
	line := backup.ProgressLine{Op: progressOp, Phase: p.phase, Objects: p.objects.Load(), TotalObjects: p.totalObjects, Bytes: p.bytes.Load(), TotalBytes: p.totalBytes}
	cmp := line
	if !force && cmp == p.last {
		return
	}
	p.last = cmp
	line.ElapsedMs = p.now().Sub(p.start).Milliseconds()
	p.logf("%s", backup.ProgressText(line))
	tasks.SetProgress(p.ctx, summary(line))
}

func (p *progress) done(r *state.ObjectCopyResult) {
	p.stop()
	p.mu.Lock()
	p.phase = PhaseDone
	p.mu.Unlock()
	p.objects.Store(r.Copied)
	p.bytes.Store(r.CopiedBytes)
	p.emit(true)
}

func summary(l backup.ProgressLine) string {
	switch l.Phase {
	case PhaseListing:
		return "Listing the files: " + itoa(l.Objects) + " so far"
	case PhaseCopying:
		if l.TotalObjects > 0 {
			return "Copying files: " + itoa(l.Objects) + " of " + itoa(l.TotalObjects) + ", " + humanBytes(l.Bytes)
		}
		return "Copying files: " + itoa(l.Objects) + ", " + humanBytes(l.Bytes)
	case PhaseScanning:
		return "Looking for file links in the database"
	}
	return "Done"
}

func itoa(n int64) string { return strconv.FormatInt(n, 10) }
