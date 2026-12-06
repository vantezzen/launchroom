package inventory

import (
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestApplyPatchesReportsInstalledVersion(t *testing.T) {
	s := &sourceFacts{npm: &npmFacts{
		prod:     map[string]bool{"nanoid@3.3.6": true, "postcss@8.4.31": true},
		dev:      map[string]bool{"semver@7.5.1": true},
		prodList: []nameVersion{{"postcss", "8.4.31"}, {"nanoid", "3.3.6"}},
	}}
	var notes []string
	s.applyPatches([]state.InventoryPatch{
		{Ecosystem: state.EcosystemNpm, Name: "nanoid", From: "3.3.6", To: "3.3.8"},
		{Ecosystem: state.EcosystemNpm, Name: "semver", From: "7.5.1", To: "7.5.2"},
		{Ecosystem: state.EcosystemPackagist, Name: "a/b", From: "1.0.0", To: "1.0.1"},
	}, &notes)
	if s.npm.prod["nanoid@3.3.6"] || !s.npm.prod["nanoid@3.3.8"] || !s.npm.dev["semver@7.5.2"] {
		t.Fatalf("facts = %+v", s.npm)
	}
	if s.npm.prodList[1] != (nameVersion{"nanoid", "3.3.8"}) || len(notes) != 1 {
		t.Fatalf("prodList = %+v notes = %v", s.npm.prodList, notes)
	}
	// Normalised: the installed 3.3.8 is runtime, no bundled 3.3.6 is left.
	comps, _ := normalize([]scanned{{eco: state.EcosystemNpm, name: "nanoid", version: "3.3.8", purl: "pkg:npm/nanoid@3.3.8"}, {eco: state.EcosystemBinary, name: "node", version: "22.11.0", purl: "pkg:generic/node@22.11.0"}}, s, nextProbe{}, &notes)
	for _, c := range comps {
		if c.Name == "nanoid" && (c.Version != "3.3.8" || c.Scope != state.ScopeRuntime) {
			t.Fatalf("component = %+v", c)
		}
	}
}
