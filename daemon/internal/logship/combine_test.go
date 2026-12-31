package logship

import (
	"context"
	"errors"
	"net/http"
	"slices"
	"strings"
	"sync"
	"testing"
	"testing/synctest"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const otherWl = "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N2"

// recorder notes when requests came and what they carried; it refuses every
// batch with a line that says "bad".
type recorder struct {
	mu    sync.Mutex
	start time.Time
	at    []time.Duration
	got   [][]string
}

func (r *recorder) ShipLogs(_ context.Context, b *state.LogBatch) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	texts := []string{}
	for _, c := range b.Chunks {
		for _, l := range c.Lines {
			texts = append(texts, l.Text)
		}
	}
	if slices.Contains(texts, "bad") {
		return &controlplane.APIError{Status: http.StatusUnprocessableEntity}
	}
	r.at = append(r.at, time.Since(r.start))
	r.got = append(r.got, texts)
	return nil
}

func chunkOf(id, text string) state.LogChunk {
	return state.LogChunk{Source: state.LogSource{Kind: state.LogSourceWorkload, ID: id}, Seq: 1, Lines: []state.LogLine{{Time: time.Now(), Stream: state.StreamStdout, Text: text}}}
}

func TestCombinerSharesRequests(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		r := &recorder{start: time.Now()}
		c := newCombiner(r, 5*time.Second, time.Second)
		var wg sync.WaitGroup
		send := func(after time.Duration, id, text string, urgent bool) {
			wg.Go(func() {
				time.Sleep(after)
				if err := c.ship(t.Context(), chunkOf(id, text), urgent); err != nil {
					t.Errorf("%s: %v", text, err)
				}
			})
		}
		send(0, string(wl), "a", false)
		send(500*time.Millisecond, otherWl, "b", false) // joins a
		send(2*time.Second, string(wl), "c", false)     // waits for the gap
		send(5*time.Second, otherWl, "d", false)        // joins c
		send(8*time.Second, string(wl), "e", true)      // doesn't wait, and takes f along
		send(7*time.Second, otherWl, "f", false)
		wg.Wait()
		var texts []string
		for _, g := range r.got {
			slices.Sort(g)
			texts = append(texts, strings.Join(g, ""))
		}
		if !slices.Equal(texts, []string{"ab", "cd", "ef"}) || !slices.Equal(r.at, []time.Duration{time.Second, 6 * time.Second, 9 * time.Second}) {
			t.Fatalf("requests %v at %v", texts, r.at)
		}
	})
}

func TestCombinerSplitsARefusedRequest(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		r := &recorder{start: time.Now()}
		c := newCombiner(r, 5*time.Second, time.Second)
		var good, bad error
		var wg sync.WaitGroup
		wg.Go(func() { good = c.ship(t.Context(), chunkOf(string(wl), "good"), false) })
		wg.Go(func() { bad = c.ship(t.Context(), chunkOf(otherWl, "bad"), false) })
		wg.Wait()
		var api *controlplane.APIError
		if good != nil || !errors.As(bad, &api) || len(r.got) != 1 {
			t.Fatalf("good %v, bad %v, stored %v", good, bad, r.got)
		}
	})
}

// slow answers after took.
type slow struct {
	recorder
	took time.Duration
}

func (s *slow) ShipLogs(ctx context.Context, b *state.LogBatch) error {
	err := s.recorder.ShipLogs(ctx, b)
	time.Sleep(s.took)
	return err
}

func TestCombinerGivesABusyDashboardTime(t *testing.T) {
	for _, tt := range []struct{ took, next time.Duration }{
		{200 * time.Millisecond, 6 * time.Second}, // the usual gap
		{time.Second, 21 * time.Second},
		{10 * time.Second, 31 * time.Second}, // at most six gaps
	} {
		synctest.Test(t, func(t *testing.T) {
			r := &slow{recorder: recorder{start: time.Now()}, took: tt.took}
			c := newCombiner(r, 5*time.Second, time.Second)
			for _, text := range []string{"a", "b"} {
				if err := c.ship(t.Context(), chunkOf(string(wl), text), false); err != nil {
					t.Fatal(err)
				}
			}
			if want := []time.Duration{time.Second, tt.next}; !slices.Equal(r.at, want) {
				t.Errorf("took %s: requests at %v, want %v", tt.took, r.at, want)
			}
		})
	}
}
