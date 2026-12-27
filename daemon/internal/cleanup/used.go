package cleanup

import (
	"encoding/json"
	"errors"
	"io/fs"
	"log/slog"
	"maps"
	"os"
	"slices"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
)

// keepUsed is how long an image stays after a run_once task last used it. A
// server move loads the image with one before anything stops, and copying
// the data can take hours.
const keepUsed = 24 * time.Hour

// UsedImages remembers when run_once last used each image, also across a
// restart.
type UsedImages struct {
	mu   sync.Mutex
	file string
	now  func() time.Time
	log  *slog.Logger
	at   map[string]time.Time // by reference
}

// NewUsedImages reads the record at file; one that can't be read is empty.
func NewUsedImages(file string, now func() time.Time, log *slog.Logger) *UsedImages {
	u := &UsedImages{file: file, now: now, log: log}
	b, err := os.ReadFile(file) //nolint:gosec // in launchroomd's data folder
	if err == nil {
		err = json.Unmarshal(b, &u.at)
	}
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		log.Warn("the record of used images can't be read, starting an empty one", "err", err)
	}
	if err != nil || u.at == nil {
		u.at = map[string]time.Time{}
	}
	return u
}

// Mark notes that ref is used now.
func (u *UsedImages) Mark(ref string) {
	u.mu.Lock()
	defer u.mu.Unlock()
	u.at[ref] = u.now().UTC()
	u.expireLocked()
	u.saveLocked()
}

// recent returns the references used within keepUsed, after dropping older
// entries and those of images that are gone.
func (u *UsedImages) recent(images []docker.Image) map[string]bool {
	out := map[string]bool{}
	if u == nil {
		return out
	}
	here := map[string]bool{}
	for _, img := range images {
		for _, r := range img.Refs {
			here[r] = true
		}
	}
	u.mu.Lock()
	defer u.mu.Unlock()
	before := len(u.at)
	u.expireLocked()
	maps.DeleteFunc(u.at, func(ref string, _ time.Time) bool { return !here[ref] })
	if len(u.at) != before {
		u.saveLocked()
	}
	for ref := range u.at {
		out[ref] = true
	}
	return out
}

func (u *UsedImages) expireLocked() {
	now := u.now()
	// Abs: a clock that was set back doesn't keep an image for years.
	maps.DeleteFunc(u.at, func(_ string, at time.Time) bool { return now.Sub(at).Abs() >= keepUsed })
}

func (u *UsedImages) saveLocked() {
	b, err := json.Marshal(u.at)
	if err == nil {
		err = atomicfile.Write(u.file, b, 0o600)
	}
	if err != nil {
		u.log.Warn("the record of used images wasn't saved", "err", err)
	}
}

// withoutUsed takes the images in used out of victims. It runs after Select,
// so a used image never changes which others go.
func withoutUsed(victims []docker.Image, used map[string]bool) []docker.Image {
	return slices.DeleteFunc(victims, func(img docker.Image) bool {
		return slices.ContainsFunc(img.Refs, func(r string) bool { return used[r] })
	})
}
