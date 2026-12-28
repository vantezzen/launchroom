package commands

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/dbtunnel"
)

const (
	databasesWrite = "write"
	databasesRead  = "read"
	databasesOff   = "off"

	databaseMinutes  = 240 // the dashboard shortens it to its own maximum (2 hours by default)
	databaseWait     = 45 * time.Second
	databaseInterval = 700 * time.Millisecond
)

// databases are the ones opened for one `launchroom run`.
type databases struct {
	app     *App
	client  *api.Client
	ids     []string
	tunnels []*dbtunnel.Tunnel
}

// openDatabases opens the databases remote points to (docs/09 R39) and puts
// their local address and temporary credentials into remote. It says which
// ones stayed closed and why; the command starts either way.
func (a *App) openDatabases(ctx context.Context, s *session, t *target, services []api.Service, remote map[string]string, mode string) *databases {
	d := &databases{app: a, client: s.Client}
	if mode == databasesOff || t.Environment.Kind == api.EnvironmentKindProduction {
		return d
	}
	for _, svc := range services {
		if svc.Kind != api.ServiceKindDatabase {
			continue
		}
		keys := privateAddresses(remote, []api.Service{svc})
		if len(keys) == 0 {
			continue
		}
		access, port, err := d.open(ctx, t, svc, mode == databasesWrite)
		if err != nil {
			if missing := (*api.Error)(nil); errors.As(err, &missing) {
				if missing.Code == "missing_ability" {
					// The same answer for every database.
					how := "run `launchroom login` again and tick \"Connect to databases\" under Custom or Full access"
					if a.Getenv("LAUNCHROOM_TOKEN") != "" {
						how = "use a LAUNCHROOM_TOKEN with the permission \"Connect to databases\""
					}
					a.warn("%s of %s wasn't opened: to allow it, %s.", svc.Name, t.Environment.Name, how)
					return d
				}
				if missing.Code == "not_found" {
					return d // a dashboard from before database accesses
				}
			}
			a.warn("%s of %s wasn't opened: %s", svc.Name, t.Environment.Name, err)
			continue
		}
		changed := useDatabase(remote, svc.Slug, access, port)
		what := "Its rows can be changed, its tables can't."
		if !access.AllowWrites {
			what = "It is read-only."
		}
		if !a.Printer.JSON {
			a.Printer.Info("%s", a.Printer.Dim(fmt.Sprintf("Connected %s of %s for this run (%s). %s", svc.Name, t.Environment.Name, strings.Join(changed, ", "), what)))
		}
	}
	return d
}

func (a *App) warn(format string, args ...any) {
	if !a.Printer.JSON {
		a.Printer.Warning(format, args...)
	}
}

func (d *databases) open(ctx context.Context, t *target, svc api.Service, writes bool) (api.DatabaseAccess, int, error) {
	access, err := d.client.OpenDatabase(ctx, t.Environment.ID, svc.ID, api.OpenDatabaseAccessRequest{AllowWrites: writes, DurationMinutes: databaseMinutes})
	if err != nil {
		return access, 0, err
	}
	d.ids = append(d.ids, access.ID)
	deadline := time.Now().Add(databaseWait)
	for access.Port == nil || access.CertificatePEM == nil || access.Password == nil {
		if access.Status == api.TaskBackedAccessStatusEnded {
			if access.EndReason != nil {
				return access, 0, errors.New(*access.EndReason)
			}
			return access, 0, errors.New("the server closed it")
		}
		if time.Now().After(deadline) {
			return access, 0, errors.New("its server didn't answer in time")
		}
		if err := d.client.Sleep(ctx, databaseInterval); err != nil {
			return access, 0, err
		}
		next, err := d.client.DatabaseAccess(ctx, access.ID)
		if err != nil {
			return access, 0, err
		}
		access = next
	}
	tunnel, err := dbtunnel.Open(ctx, dbtunnel.Remote{
		Addresses: access.Addresses,
		Port:      *access.Port,
		CertPEM:   *access.CertificatePEM,
		Postgres:  access.Engine != nil && *access.Engine == api.SourceDatabaseEnginePostgres,
		OnRefused: (&refusals{databases: d, id: access.ID, name: svc.Name}).explain,
	})
	if err != nil {
		return access, 0, fmt.Errorf("port %d of its server doesn't answer (%w). It is open to %s only. Allow TCP 40100-40199 in the server's and the provider's firewall", *access.Port, err, strings.Join(access.AllowFrom, ", "))
	}
	d.tunnels = append(d.tunnels, tunnel)
	return access, tunnel.Port(), nil
}

// refusals says why a database takes no new connection: at most once a
// minute, since an app without a pool runs into it on every query.
type refusals struct {
	databases *databases
	id, name  string

	mu   sync.Mutex
	last time.Time
}

func (r *refusals) explain(ctx context.Context) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if !r.last.IsZero() && time.Since(r.last) < time.Minute {
		return
	}
	r.last = time.Now()
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	access, err := r.databases.client.DatabaseAccess(ctx, r.id)
	if err == nil && access.Status != api.TaskBackedAccessStatusEnded {
		atOnce := 32
		if access.Engine != nil && *access.Engine == api.SourceDatabaseEnginePostgres {
			atOnce = 10
		}
		r.databases.app.warn("%s took no new connection. It allows you %d new ones a minute and %d at a time. Let your app reuse them with a connection pool of %[3]d or less.", r.name, cmp.Or(access.ConnectionsPerMinute, 20), cmp.Or(access.ConnectionLimit, atOnce))
		return
	}
	if ctx.Err() == nil {
		r.databases.app.warn("The connection to %s has ended. Start `launchroom run` again to open it.", r.name)
	}
}

// close ends every access, also after Ctrl-C. What isn't reached here ends
// on the server when it goes unused.
func (d *databases) close(ctx context.Context) {
	for _, t := range d.tunnels {
		t.Close()
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
	defer cancel()
	for _, id := range d.ids {
		// 401: the token was revoked, which closed it already.
		if err := d.client.EndDatabaseAccess(ctx, id); err != nil && !api.IsStatus(err, http.StatusUnauthorized) && !api.IsStatus(err, http.StatusNotFound) && !api.IsStatus(err, http.StatusForbidden) {
			d.app.warn("Couldn't close a database connection: %s. It ends on its own after 15 minutes.", err)
		}
	}
}

// useDatabase points the variables that name the service slug to the local
// port and returns their keys.
func useDatabase(vars map[string]string, slug string, access api.DatabaseAccess, port int) []string {
	host, localPort, password := "127.0.0.1", strconv.Itoa(port), ""
	if access.Password != nil {
		password = *access.Password
	}
	changed := map[string]bool{}
	for _, key := range privateAddresses(vars, []api.Service{{Slug: slug}}) {
		value := vars[key]
		switch {
		case strings.Contains(value, "://"):
			u, err := url.Parse(value)
			if err != nil {
				continue // still reported as a private address
			}
			u.User = url.UserPassword(access.Username, password)
			u.Host = host + ":" + localPort
			vars[key] = u.String()
		case strings.Contains(value, ":"):
			vars[key] = host + ":" + localPort
		default:
			vars[key] = host
			// DB_HOST comes with DB_PORT, DB_USERNAME and DB_PASSWORD; a
			// bare HOST says nothing about PORT or USER.
			if prefix := hostKey.ReplaceAllString(key, ""); prefix != "" {
				for suffix, v := range map[string]string{"PORT": localPort, "USER": access.Username, "USERNAME": access.Username, "PASSWORD": password, "PASS": password} {
					if _, ok := vars[prefix+suffix]; ok {
						vars[prefix+suffix] = v
						changed[prefix+suffix] = true
					}
				}
			}
		}
		changed[key] = true
	}
	return slices.Sorted(maps.Keys(changed))
}
