package docker

import (
	"context"
	"strings"
	"sync"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Containers on a network storage. While the share doesn't answer, Docker
// blocks every call about a container that is starting or stopping on it,
// inspecting included, and answers for all others. So a list never waits for
// one of them for long, and says which ones didn't answer.

// answerWithin is how long a list waits for one such container. All of them
// are asked at once, and one that didn't answer isn't asked again before
// Docker answered the first call.
const answerWithin = 3 * time.Second

type remoteVolumes struct {
	mu sync.Mutex
	// kinds: whether a storage volume is a network storage, by name.
	kinds map[string]bool
	// silent are the containers with an unanswered inspect.
	silent map[string]bool
}

func (r *remoteVolumes) learn(name string, options map[string]string) {
	s, err := storagevol.ParseOptions(options)
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.kinds == nil {
		r.kinds = map[string]bool{}
	}
	r.kinds[name] = err == nil && s.Kind != state.StorageDisk
}

// remote reports whether a container mounts a network storage. Volumes made
// before launchroomd started are looked up once.
func (e *Engine) remote(ctx context.Context, s container.Summary, looked *bool) bool {
	for _, m := range s.Mounts {
		if m.Type != mount.TypeVolume || !names.ReServiceVolume.MatchString(m.Name) && !names.ReStorageVolume.MatchString(m.Name) {
			continue
		}
		e.remotes.mu.Lock()
		remote, known := e.remotes.kinds[m.Name]
		e.remotes.mu.Unlock()
		if !known && !*looked {
			*looked = true
			_, _ = e.ListVolumes(ctx)
			e.remotes.mu.Lock()
			remote = e.remotes.kinds[m.Name]
			e.remotes.mu.Unlock()
		}
		if remote {
			return true
		}
	}
	return false
}

// inspectRemote inspects a container on a network storage. When Docker
// doesn't answer in time it returns what the list knows, marked NoAnswer.
func (e *Engine) inspectRemote(ctx context.Context, s container.Summary) (Container, error) {
	e.remotes.mu.Lock()
	silent := e.remotes.silent[s.ID]
	e.remotes.mu.Unlock()
	type answer struct {
		c   Container
		err error
	}
	ch := make(chan answer, 1)
	if !silent {
		go func() {
			// Docker keeps the call when launchroomd gives up on it, so it is
			// left to wait instead of being asked again every time.
			c, err := e.inspect(context.WithoutCancel(ctx), s.ID, silentFor)
			ch <- answer{c, err}
			e.remotes.mu.Lock()
			delete(e.remotes.silent, s.ID)
			e.remotes.mu.Unlock()
		}()
		t := time.NewTimer(answerWithin)
		defer t.Stop()
		select {
		case a := <-ch:
			a.c.Remote = true
			return a.c, a.err
		case <-ctx.Done():
			return Container{}, ctx.Err()
		case <-t.C:
			e.remotes.mu.Lock()
			select {
			case a := <-ch:
				e.remotes.mu.Unlock()
				a.c.Remote = true
				return a.c, a.err
			default:
			}
			if e.remotes.silent == nil {
				e.remotes.silent = map[string]bool{}
			}
			e.remotes.silent[s.ID] = true
			e.remotes.mu.Unlock()
		}
	}
	c := fromSummary(s)
	c.Remote, c.NoAnswer = true, true
	return c, nil
}

// silentFor is how long an unanswered inspect is left waiting.
const silentFor = 10 * time.Minute

// IsNameTaken says that a container of this name exists. After a create that timed
// out Docker may have carried it out all the same.
func IsNameTaken(err error) bool {
	return err != nil && strings.Contains(err.Error(), "is already in use by container")
}
