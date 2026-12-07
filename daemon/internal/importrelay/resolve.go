// Package importrelay copies a database another platform runs on the same
// server without opening anything to the internet (D142, docs/09 R54).
//
// An import throwaway (the target database's image with its client tools)
// joins lr-system-import beside its environment network. On that network's
// gateway launchroomd listens on one port; a connection from the
// throwaway's address is relayed to the source database, which launchroomd
// resolved itself from the foreign containers dockerd-guard lists: a
// running container (or swarm task) of the given name that exposes the
// given port. The task spec never carries an address, so a compromised
// control plane can't point the relay at the host, the metadata address or
// launchroom's own databases. The firewall's import chain keeps the
// throwaway from reaching anything else on that network.
package importrelay

import (
	"context"
	"errors"
	"fmt"
	"net/netip"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Port is the relay's TCP port on lr-system-import's gateway.
const Port = 15433

// labelSwarmService names a swarm task's service.
const labelSwarmService = "com.docker.swarm.service.name"

// gwBridge is Swarm's bridge to the host; an overlay-only task is reached
// on its address there (docs/notes/2026-12-imports/phase3 proof V2).
const gwBridge = "docker_gwbridge"

// Foreign is what resolution reads, through dockerd-guard's foreign scope.
type Foreign interface {
	ForeignContainers(ctx context.Context) ([]guardapi.ForeignContainerSummary, error)
	ForeignNetwork(ctx context.Context, ref string) (guardapi.ForeignNetwork, error)
}

// Source is a resolved same-host database.
type Source struct {
	// Container is the foreign container's name (for messages and logs).
	Container string
	// Addr is where launchroomd dials it.
	Addr netip.AddrPort
}

// ErrNotFound means no running foreign container or swarm task has the name.
var ErrNotFound = errors.New("not running on this server")

// Resolve finds the foreign database container src names and the address
// launchroomd reaches its port on: its address on a local bridge network,
// else its docker_gwbridge address (a swarm task on an overlay), else a
// loopback port it publishes. Containers on the host network are refused:
// nothing would tie a loopback port to them.
func Resolve(ctx context.Context, f Foreign, src state.SameHostSource) (Source, error) {
	if err := src.Name.Validate(); err != nil {
		return Source{}, err
	}
	if src.Port < 1 || src.Port > 65535 {
		return Source{}, fmt.Errorf("port %d is out of range", src.Port)
	}
	name := string(src.Name)
	list, err := f.ForeignContainers(ctx)
	if err != nil {
		return Source{}, err
	}
	var byName, byService []guardapi.ForeignContainerSummary
	for _, c := range list {
		if c.State != "running" {
			continue
		}
		if slices.Contains(c.Names, "/"+name) {
			byName = append(byName, c)
		} else if c.Labels[labelSwarmService] == name {
			byService = append(byService, c)
		}
	}
	cands := byName
	if len(cands) == 0 {
		cands = byService
	}
	if len(cands) == 0 {
		return Source{}, fmt.Errorf("%s is %w; start it on the platform that runs it and copy again", name, ErrNotFound)
	}
	slices.SortFunc(cands, func(a, b guardapi.ForeignContainerSummary) int { return strings.Compare(a.ID, b.ID) })
	c := cands[0]
	display := strings.TrimPrefix(firstName(c), "/")
	port := uint16(src.Port)
	exposed := false
	for _, p := range c.Ports {
		if p.PrivatePort == port && (p.Type == "" || p.Type == "tcp") {
			exposed = true
		}
	}
	if !exposed {
		return Source{}, fmt.Errorf("%s doesn't expose port %d", display, src.Port)
	}
	if _, ok := c.Networks["host"]; ok {
		return Source{}, fmt.Errorf("%s runs on the host network, which launchroom doesn't copy from; dump it and upload the file instead", display)
	}

	// Its address on a bridge network: the host routes to every local bridge.
	nets := make([]string, 0, len(c.Networks))
	for n := range c.Networks {
		nets = append(nets, n)
	}
	slices.Sort(nets)
	for _, n := range nets {
		ep := c.Networks[n]
		ip, err := netip.ParseAddr(ep.IPAddress)
		if err != nil || !ip.Is4() || n == gwBridge {
			continue
		}
		ref := ep.NetworkID
		if ref == "" {
			ref = n
		}
		info, err := f.ForeignNetwork(ctx, ref)
		if err != nil || info.Driver != "bridge" || info.Scope == "swarm" {
			continue
		}
		return Source{Container: display, Addr: netip.AddrPortFrom(ip, port)}, nil
	}
	// A swarm task on an overlay: its sandbox's address on docker_gwbridge,
	// keyed by its container id there.
	if gw, err := f.ForeignNetwork(ctx, gwBridge); err == nil {
		if m, ok := gw.Containers[c.ID]; ok {
			if p, err := netip.ParsePrefix(m.IPv4Address); err == nil && p.Addr().Is4() {
				return Source{Container: display, Addr: netip.AddrPortFrom(p.Addr(), port)}, nil
			}
		}
	}
	// A port it publishes on the host.
	for _, p := range c.Ports {
		if p.PrivatePort != port || p.PublicPort == 0 || (p.Type != "" && p.Type != "tcp") {
			continue
		}
		ip, err := netip.ParseAddr(p.IP)
		if err != nil || ip.IsUnspecified() || ip.IsLoopback() {
			return Source{Container: display, Addr: netip.AddrPortFrom(netip.AddrFrom4([4]byte{127, 0, 0, 1}), p.PublicPort)}, nil
		}
		if ip.Is4() {
			return Source{Container: display, Addr: netip.AddrPortFrom(ip, p.PublicPort)}, nil
		}
	}
	return Source{}, fmt.Errorf("launchroom can't reach %s on this server: it is on no local network and publishes no port %d", display, src.Port)
}

func firstName(c guardapi.ForeignContainerSummary) string {
	if len(c.Names) > 0 {
		return c.Names[0]
	}
	return c.ID[:min(12, len(c.ID))]
}
