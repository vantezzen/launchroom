package logship

import (
	"context"
	"slices"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Limits of one request.
const (
	maxChunks   = 256 // of a LogBatch
	shipTimeout = 30 * time.Second
	// A dashboard that takes long to answer is busy: then the next request
	// waits for this many times as long as the last one took.
	backOff    = 20
	maxBackOff = 6 // times the usual gap (30 s)
)

// combiner sends the batches of all followers together: a server's
// containers each print a line now and then (their health check), and one
// request per container and line kept the dashboard of a one-core server
// busy (D195).
type combiner struct {
	client Shipper
	// gap is the least time between two requests, however many containers
	// print; wait is how long the first lines after a quiet time wait for
	// those of other containers.
	gap, wait time.Duration

	mu      sync.Mutex
	waiting []*parcel
	timer   *time.Timer
	due     time.Time
	last    time.Time // when the last request started
	took    time.Duration
}

// parcel is one follower's batch on its way; done carries its outcome.
type parcel struct {
	ctx   context.Context
	chunk state.LogChunk
	done  chan error
}

func newCombiner(client Shipper, gap, wait time.Duration) *combiner {
	return &combiner{client: client, gap: gap, wait: wait}
}

// ship hands chunk to the next request and returns its outcome. An urgent one
// (startup output, which someone watches during a rollout, a full batch or
// the last lines) doesn't wait for the gap.
func (c *combiner) ship(ctx context.Context, chunk state.LogChunk, urgent bool) error {
	p := &parcel{ctx: ctx, chunk: chunk, done: make(chan error, 1)}
	c.mu.Lock()
	now := time.Now()
	due := now.Add(c.wait)
	if next := c.last.Add(min(max(c.gap, backOff*c.took), maxBackOff*c.gap)); !urgent && next.After(due) {
		due = next
	}
	c.waiting = append(c.waiting, p)
	if c.timer == nil || due.Before(c.due) {
		if c.timer != nil {
			c.timer.Stop()
		}
		c.due = due
		c.timer = time.AfterFunc(due.Sub(now), c.send)
	}
	c.mu.Unlock()
	select {
	case err := <-p.done:
		return err
	case <-ctx.Done():
		return ctx.Err()
	}
}

// send ships everything that waits, at most batchLines lines per request.
func (c *combiner) send() {
	c.mu.Lock()
	all := c.waiting
	c.waiting, c.timer = nil, nil
	c.last = time.Now()
	c.mu.Unlock()
	// Whoever gave up sends the same chunk again later.
	all = slices.DeleteFunc(all, func(p *parcel) bool { return p.ctx.Err() != nil })
	for len(all) > 0 {
		n, lines := 1, len(all[0].chunk.Lines)
		for n < len(all) && n < maxChunks && lines+len(all[n].chunk.Lines) <= batchLines {
			lines += len(all[n].chunk.Lines)
			n++
		}
		c.request(all[:n])
		all = all[n:]
	}
}

func (c *combiner) request(ps []*parcel) {
	batch := &state.LogBatch{TypeMeta: state.NewTypeMeta(state.KindLogBatch)}
	for _, p := range ps {
		batch.Chunks = append(batch.Chunks, p.chunk)
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ps[0].ctx), shipTimeout)
	start := time.Now()
	err := c.client.ShipLogs(ctx, batch)
	cancel()
	c.mu.Lock()
	c.took = time.Since(start)
	c.mu.Unlock()
	if len(ps) > 1 && err != nil && (!controlplane.IsRetryable(err) || batch.Validate() != nil) {
		// One container's lines must not hold up the others'.
		for _, p := range ps {
			c.request([]*parcel{p})
		}
		return
	}
	for _, p := range ps {
		p.done <- err
	}
}
