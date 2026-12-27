package main

import (
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestDiskDue(t *testing.T) {
	type vols = map[state.VolumeID]state.HostName
	one, two := vols{"a": "lr-v_1"}, vols{"a": "lr-v_1", "b": "lr-v_2"}
	for name, c := range map[string]struct {
		since              time.Duration
		declared, measured vols
		want               bool
	}{
		"first":          {0, vols{}, nil, true},
		"nothing new":    {29 * time.Minute, one, one, false},
		"interval":       {30 * time.Minute, one, one, true},
		"new volume":     {2 * time.Minute, two, one, true},
		"new, too early": {time.Minute, two, one, false},
		"moved":          {3 * time.Minute, vols{"a": "lr-v_3"}, one, true},
		"deleted":        {3 * time.Minute, one, two, false},
	} {
		if got := diskDue(c.since, c.declared, c.measured); got != c.want {
			t.Errorf("%s: %v", name, got)
		}
	}
}
