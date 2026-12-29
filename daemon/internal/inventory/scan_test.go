package inventory

import (
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestUsesNext(t *testing.T) {
	npm := func(name string) []scanned { return []scanned{{eco: state.EcosystemNpm, name: name}} }
	for name, c := range map[string]struct {
		comps []scanned
		src   *sourceFacts
		want  bool
	}{
		"package in the image":    {npm("next"), nil, true},
		"only in the source":      {nil, &sourceFacts{npm: &npmFacts{direct: map[string]bool{"next": true}}}, true},
		"another package":         {npm("next-themes"), &sourceFacts{npm: &npmFacts{}}, false},
		"another ecosystem":       {[]scanned{{eco: state.EcosystemPyPI, name: "next"}}, &sourceFacts{}, false},
		"image without a package": {nil, nil, false},
	} {
		if got := usesNext(c.comps, c.src); got != c.want {
			t.Errorf("%s: %v", name, got)
		}
	}
}
