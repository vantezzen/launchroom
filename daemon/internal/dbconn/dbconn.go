// Package dbconn reads once a minute how many client connections the managed
// Postgres, MySQL and MariaDB databases of this server have open and how
// many they allow (D180, docs/15 §1). The client in the database's own
// container asks over loopback, with the password in its environment.
//
// The answer matters most when every connection is taken. MySQL and MariaDB
// keep one more for root. Postgres keeps some for superusers, but launchroom's
// apps sign in as one and can take those too, so there the refusal itself is
// the answer: every connection is in use. The limit is then the last one
// read, or the one in Postgres' control file.
package dbconn

import (
	"bytes"
	"context"
	"errors"
	"log/slog"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	// Interval is how often every database is asked.
	Interval    = time.Minute
	readTimeout = 10 * time.Second
	workers     = 4
	execUser    = "65534:65534"
	maxOutput   = 64 << 10
)

// Docker is what the reader needs.
type Docker interface {
	docker.ContainerLister
	docker.Execer
}

// Options configures a Reader.
type Options struct {
	Docker Docker
	// State is the verified NodeState (nil: none yet).
	State func() *state.NodeState
	// Env opens a workload's environment (the database password).
	Env func(state.WorkloadID) (map[string]secret.Secret, error)
	// Record takes a reading.
	Record func(w state.WorkloadID, used, limit int64)
	Log    *slog.Logger
}

// Reader reads the connection counts.
type Reader struct {
	o  Options
	mu sync.Mutex
	// limits is the last limit read per workload.
	limits map[state.WorkloadID]int64
}

// New returns a Reader.
func New(o Options) *Reader {
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	return &Reader{o: o, limits: map[state.WorkloadID]int64{}}
}

// Run reads every Interval until ctx is done.
func (r *Reader) Run(ctx context.Context) {
	t := time.NewTimer(untilNext(time.Now()))
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			r.Read(ctx)
			t.Reset(untilNext(time.Now()))
		}
	}
}

// untilNext is the time until the middle of a minute. Samples are kept per
// minute, and a reading near its edge would leave one minute without any.
func untilNext(now time.Time) time.Duration {
	next := now.Truncate(Interval).Add(Interval / 2)
	if !next.After(now) {
		next = next.Add(Interval)
	}
	return next.Sub(now)
}

// engineOf is the engine to ask w about, "" for everything else: a database
// that serves on its engine's port (not a command that uses its image).
func engineOf(w *state.WorkloadSpec) state.DatabaseEngine {
	e := w.Engine()
	switch e {
	case state.EnginePostgres, state.EngineMySQL, state.EngineMariaDB:
	default:
		return ""
	}
	if w.Port == nil || int(*w.Port) != dbengine.Of(e).Port || w.Schedule != nil {
		return ""
	}
	return e
}

// Read asks every running database once. One that can't be read is left out
// of this minute.
func (r *Reader) Read(ctx context.Context) {
	ns := r.o.State()
	if ns == nil {
		return
	}
	engines := map[state.WorkloadID]state.DatabaseEngine{}
	for i := range ns.Workloads {
		if e := engineOf(&ns.Workloads[i]); e != "" {
			engines[ns.Workloads[i].ID] = e
		}
	}
	r.mu.Lock()
	for id := range r.limits {
		if engines[id] == "" {
			delete(r.limits, id)
		}
	}
	r.mu.Unlock()
	if len(engines) == 0 {
		return
	}
	lctx, cancel := context.WithTimeout(ctx, readTimeout)
	cs, err := r.o.Docker.ListContainers(lctx, nil)
	cancel()
	if err != nil {
		r.o.Log.Debug("listing containers for connection counts failed", "err", err)
		return
	}
	sem := make(chan struct{}, workers)
	var wg sync.WaitGroup
	for id, engine := range engines {
		c := docker.PickWorkload(cs, id)
		if c == nil || c.State != docker.StateRunning || c.NoAnswer {
			continue
		}
		wg.Add(1)
		go func() {
			defer wg.Done()
			sem <- struct{}{}
			defer func() { <-sem }()
			rctx, cancel := context.WithTimeout(ctx, readTimeout)
			defer cancel()
			used, limit, err := r.read(rctx, id, engine, c.ID)
			if err != nil {
				r.o.Log.Debug("reading a database's connections failed", "workload", id, "err", err)
				return
			}
			r.o.Record(id, used, limit)
		}()
	}
	wg.Wait()
}

func (r *Reader) read(ctx context.Context, id state.WorkloadID, engine state.DatabaseEngine, container string) (used, limit int64, err error) {
	env, err := r.o.Env(id)
	if err != nil {
		return 0, 0, err
	}
	l, err := dbengine.LoginOf(engine, env)
	if err != nil {
		return 0, 0, err
	}
	var full bool
	if engine == state.EnginePostgres {
		used, limit, full, err = r.postgres(ctx, container, l)
	} else {
		used, limit, full, err = r.mysql(ctx, container, engine, l)
	}
	if err != nil {
		return 0, 0, err
	}
	if !full {
		r.mu.Lock()
		r.limits[id] = limit
		r.mu.Unlock()
		return used, limit, nil
	}
	r.mu.Lock()
	limit = r.limits[id]
	r.mu.Unlock()
	if limit == 0 && engine == state.EnginePostgres {
		limit = r.controlLimit(ctx, container)
	}
	if limit == 0 {
		return 0, 0, errors.New("every connection is taken and the limit isn't known")
	}
	return limit, limit, nil
}

const postgresSQL = "SELECT (SELECT count(*) FROM pg_stat_activity WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()), current_setting('max_connections');\n"

func (r *Reader) postgres(ctx context.Context, container string, l dbengine.Login) (used, limit int64, full bool, err error) {
	out, stderr, err := r.exec(ctx, container, docker.ExecOptions{
		Argv: []string{"psql", "-X", "-q", "-A", "-t", "-F", " ", "-v", "ON_ERROR_STOP=1", "--host=127.0.0.1", "--username=" + l.User, "--dbname=" + l.Database},
		User: execUser, Stdin: strings.NewReader(postgresSQL),
		Env: []string{"HOME=/tmp", "PGPASSWORD=" + l.Password, "PGAPPNAME=launchroom", "PGCONNECT_TIMEOUT=5", "PGOPTIONS=-c statement_timeout=5000"},
	})
	if err != nil {
		return 0, 0, strings.Contains(stderr, "too many clients already") || strings.Contains(stderr, "remaining connection slots are reserved"), errUnless(err, stderr,
			"too many clients already", "remaining connection slots are reserved")
	}
	used, limit, err = pair(strings.Fields(out))
	return used, limit, false, err
}

// controlLimit is max_connections of the running server as Postgres keeps it
// in its control file (0: not readable). It needs no connection.
func (r *Reader) controlLimit(ctx context.Context, container string) int64 {
	out, _, err := r.exec(ctx, container, docker.ExecOptions{Argv: []string{"pg_controldata"}, User: "postgres", Env: []string{"LC_ALL=C"}})
	if err != nil {
		return 0
	}
	for line := range strings.Lines(out) {
		if v, ok := strings.CutPrefix(line, "max_connections setting:"); ok {
			n, _ := strconv.ParseInt(strings.TrimSpace(v), 10, 64)
			return n
		}
	}
	return 0
}

const mysqlSQL = "SELECT @@GLOBAL.max_connections;\nSHOW GLOBAL STATUS LIKE 'Threads_connected';\n"

func (r *Reader) mysql(ctx context.Context, container string, engine state.DatabaseEngine, l dbengine.Login) (used, limit int64, full bool, err error) {
	logins := [][2]string{{l.User, l.Password}}
	if l.Root != "" {
		logins = [][2]string{{"root", l.Root}, logins[0]}
	}
	var stderr, out string
	for _, login := range logins {
		out, stderr, err = r.exec(ctx, container, docker.ExecOptions{
			Argv: []string{dbengine.Client(engine), "--protocol=tcp", "--host=127.0.0.1", "--user=" + login[0], "--connect-timeout=5", "-N", "-B"},
			User: execUser, Stdin: strings.NewReader(mysqlSQL), Env: []string{"HOME=/tmp", "MYSQL_PWD=" + login[1]},
		})
		if err == nil || !strings.Contains(stderr, "ERROR 1045") { // not a wrong password
			break
		}
	}
	if err != nil {
		return 0, 0, strings.Contains(stderr, "ERROR 1040"), errUnless(err, stderr, "ERROR 1040")
	}
	// "151", then "Threads_connected	4": launchroomd's own is one of them.
	f := strings.Fields(out)
	if len(f) != 3 {
		return 0, 0, false, errors.New("unexpected answer")
	}
	used, limit, err = pair([]string{f[2], f[0]})
	return max(used-1, 0), limit, false, err
}

func pair(f []string) (used, limit int64, err error) {
	if len(f) != 2 {
		return 0, 0, errors.New("unexpected answer")
	}
	if used, err = strconv.ParseInt(f[0], 10, 64); err != nil {
		return 0, 0, errors.New("unexpected answer")
	}
	if limit, err = strconv.ParseInt(f[1], 10, 64); err != nil || limit < 1 {
		return 0, 0, errors.New("unexpected answer")
	}
	return used, limit, nil
}

// errUnless is err, or nil when stderr has one of the texts.
func errUnless(err error, stderr string, texts ...string) error {
	for _, t := range texts {
		if strings.Contains(stderr, t) {
			return nil
		}
	}
	return err
}

// exec runs one client; stderr is returned to be matched, never logged.
func (r *Reader) exec(ctx context.Context, container string, o docker.ExecOptions) (stdout, stderr string, err error) {
	out := &limited{}
	o.Stdout = out
	res, err := r.o.Docker.ExecStream(ctx, container, o)
	if err != nil {
		return "", res.Stderr, err
	}
	if res.ExitCode != 0 {
		return "", res.Stderr, errors.New("the client exited with " + strconv.Itoa(res.ExitCode))
	}
	return out.b.String(), res.Stderr, nil
}

type limited struct{ b bytes.Buffer }

func (l *limited) Write(p []byte) (int, error) {
	if l.b.Len()+len(p) > maxOutput {
		return 0, errors.New("the answer is too long")
	}
	return l.b.Write(p)
}
