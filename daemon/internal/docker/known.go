package docker

import (
	"context"
	"slices"
	"sync"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/names"
)

// knownFor is how long launchroomd remembers which containers exist. With the
// containerd image store Docker reads the image of every container it lists:
// about 14 ms of CPU each on a small server, up to a second per list, and
// launchroomd listed every few seconds (D189). Inspecting one takes 1 ms.
// Containers with launchroom's labels are created by this process, which
// forgets the list then; the limit covers everything else.
const knownFor = time.Minute

// known remembers a container list. Only ids and labels may be read from it:
// everything else changes while a container lives.
type known struct {
	mu    sync.Mutex
	gen   uint64
	at    time.Time
	items []container.Summary
}

// get returns the remembered list, or false and the generation to put with.
func (k *known) get() ([]container.Summary, uint64, bool) {
	k.mu.Lock()
	defer k.mu.Unlock()
	return k.items, k.gen, !k.at.IsZero() && time.Since(k.at) < knownFor
}

// put remembers a list asked for at gen, unless it was outdated since.
func (k *known) put(gen uint64, items []container.Summary) {
	k.mu.Lock()
	defer k.mu.Unlock()
	if gen == k.gen {
		k.items, k.at = items, time.Now()
	}
}

func (k *known) forget() {
	k.mu.Lock()
	defer k.mu.Unlock()
	k.gen++
	k.items, k.at = nil, time.Time{}
}

// managed returns the managed containers with the labels. A workload that
// isn't remembered is asked for again: someone wants that very container, and
// something else may have created it (a repair by launchroom doctor).
func (e *Engine) managed(ctx context.Context, labels map[string]string) ([]container.Summary, error) {
	items, gen, ok := e.known.get()
	if wl := labels[names.LabelWorkload]; ok && wl != "" {
		ok = slices.ContainsFunc(items, func(s container.Summary) bool { return s.Labels[names.LabelWorkload] == wl })
	}
	if !ok {
		lctx, cancel := e.call(ctx)
		res, err := e.api.ContainerList(lctx, client.ContainerListOptions{All: true, Filters: e.managedFilter(nil)})
		cancel()
		if err != nil {
			return nil, wrap("list containers", err)
		}
		items = res.Items
		// Archive helpers and containers on a network storage are reported
		// from the list itself, so it has to be a new one each time.
		looked := false
		if !slices.ContainsFunc(items, func(s container.Summary) bool { return archiveHelper(s.Labels) || e.remote(ctx, s, &looked) }) {
			e.known.put(gen, items)
		}
	}
	if len(labels) == 0 {
		return items, nil
	}
	var out []container.Summary
	for _, s := range items {
		if hasLabels(s.Labels, labels) {
			out = append(out, s)
		}
	}
	return out, nil
}

func hasLabels(have, want map[string]string) bool {
	for k, v := range want {
		if got, ok := have[k]; !ok || got != v {
			return false
		}
	}
	return true
}
