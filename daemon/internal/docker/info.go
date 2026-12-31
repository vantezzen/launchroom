package docker

import (
	"context"
	"sync"
	"time"

	"github.com/moby/moby/api/types/system"
	"github.com/moby/moby/client"
)

// infoFor is how long Docker's info is remembered. launchroomd reads facts
// from it that only change when Docker is updated or restarted, and every
// report asked again (12 ms of CPU on a small server).
const infoFor = 10 * time.Minute

type rememberedInfo struct {
	mu   sync.Mutex
	at   time.Time
	info system.Info
}

// knownInfo is Docker's info, at most infoFor old.
func (e *Engine) knownInfo(ctx context.Context) (system.Info, error) {
	e.info.mu.Lock()
	info, at := e.info.info, e.info.at
	e.info.mu.Unlock()
	if !at.IsZero() && time.Since(at) < infoFor {
		return info, nil
	}
	return e.askInfo(ctx)
}

// askInfo asks Docker and remembers the answer.
func (e *Engine) askInfo(ctx context.Context) (system.Info, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	res, err := e.api.Info(ctx, client.InfoOptions{})
	if err != nil {
		return system.Info{}, wrap("info", err)
	}
	e.info.mu.Lock()
	e.info.info, e.info.at = res.Info, time.Now()
	e.info.mu.Unlock()
	return res.Info, nil
}
