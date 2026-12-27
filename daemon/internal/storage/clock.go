package storage

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
)

// Clock reads the server's wall clock against the one that only runs
// forward, so a clock that was set in between shows.
type Clock interface {
	// Now is the wall time, the boot it belongs to, and wall minus uptime.
	Now() (wall time.Time, boot string, offset time.Duration, err error)
}

type systemClock struct{}

func (systemClock) Now() (time.Time, string, time.Duration, error) {
	id, err := os.ReadFile("/proc/sys/kernel/random/boot_id")
	if err != nil {
		return time.Time{}, "", 0, err
	}
	var up unix.Timespec
	if err := unix.ClockGettime(unix.CLOCK_BOOTTIME, &up); err != nil {
		return time.Time{}, "", 0, err
	}
	wall := time.Now()
	return wall, strings.TrimSpace(string(id)), time.Duration(wall.UnixNano() - up.Nano()), nil
}

// fence is the time before which everything is known to be copied from one
// place to another (contract §5.2), with the clock it was read from.
type fence struct {
	At     time.Time     `json:"at"`
	Boot   string        `json:"boot"`
	Offset time.Duration `json:"offset"`
	Saved  time.Time     `json:"saved"`
}

const (
	maxClockStep = time.Second
	fencesFile   = "volume-copy-fences.json"
	keepFences   = 30 * 24 * time.Hour
)

// sameClock: no reboot and no set clock between the two readings.
func (f fence) sameClock(o fence) bool {
	d := f.Offset - o.Offset
	return f.Boot != "" && f.Boot == o.Boot && d <= maxClockStep && d >= -maxClockStep
}

func (m *Manager) reading() (fence, error) {
	at, boot, offset, err := m.o.Clock.Now()
	return fence{At: at, Boot: boot, Offset: offset, Saved: m.o.Now().UTC()}, err
}

func (m *Manager) fences() map[string]fence {
	out := map[string]fence{}
	b, err := os.ReadFile(filepath.Join(m.o.Dir, fencesFile))
	if err != nil || json.Unmarshal(b, &out) != nil {
		return map[string]fence{} // without a fence the content is compared
	}
	return out
}

func (m *Manager) saveFence(key string, f *fence) error {
	all := m.fences()
	for k, v := range all {
		if m.o.Now().Sub(v.Saved) > keepFences {
			delete(all, k)
		}
	}
	delete(all, key)
	if f != nil {
		all[key] = *f
	}
	b, err := json.Marshal(all)
	if err != nil {
		return err
	}
	return atomicfile.Write(filepath.Join(m.o.Dir, fencesFile), b, 0o600)
}

// journal remembers a format launchroomd started, until it knows the end.
func (m *Manager) journal(uuid string) string {
	return filepath.Join(m.o.Dir, "storage-format-"+uuid)
}

func (m *Manager) journaled(uuid string) (bool, error) {
	_, err := os.Stat(m.journal(uuid))
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}
	return err == nil, err
}
