package transfer

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Streams (D170, docs/14 §13.5): one server sends a volume while another
// reads it, and the dashboard keeps only the chunks in between. Both sides
// wait for each other through it: a full window answers 429, and the reader
// asks how far the stream is. The end is never guessed from silence.

// StreamClient is the dashboard side of a stream (controlplane.Client).
type StreamClient interface {
	Client
	CheckTransferChunk(ctx context.Context, id state.TransferID, n int, sha256 state.SHA256Hex) error
	AckTransfer(ctx context.Context, id state.TransferID, next, attempt int) error
	TransferStream(ctx context.Context, id state.TransferID) (*state.TransferStream, error)
}

var _ StreamClient = (*controlplane.Client)(nil)

// ErrStreamDiffers means that a second attempt read something else than was sent
// before, or what arrived isn't what was sent. The stream has to start over.
var ErrStreamDiffers = errors.New("transfer: the data isn't what was sent before")

// Times bounds how long a stream waits; zero values are the defaults.
type Times struct {
	// First is how long the reader waits for the first chunk (15 min).
	First time.Duration
	// Stalled ends a stream in which nothing moved for so long (30 min,
	// longer than an update of the dashboard takes).
	Stalled time.Duration
	// Poll is how often the reader looks for the next chunk (1 s).
	Poll time.Duration
	// Backoff is the first wait after an error (1 s, doubled up to 30 s).
	Backoff time.Duration
}

func (t *Times) defaults() {
	for d, v := range map[*time.Duration]time.Duration{&t.First: 15 * time.Minute, &t.Stalled: 30 * time.Minute, &t.Poll: time.Second, &t.Backoff: time.Second} {
		if *d <= 0 {
			*d = v
		}
	}
}

const maxStreamBackoff = 30 * time.Second

// patience retries what may work later until nothing moved for too long.
type patience struct {
	t     Times
	moved time.Time
}

func (p *patience) do(ctx context.Context, fn func() error) error {
	wait := p.t.Backoff
	for {
		err := fn()
		switch {
		case err == nil:
			return nil
		case ctx.Err() != nil:
			return ctx.Err()
		case !controlplane.IsRetryable(err):
			return err
		case time.Since(p.moved) > p.t.Stalled:
			return fmt.Errorf("transfer: nothing moved for %s: %w", p.t.Stalled, err)
		}
		d := wait
		var api *controlplane.APIError
		if errors.As(err, &api) && api.RetryAfter > 0 {
			d = min(api.RetryAfter, maxStreamBackoff)
		} else {
			wait = min(2*wait, maxStreamBackoff)
		}
		if err := sleep(ctx, d); err != nil {
			return err
		}
	}
}

func sleep(ctx context.Context, d time.Duration) error {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-t.C:
		return nil
	}
}

func answered(err error, status int) bool {
	var api *controlplane.APIError
	return errors.As(err, &api) && api.Status == status
}

// StreamWriter sends what is written to it, in chunks. An attempt after
// another one reads the data again: chunks that are already there aren't sent
// but have to be the same. Errors are sticky.
type StreamWriter struct {
	ctx      context.Context //nolint:containedctx // like Uploader: the stream's context
	c        StreamClient
	id       state.TransferID
	wait     patience
	buf      []byte
	n        int
	next     int // the chunk the dashboard expects
	size     int64
	digest   *Digest
	progress Progress
	err      error
	closed   bool
}

// NewStreamWriter opens a stream for its source.
func NewStreamWriter(ctx context.Context, c StreamClient, target state.TransferTarget, t Times, progress Progress) (*StreamWriter, error) {
	t.defaults()
	w := &StreamWriter{ctx: ctx, c: c, id: target.ID, wait: patience{t: t, moved: time.Now()}, buf: make([]byte, 0, target.ChunkBytes), digest: NewDigest(), progress: progress}
	return w, w.look()
}

// look asks which chunk is next.
func (w *StreamWriter) look() error {
	var s *state.TransferStream
	err := w.wait.do(w.ctx, func() (err error) {
		s, err = w.c.TransferStream(w.ctx, w.id)
		return err
	})
	switch {
	case err != nil:
		return fmt.Errorf("transfer: %w", err)
	case s.State != state.StreamOpen:
		return errors.New("transfer: the other server doesn't read this stream any more")
	case s.Next < w.n:
		return errors.New("transfer: the other server started over")
	}
	w.next = s.Next
	return nil
}

// Write implements io.Writer.
func (w *StreamWriter) Write(p []byte) (int, error) {
	if w.err != nil {
		return 0, w.err
	}
	written := 0
	for len(p) > 0 {
		k := min(cap(w.buf)-len(w.buf), len(p))
		w.buf = append(w.buf, p[:k]...)
		p, written = p[k:], written+k
		if len(w.buf) == cap(w.buf) {
			if err := w.flush(); err != nil {
				return written, err
			}
		}
	}
	return written, nil
}

func (w *StreamWriter) flush() error {
	if len(w.buf) == 0 {
		return nil
	}
	if w.size+int64(len(w.buf)) > state.MaxTransferBytes {
		w.err = fmt.Errorf("transfer: more than %s can't be copied this way", HumanBytes(state.MaxTransferBytes))
		return w.err
	}
	if err := w.send(); err != nil {
		w.err = fmt.Errorf("transfer: sending chunk %d: %w", w.n+1, err)
		return w.err
	}
	w.wait.moved = time.Now()
	w.digest.AddChunk(w.buf)
	w.size += int64(len(w.buf))
	w.n++
	w.buf = w.buf[:0]
	if w.progress != nil {
		w.progress(w.size, 0)
	}
	return nil
}

func (w *StreamWriter) send() error {
	sum := sha256.Sum256(w.buf)
	var err error
	// The dashboard and this side can disagree about the next chunk once,
	// after an answer that got lost.
	for range 3 {
		there := w.n < w.next
		err = w.wait.do(w.ctx, func() error {
			if there {
				return w.c.CheckTransferChunk(w.ctx, w.id, w.n, state.SHA256Hex(hex.EncodeToString(sum[:])))
			}
			return w.c.PutTransferChunk(w.ctx, w.id, w.n, w.buf)
		})
		switch {
		case err == nil:
			w.next = max(w.next, w.n+1)
			return nil
		case there && answered(err, http.StatusUnprocessableEntity):
			return ErrStreamDiffers
		case !answered(err, http.StatusConflict):
			return err
		}
		if err := w.look(); err != nil {
			return err
		}
	}
	return err
}

// Close sends the rest. The stream is complete only once the task succeeded.
func (w *StreamWriter) Close() error {
	if w.closed || w.err != nil {
		return w.err
	}
	w.closed = true
	if err := w.flush(); err != nil {
		return err
	}
	if w.next > w.n {
		w.err = fmt.Errorf("transfer: %w: it was longer", ErrStreamDiffers)
	}
	return w.err
}

// Result returns what was sent (valid after a successful Close).
func (w *StreamWriter) Result() Result {
	return Result{SizeBytes: w.size, Chunks: w.n, SHA256: w.digest.Hex()}
}

// StreamReader reads a stream while it is written. io.EOF comes only after
// the source's task succeeded and everything it sent arrived unchanged.
type StreamReader struct {
	c       StreamClient
	ref     state.TransferStreamRef
	attempt int
	wait    patience
	chunks  chan []byte
	cancel  context.CancelFunc
	// taken counts the chunks that were read to their end.
	taken atomic.Int64
	acked int64

	// of the reading side
	cur  []byte
	held bool
	done bool

	// written before chunks is closed
	err error
	res Result
}

// OpenStream starts reading. A higher attempt than before makes the stream
// start over. ctx bounds the whole stream; Close ends it.
func OpenStream(ctx context.Context, c StreamClient, ref state.TransferStreamRef, attempt int, t Times) (*StreamReader, error) {
	t.defaults()
	r := &StreamReader{c: c, ref: ref, attempt: attempt, wait: patience{t: t, moved: time.Now()}, chunks: make(chan []byte, 1)}
	if err := r.wait.do(ctx, func() error { return c.AckTransfer(ctx, ref.ID, 0, attempt) }); err != nil {
		return nil, fmt.Errorf("transfer: %w", err)
	}
	return r, nil
}

// Start begins to fetch. It is separate, so that preparing the target
// doesn't count as waiting for the first chunk.
func (r *StreamReader) Start(ctx context.Context) {
	ctx, r.cancel = context.WithCancel(ctx)
	r.wait.moved = time.Now()
	go func() {
		defer close(r.chunks)
		if err := r.fetch(ctx); err != nil {
			r.err = fmt.Errorf("transfer: %w", err)
		}
	}()
}

func (r *StreamReader) fetch(ctx context.Context) error {
	digest, size, known := NewDigest(), int64(0), 0
	for n := 0; ; {
		if err := r.ack(ctx); err != nil {
			return err
		}
		if n >= known {
			s, err := r.look(ctx)
			if err != nil {
				return err
			}
			if s.State == state.StreamComplete && n >= *s.Chunks {
				r.res = Result{SizeBytes: size, Chunks: n, SHA256: digest.Hex()}
				if n != *s.Chunks || size != *s.SizeBytes || r.res.SHA256 != string(s.SHA256) {
					return fmt.Errorf("%w: it arrived damaged", ErrStreamDiffers)
				}
				return nil
			}
			if known = s.Next; n >= known {
				limit := r.wait.t.Stalled
				if n == 0 {
					limit = r.wait.t.First
				}
				if time.Since(r.wait.moved) > limit {
					return fmt.Errorf("the other server sent nothing for %s", limit)
				}
				if err := sleep(ctx, r.wait.t.Poll); err != nil {
					return err
				}
				continue
			}
		}
		var chunk []byte
		err := r.wait.do(ctx, func() (err error) {
			chunk, err = r.c.FetchTransferChunk(ctx, r.ref.ID, n, r.ref.ChunkBytes)
			return err
		})
		if answered(err, http.StatusTooEarly) {
			known = n
			if err := sleep(ctx, r.wait.t.Poll); err != nil {
				return err
			}
			continue
		}
		if err != nil {
			return fmt.Errorf("fetching chunk %d: %w", n+1, err)
		}
		if size += int64(len(chunk)); len(chunk) == 0 || size > state.MaxTransferBytes {
			return fmt.Errorf("chunk %d is empty, or the stream is too long", n+1)
		}
		digest.AddChunk(chunk)
		select {
		case r.chunks <- chunk:
		case <-ctx.Done():
			return ctx.Err()
		}
		n++
		// After the reader took it: a slow disk isn't a silent source.
		r.wait.moved = time.Now()
	}
}

func (r *StreamReader) look(ctx context.Context) (s *state.TransferStream, err error) {
	err = r.wait.do(ctx, func() (err error) {
		s, err = r.c.TransferStream(ctx, r.ref.ID)
		return err
	})
	if err == nil && s.State == state.StreamFailed {
		err = errors.New("the other server stopped sending")
	}
	return s, err
}

// ack lets the dashboard delete what was taken. Extracting can't be
// continued after a restart, so nothing before the end is worth keeping.
func (r *StreamReader) ack(ctx context.Context) error {
	taken := r.taken.Load()
	if taken == r.acked {
		return nil
	}
	if err := r.wait.do(ctx, func() error { return r.c.AckTransfer(ctx, r.ref.ID, int(taken), r.attempt) }); err != nil {
		return fmt.Errorf("confirming chunk %d: %w", taken, err)
	}
	r.acked = taken
	return nil
}

// Read implements io.Reader.
func (r *StreamReader) Read(p []byte) (int, error) {
	for len(r.cur) == 0 {
		if r.held {
			r.held = false
			r.taken.Add(1)
		}
		if !r.done {
			var ok bool
			if r.cur, ok = <-r.chunks; ok {
				r.held = true
				continue
			}
			r.done = true
		}
		if r.err != nil {
			return 0, r.err
		}
		return 0, io.EOF
	}
	n := copy(p, r.cur)
	r.cur = r.cur[n:]
	return n, nil
}

// Stop ends a started stream from outside: a blocked Read returns.
func (r *StreamReader) Stop() { r.cancel() }

// Close ends a started stream and waits for its last request.
func (r *StreamReader) Close() {
	r.cancel()
	for range r.chunks { //nolint:revive // until fetch ended
	}
	r.done = true
	r.cur, r.held = nil, false
}

// Result returns what arrived (valid once Read returned io.EOF).
func (r *StreamReader) Result() Result { return r.res }
