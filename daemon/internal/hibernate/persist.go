package hibernate

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// fileVersion is the format of data/daemon/hibernation.json (docs/24 §4.4).
const fileVersion = 1

type stateFile struct {
	Version int           `json:"version"`
	Groups  []groupRecord `json:"groups"`
}

type groupRecord struct {
	Key            state.HibernationKey     `json:"key"`
	State          state.HibernationState   `json:"state"`
	Since          time.Time                `json:"since"`
	Partial        bool                     `json:"partial,omitempty"`
	UpTo           int                      `json:"upTo"`
	LastActivityAt *time.Time               `json:"lastActivityAt,omitempty"`
	AwakeSince     *time.Time               `json:"awakeSince,omitempty"`
	Members        []memberRecord           `json:"members,omitempty"`
	FreedMB        int                      `json:"freedMb,omitempty"`
	LastWake       *state.HibernationWake   `json:"lastWake,omitempty"`
	Trigger        state.HibernationTrigger `json:"trigger,omitempty"`
}

type memberRecord struct {
	Service      state.ServiceID `json:"service"`
	LastMemoryMB int             `json:"lastMemoryMb,omitempty"`
}

// load reads the persisted groups. A missing or unreadable file means every
// group is awake (fail open, docs/24 §4.4).
func load(path string) (map[state.HibernationKey]groupRecord, error) {
	out := map[state.HibernationKey]groupRecord{}
	if path == "" {
		return out, nil
	}
	raw, err := os.ReadFile(path) //nolint:gosec // G304: launchroomd's own data dir, never from input
	if errors.Is(err, fs.ErrNotExist) {
		return out, nil
	}
	if err != nil {
		return out, err
	}
	var f stateFile
	if err := json.Unmarshal(raw, &f); err != nil {
		return out, err
	}
	if f.Version != fileVersion {
		return out, errors.New("hibernation state: unknown version")
	}
	for _, g := range f.Groups {
		if g.Key.Validate() != nil || g.State.Validate() != nil || g.Since.IsZero() {
			continue
		}
		g.UpTo = min(max(g.UpTo, -1), state.MaxHibernationStage)
		if g.LastWake != nil && (g.LastWake.Trigger.Validate() != nil || g.LastWake.At.IsZero()) {
			g.LastWake = nil
		}
		if g.Trigger != "" && g.Trigger.Validate() != nil {
			g.Trigger = ""
		}
		g.Members = slices.DeleteFunc(g.Members, func(m memberRecord) bool { return m.Service.Validate() != nil })
		g.FreedMB = max(g.FreedMB, 0)
		out[g.Key] = g
	}
	return out, nil
}

// save writes the groups atomically (0600).
func save(path string, groups []groupRecord) error {
	if path == "" {
		return nil
	}
	slices.SortFunc(groups, func(a, b groupRecord) int { return strings.Compare(string(a.Key), string(b.Key)) })
	raw, err := json.Marshal(stateFile{Version: fileVersion, Groups: groups})
	if err != nil {
		return err
	}
	return atomicfile.Write(path, raw, 0o600)
}
