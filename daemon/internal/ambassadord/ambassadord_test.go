package ambassadord

import (
	"slices"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestServicesWithTheSamePortDontBreakTheOthers(t *testing.T) {
	t.Parallel()
	on := func(network, alias string, port int) policy.Ambassador {
		return policy.Ambassador{Network: state.NetworkSpec{Name: state.HostName(network)}, Alias: state.Slug(alias), Port: state.Port(port)}
	}
	desired := []policy.Ambassador{
		on("lr-e_a", "mysql", 3306), on("lr-e_a", "redis", 6379), on("lr-e_a", "valkey", 6379), on("lr-e_a", "valkey", 8000),
		on("lr-e_b", "cache", 6379),
	}
	names := func(as []policy.Ambassador) []string {
		var out []string
		for _, a := range as {
			out = append(out, string(a.Network.Name)+"/"+string(a.Alias))
		}
		return slices.Compact(out)
	}
	for _, tc := range []struct {
		name           string
		current        map[string][]string
		kept, clashing []string
	}{
		{"first by name", nil, []string{"lr-e_a/mysql", "lr-e_a/redis", "lr-e_b/cache"}, []string{"lr-e_a/valkey"}},
		{"the one already served stays", map[string][]string{"lr-e_a": {"valkey"}}, []string{"lr-e_a/mysql", "lr-e_a/valkey", "lr-e_b/cache"}, []string{"lr-e_a/redis"}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			t.Parallel()
			kept, clashing := distinctPorts(desired, tc.current)
			if got := names(kept); !slices.Equal(got, tc.kept) || !slices.Equal(clashing, tc.clashing) {
				t.Fatalf("kept %v, clashing %v; want %v, %v", got, clashing, tc.kept, tc.clashing)
			}
		})
	}
}
