package importrelay

import (
	"context"
	"fmt"
	"net/netip"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
)

// NetworkClient is what EnsureNetwork needs from the Docker layer.
type NetworkClient interface {
	ListNetworks(ctx context.Context) ([]docker.Network, error)
	CreateNetwork(ctx context.Context, n docker.NetworkCreate) (string, error)
}

// Gateway is the relay's listen address on subnet.
func Gateway(subnet netip.Prefix) netip.AddrPort {
	return netip.AddrPortFrom(subnet.Addr().Next(), Port)
}

// EnsureNetwork creates lr-system-import with subnet when it is missing
// (like the build network): the firewall gives its bridge the import chain
// before any container joins it (docker's isolation check on create).
func EnsureNetwork(ctx context.Context, c NetworkClient, serverID string, subnet netip.Prefix) error {
	ns, err := c.ListNetworks(ctx)
	if err != nil {
		return err
	}
	for _, n := range ns {
		if n.Name != names.ImportNetwork {
			continue
		}
		if len(n.Subnets) == 1 && n.Subnets[0] == subnet {
			return nil
		}
		return fmt.Errorf("importrelay: network %s exists with subnet %v, want %s (remove it or change LR_IMPORT_SUBNET)", names.ImportNetwork, n.Subnets, subnet)
	}
	labels := docker.ManagedLabels(serverID)
	// The system label keeps the reconciler from removing it while no
	// import container is attached yet.
	labels[names.LabelSystem] = names.SystemImport
	labels[names.LabelNetwork] = "system-import"
	_, err = c.CreateNetwork(ctx, docker.NetworkCreate{Name: names.ImportNetwork, Subnet: subnet, Labels: labels})
	return err
}
