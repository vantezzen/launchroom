// Package hibernate owns the hibernation groups of this server (D115,
// docs/24 §4): it stops a group's members after idleAfter without a request
// that counts, starts them again stage by stage when the edge's lr_wake
// module asks for a route (or a change, a task, a schedule or the
// hibernation task needs them), keeps the edge table of the module, checks
// free memory before a wake and persists each group's state, so a restarted
// launchroomd never starts sleeping containers. Like cron schedules (D51)
// it acts on its own clock, also while the dashboard is unreachable.
package hibernate

import (
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Timings (docs/24 §4.3, §6.2, §8.1).
const (
	// Tick is how often groups are checked and the edge's activity is read.
	Tick = 15 * time.Second
	// WakeDeadline bounds a wake; after it the group counts as awake and
	// the usual health rules apply.
	WakeDeadline = 120 * time.Second
	// ManualWait is how long "Hibernate now" waits for in-flight requests.
	ManualWait = 10 * time.Second
	// ScheduleWait is how long a scheduled run waits for the lower stages.
	ScheduleWait = 60 * time.Second
	// LongPoll bounds a wake endpoint call with wait=1.
	LongPoll = 25 * time.Second
	// RefusedRetry is the retryAfter of a refused wake.
	RefusedRetry = 30 * time.Second
	// readyInterval is how often a waking member's readiness is checked.
	readyInterval = 100 * time.Millisecond
	// activityPersist bounds how often activity alone is written.
	activityPersist = time.Minute
	// EdgeGrace is how long the edge may be without the wake handler
	// before launchroomd wakes every asleep group (trigger edge).
	EdgeGrace = time.Minute
	// eventBuffer bounds the undelivered events (oldest dropped).
	eventBuffer = 512
)

// view is what decide needs to know about one group.
type view struct {
	State state.HibernationState
	// Busy: a transition runs (one at a time per group).
	Busy bool
	Hold state.HibernationHold
	// InFlight are requests the edge is answering for the group's routes.
	InFlight     int
	LastActivity time.Time
	AwakeSince   time.Time
	IdleAfter    time.Duration
	// EdgeDown is how long the edge has been without the wake handler.
	EdgeDown time.Duration
	// StrayRunning: an asleep group has a member container running that
	// no wake started (Docker's restart policy after a reboot).
	StrayRunning bool
}

// action is what to do with a group now.
type action int

const (
	doNothing action = iota
	doHibernate
	doWakeEdge
	doRestop
)

// idleSince is when the group's idle clock started: the newest of its last
// request, its wake and launchroomd's own start (the idle clock never
// starts before launchroomd did, docs/24 §4.4).
func idleSince(v view, boot time.Time) time.Time {
	t := boot
	if v.LastActivity.After(t) {
		t = v.LastActivity
	}
	if v.AwakeSince.After(t) {
		t = v.AwakeSince
	}
	return t
}

// decide is the per-tick decision for one group (pure, docs/24 §4.3).
func decide(v view, now, boot time.Time) action {
	if v.Busy {
		return doNothing
	}
	switch v.State {
	case state.HibernationAsleep:
		if v.Hold == state.HoldEdge && v.EdgeDown >= EdgeGrace {
			// Without the wake handler nothing could wake the group:
			// fail open (trigger edge). The grace covers a Caddy that
			// starts after launchroomd (a reboot).
			return doWakeEdge
		}
		if v.StrayRunning {
			return doRestop
		}
	case state.HibernationAwake:
		if v.Hold != "" || v.InFlight > 0 || v.IdleAfter <= 0 {
			return doNothing
		}
		if !now.Before(idleSince(v, boot).Add(v.IdleAfter)) {
			return doHibernate
		}
	}
	return doNothing
}

// hibernatesAt is when an awake group without a hold hibernates (nil
// otherwise, Report.hibernation[].hibernatesAt).
func hibernatesAt(v view, boot time.Time) *time.Time {
	if v.State != state.HibernationAwake || v.Hold != "" || v.IdleAfter <= 0 {
		return nil
	}
	t := idleSince(v, boot).Add(v.IdleAfter).UTC()
	return &t
}

// admission is the wake memory check (docs/24 §8.1): admit when
// available − need ≥ reserve, reserve = max(256 MB, 5 % of MemTotal).
func admission(needMB, availableMB, totalMB int64) bool {
	reserve := max(int64(256), totalMB*5/100)
	return availableMB-needMB >= reserve
}

// bypassesAdmission: wakes that must never leave a service down (docs/24 §8.1).
func bypassesAdmission(t state.HibernationTrigger, force bool) bool {
	return force || t == state.TriggerChange || t == state.TriggerPolicy || t == state.TriggerEdge
}

// memberNeed is a member's expected memory: its usage before it last
// hibernated, else min(its limit, 256 MB).
func memberNeed(lastMB, limitMB int) int64 {
	if lastMB > 0 {
		return int64(lastMB)
	}
	if limitMB > 0 && limitMB < 256 {
		return int64(limitMB)
	}
	return 256
}
