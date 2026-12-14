package objectcopy

import (
	"context"
	"io"
	"sync"
	"time"
)

// Limiter caps the bytes per second readers wrapped by it deliver, shared
// by every reader of one limiter (a token bucket holding one second).
type Limiter struct {
	rate float64
	now  func() time.Time

	mu     sync.Mutex
	tokens float64
	last   time.Time
}

// NewLimiter returns a limiter of bytesPerSecond (≤ 0: nil, unlimited).
func NewLimiter(bytesPerSecond int64, now func() time.Time) *Limiter {
	if bytesPerSecond <= 0 {
		return nil
	}
	if now == nil {
		now = time.Now
	}
	return &Limiter{rate: float64(bytesPerSecond), now: now, tokens: float64(bytesPerSecond), last: now()}
}

// wait blocks until n bytes may pass.
func (l *Limiter) wait(ctx context.Context, n int) error {
	for {
		l.mu.Lock()
		now := l.now()
		l.tokens = min(l.rate, l.tokens+now.Sub(l.last).Seconds()*l.rate)
		l.last = now
		need := float64(n)
		if l.tokens >= need || l.tokens >= l.rate {
			l.tokens -= need
			l.mu.Unlock()
			return nil
		}
		delay := time.Duration((need - l.tokens) / l.rate * float64(time.Second))
		l.mu.Unlock()
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(min(delay, time.Second)):
		}
	}
}

// Reader wraps r so it delivers no faster than the limiter allows (nil
// limiter: r itself).
func (l *Limiter) Reader(ctx context.Context, r io.Reader) io.Reader {
	if l == nil {
		return r
	}
	return &limitedReader{ctx: ctx, r: r, l: l}
}

type limitedReader struct {
	ctx context.Context
	r   io.Reader
	l   *Limiter
}

func (lr *limitedReader) Read(b []byte) (int, error) {
	// Small reads keep the bucket fair between concurrent copies.
	if len(b) > 256<<10 {
		b = b[:256<<10]
	}
	n, err := lr.r.Read(b)
	if n > 0 {
		if werr := lr.l.wait(lr.ctx, n); werr != nil {
			return n, werr
		}
	}
	return n, err
}
