package tasks

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"sort"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// maxJournalEntries bounds the journal: tasks are only remembered until
// their deadline, so this is far above anything a server runs at once.
const maxJournalEntries = 4096

// Journal remembers which task attempts this server started, until their
// deadline, across restarts (<data>/tasks-started.json). The runner never
// starts the same (task id, attempt) twice: a replayed lease, or the same
// attempt handed out again, is refused (docs/03 §7.1, protocol/SIGNING.md
// §5). A new attempt of a task (a re-lease after a release or an expired
// lease) has a new number and runs. Safe for concurrent use; one journal is
// shared by all runners of a process.
type Journal struct {
	path string
	now  func() time.Time

	mu      sync.Mutex
	started map[journalKey]time.Time // → deadline
}

type journalKey struct {
	Task    state.TaskID
	Attempt int
}

type journalEntry struct {
	Task     state.TaskID `json:"task"`
	Attempt  int          `json:"attempt"`
	Deadline time.Time    `json:"deadline"`
}

type journalFile struct {
	Started []journalEntry `json:"started"`
}

// OpenJournal reads the journal at path (missing: empty). An unreadable or
// corrupt file is an error: the caller decides whether to start without it.
// An empty path keeps the journal in memory only (tests).
func OpenJournal(path string, now func() time.Time) (*Journal, error) {
	if now == nil {
		now = time.Now
	}
	j := &Journal{path: path, now: now, started: map[journalKey]time.Time{}}
	if path == "" {
		return j, nil
	}
	data, err := os.ReadFile(path) //nolint:gosec // launchroomd's own data dir, not user input
	if errors.Is(err, fs.ErrNotExist) {
		return j, nil
	}
	if err != nil {
		return nil, fmt.Errorf("tasks: read journal: %w", err)
	}
	var f journalFile
	if err := json.Unmarshal(data, &f); err != nil {
		return nil, fmt.Errorf("tasks: journal %s: %w", path, err)
	}
	for _, e := range f.Started {
		if e.Task.Validate() == nil && e.Attempt > 0 {
			j.started[journalKey{e.Task, e.Attempt}] = e.Deadline
		}
	}
	return j, nil
}

// Start records that t's attempt starts now. It fails when the attempt was
// already started (and its deadline has not passed) or when the record
// can't be persisted: the task must then not run (fail closed).
func (j *Journal) Start(t state.Task) error {
	j.mu.Lock()
	defer j.mu.Unlock()
	now := j.now()
	for k, deadline := range j.started {
		if now.After(deadline) {
			delete(j.started, k)
		}
	}
	k := journalKey{t.ID, t.Attempt}
	if _, seen := j.started[k]; seen {
		return fmt.Errorf("tasks: attempt %d of %s was already started on this server", t.Attempt, t.ID)
	}
	if len(j.started) >= maxJournalEntries {
		return errors.New("tasks: too many started tasks remembered")
	}
	j.started[k] = t.Deadline
	if err := j.persist(); err != nil {
		delete(j.started, k)
		return err
	}
	return nil
}

func (j *Journal) persist() error {
	if j.path == "" {
		return nil
	}
	f := journalFile{Started: make([]journalEntry, 0, len(j.started))}
	for k, deadline := range j.started {
		f.Started = append(f.Started, journalEntry{Task: k.Task, Attempt: k.Attempt, Deadline: deadline.UTC()})
	}
	sort.Slice(f.Started, func(a, b int) bool {
		if f.Started[a].Task != f.Started[b].Task {
			return f.Started[a].Task < f.Started[b].Task
		}
		return f.Started[a].Attempt < f.Started[b].Attempt
	})
	data, err := json.Marshal(f)
	if err != nil {
		return fmt.Errorf("tasks: encode journal: %w", err)
	}
	if err := atomicfile.Write(j.path, data, 0o600); err != nil {
		return fmt.Errorf("tasks: persist journal: %w", err)
	}
	return nil
}
