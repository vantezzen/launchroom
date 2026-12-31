package update

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/client"
)

// progress is how far the supervisor got (progress.json next to backup/).
// Docker starts the supervisor again after a power cut or a crash; without
// it the second run would back up files the first one had already replaced,
// and copy a database the new release had already migrated.
type progress struct {
	StartedAt time.Time `json:"startedAt"`
	// Ready: the files are backed up and the database is copied. Until
	// then nothing was changed, and a second run starts over.
	Ready  bool        `json:"ready,omitempty"`
	Saved  []savedFile `json:"saved,omitempty"`
	Dumped bool        `json:"dumped,omitempty"`
	// Failure and RollbackAt are set once the rollback began: a second run
	// goes on with it and never installs again. The database may be half
	// restored at that point.
	Failure         string    `json:"failure,omitempty"`
	MigrationFailed string    `json:"migrationFailed,omitempty"`
	RollbackAt      time.Time `json:"rollbackAt,omitzero"`
	// Status is the outcome, written before the database copy is deleted.
	Status *Status `json:"status,omitempty"`
}

func progressPath(backup string) string { return filepath.Join(filepath.Dir(backup), fileProgress) }

// readProgress returns nil when no earlier run of this update got anywhere.
func readProgress(backup string) (*progress, error) {
	var p progress
	err := readJSON(progressPath(backup), &p)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	return &p, nil
}

func (pr *progress) write(backup string) error { return writeJSON(progressPath(backup), pr) }

// disarm ends Docker's restarts of the supervisor's own container. Should
// it fail, Docker runs the supervisor again, which finds its status and
// tries this again.
func (s *Supervisor) disarm(ctx context.Context) {
	if s.API == nil {
		return
	}
	host, err := os.Hostname()
	if err == nil {
		_, err = s.API.ContainerUpdate(ctx, host, client.ContainerUpdateOptions{
			RestartPolicy: &container.RestartPolicy{Name: container.RestartPolicyDisabled},
		})
	}
	if err != nil {
		s.Log.Warn("could not switch off the supervisor's restarts", "err", err)
	}
}

// supervisorGone reports whether the supervisor is down for good. After a
// restart of the server Docker may start launchroomd first, so it counts as
// gone only when it stays down for grace.
type supervisorGone struct {
	grace time.Duration
	since time.Time
}

func (g *supervisorGone) check(running bool, now time.Time) bool {
	if running {
		g.since = time.Time{}
		return false
	}
	if g.since.IsZero() {
		g.since = now
	}
	return now.Sub(g.since) >= g.grace
}
