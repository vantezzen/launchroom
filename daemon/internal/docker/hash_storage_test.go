package docker

import (
	"encoding/json/v2"
	"os"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// goldenSpecHashes were taken before storages existed (D170): the update
// must not recreate the container of any service that isn't on a storage.
// If this test fails, fix the code, never the values.
var goldenSpecHashes = map[state.WorkloadID]string{
	"wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7": "eba836702026db28750b1b2d5a4cc79a",
	"wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8": "82e08166886a75c7346f5d88022cac3c",
}

func TestSpecHashOfVolumesWithoutStorageIsUnchanged(t *testing.T) {
	raw, err := os.ReadFile("../../../protocol/fixtures/v1/node-state.shared-volume.json")
	if err != nil {
		t.Fatal(err)
	}
	var s state.NodeState
	if err := json.Unmarshal(raw, &s); err != nil {
		t.Fatal(err)
	}
	nets, vols := map[state.NetworkID]state.HostName{}, map[state.VolumeID]VolumeRef{}
	for _, n := range s.Networks {
		nets[n.ID] = n.Name
	}
	for _, v := range s.Volumes {
		vols[v.ID] = VolumeRef{Name: v.Name}
	}
	for _, w := range s.Workloads {
		if len(w.Mounts) == 0 {
			continue
		}
		cc, err := BuildContainer(WorkloadInput{
			ServerID: s.ServerID, Spec: w, Env: map[string]secret.Secret{"A": "1"}, Networks: nets, Volumes: vols,
		}, policy.DefaultConfig())
		if err != nil {
			t.Fatal(err)
		}
		h, err := SpecHash(cc, EnvHashKey([]byte("k")))
		if err != nil {
			t.Fatal(err)
		}
		if h != goldenSpecHashes[w.ID] {
			t.Errorf("%s: spec hash %s, want %s", w.ID, h, goldenSpecHashes[w.ID])
		}
	}
}
