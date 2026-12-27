package backup

import (
	"context"
	"errors"
	"fmt"
	"net"
	"net/url"
	"slices"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Copies for major version upgrades (D148, docs/14 §15): a db_import with a
// `workload` source copies every database of another database workload of
// this server (the old major version) into the target workload (the new
// one, started next to it on a new volume). The dump runs with the
// target's own, newer client tools in the usual import throwaway, so a
// logical dump of the older server loads into the newer one; afterwards
// launchroomd counts every table's rows exactly on both sides and fails
// when anything differs. The old workload and its volume are only read.

// maxCountBatch bounds how many tables one MySQL count statement sums.
const maxCountBatch = 200

// errCopyMismatch marks a verification that found different contents.
var errCopyMismatch = errors.New("the copy doesn't match the source")

// workloadSource is the old database workload of a copy.
type workloadSource struct {
	container string
	login     dbengine.Login
	host      string // its address on the shared environment network
}

func (e *Engine) workloadSource(ctx context.Context, spec *state.DbImportSpec, t *importTarget) (*workloadSource, error) {
	id := spec.Source.Workload
	env, err := e.workloadEnv(id)
	if err != nil {
		return nil, err
	}
	login, err := dbengine.LoginOf(spec.Engine, env)
	if err != nil {
		return nil, err
	}
	rt, err := e.o.Workload(id)
	if err != nil {
		return nil, err
	}
	// Both run in one environment: the copy never crosses networks.
	if rt.Network != t.rt.Network {
		return nil, errors.New("backup: the source workload isn't on the target's environment network")
	}
	container, err := e.container(ctx, id)
	if err != nil {
		return nil, err
	}
	c, err := e.o.Runtime.InspectContainer(ctx, container)
	if err != nil {
		return nil, err
	}
	ip, ok := c.Networks[rt.Network]
	if !ok || !ip.IsValid() {
		return nil, fmt.Errorf("backup: the source database has no address on its environment network %s", rt.Network)
	}
	return &workloadSource{container: container, login: login, host: ip.String()}, nil
}

// conn is the source's database db as a connection (it holds a secret).
func (w *workloadSource) conn(engine state.DatabaseEngine, db string) *sourceConn {
	facts := dbengine.Of(engine)
	user, pw := w.login.User, w.login.Password
	if db != w.login.Database && w.login.Root != "" && engine != state.EnginePostgres {
		user, pw = "root", w.login.Root
	}
	u := url.URL{Scheme: facts.URLSchemes[0], User: url.UserPassword(user, pw), Host: net.JoinHostPort(w.host, facts.PortText()), Path: "/" + db}
	return &sourceConn{raw: u.String(), scheme: facts.URLSchemes[0], host: w.host, port: facts.PortText(), user: user, pw: pw, db: db, params: url.Values{}}
}

// local is the source's database db as a target for the count queries,
// run inside the source container itself.
func (w *workloadSource) local(engine state.DatabaseEngine, db string) *importTarget {
	t := &importTarget{engine: engine, name: db, user: w.login.User, db: db, home: w.login.Database, pw: w.login.Password, rootPw: w.login.Root, container: w.container}
	t.named = db != t.home
	return t
}

// importFromWorkload runs a db_import from a workload source.
func (e *Engine) importFromWorkload(ctx context.Context, spec *state.DbImportSpec, logf Logf, progress Progress) (*state.DataImportResult, error) {
	start := e.o.Now()
	if e.o.Workload == nil || e.o.Runtime == nil {
		return nil, fmt.Errorf("backup: copies between workloads: %w", ErrUnsupported)
	}
	t, err := e.importTarget(ctx, spec, true)
	if err != nil {
		return nil, err
	}
	src, err := e.workloadSource(ctx, spec, t)
	if err != nil {
		return nil, err
	}
	dbs, err := e.sourceDatabases(ctx, spec.Engine, src)
	if err != nil {
		return nil, err
	}
	before, err := e.inspectTarget(ctx, t)
	if err != nil {
		return nil, err
	}
	if !before.empty() && !spec.Replace {
		return nil, fmt.Errorf("%s isn't empty (%s). Choose Replace everything to import into it", t.name, describeContents(t.engine, before))
	}

	e.sweepImports(ctx)
	home := src.conn(spec.Engine, src.login.Database)
	jobs := e.parallelJobs(spec, home)
	var warnings []string
	var stage *docker.Volume
	if jobs > 0 {
		var removeStage func()
		if stage, removeStage, err = e.stageVolume(ctx, e.storageOf(ctx, t.container)); err != nil {
			logf("Copying in one stream: %s", err)
			warnings = append(warnings, "Copied in one stream: the staging volume couldn't be created")
			jobs = 0
		} else {
			defer removeStage()
		}
	}
	id, remove, err := e.importThrowawayStaged(ctx, t, spec, helperImport, nil, stage)
	if err != nil {
		return nil, err
	}
	defer remove()

	v, _, _, err := e.probeSource(ctx, id, spec.Engine, home)
	if err != nil {
		return nil, err
	}
	sniffed := Sniffed{Format: dumpsOf(spec.Engine).format, Family: sourceFamily(spec.Engine, v), Server: v}
	w, err := checkCompatible(sniffed, spec.Engine, before.version, t.name)
	if err != nil {
		return nil, err
	}
	warnings = append(warnings, w...)
	logf("Copying %d %s from %s to %s %s", len(dbs), plural(len(dbs), "database", "databases"), sniffed.SourceVersion(), dumpsOf(spec.Engine).family, before.version)

	res := &state.DataImportResult{Mode: spec.Mode, Format: sniffed.Format, SourceVersion: sniffed.SourceVersion(), Databases: len(dbs)}
	tr := e.track(ctx, "import", logf)
	defer tr.stopTicker()
	for _, db := range dbs {
		copied, err := e.copyWorkloadDatabase(ctx, id, spec, t, src, db, stage, jobs, tr, logf, progress)
		if err != nil {
			return nil, err
		}
		warnings = append(warnings, copied.warnings...)
		res.Tables += copied.tables
		res.Rows += copied.rows
		res.SizeBytes += copied.size
		res.SourceBytes += copied.sourceSize
		res.ReadBytes += copied.read
		res.Jobs = max(res.Jobs, copied.jobs)
		res.ServerVersion = copied.version
	}
	res.Empty = res.Tables == 0
	res.Verified = true
	// One user owns everything on both sides: the ownership note says nothing here.
	warnings = slices.DeleteFunc(warnings, func(w string) bool { return w == ownershipWarning })
	res.Warnings = limitWarnings(warnings)
	res.DurationMs = e.o.Now().Sub(start).Milliseconds()
	tr.finish(res.ReadBytes)
	logf("Copied and verified %d %s: %d tables, %d rows", len(dbs), plural(len(dbs), "database", "databases"), res.Tables, res.Rows)
	return res, nil
}

// copiedDatabase is what one database's copy brought.
type copiedDatabase struct {
	tables, rows, size, sourceSize, read int64
	jobs                                 int
	version                              string
	warnings                             []string
}

// copyWorkloadDatabase copies one database of the source into the target
// (created when missing, replaced when it holds anything) and verifies it.
func (e *Engine) copyWorkloadDatabase(ctx context.Context, id string, spec *state.DbImportSpec, home *importTarget, src *workloadSource, db string, stage *docker.Volume, jobs int, tr *tracker, logf Logf, progress Progress) (*copiedDatabase, error) {
	t := *home
	t.db, t.name, t.named = db, db, db != home.home
	if t.named && (t.engine == state.EngineMySQL || t.engine == state.EngineMariaDB) && t.rootPw == "" {
		return nil, fmt.Errorf("copying the database %s needs the root password, which the new database's environment doesn't have", db)
	}
	exists := true
	var err error
	if t.named {
		if exists, err = e.exists(ctx, &t); err != nil {
			return nil, err
		}
	}
	if exists {
		in, err := e.inspectTarget(ctx, &t)
		if err != nil {
			return nil, err
		}
		if !in.empty() {
			logf("Dropping and recreating %s", db)
			if err := e.replace(ctx, &t); err != nil {
				return nil, fmt.Errorf("replacing %s: %w", db, err)
			}
			exists = !t.named
		}
	}
	if t.named {
		if err := e.ensureDatabase(ctx, &t, exists); err != nil {
			return nil, fmt.Errorf("creating %s: %w", db, err)
		}
	}
	conn := src.conn(spec.Engine, db)
	srcBefore, err := e.inspectTarget(ctx, src.local(spec.Engine, db))
	if err != nil {
		return nil, fmt.Errorf("reading %s from the old database: %w", db, err)
	}
	out := &copiedDatabase{sourceSize: srcBefore.size}
	progress("Copying " + db)
	logf("Copying %s", db)
	var staged *stagedDump
	if jobs > 0 && spec.Engine == state.EnginePostgres {
		var why string
		if staged, why, err = e.copyParallel(ctx, id, stage.Storage(), conn, jobs, srcBefore.size, tr, logf, progress); err != nil {
			return nil, err
		}
		if why != "" {
			out.warnings = append(out.warnings, why)
		}
	}
	if staged != nil {
		out.read, out.warnings, err = e.restoreParallel(ctx, id, &t, staged, jobs, tr, progress)
		out.jobs = jobs
		e.clearStage(ctx, id)
	} else {
		// MySQL keeps a binary log: only an account with SUPER may create
		// triggers and routines then, so the copy loads as root (DEFINER
		// clauses are removed as for any import; the objects are root's).
		restore := t
		if (t.engine == state.EngineMySQL || t.engine == state.EngineMariaDB) && t.rootPw != "" {
			restore.user, restore.pw = "root", t.rootPw
		}
		var w []string
		out.read, w, err = e.importFromURL(ctx, id, &restore, conn, progress)
		out.warnings = append(out.warnings, w...)
	}
	if err != nil {
		return nil, fmt.Errorf("copying %s: %w", db, err)
	}
	after, err := e.inspectTarget(ctx, &t)
	if err != nil {
		return nil, err
	}
	out.size, out.version = after.size, after.version.String()

	progress("Verifying " + db)
	srcTables, srcRows, err := e.exactCounts(ctx, src.local(spec.Engine, db))
	if err != nil {
		return nil, fmt.Errorf("counting the rows of %s in the old database: %w", db, err)
	}
	dstTables, dstRows, err := e.exactCounts(ctx, &t)
	if err != nil {
		return nil, fmt.Errorf("counting the rows of %s in the new database: %w", db, err)
	}
	if srcTables != dstTables || srcRows != dstRows {
		return nil, fmt.Errorf("%w: %s has %d tables with %d rows in the old database and %d tables with %d rows in the new one", errCopyMismatch, db, srcTables, srcRows, dstTables, dstRows)
	}
	out.tables, out.rows = dstTables, dstRows
	logf("Verified %s: %d tables, %d rows on both sides", db, dstTables, dstRows)
	return out, nil
}

// sourceDatabases lists what a workload source holds: its own database
// first, then every other user database. Postgres' `postgres` database is
// copied only when something was created in it (the new server has its
// own); a name launchroom can't quote safely refuses the copy.
func (e *Engine) sourceDatabases(ctx context.Context, engine state.DatabaseEngine, src *workloadSource) ([]string, error) {
	home := src.local(engine, src.login.Database)
	var argv, env []string
	switch engine {
	case state.EnginePostgres:
		argv = []string{"psql", "-X", "-A", "-t", "--host=127.0.0.1", "--username=" + home.user, "--dbname=" + home.db, "-c",
			"SELECT datname FROM pg_catalog.pg_database WHERE NOT datistemplate AND datallowconn ORDER BY datname"}
		env = []string{"PGPASSWORD=" + home.pw, "PGAPPNAME=launchroom"}
	case state.EngineMySQL, state.EngineMariaDB:
		user, pw := home.user, home.pw
		if home.rootPw != "" {
			user, pw = "root", home.rootPw
		}
		argv = []string{dbengine.Client(engine), "--protocol=tcp", "--host=127.0.0.1", "--user=" + user, "-N", "-B", "-e",
			"SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ('mysql','information_schema','performance_schema','sys') ORDER BY schema_name"}
		env = []string{"MYSQL_PWD=" + pw}
	default:
		return nil, fmt.Errorf("backup: copies of %s: %w", engine, ErrUnsupported)
	}
	out, err := e.execOut(ctx, src.container, env, argv)
	if err != nil {
		return nil, fmt.Errorf("listing the databases of the old database: %w", err)
	}
	dbs := []string{home.db}
	for line := range strings.SplitSeq(out, "\n") {
		name := strings.TrimSpace(line)
		if name == "" || name == home.db || reservedSystemDatabase(engine, name) {
			continue
		}
		if state.DatabaseIdent(name).Validate() != nil {
			return nil, fmt.Errorf("the old database holds a database named %q, which launchroom can't copy by name (letters, digits and underscores only). Rename it, then try again", state.Clip(name, 64))
		}
		if engine == state.EnginePostgres && name == "postgres" {
			in, err := e.inspectTarget(ctx, src.local(engine, name))
			if err != nil {
				return nil, err
			}
			if in.empty() {
				continue
			}
		}
		dbs = append(dbs, name)
	}
	return dbs, nil
}

func reservedSystemDatabase(engine state.DatabaseEngine, name string) bool {
	switch engine {
	case state.EnginePostgres:
		return name == "template0" || name == "template1"
	default:
		switch strings.ToLower(name) {
		case "mysql", "information_schema", "performance_schema", "sys":
			return true
		}
	}
	return false
}

// exactCounts counts the user tables of one database and their rows
// exactly (not the statistics), inside the database's own container.
func (e *Engine) exactCounts(ctx context.Context, t *importTarget) (int64, int64, error) {
	switch t.engine {
	case state.EnginePostgres:
		out, err := e.execOut(ctx, t.container, []string{"PGPASSWORD=" + t.pw, "PGAPPNAME=launchroom"},
			[]string{"psql", "-X", "-A", "-t", "-q", "-v", "ON_ERROR_STOP=1", "--host=127.0.0.1", "--username=" + t.user, "--dbname=" + t.db, "-c", countQuery})
		if err != nil {
			return 0, 0, err
		}
		return parseCounts(lastLine(out))
	case state.EngineMySQL, state.EngineMariaDB:
		return e.mysqlExactCounts(ctx, t)
	}
	return 0, 0, ErrUnsupported
}

func (e *Engine) mysqlExactCounts(ctx context.Context, t *importTarget) (int64, int64, error) {
	user, pw := t.mysqlAdmin()
	run := func(sql string) (string, error) {
		return e.execOut(ctx, t.container, []string{"MYSQL_PWD=" + pw}, []string{
			dbengine.Client(t.engine), "--protocol=tcp", "--host=127.0.0.1", "--user=" + user, "-N", "-B", "-e", sql,
		})
	}
	out, err := run("SELECT table_name FROM information_schema.tables WHERE table_schema = '" + t.db + "' AND table_type = 'BASE TABLE' ORDER BY table_name")
	if err != nil {
		return 0, 0, err
	}
	var tables []string
	for line := range strings.SplitSeq(out, "\n") {
		if name := strings.TrimRight(line, "\r"); name != "" {
			tables = append(tables, name)
		}
	}
	var rows int64
	for i := 0; i < len(tables); i += maxCountBatch {
		batch := tables[i:min(i+maxCountBatch, len(tables))]
		parts := make([]string, len(batch))
		for j, name := range batch {
			parts[j] = "(SELECT COUNT(*) FROM " + quoteMySQL(t.db) + "." + quoteMySQL(name) + ")"
		}
		out, err := run("SELECT " + strings.Join(parts, " + "))
		if err != nil {
			return 0, 0, err
		}
		n, err := strconv.ParseInt(strings.TrimSpace(lastLine(out)), 10, 64)
		if err != nil {
			return 0, 0, fmt.Errorf("unexpected count output %q", state.Clip(out, 64))
		}
		rows += n
	}
	return int64(len(tables)), rows, nil
}

// quoteMySQL quotes an identifier read from the server itself.
func quoteMySQL(name string) string {
	return "`" + strings.ReplaceAll(name, "`", "``") + "`"
}

func plural(n int, one, many string) string {
	if n == 1 {
		return one
	}
	return many
}
