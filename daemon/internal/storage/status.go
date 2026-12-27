package storage

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"net"
	"os"
	"path/filepath"
	"strconv"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	statusFile = "storages.json"
	// statusEvery is how old the file may get while nothing changes.
	statusEvery = 5 * time.Minute
)

// Status is what `launchroomd doctor` reads: it runs in a container of its
// own, without the storages mounted.
type Status struct {
	At       time.Time    `json:"at"`
	Storages []StatusItem `json:"storages"`
}

// StatusItem is one storage.
type StatusItem struct {
	ID state.StorageID `json:"id"`
	// What is the disk's UUID or the folder of a mount.
	What       string             `json:"what"`
	State      state.StorageState `json:"state"`
	Message    string             `json:"message,omitempty"`
	TotalBytes int64              `json:"totalBytes"`
	FreeBytes  int64              `json:"freeBytes"`
}

// ReadStatus reads the file from launchroomd's data folder. ok is false
// when this server never had a storage.
func ReadStatus(dir string) (s Status, ok bool, err error) {
	b, err := os.ReadFile(filepath.Join(dir, statusFile)) //nolint:gosec // our own file
	if errors.Is(err, fs.ErrNotExist) {
		return Status{}, false, nil
	}
	if err != nil {
		return Status{}, false, err
	}
	return s, true, json.Unmarshal(b, &s)
}

// writeStatus keeps the file up to date. saved and at are what was written last.
func (m *Manager) writeStatus(saved string, at time.Time) (string, time.Time) {
	ns := m.nodeState()
	if ns == nil {
		return saved, at
	}
	now := m.o.Now()
	s := Status{At: now.UTC(), Storages: []StatusItem{}}
	m.mu.Lock()
	key := ""
	for _, spec := range ns.Storages {
		e := m.entries[spec.ID]
		if e == nil || e.state == "" {
			continue
		}
		it := StatusItem{ID: spec.ID, What: "the disk " + string(spec.UUID), State: e.state, Message: e.message}
		if spec.Kind == state.StorageMount {
			it.What = string(spec.MountPoint)
		}
		if spec.Kind == state.StorageNFS {
			it.What = "the network storage " + net.JoinHostPort(string(spec.Host), strconv.Itoa(spec.Port)) + " " + string(spec.ExportPath)
		}
		if e.total != nil && e.free != nil {
			it.TotalBytes, it.FreeBytes = *e.total, *e.free
		}
		s.Storages = append(s.Storages, it)
		key += fmt.Sprint(it.ID, it.State, it.Message, ";")
	}
	m.mu.Unlock()
	if key == saved && (key == "" || now.Sub(at) < statusEvery) {
		return saved, at
	}
	b, err := json.Marshal(s)
	if err == nil {
		err = atomicfile.Write(filepath.Join(m.o.Dir, statusFile), b, 0o600)
	}
	if err != nil {
		m.o.Log.Warn("storage status for the doctor not written", "err", err)
		return saved, at
	}
	return key, now
}
