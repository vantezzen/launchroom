package lrwake

import (
	"errors"
	"net/http"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp/reverseproxy"
)

// Upstreams is http.reverse_proxy.upstreams.lr_wake: the route's current
// dials from the edge table (docs/24 §6.1), so wakes and new container
// addresses never change Caddy's config.
type Upstreams struct {
	Route string `json:"route"`
}

// CaddyModule returns the Caddy module information.
func (*Upstreams) CaddyModule() caddy.ModuleInfo {
	return caddy.ModuleInfo{ID: "http.reverse_proxy.upstreams.lr_wake", New: func() caddy.Module { return new(Upstreams) }}
}

// Provision checks the route id.
func (u *Upstreams) Provision(caddy.Context) error {
	if !validRoute(u.Route) {
		return errors.New("lr_wake upstreams: route is not a route id")
	}
	return nil
}

// GetUpstreams implements reverseproxy.UpstreamSource.
func (u *Upstreams) GetUpstreams(*http.Request) ([]*reverseproxy.Upstream, error) {
	dials := table.dials(u.Route)
	out := make([]*reverseproxy.Upstream, 0, len(dials))
	for _, d := range dials {
		out = append(out, &reverseproxy.Upstream{Dial: d})
	}
	return out, nil
}

var (
	_ caddy.Provisioner           = (*Upstreams)(nil)
	_ reverseproxy.UpstreamSource = (*Upstreams)(nil)
)
