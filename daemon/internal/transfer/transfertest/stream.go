// Package transfertest is the dashboard side of a stream in memory (D170),
// with the rules of App\Actions\Transfers\StoreStreamChunk and
// AcknowledgeStream.
package transfertest

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Dashboard keeps one stream.
type Dashboard struct {
	ChunkBytes int64
	Window     int
	// Before and After run around every request ("put", "check", "fetch",
	// "ack", "look"); an error replaces the answer, so one from After is an
	// answer that got lost.
	Before, After func(op string, n int) error
	// Damage changes a chunk on the way to the target.
	Damage func(n int, chunk []byte) []byte

	mu       sync.Mutex
	chunks   map[int][]byte
	sums     []string
	acked    int
	size     int64
	attempt  int
	Restarts int
	state    state.TransferStreamState
	total    transfer.Result
	// Held is the most chunks that were kept at once.
	Held int
	Sent int
}

var _ transfer.StreamClient = (*Dashboard)(nil)

func status(code int) error { return &controlplane.APIError{Status: code} }

func (d *Dashboard) around(op string, n int, fn func() error) error {
	if d.Before != nil {
		if err := d.Before(op, n); err != nil {
			return err
		}
	}
	d.mu.Lock()
	err := fn()
	d.mu.Unlock()
	if d.After != nil && err == nil {
		err = d.After(op, n)
	}
	return err
}

func (d *Dashboard) open() bool { return d.state == "" || d.state == state.StreamOpen }

func sum(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

// PutTransferChunk implements transfer.StreamClient.
func (d *Dashboard) PutTransferChunk(_ context.Context, _ state.TransferID, n int, data []byte) error {
	return d.around("put", n, func() error {
		switch {
		case !d.open():
			return status(410)
		case n < len(d.sums):
			return d.same(n, sum(data))
		case n > len(d.sums):
			return status(409)
		case len(data) == 0 || int64(len(data)) > d.ChunkBytes || d.size != int64(n)*d.ChunkBytes:
			return status(422)
		case n-d.acked >= d.Window:
			return &controlplane.APIError{Status: 429, RetryAfter: time.Millisecond}
		}
		if d.chunks == nil {
			d.chunks = map[int][]byte{}
		}
		d.chunks[n] = bytes.Clone(data)
		d.sums = append(d.sums, sum(data))
		d.size += int64(len(data))
		d.Sent++
		d.Held = max(d.Held, len(d.chunks))
		return nil
	})
}

func (d *Dashboard) same(n int, s string) error {
	if d.sums[n] != s {
		return status(422)
	}
	return nil
}

// CheckTransferChunk implements transfer.StreamClient.
func (d *Dashboard) CheckTransferChunk(_ context.Context, _ state.TransferID, n int, s state.SHA256Hex) error {
	return d.around("check", n, func() error {
		switch {
		case !d.open():
			return status(410)
		case n >= len(d.sums):
			return status(409)
		}
		return d.same(n, string(s))
	})
}

// FetchTransferChunk implements transfer.StreamClient.
func (d *Dashboard) FetchTransferChunk(_ context.Context, _ state.TransferID, n int, _ int64) (out []byte, err error) {
	err = d.around("fetch", n, func() error {
		switch {
		case d.state == state.StreamFailed || n < d.acked:
			return status(410)
		case n >= len(d.sums) && d.open():
			return status(425)
		case n >= len(d.sums):
			return status(422)
		}
		out = bytes.Clone(d.chunks[n])
		if d.Damage != nil {
			out = d.Damage(n, out)
		}
		return nil
	})
	return out, err
}

// AckTransfer implements transfer.StreamClient.
func (d *Dashboard) AckTransfer(_ context.Context, _ state.TransferID, next, attempt int) error {
	return d.around("ack", next, func() error {
		if d.state == state.StreamFailed {
			return status(410)
		}
		if attempt < d.attempt {
			return status(409)
		}
		if attempt > d.attempt {
			if d.acked > 0 {
				d.chunks, d.sums, d.acked, d.size, d.state = nil, nil, 0, 0, ""
				d.Restarts++
			}
			d.attempt = attempt
		}
		if next > len(d.sums) {
			return status(409)
		}
		for ; d.acked < next; d.acked++ {
			delete(d.chunks, d.acked)
		}
		return nil
	})
}

// TransferStream implements transfer.StreamClient.
func (d *Dashboard) TransferStream(context.Context, state.TransferID) (s *state.TransferStream, err error) {
	err = d.around("look", 0, func() error {
		s = &state.TransferStream{TypeMeta: state.NewTypeMeta(state.KindTransferStream), State: state.StreamOpen, Next: len(d.sums), Acked: d.acked}
		if d.state != "" {
			s.State = d.state
		}
		if s.State == state.StreamComplete {
			s.Chunks, s.SizeBytes, s.SHA256 = &d.total.Chunks, &d.total.SizeBytes, state.SHA256Hex(d.total.SHA256)
		}
		return s.Validate()
	})
	return s, err
}

// Complete is the end of the source's task.
func (d *Dashboard) Complete(r transfer.Result) {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.state, d.total = state.StreamComplete, r
}

// Restarted reports whether a target started over.
func (d *Dashboard) Restarted() bool {
	d.mu.Lock()
	defer d.mu.Unlock()
	return d.Restarts > 0
}

// Fail ends the stream.
func (d *Dashboard) Fail() {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.state = state.StreamFailed
}

// ErrLost is an answer that never came.
var ErrLost = errors.New("connection reset")
