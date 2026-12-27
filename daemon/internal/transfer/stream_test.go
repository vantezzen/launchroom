package transfer_test

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"math/rand/v2"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
	"github.com/vantezzen/launchroom/daemon/internal/transfer/transfertest"
)

const (
	streamID  = state.TransferID("dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R0")
	chunkSize = 1000
)

var fast = transfer.Times{First: 300 * time.Millisecond, Stalled: 300 * time.Millisecond, Poll: time.Millisecond, Backoff: time.Millisecond}

func random(n int) []byte {
	out := make([]byte, n)
	_, _ = rand.NewChaCha8([32]byte{1}).Read(out)
	return out
}

func dashboard() *transfertest.Dashboard {
	return &transfertest.Dashboard{ChunkBytes: chunkSize, Window: 4}
}

// send is the source's task; it completes the stream like the dashboard does.
func send(ctx context.Context, d *transfertest.Dashboard, data []byte, stopAt int) error {
	w, err := transfer.NewStreamWriter(ctx, d, state.TransferTarget{ID: streamID, ChunkBytes: chunkSize, Stream: true}, fast, nil)
	if err != nil {
		return err
	}
	for off := 0; off < len(data); off += 333 {
		if stopAt > 0 && off >= stopAt {
			return errKilled
		}
		if _, err := w.Write(data[off:min(off+333, len(data))]); err != nil {
			return err
		}
	}
	if err := w.Close(); err != nil {
		return err
	}
	d.Complete(w.Result())
	return nil
}

var errKilled = errors.New("launchroomd was stopped")

// receive is the target's task.
func receive(ctx context.Context, d *transfertest.Dashboard, attempt, stopAt int) ([]byte, transfer.Result, error) {
	r, err := transfer.OpenStream(ctx, d, state.TransferStreamRef{ID: streamID, ChunkBytes: chunkSize}, attempt, fast)
	if err != nil {
		return nil, transfer.Result{}, err
	}
	r.Start(ctx)
	defer r.Close()
	if stopAt > 0 {
		_, err := io.CopyN(io.Discard, r, int64(stopAt))
		return nil, transfer.Result{}, errors.Join(err, errKilled)
	}
	got, err := io.ReadAll(r)
	return got, r.Result(), err
}

func both(t *testing.T, d *transfertest.Dashboard, data []byte) (sent, received error) {
	t.Helper()
	var wg sync.WaitGroup
	wg.Go(func() { sent = send(t.Context(), d, data, 0) })
	got, res, err := receive(t.Context(), d, 1, 0)
	wg.Wait()
	if err == nil && (!bytes.Equal(got, data) || res.SizeBytes != int64(len(data)) || res.SHA256 != transfer.FileDigest(data, chunkSize)) {
		t.Fatalf("received %d of %d bytes: %+v", len(got), len(data), res)
	}
	return sent, err
}

func TestStream(t *testing.T) {
	for _, n := range []int{1, chunkSize - 1, chunkSize, chunkSize + 1, 4 * chunkSize, 50*chunkSize + 7} {
		d := dashboard()
		if s, r := both(t, d, random(n)); s != nil || r != nil {
			t.Fatalf("%d bytes: %v, %v", n, s, r)
		}
		if d.Held > d.Window {
			t.Errorf("%d bytes: %d chunks were kept", n, d.Held)
		}
	}
}

// Every request fails once on the way there, or its answer gets lost.
func TestStreamThroughTrouble(t *testing.T) {
	for _, after := range []bool{false, true} {
		d := dashboard()
		var mu sync.Mutex
		seen := map[string]int{}
		trouble := func(op string, n int) error {
			mu.Lock()
			defer mu.Unlock()
			k := fmt.Sprint(op, n)
			seen[k]++
			switch seen[k] {
			case 1:
				return transfertest.ErrLost
			case 2:
				return &controlplane.APIError{Status: 502}
			}
			return nil
		}
		if after {
			d.After = trouble
		} else {
			d.Before = trouble
		}
		if s, r := both(t, d, random(20*chunkSize+1)); s != nil || r != nil {
			t.Fatalf("after=%t: %v, %v", after, s, r)
		}
		if d.Sent != 21 {
			t.Errorf("stored %d chunks", d.Sent)
		}
	}
}

func TestStreamSourceStartsAgain(t *testing.T) {
	data := random(20*chunkSize + 5)
	for _, at := range []int{1, 10 * chunkSize, 60 * 333} {
		d := dashboard()
		type out struct {
			got []byte
			err error
		}
		done := make(chan out, 1)
		go func() {
			got, _, err := receive(t.Context(), d, 1, 0)
			done <- out{got, err}
		}()
		if err := send(t.Context(), d, data, at); !errors.Is(err, errKilled) {
			t.Fatal(err)
		}
		if err := send(t.Context(), d, data, 0); err != nil {
			t.Fatal(err)
		}
		if o := <-done; o.err != nil || !bytes.Equal(o.got, data) || d.Sent != 21 {
			t.Fatalf("stopped at %d: %v, %d chunks sent", at, o.err, d.Sent)
		}
	}
}

func TestStreamSourceReadsSomethingElse(t *testing.T) {
	data := random(3*chunkSize + 10)
	changed := bytes.Clone(data)
	changed[chunkSize+1]++
	for what, second := range map[string][]byte{"changed": changed, "shorter": data[:2*chunkSize]} {
		d := dashboard()
		// Everything was sent, but the task didn't end.
		w, err := transfer.NewStreamWriter(t.Context(), d, state.TransferTarget{ID: streamID, ChunkBytes: chunkSize}, fast, nil)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := w.Write(data); err != nil {
			t.Fatal(err)
		}
		if err := w.Close(); err != nil {
			t.Fatal(err)
		}
		if err := send(t.Context(), d, second, 0); !errors.Is(err, transfer.ErrStreamDiffers) {
			t.Errorf("%s: %v", what, err)
		}
	}
}

func TestStreamTargetStartsAgain(t *testing.T) {
	data := random(20*chunkSize + 5)
	for _, at := range []int{1, 10 * chunkSize, len(data)} {
		d := dashboard()
		sent := make(chan error, 1)
		go func() { sent <- send(t.Context(), d, data, 0) }()
		if _, _, err := receive(t.Context(), d, 1, at); !errors.Is(err, errKilled) {
			t.Fatal(err)
		}
		again := make(chan error, 1)
		received := make(chan struct{})
		go func() {
			// The dashboard ends the export and creates a new one.
			err := <-sent
			for !d.Restarted() {
				select {
				case <-received:
					again <- err
					return
				case <-time.After(time.Millisecond):
				}
			}
			again <- send(t.Context(), d, data, 0)
		}()
		got, _, err := receive(t.Context(), d, 2, 0)
		close(received)
		if err := errors.Join(err, <-again); err != nil || !bytes.Equal(got, data) {
			t.Fatalf("stopped at %d: %v", at, err)
		}
		if _, _, err := receive(t.Context(), d, 1, 0); err == nil {
			t.Error("the first attempt could still read")
		}
	}
}

func TestStreamDamagedOnTheWay(t *testing.T) {
	d := dashboard()
	d.Damage = func(n int, b []byte) []byte {
		if n == 2 {
			b[5] ^= 1
		}
		return b
	}
	if _, err := both(t, d, random(5*chunkSize)); !errors.Is(err, transfer.ErrStreamDiffers) {
		t.Fatalf("%v", err)
	}
}

// Silence is never the end.
func TestStreamEndsOnlyWhenComplete(t *testing.T) {
	d := dashboard()
	w, err := transfer.NewStreamWriter(t.Context(), d, state.TransferTarget{ID: streamID, ChunkBytes: chunkSize}, fast, nil)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := w.Write(random(2 * chunkSize)); err != nil {
		t.Fatal(err)
	}
	if _, _, err := receive(t.Context(), d, 1, 0); err == nil || !strings.Contains(err.Error(), "sent nothing") {
		t.Fatalf("no end: %v", err)
	}
	if _, _, err := receive(t.Context(), dashboard(), 1, 0); err == nil || !strings.Contains(err.Error(), "sent nothing") {
		t.Fatalf("no start: %v", err)
	}
	d.Fail()
	if _, _, err := receive(t.Context(), d, 1, 0); err == nil {
		t.Fatal("read a failed stream")
	}
	// Nobody reads: the window stays full.
	if err := send(t.Context(), dashboard(), random(9*chunkSize), 0); err == nil || !strings.Contains(err.Error(), "nothing moved") {
		t.Fatalf("no reader: %v", err)
	}
}

func TestStreamRefusals(t *testing.T) {
	for _, code := range []int{401, 403, 404, 410} {
		calls := 0
		d := dashboard()
		d.Before = func(op string, _ int) error {
			if op == "put" || op == "fetch" {
				calls++
				return &controlplane.APIError{Status: code}
			}
			return nil
		}
		if err := send(t.Context(), d, random(10), 0); err == nil || calls != 1 {
			t.Errorf("%d: %v after %d calls", code, err, calls)
		}
	}
}

func TestStreamCancelled(t *testing.T) {
	ctx, cancel := context.WithCancel(t.Context())
	time.AfterFunc(50*time.Millisecond, cancel)
	if _, _, err := receive(ctx, dashboard(), 1, 0); !errors.Is(err, context.Canceled) {
		t.Fatalf("%v", err)
	}
}
