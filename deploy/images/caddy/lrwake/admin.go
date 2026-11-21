package lrwake

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/netip"

	"github.com/caddyserver/caddy/v2"
)

// Admin is admin.api.lr_wake: launchroomd's routes on Caddy's admin
// listener (loopback, the same trust as /load, docs/24 §6.1):
//
//   - PUT /launchroom/wake/state replaces the edge table (§6.3). A body
//     with a generation older than the table's is refused with 409 and
//     {"gen": <current>}, so launchroomd sees that a newer table is in place.
//   - GET /launchroom/wake/activity returns the counters (§7.2).
type Admin struct{}

// Bounds of a PUT.
const (
	maxBody          = 1 << 20
	maxRoutes        = 4096
	maxDialsPerRoute = 64
)

// CaddyModule returns the Caddy module information.
func (Admin) CaddyModule() caddy.ModuleInfo {
	return caddy.ModuleInfo{ID: "admin.api.lr_wake", New: func() caddy.Module { return new(Admin) }}
}

// Routes implements caddy.AdminRouter.
func (Admin) Routes() []caddy.AdminRoute {
	return []caddy.AdminRoute{
		{Pattern: "/launchroom/wake/state", Handler: caddy.AdminHandlerFunc(putState)},
		{Pattern: "/launchroom/wake/activity", Handler: caddy.AdminHandlerFunc(getActivity)},
	}
}

type statePut struct {
	Gen    *uint64               `json:"gen"`
	Routes map[string]tableRoute `json:"routes"`
}

func putState(w http.ResponseWriter, r *http.Request) error {
	if r.Method != http.MethodPut {
		return caddy.APIError{HTTPStatus: http.StatusMethodNotAllowed, Err: errors.New("method not allowed")}
	}
	body, err := io.ReadAll(io.LimitReader(r.Body, maxBody+1))
	if err != nil {
		return caddy.APIError{HTTPStatus: http.StatusBadRequest, Err: errors.New("can't read the body")}
	}
	if len(body) > maxBody {
		return caddy.APIError{HTTPStatus: http.StatusRequestEntityTooLarge, Err: errors.New("body too large")}
	}
	var p statePut
	if err := json.Unmarshal(body, &p); err != nil {
		return caddy.APIError{HTTPStatus: http.StatusBadRequest, Err: errors.New("body is not a wake table")}
	}
	if err := p.validate(); err != nil {
		return caddy.APIError{HTTPStatus: http.StatusBadRequest, Err: err}
	}
	if !table.replace(*p.Gen, p.Routes) {
		return writeJSON(w, http.StatusConflict, map[string]uint64{"gen": table.activity().Gen})
	}
	return writeJSON(w, http.StatusOK, map[string]uint64{"gen": *p.Gen})
}

func (p *statePut) validate() error {
	if p.Gen == nil {
		return errors.New("gen is required")
	}
	if len(p.Routes) > maxRoutes {
		return fmt.Errorf("at most %d routes", maxRoutes)
	}
	for id, tr := range p.Routes {
		if !validRoute(id) {
			return errors.New("a route is not a route id")
		}
		switch tr.State {
		case stateAwake:
			if len(tr.Dials) > maxDialsPerRoute {
				return fmt.Errorf("route %s: at most %d dials", id, maxDialsPerRoute)
			}
			for _, d := range tr.Dials {
				if !validDial(d) {
					return fmt.Errorf("route %s: a dial is not ip:port", id)
				}
			}
		case stateAsleep:
			if len(tr.Dials) > 0 {
				return fmt.Errorf("route %s: an asleep route has no dials", id)
			}
		default:
			return fmt.Errorf("route %s: state must be awake or asleep", id)
		}
	}
	return nil
}

func validDial(d string) bool {
	ap, err := netip.ParseAddrPort(d)
	return err == nil && ap.Port() != 0 && ap.Addr().Zone() == "" && ap.String() == d
}

func getActivity(w http.ResponseWriter, r *http.Request) error {
	if r.Method != http.MethodGet {
		return caddy.APIError{HTTPStatus: http.StatusMethodNotAllowed, Err: errors.New("method not allowed")}
	}
	return writeJSON(w, http.StatusOK, table.activity())
}

func writeJSON(w http.ResponseWriter, status int, v any) error {
	b, err := json.Marshal(v)
	if err != nil {
		return err
	}
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	_, err = w.Write(b)
	return err
}
