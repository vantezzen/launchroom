package importrelay

import (
	"context"
	"net/netip"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
)

type fakeNetworks struct {
	list    []docker.Network
	created []docker.NetworkCreate
}

func (f *fakeNetworks) ListNetworks(context.Context) ([]docker.Network, error) { return f.list, nil }

func (f *fakeNetworks) CreateNetwork(_ context.Context, n docker.NetworkCreate) (string, error) {
	f.created = append(f.created, n)
	return "id", nil
}

func TestEnsureNetworkMarksItAsSystem(t *testing.T) {
	f := &fakeNetworks{}
	subnet := netip.MustParsePrefix("10.232.2.0/24")
	if err := EnsureNetwork(context.Background(), f, "srv_1", subnet); err != nil {
		t.Fatal(err)
	}
	if len(f.created) != 1 {
		t.Fatalf("created %d networks, want 1", len(f.created))
	}
	// Without it the reconciler removes the network before the import
	// container joins (it prunes managed networks with no system label).
	if got := f.created[0].Labels[names.LabelSystem]; got != names.SystemImport {
		t.Fatalf("%s = %q, want %q", names.LabelSystem, got, names.SystemImport)
	}
}
