package backup

import (
	"context"
	"errors"
	"fmt"
	"net"
	"net/netip"
	"net/url"
	"strconv"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/importrelay"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Same-host imports (D142, docs/09 R54): a database another platform runs
// on this server is read through the import relay, a volume of it through
// a read-only copy while it is stopped (samehostvolume.go).

// SameHostOptions enables same-host imports.
type SameHostOptions struct {
	// Foreign reads the other platform's containers, networks and volumes
	// through dockerd-guard's foreign scope (only while the host switch
	// is on).
	Foreign docker.SameHostOps
	// Relay is the import relay on lr-system-import's gateway.
	Relay *importrelay.Server
	// EnsureNetwork creates lr-system-import when it is missing.
	EnsureNetwork func(ctx context.Context) error
}

// errSameHostOff: this server can't copy from another platform on it.
var errSameHostOff = errors.New("copying from another platform on this server needs the host switch (LR_HOST_INSPECTION) and a launchroomd that supports it")

// sameHostSource is a same_host source resolved by launchroomd.
type sameHostSource struct {
	importrelay.Source
	// session is the relay session while a throwaway uses it.
	session *importrelay.Session
}

// resolveSameHost resolves a same_host source's container (never an
// address from the spec).
func (e *Engine) resolveSameHost(ctx context.Context, spec *state.DbImportSpec) (*sameHostSource, error) {
	sh := e.o.SameHost
	if sh == nil || sh.Foreign == nil || sh.Relay == nil || spec.Source == nil || spec.Source.SameHost == nil {
		return nil, errSameHostOff
	}
	src, err := importrelay.Resolve(ctx, sh.Foreign, *spec.Source.SameHost)
	if errors.Is(err, docker.ErrHostInspectionOff) {
		return nil, errSameHostOff
	}
	if err != nil {
		return nil, err
	}
	return &sameHostSource{Source: src}, nil
}

// sameHostConn parses a same_host source's SOURCE_URL (its login and
// database; its host and port are replaced once the relay runs).
func (e *Engine) sameHostConn(ctx context.Context, spec *state.DbImportSpec, raw string) (*sourceConn, error) {
	src, err := parseSourceURL(spec.Engine, raw)
	if err != nil {
		return nil, err
	}
	if src.scheme == "mongodb+srv" {
		return nil, errors.New("a mongodb+srv:// URL names a DNS record, not a container; use mongodb://")
	}
	if src.sameHost, err = e.resolveSameHost(ctx, spec); err != nil {
		return nil, err
	}
	return src, nil
}

// relayThrowaway joins the throwaway to the relay's network and opens a
// session from its address there to the resolved source; src then points
// at the relay. The returned function ends the session.
func (e *Engine) relayThrowaway(ctx context.Context, id string, src *sourceConn) (func(), error) {
	c, err := e.o.Runtime.InspectContainer(ctx, id)
	if err != nil {
		return nil, err
	}
	from, ok := c.Networks[names.ImportNetwork]
	if !ok || !from.IsValid() {
		return nil, fmt.Errorf("backup: the import container has no address on %s", names.ImportNetwork)
	}
	until := e.o.Now().Add(6 * time.Hour)
	if dl, ok := ctx.Deadline(); ok {
		until = dl
	}
	relay := e.o.SameHost.Relay
	ss, err := relay.Open(ctx, from, src.sameHost.Addr, until, src.sameHost.Container)
	if err != nil {
		return nil, err
	}
	src.sameHost.session = ss
	src.redirect(relay.Addr())
	return ss.Close, nil
}

// redirect points the connection at addr, keeping user, password,
// database and parameters.
func (s *sourceConn) redirect(addr netip.AddrPort) {
	s.host, s.port = addr.Addr().String(), strconv.Itoa(int(addr.Port()))
	if u, err := url.Parse(s.raw); err == nil {
		u.Host = net.JoinHostPort(s.host, s.port)
		s.raw = u.String()
	}
}

// sameHostReachError explains a failed connection through the relay.
func sameHostReachError(src *sourceConn, detail string) error {
	return fmt.Errorf("couldn't reach %s on this server through the import relay: %s", src.sameHost.Container, detail)
}
