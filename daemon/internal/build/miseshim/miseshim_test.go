package miseshim

import (
	"slices"
	"testing"
)

func TestEnvAddsSettingsOnce(t *testing.T) {
	got := Env([]string{"PATH=/bin", "MISE_NO_CONFIG=1"})
	if !slices.Contains(got, "MISE_PYTHON_COMPILE=0") || len(got) != 3 {
		t.Fatalf("Env = %v", got)
	}
	kept := Env([]string{"MISE_PYTHON_COMPILE=1"})
	if !slices.Equal(kept, []string{"MISE_PYTHON_COMPILE=1"}) {
		t.Fatalf("an explicit setting must win: %v", kept)
	}
}

func TestValidName(t *testing.T) {
	for name, want := range map[string]bool{
		"mise-2026.10.8": true,
		"mise":           false,
		"mise-../x":      false,
		"launchroomd":    false,
		"mise-1.2":       false,
	} {
		if ValidName(name) != want {
			t.Errorf("ValidName(%q) = %v", name, !want)
		}
	}
}
