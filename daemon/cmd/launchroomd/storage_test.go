package main

import (
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

// Once a server can have storages it says so until launchroomd restarts.
func TestStorageDecision(t *testing.T) {
	good := docker.RuntimeFacts{OSType: "linux", Version: "29.1.0", MountTable: true}
	old := good
	old.Version = "25.0.1"
	rt := &daemonRuntime{storages: &storage.Manager{}, now: time.Now}
	rt.decideStorages(old)
	if why := rt.storageUnavailable.Load(); why == nil || *why != state.StorageDockerVersion {
		t.Fatalf("%v", why)
	}
	if r := rt.storageReport(t.Context()); r == nil || r.Unavailable != state.StorageDockerVersion {
		t.Fatalf("%+v", r)
	}
	rt.decideStorages(good) // Docker was updated
	rt.decideStorages(old)
	if why := rt.storageUnavailable.Load(); why == nil || *why != "" {
		t.Fatalf("%v", why)
	}
}

func TestLoopDisksOnlyInDevelopment(t *testing.T) {
	for v, want := range map[string]string{"0.1.9": "", "0.2.0-rc.1": "", "0.1.9-dev": "/data/dev-disks/server-1"} {
		if got := devLoopDisks("/data/dev-disks/server-1", v); got != want {
			t.Errorf("%s: %q", v, got)
		}
	}
}
