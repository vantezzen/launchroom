package buildkitd

import (
	"context"
	"errors"
	"time"
)

// recyclePoll is how often KeepSmall looks at the build slots.
const recyclePoll = 5 * time.Second

// recycleIdle is how long no build or scan ran before buildkitd is started
// anew: a scan follows a build, and a second push often comes right after.
const recycleIdle = time.Minute

// recycleAfter is how many builds one buildkitd runs when they follow each
// other without an idle minute: the same build took 87 s at first and up to
// 196 s later in a row. A restart takes 1 to 6 s.
const recycleAfter = 3

// stopGrace is what buildkitd gets to close its databases.
const stopGrace = 20 * time.Second

// KeepSmall restarts buildkitd once it has been idle after work. It keeps
// the file lists of the last 20 images and folders it read in memory and
// never gives that back: 0.9 GB after five builds and scans of a Laravel
// app, most of it swapped out, which slowed the apps and made the next
// build's file copies 10 times slower. The build cache is on disk and stays.
//
// It holds every slot meanwhile, so a build or scan that starts then waits
// for the new process instead of losing the old one. It returns when ctx ends.
func (m *Manager) KeepSmall(ctx context.Context, slots chan struct{}) {
	m.keepSmall(ctx, slots, recyclePoll, recycleIdle)
}

func (m *Manager) keepSmall(ctx context.Context, slots chan struct{}, poll, idle time.Duration) {
	tick := time.NewTicker(poll)
	defer tick.Stop()
	used, last := false, time.Time{}
	for {
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
		if len(slots) > 0 {
			used, last = true, time.Now()
			continue
		}
		if !used || time.Since(last) < idle {
			continue
		}
		release, ok := takeAll(slots)
		if !ok {
			continue
		}
		err := m.restart(ctx)
		m.builds.Store(0)
		release()
		if err != nil && ctx.Err() == nil {
			m.o.Log.Warn("system buildkitd: restart after builds failed", "err", err)
		}
		used = false
	}
}

// BeforeBuild starts buildkitd anew when recycleAfter builds ran since its
// last start. The caller holds one slot; with another one in use nothing
// happens, and the next build tries again.
func (m *Manager) BeforeBuild(ctx context.Context, slots chan struct{}) {
	if m.builds.Add(1) <= recycleAfter {
		return
	}
	release, ok := take(slots, cap(slots)-1)
	if !ok {
		return
	}
	defer release()
	if err := m.restart(ctx); err != nil && ctx.Err() == nil {
		m.o.Log.Warn("system buildkitd: restart between builds failed", "err", err)
	}
	m.builds.Store(1) // the caller's
}

// takeAll takes every slot, or none when one is in use.
func takeAll(slots chan struct{}) (release func(), ok bool) { return take(slots, cap(slots)) }

func take(slots chan struct{}, n int) (release func(), ok bool) {
	taken := 0
	release = func() {
		for range taken {
			<-slots
		}
	}
	for range n {
		select {
		case slots <- struct{}{}:
			taken++
		default:
			release()
			return nil, false
		}
	}
	return release, true
}

// restart stops and starts the container; builds wait until it answers
// (WaitClient).
func (m *Manager) restart(ctx context.Context) error {
	m.mu.Lock()
	id := m.running
	m.mu.Unlock()
	if id == "" {
		return nil
	}
	start := time.Now()
	stopped := m.o.Docker.StopContainer(ctx, id, stopGrace)
	// Also after a failed stop and while launchroomd ends: Docker doesn't
	// start a stopped container by itself.
	sctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), stopGrace)
	defer cancel()
	if err := errors.Join(stopped, m.o.Docker.StartContainer(sctx, id)); err != nil {
		return err
	}
	m.o.Log.Info("system buildkitd restarted after builds", "tookMs", time.Since(start).Milliseconds())
	return nil
}
