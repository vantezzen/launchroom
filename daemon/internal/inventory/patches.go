package inventory

import (
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// applyPatches reports the versions the build installed instead of the
// ones the lockfile names (security patches, D140): the build updated the
// lockfile inside the build container, the repository still has the old
// one. Composer scopes go by name, so only npm's versioned facts change.
func (s *sourceFacts) applyPatches(patches []state.InventoryPatch, notes *[]string) {
	if s == nil || s.npm == nil || len(patches) == 0 {
		return
	}
	f := s.npm
	moved := 0
	for _, p := range patches {
		if p.Ecosystem != state.EcosystemNpm {
			continue
		}
		from, to := key(string(p.Name), string(p.From)), key(string(p.Name), string(p.To))
		if f.prod[from] {
			delete(f.prod, from)
			f.prod[to] = true
			moved++
		}
		if f.dev[from] {
			delete(f.dev, from)
			f.dev[to] = true
			moved++
		}
		seen := map[string]bool{}
		list := f.prodList[:0]
		for _, nv := range f.prodList {
			if nv.name == string(p.Name) && nv.version == string(p.From) {
				nv.version = string(p.To)
			}
			if k := key(nv.name, nv.version); !seen[k] {
				seen[k] = true
				list = append(list, nv)
			}
		}
		f.prodList = list
	}
	if moved > 0 {
		*notes = append(*notes, "Security updates of the build replaced versions the lockfile names; the versions the image installs are listed")
	}
}
