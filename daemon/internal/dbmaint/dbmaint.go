// Package dbmaint runs the db_maintenance task (D169, docs/03 §7): table
// sizes, VACUUM (ANALYZE) and VACUUM (FULL, ANALYZE) of a managed Postgres.
//
// The SQL is fixed here. A table name from the dashboard only selects a row
// of the catalog, handed over as a psql variable; the names in the VACUUM
// statement are the catalog's own, quoted. psql runs inside the database's
// container as nobody, with the password in its environment.
//
// VACUUM FULL writes a new copy of the table next to the old one, so it
// starts only when the copy fits (need), and is stopped when the free space
// falls below a floor while it runs: a full disk would take the database
// down. Stopping it, like cancelling the task, ends the server-side backend
// by its application name, because closing psql's stream doesn't.
package dbmaint

import (
	"bytes"
	"cmp"
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"path"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/access"
	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

const (
	execUser = "65534:65534"
	// appPrefix starts the application_name of every maintenance backend.
	appPrefix = "launchroom-maintenance"
	// inspectTimeout bounds the catalog query, lockWait how long VACUUM
	// FULL waits for its lock (every query on the table queues behind it).
	inspectTimeout = 60 * time.Second
	lockWait       = 10 * time.Second
	stopTimeout    = 20 * time.Second
	watchInterval  = 2 * time.Second
	maxOutput      = 1 << 20

	mb = int64(1) << 20
	gb = int64(1) << 30
)

// Docker is what the handler needs.
type Docker interface {
	docker.ContainerLister
	docker.Execer
}

// Options configures the handler.
type Options struct {
	Docker Docker
	// Env opens a workload's environment (the database password).
	Env func(state.WorkloadID) (map[string]secret.Secret, error)
	// HostFree is the free space of the disk the workload's data is on, used
	// when the container has no df.
	HostFree func(state.WorkloadID) (int64, bool)
	// Watch is how often the free space is read during VACUUM FULL.
	Watch time.Duration
	Now   func() time.Time
	Log   *slog.Logger
}

// Refusal is an action that didn't run, or was stopped, for a typed reason.
type Refusal struct {
	Reason state.DBMaintenanceRefusal
	Msg    string
}

func (r *Refusal) Error() string { return r.Msg }

type runner struct {
	o    Options
	mu   sync.Mutex
	busy map[state.WorkloadID]bool
}

// Handler returns the task handler.
func Handler(o Options) tasks.Handler {
	if o.Watch <= 0 {
		o.Watch = watchInterval
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	r := &runner{o: o, busy: map[state.WorkloadID]bool{}}
	return r.task
}

func (r *runner) task(ctx context.Context, t state.Task) (state.TaskResults, error) {
	spec, ok := t.Spec.(*state.DbMaintenanceSpec)
	if !ok {
		return state.TaskResults{}, errors.New("db_maintenance: unexpected spec")
	}
	if err := spec.Validate(); err != nil {
		return state.TaskResults{}, err
	}
	res := &state.DbMaintenanceResult{Action: spec.Action, MeasuredAt: r.o.Now().UTC(), Tables: []state.DbTableStat{}}
	err := r.run(ctx, spec, res)
	var ref *Refusal
	if errors.As(err, &ref) {
		res.Refusal = ref.Reason
		return state.TaskResults{DbMaintenance: res}, err
	}
	if err != nil {
		return state.TaskResults{}, err
	}
	return state.TaskResults{DbMaintenance: res}, nil
}

func (r *runner) run(ctx context.Context, spec *state.DbMaintenanceSpec, res *state.DbMaintenanceResult) error {
	r.mu.Lock()
	if r.busy[spec.Workload] {
		r.mu.Unlock()
		return busy()
	}
	r.busy[spec.Workload] = true
	r.mu.Unlock()
	defer func() {
		r.mu.Lock()
		delete(r.busy, spec.Workload)
		r.mu.Unlock()
	}()

	c, err := docker.WorkloadContainer(ctx, r.o.Docker, spec.Workload)
	if err != nil {
		return err
	}
	if c == nil || !c.Running() {
		return errors.New("the database isn't running on this server")
	}
	env, err := r.o.Env(spec.Workload)
	if err != nil {
		return err
	}
	l, err := dbengine.LoginOf(spec.Engine, env)
	if err != nil {
		return err
	}
	pg := &postgres{r: r, container: c.ID, workload: spec.Workload, login: l, app: appPrefix + "-" + token(), mask: secret.NewMasker(l.Password)}

	before, err := pg.inspect(ctx, spec.Table)
	if err != nil {
		return err
	}
	pg.fill(ctx, before, res)
	if spec.Action == state.DBInspect {
		return nil
	}
	if before.Running > 0 {
		return busy()
	}
	target := before.target(spec.Table)
	if spec.Table != nil && target == nil {
		return &Refusal{state.DBRefusedTableMissing, fmt.Sprintf("the table %s.%s doesn't exist any more", schemaOf(spec.Table), spec.Table.Name)}
	}
	size := before.DatabaseBytes
	if target != nil {
		size = target.TotalBytes
	}
	res.BeforeBytes = &size

	stmt := "VACUUM (ANALYZE)"
	if spec.Action == state.DBVacuumFull {
		stmt = "VACUUM (FULL, ANALYZE)"
		need := before.need(target, res.DiskBytes)
		res.NeededBytes = &need
		if res.FreeBytes == nil {
			return &Refusal{state.DBRefusedFreeUnknown, "the free space on this server couldn't be read, so the table wasn't rewritten"}
		}
		if *res.FreeBytes < need {
			return &Refusal{state.DBRefusedNoSpace, fmt.Sprintf("rewriting the table needs %s of free space and %s are free", human(need), human(*res.FreeBytes))}
		}
	}
	if target != nil {
		name, err := target.quoted()
		if err != nil {
			return err
		}
		stmt += " " + name
	}
	started := r.o.Now()
	r.o.Log.Info("database maintenance started", "workload", spec.Workload, "action", spec.Action)
	if err := pg.vacuum(ctx, stmt, spec.Action == state.DBVacuumFull, reserve(res.DiskBytes)/2); err != nil {
		return err
	}
	res.DurationMs = r.o.Now().Sub(started).Milliseconds()
	after, err := pg.inspect(ctx, spec.Table)
	if err != nil {
		return err
	}
	res.MeasuredAt = r.o.Now().UTC()
	pg.fill(ctx, after, res)
	left := after.DatabaseBytes
	if spec.Table != nil {
		t := after.target(spec.Table)
		if t == nil {
			return nil // dropped meanwhile: there is no size to compare
		}
		left = t.TotalBytes
	}
	res.AfterBytes = &left
	r.o.Log.Info("database maintenance finished", "workload", spec.Workload, "action", spec.Action, "before", size, "after", left)
	return nil
}

func busy() error {
	return &Refusal{state.DBRefusedBusy, "another cleanup is running on this database"}
}

// catalog is the answer of inspectSQL.
type catalog struct {
	Version       int     `json:"version"`
	DatabaseBytes int64   `json:"databaseBytes"`
	DataDir       string  `json:"dataDir"`
	WalLevel      string  `json:"walLevel"`
	WalKept       bool    `json:"walKept"`
	MaxWalBytes   int64   `json:"maxWalBytes"`
	Running       int     `json:"running"`
	TableCount    int     `json:"tableCount"`
	Tables        []table `json:"tables"`
}

type table struct {
	Schema     string     `json:"schema"`
	Name       string     `json:"name"`
	TotalBytes int64      `json:"totalBytes"`
	HeapBytes  int64      `json:"heapBytes"`
	ToastBytes int64      `json:"toastBytes"`
	IndexBytes int64      `json:"indexBytes"`
	LiveRows   int64      `json:"liveRows"`
	DeadRows   int64      `json:"deadRows"`
	ToastRows  int64      `json:"toastRows"`
	RowBytes   *float64   `json:"rowBytes"`
	Indexes    []index    `json:"indexes"`
	VacuumedAt *time.Time `json:"vacuumedAt"`
}

// index is one index of a table. KeyBytes is the average width of its
// columns, nil when it can't be told from the statistics (expressions, or
// anything but a B-tree).
type index struct {
	Bytes    int64    `json:"bytes"`
	KeyBytes *float64 `json:"keyBytes"`
}

// inspectSQL reads everything in one statement. lr_schema and lr_table are
// psql variables (:'x' quotes them); the table they name is always in the
// answer, besides the largest ones.
//
// Rows come from the statistics collector, and from reltuples when it has
// none (it is emptied by a crash). RowBytes is the average stored row from
// pg_stats: header and line pointer (28 bytes) plus the column widths.
const inspectSQL = `WITH t AS (
  SELECT c.oid, n.nspname, c.relname, c.reltuples, c.reltoastrelid,
    COALESCE(pg_total_relation_size(c.oid), 0) AS total, COALESCE(pg_relation_size(c.oid), 0) AS heap,
    COALESCE(pg_indexes_size(c.oid), 0) AS idx,
    CASE WHEN c.reltoastrelid <> 0 THEN COALESCE(pg_total_relation_size(c.reltoastrelid), 0) ELSE 0 END AS toast
  FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
  WHERE c.relkind IN ('r','m') AND c.relpersistence <> 't'
    AND n.nspname NOT IN ('pg_catalog','information_schema') AND n.nspname NOT LIKE 'pg\_toast%' AND n.nspname NOT LIKE 'pg\_temp%'
), top AS (
  SELECT * FROM t ORDER BY (nspname = :'lr_schema' AND relname = :'lr_table') DESC, total DESC LIMIT 60
), d AS (
  SELECT top.*, s.n_live_tup AS live, s.n_dead_tup AS dead, GREATEST(s.last_vacuum, s.last_autovacuum) AS vacuumed,
    COALESCE(ts.n_live_tup, 0) AS toastlive,
    (SELECT 28 + sum((1 - p.null_frac) * p.avg_width) FROM pg_stats p WHERE p.schemaname = top.nspname AND p.tablename = top.relname AND NOT p.inherited) AS width,
    (SELECT json_agg(json_build_object('bytes', COALESCE(pg_relation_size(i.indexrelid), 0), 'keyBytes',
      CASE WHEN am.amname = 'btree' AND NOT 0 = ANY (i.indkey::int2[]) THEN (
        SELECT CASE WHEN count(p.attname) = count(*) THEN sum(p.avg_width) END
        FROM unnest(i.indkey::int2[]) k JOIN pg_attribute a ON a.attrelid = top.oid AND a.attnum = k
        LEFT JOIN pg_stats p ON p.schemaname = top.nspname AND p.tablename = top.relname AND p.attname = a.attname AND NOT p.inherited
      ) END)) FROM pg_index i JOIN pg_class ic ON ic.oid = i.indexrelid JOIN pg_am am ON am.oid = ic.relam WHERE i.indrelid = top.oid) AS indexes
  FROM top LEFT JOIN pg_stat_all_tables s ON s.relid = top.oid LEFT JOIN pg_stat_all_tables ts ON ts.relid = top.reltoastrelid AND top.reltoastrelid <> 0
)
SELECT json_build_object(
  'version', current_setting('server_version_num')::int,
  'databaseBytes', pg_database_size(current_database()),
  'dataDir', current_setting('data_directory'),
  'walLevel', current_setting('wal_level'),
  'walKept', current_setting('archive_mode') <> 'off' OR EXISTS (SELECT 1 FROM pg_replication_slots),
  'maxWalBytes', pg_size_bytes(current_setting('max_wal_size')),
  'running', (SELECT count(*) FROM pg_stat_activity WHERE application_name LIKE 'launchroom-maintenance-%' AND pid <> pg_backend_pid()),
  'tableCount', (SELECT count(*) FROM t),
  'tables', COALESCE((SELECT json_agg(json_build_object(
    'schema', nspname, 'name', relname, 'totalBytes', total, 'heapBytes', heap, 'toastBytes', toast, 'indexBytes', idx,
    'liveRows', CASE WHEN COALESCE(live, 0) = 0 AND COALESCE(dead, 0) = 0 THEN GREATEST(reltuples, 0)::bigint ELSE live END,
    'deadRows', COALESCE(dead, 0), 'toastRows', toastlive, 'rowBytes', width, 'indexes', COALESCE(indexes, '[]'::json), 'vacuumedAt', vacuumed)) FROM d), '[]'::json));
`

func (c *catalog) target(ref *state.TableRef) *table {
	if ref == nil {
		return nil
	}
	for i := range c.Tables {
		if c.Tables[i].Schema == schemaOf(ref) && c.Tables[i].Name == string(ref.Name) {
			return &c.Tables[i]
		}
	}
	return nil
}

func schemaOf(ref *state.TableRef) string {
	if ref.Schema == "" {
		return "public"
	}
	return string(ref.Schema)
}

// quoted is the catalog's name as SQL; names outside the protocol's grammar
// are refused before they are quoted.
func (t *table) quoted() (string, error) {
	for _, n := range []string{t.Schema, t.Name} {
		if err := state.TableName(n).Validate(); err != nil {
			return "", err
		}
	}
	s, err := access.QuoteIdent(t.Schema)
	if err != nil {
		return "", err
	}
	n, err := access.QuoteIdent(t.Name)
	return s + "." + n, err
}

// live estimates the bytes a rewritten copy of the table takes, indexes
// apart; ok is false without statistics. A TOAST chunk is counted as a full
// one, so the estimate errs on the large side.
func (t *table) live() (heap, index int64, ok bool) {
	if t.RowBytes == nil {
		return 0, 0, false
	}
	const pageFill, toastChunk = 1.05, 2100
	main := min(int64(float64(t.LiveRows)**t.RowBytes*pageFill), t.HeapBytes)
	toast := min(t.ToastRows*toastChunk, t.ToastBytes)
	// VACUUM never shrinks an index, so its size says nothing about the rows
	// left: a B-tree entry is its key, padded, plus 12 bytes, on pages 90 %
	// full. Other indexes are taken to shrink like the table.
	share := 1.0
	if t.HeapBytes > 0 {
		share = float64(main) / float64(t.HeapBytes)
	}
	known := int64(0)
	for _, i := range t.Indexes {
		known += i.Bytes
		if i.KeyBytes == nil {
			index += int64(float64(i.Bytes) * share)
			continue
		}
		index += min(int64(float64(t.LiveRows)*(*i.KeyBytes+7+12)/0.9)+2*8192, i.Bytes)
	}
	index += int64(float64(max(t.IndexBytes-known, 0)) * share)
	return main + toast, index, true
}

// reclaimable estimates what a rewrite gives back (nil: unknown).
func (t *table) reclaimable() *int64 {
	heap, index, ok := t.live()
	if !ok {
		return nil
	}
	v := max(t.TotalBytes-heap-index, 0)
	return &v
}

// need is the free space VACUUM FULL of t asks for: the new copy (a fifth
// more than estimated, never more than the table now; the whole table
// without statistics), the sort files of its index builds, the WAL it
// writes, and the reserve. WAL is as large as the copy while something keeps
// it (archiving, replication slots); otherwise checkpoints recycle it at
// about max_wal_size, doubled here. wal_level minimal writes next to none.
func (c *catalog) need(t *table, disk *int64) int64 {
	copySize, index := t.TotalBytes, t.IndexBytes
	if h, i, ok := t.live(); ok {
		copySize, index = min((h+i)*6/5, t.TotalBytes), min(i*6/5, t.IndexBytes)
	}
	wal := copySize
	switch {
	case c.WalLevel == "minimal":
		wal = 0
	case !c.WalKept:
		wal = min(copySize, 2*c.MaxWalBytes)
	}
	return copySize + index + wal + reserve(disk)
}

// reserve is the space that stays free for the app to go on writing: 1 % of
// the disk, between 512 MB and 2 GB. A running VACUUM FULL is stopped at
// half of it.
func reserve(disk *int64) int64 {
	if disk == nil {
		return 512 * mb
	}
	return storagevol.Reserve(*disk)
}

type postgres struct {
	r         *runner
	container string
	workload  state.WorkloadID
	login     dbengine.Login
	app       string
	mask      *secret.Masker
}

// psql runs one script from stdin with fixed argv.
func (pg *postgres) psql(ctx context.Context, script, app, options string, vars ...string) (string, error) {
	argv := []string{"psql", "-X", "-q", "-A", "-t", "-v", "ON_ERROR_STOP=1"}
	for _, v := range vars {
		argv = append(argv, "-v", v)
	}
	argv = append(argv, "--host=127.0.0.1", "--username="+pg.login.User, "--dbname="+pg.login.Database)
	out := &limited{}
	res, err := pg.r.o.Docker.ExecStream(ctx, pg.container, docker.ExecOptions{
		Argv: argv, User: execUser, Stdin: strings.NewReader(script), Stdout: out,
		Env: []string{"HOME=/tmp", "PGPASSWORD=" + pg.login.Password, "PGAPPNAME=" + app, "PGCONNECT_TIMEOUT=20", "PGOPTIONS=" + options},
	})
	if err != nil {
		return "", err
	}
	if res.ExitCode != 0 {
		return "", errors.New(state.Clip(strings.TrimSpace(pg.mask.Mask(res.Stderr)), 1000))
	}
	return out.b.String(), nil
}

func (pg *postgres) inspect(ctx context.Context, ref *state.TableRef) (*catalog, error) {
	schema, name := "", ""
	if ref != nil {
		schema, name = schemaOf(ref), string(ref.Name)
	}
	ictx, cancel := context.WithTimeout(ctx, inspectTimeout+10*time.Second)
	defer cancel()
	out, err := pg.psql(ictx, inspectSQL, "launchroom",
		"-c statement_timeout="+strconv.FormatInt(inspectTimeout.Milliseconds(), 10)+" -c default_transaction_read_only=on -c timezone=UTC",
		"lr_schema="+schema, "lr_table="+name)
	if err != nil {
		if ctx.Err() == nil && (errors.Is(err, context.DeadlineExceeded) || strings.Contains(err.Error(), "statement timeout")) {
			return nil, errors.New("the database is too busy: reading the table sizes took longer than a minute")
		}
		return nil, err
	}
	var c catalog
	if err := json.Unmarshal([]byte(out), &c); err != nil {
		return nil, fmt.Errorf("unexpected answer from the catalog: %w", err)
	}
	return &c, nil
}

// fill writes the sizes into res.
func (pg *postgres) fill(ctx context.Context, c *catalog, res *state.DbMaintenanceResult) {
	res.ServerVersion, res.DatabaseBytes, res.TableCount = c.Version, c.DatabaseBytes, c.TableCount
	res.FreeBytes, res.DiskBytes = nil, nil
	if free, disk, ok := pg.space(ctx, c.DataDir); ok {
		res.FreeBytes = &free
		if disk > 0 {
			res.DiskBytes = &disk
		}
	}
	res.Tables = []state.DbTableStat{}
	ts := slices.Clone(c.Tables)
	slices.SortStableFunc(ts, func(a, b table) int { return cmp.Compare(b.TotalBytes, a.TotalBytes) })
	for _, t := range ts {
		if len(res.Tables) == state.MaxDBMaintenanceTables {
			break
		}
		if state.TableName(t.Schema).Validate() != nil || state.TableName(t.Name).Validate() != nil {
			continue // only names a task can address again
		}
		res.Tables = append(res.Tables, state.DbTableStat{
			Schema: state.TableName(t.Schema), Name: state.TableName(t.Name), TotalBytes: t.TotalBytes, IndexBytes: t.IndexBytes,
			LiveRows: max(t.LiveRows, 0), DeadRows: max(t.DeadRows, 0), ReclaimableBytes: t.reclaimable(),
			FullNeedsBytes: c.need(&t, res.DiskBytes), VacuumedAt: t.VacuumedAt,
		})
	}
}

// space reads the filesystem of the data directory with df inside the
// container, so it is right for whatever disk the volume is on. The data
// directory may be closed to nobody: its parents are tried, which are on the
// same volume or, above it, on Docker's own disk.
func (pg *postgres) space(ctx context.Context, dir string) (free, disk int64, ok bool) {
	dctx, cancel := context.WithTimeout(ctx, 15*time.Second)
	defer cancel()
	for d := path.Clean(dir); path.IsAbs(d) && d != "/"; d = path.Dir(d) {
		out := &limited{}
		res, err := pg.r.o.Docker.ExecStream(dctx, pg.container, docker.ExecOptions{Argv: []string{"df", "-P", "-k", d}, User: execUser, Stdout: out})
		if err != nil {
			break
		}
		if res.ExitCode == 0 {
			if free, disk, ok = parseDF(out.b.String()); ok {
				return free, disk, true
			}
		}
	}
	if pg.r.o.HostFree != nil {
		free, ok = pg.r.o.HostFree(pg.workload)
	}
	return free, 0, ok
}

// parseDF reads POSIX df output in 1024-byte blocks.
func parseDF(out string) (free, disk int64, ok bool) {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	f := strings.Fields(lines[len(lines)-1])
	if len(lines) < 2 || len(f) < 6 {
		return 0, 0, false
	}
	total, err1 := strconv.ParseInt(f[1], 10, 64)
	avail, err2 := strconv.ParseInt(f[3], 10, 64)
	return max(avail, 0) << 10, total << 10, err1 == nil && err2 == nil && total > 0
}

// vacuum runs stmt until it ends, ctx is done, or (watched) the free space
// falls below floor.
func (pg *postgres) vacuum(ctx context.Context, stmt string, watched bool, floor int64) error {
	// Parallel workers share memory through /dev/shm, 64 MB by default in a
	// container: too small for a large index, so there are none.
	options := "-c statement_timeout=0 -c max_parallel_maintenance_workers=0"
	if watched {
		options += " -c lock_timeout=" + strconv.FormatInt(lockWait.Milliseconds(), 10)
	}
	vctx, cancel := context.WithCancel(ctx)
	defer cancel()
	var lowSpace bool
	var wg sync.WaitGroup
	if watched {
		wg.Go(func() {
			t := time.NewTicker(pg.r.o.Watch)
			defer t.Stop()
			dir, _ := pg.psql(vctx, "SHOW data_directory;\n", "launchroom", "")
			for {
				select {
				case <-vctx.Done():
					return
				case <-t.C:
				}
				if free, _, ok := pg.space(vctx, strings.TrimSpace(dir)); ok && vctx.Err() == nil && free < floor {
					lowSpace = true
					cancel()
					return
				}
			}
		})
	}
	_, err := pg.psql(vctx, stmt+";\n", pg.app, options)
	stopped := vctx.Err() != nil
	cancel()
	wg.Wait()
	if stopped {
		pg.stop(ctx)
	}
	switch {
	case err == nil:
		return nil
	case ctx.Err() != nil:
		return ctx.Err()
	case lowSpace, strings.Contains(err.Error(), "No space left on device"):
		return &Refusal{state.DBRefusedSpaceRanOut, "free space ran low while the table was rewritten, so it was stopped; the table is unchanged"}
	case strings.Contains(err.Error(), "lock timeout"):
		return &Refusal{state.DBRefusedLocked, "other queries kept the table locked"}
	}
	return err
}

// stop ends the backend of this run and waits until it is gone, so its
// half-written copy is removed before the task reports.
func (pg *postgres) stop(ctx context.Context) {
	sctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), stopTimeout)
	defer cancel()
	for {
		out, err := pg.psql(sctx, "SELECT count(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE application_name = :'lr_app' AND pid <> pg_backend_pid();\n",
			"launchroom", "-c statement_timeout=10000", "lr_app="+pg.app)
		if err != nil {
			pg.r.o.Log.Warn("stopping database maintenance failed", "err", err)
			return
		}
		if strings.TrimSpace(out) == "0" {
			return
		}
		select {
		case <-sctx.Done():
			return
		case <-time.After(300 * time.Millisecond):
		}
	}
}

// limited keeps at most maxOutput bytes.
type limited struct{ b bytes.Buffer }

func (l *limited) Write(p []byte) (int, error) {
	if l.b.Len()+len(p) > maxOutput {
		return 0, errors.New("the answer is too large")
	}
	return l.b.Write(p)
}

func token() string {
	b := make([]byte, 8)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

func human(n int64) string {
	if n >= gb {
		return strconv.FormatFloat(float64(n)/float64(gb), 'f', 1, 64) + " GB"
	}
	return strconv.FormatInt(n/mb, 10) + " MB"
}
