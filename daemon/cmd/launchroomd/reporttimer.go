package main

import (
	"context"
	"encoding/json"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	// minReportGap is the shortest time between two reports.
	minReportGap = time.Second
	// laterReport is how long a change that only refreshes what the
	// dashboard shows waits for another report to carry it. A report costs
	// the dashboard half a second of CPU on a small server.
	laterReport = 5 * time.Second
)

// reportTimer decides when the next report goes out: at once after now, and
// within laterReport after later. Every report is a full snapshot, so one
// sent in between carries what was waiting.
type reportTimer struct {
	nowC, laterC chan struct{}
	last         time.Time
}

func newReportTimer() *reportTimer {
	return &reportTimer{nowC: make(chan struct{}, 1), laterC: make(chan struct{}, 1)}
}

func (t *reportTimer) now()   { notify(t.nowC) }
func (t *reportTimer) later() { notify(t.laterC) }

// wait blocks until a report is due (false: ctx ended).
func (t *reportTimer) wait(ctx context.Context) bool {
	var due <-chan time.Time
	for kicked := false; !kicked; {
		select {
		case <-ctx.Done():
			return false
		case <-t.laterC:
			if due == nil {
				due = time.After(laterReport)
			}
		case <-due:
			kicked = true
		case <-t.nowC:
			kicked = true
		}
	}
	if sleep(ctx, minReportGap-time.Since(t.last)) != nil {
		return false
	}
	// The report is built after this, so it carries what was asked for meanwhile.
	for _, c := range []chan struct{}{t.nowC, t.laterC} {
		select {
		case <-c:
		default:
		}
	}
	t.last = time.Now()
	return true
}

// passFingerprint tells whether two reconcile passes found the same: their
// results as text, without the times and counters that differ every time.
func passFingerprint(err error, version int64, workloads []state.WorkloadStatus, ingress *state.IngressStatus, deletions []state.VolumeDeletionResult) string {
	same := make([]state.WorkloadStatus, len(workloads))
	for i, w := range workloads {
		w.ObservedAt = time.Time{}
		if w.Health != nil {
			h := *w.Health
			h.LastCheckedAt, h.Attempts, h.ConsecutiveFailures = nil, 0, 0
			w.Health = &h
		}
		same[i] = w
	}
	failure := ""
	if err != nil {
		failure = err.Error()
	}
	b, jerr := json.Marshal([]any{failure, version, same, ingress, deletions})
	if jerr != nil {
		return time.Now().String() // never the same: report at once
	}
	return string(b)
}
