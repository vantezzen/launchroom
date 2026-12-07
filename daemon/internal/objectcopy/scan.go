package objectcopy

import (
	"bufio"
	"bytes"
	"context"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"sort"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// URL scans (D144): which text columns of a database on this server hold
// values that start with a URL prefix, and which distinct values those are
// (the public files a urls copy downloads). Every query is generated here:
// identifiers come from the database's own catalog and are quoted by
// launchroomd, prefixes travel as psql variables (Postgres) or hex
// literals (MySQL, MariaDB), LIKE wildcards in them are escaped. Sessions
// are read only, every statement has a 30 second limit and reads at most
// 100,000 rows of a column.

const (
	maxScanColumns = 2000
	scanRowCap     = 100000
	scanMarker     = "lr"
)

// column is a text column of the scanned database.
type column struct {
	schema, table, name string
}

func (c column) display() string {
	if c.schema == "" {
		return c.table
	}
	return c.schema + "." + c.table
}

// dbScan runs the generated queries inside the database's container.
type dbScan struct {
	o         Options
	engine    state.DatabaseEngine
	container string
	user, pw  string
	db        string
}

func openScan(ctx context.Context, o Options, d state.URLDatabase) (*dbScan, error) {
	if o.Runtime == nil || o.WorkloadEnv == nil {
		return nil, errors.New("object copy: this server can't reach workloads")
	}
	env, err := o.WorkloadEnv(d.Workload)
	if err != nil {
		return nil, fmt.Errorf("object copy: the database's environment: %w", err)
	}
	l, err := dbengine.LoginOf(d.Engine, env)
	if err != nil {
		return nil, err
	}
	s := &dbScan{o: o, engine: d.Engine, user: l.User, pw: l.Password, db: l.Database}
	if d.Database != "" && string(d.Database) != l.Database {
		s.db = string(d.Database)
		if d.Engine != state.EnginePostgres {
			if l.Root == "" {
				return nil, errors.New("reading another database of this service needs its root password, which its environment doesn't have")
			}
			s.user, s.pw = "root", l.Root
		}
	}
	if s.container, _, err = o.Runtime.WorkloadAddress(ctx, d.Workload); err != nil {
		return nil, fmt.Errorf("object copy: the database isn't running: %w", err)
	}
	return s, nil
}

// likePattern is prefix with LIKE's wildcards escaped (backslash, the
// default escape of both engines), followed by %.
func likePattern(prefix string) string {
	r := strings.NewReplacer(`\`, `\\`, `%`, `\%`, `_`, `\_`)
	return r.Replace(prefix) + "%"
}

func pgIdent(s string) string { return `"` + strings.ReplaceAll(s, `"`, `""`) + `"` }

func myIdent(s string) string { return "`" + strings.ReplaceAll(s, "`", "``") + "`" }

// safeName: names a generated query may carry (psql would read a
// backslash or a colon sequence inside a script line differently than the
// server; such columns are skipped).
func safeName(s string) bool {
	return s != "" && !strings.ContainsAny(s, "\\\x00\r\n")
}

// run feeds script to the engine's client and returns its stdout.
func (s *dbScan) run(ctx context.Context, script string, prefixes []state.URLPrefix, records bool, w io.Writer) error {
	var argv, env []string
	switch s.engine {
	case state.EnginePostgres:
		argv = []string{"psql", "-X", "-q", "-A", "-t", "-F", "|", "--host=127.0.0.1", "--username=" + s.user, "--dbname=" + s.db, "-v", "ON_ERROR_STOP=0"}
		if records {
			argv = append(argv, "-0")
		}
		for i, p := range prefixes {
			argv = append(argv, "-v", "p"+strconv.Itoa(i)+"="+likePattern(string(p)))
		}
		argv = append(argv, "-f", "-")
		env = []string{"PGPASSWORD=" + s.pw, "PGAPPNAME=launchroom", "PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=30s"}
	default:
		argv = []string{dbengine.Client(s.engine), "--protocol=tcp", "--host=127.0.0.1", "--user=" + s.user, "--database=" + s.db, "--batch", "--skip-column-names", "--raw", "--force"}
		env = []string{"MYSQL_PWD=" + s.pw}
	}
	return s.o.Runtime.ExecTo(ctx, s.container, strings.NewReader(script), env, argv, w)
}

func (s *dbScan) pgVar(i int) string { return ":'p" + strconv.Itoa(i) + "'" }

func (s *dbScan) myLiteral(prefix state.URLPrefix) string {
	return "CONVERT(X'" + hex.EncodeToString([]byte(likePattern(string(prefix)))) + "' USING utf8mb4)"
}

// columns lists the text columns of the database's own tables, hex-encoded
// so any name comes back intact.
func (s *dbScan) columns(ctx context.Context) ([]column, error) {
	var q string
	if s.engine == state.EnginePostgres {
		q = `SELECT encode(convert_to(n.nspname, 'UTF8'), 'hex'), encode(convert_to(c.relname, 'UTF8'), 'hex'), encode(convert_to(a.attname, 'UTF8'), 'hex') ` +
			`FROM pg_catalog.pg_attribute a JOIN pg_catalog.pg_class c ON c.oid = a.attrelid JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace ` +
			`WHERE c.relkind IN ('r', 'p') AND a.attnum > 0 AND NOT a.attisdropped ` +
			`AND a.atttypid IN ('pg_catalog.text'::pg_catalog.regtype, 'pg_catalog.varchar'::pg_catalog.regtype, 'pg_catalog.bpchar'::pg_catalog.regtype) ` +
			`AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\_toast%' AND n.nspname NOT LIKE 'pg\_temp%' ` +
			`ORDER BY n.nspname, c.relname, a.attnum;` + "\n"
	} else {
		q = "SET SESSION TRANSACTION READ ONLY;\n" +
			"SELECT '', HEX(c.TABLE_NAME), HEX(c.COLUMN_NAME) FROM information_schema.COLUMNS c JOIN information_schema.TABLES t " +
			"ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME " +
			"WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' " +
			"AND c.DATA_TYPE IN ('varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext') ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION;\n"
	}
	var out bytes.Buffer
	if err := s.run(ctx, q, nil, false, &limited{w: &out, n: 16 << 20}); err != nil {
		return nil, fmt.Errorf("listing the database's columns: %w", err)
	}
	sep := "|"
	if s.engine != state.EnginePostgres {
		sep = "\t"
	}
	var cols []column
	for line := range strings.SplitSeq(out.String(), "\n") {
		f := strings.Split(strings.TrimRight(line, "\r"), sep)
		if len(f) != 3 {
			continue
		}
		var parts [3]string
		ok := true
		for i, h := range f {
			b, err := hex.DecodeString(strings.TrimSpace(h))
			if err != nil {
				ok = false
				break
			}
			parts[i] = string(b)
		}
		if ok && parts[1] != "" && parts[2] != "" {
			cols = append(cols, column{schema: parts[0], table: parts[1], name: parts[2]})
		}
	}
	return cols, nil
}

func (s *dbScan) table(c column) string {
	if s.engine == state.EnginePostgres {
		return pgIdent(c.schema) + "." + pgIdent(c.table)
	}
	return myIdent(c.table)
}

// value is the column as text, compared byte for byte.
func (s *dbScan) value(c column) string {
	if s.engine == state.EnginePostgres {
		return pgIdent(c.name) + "::text"
	}
	return "CONVERT(" + myIdent(c.name) + " USING utf8mb4) COLLATE utf8mb4_bin"
}

func (s *dbScan) pattern(i int, p state.URLPrefix) string {
	if s.engine == state.EnginePostgres {
		return s.pgVar(i)
	}
	return s.myLiteral(p) + " COLLATE utf8mb4_bin"
}

func (s *dbScan) preamble() string {
	switch s.engine {
	case state.EngineMySQL:
		return "SET SESSION TRANSACTION READ ONLY;\nSET SESSION max_execution_time = 30000;\n"
	case state.EngineMariaDB:
		return "SET SESSION TRANSACTION READ ONLY;\nSET SESSION max_statement_time = 30;\n"
	}
	return ""
}

func (s *dbScan) where(c column, prefixes []state.URLPrefix) string {
	conds := make([]string, len(prefixes))
	for i, p := range prefixes {
		conds[i] = s.value(c) + " LIKE " + s.pattern(i, p)
	}
	return strings.Join(conds, " OR ")
}

// countScript is one statement per column: the rows read (capped) and,
// per prefix, how many of them start with it.
func (s *dbScan) countScript(cols []column, prefixes []state.URLPrefix) string {
	var b strings.Builder
	b.WriteString(s.preamble())
	for i, c := range cols {
		fmt.Fprintf(&b, "SELECT '%s', %d, COUNT(*)", scanMarker, i)
		for j, p := range prefixes {
			fmt.Fprintf(&b, ", COALESCE(SUM(CASE WHEN v LIKE %s THEN 1 ELSE 0 END), 0)", s.pattern(j, p))
		}
		fmt.Fprintf(&b, " FROM (SELECT %s AS v FROM %s WHERE %s LIMIT %d) x;\n", s.value(c), s.table(c), s.where(c, prefixes), scanRowCap)
	}
	return b.String()
}

// valuesScript lists the distinct matching values of the columns.
func (s *dbScan) valuesScript(cols []column, prefixes []state.URLPrefix, limit int64) string {
	var b strings.Builder
	b.WriteString(s.preamble())
	for _, c := range cols {
		fmt.Fprintf(&b, "SELECT DISTINCT %s FROM %s WHERE %s LIMIT %d;\n", s.value(c), s.table(c), s.where(c, prefixes), limit)
	}
	return b.String()
}

// scanColumns counts the matches per column and prefix.
func scanColumns(ctx context.Context, s *dbScan, prefixes []state.URLPrefix, p *progress) (found []state.URLColumn, matched []column, scanned, skipped int64, err error) {
	all, err := s.columns(ctx)
	if err != nil {
		return nil, nil, 0, 0, err
	}
	var cols []column
	for _, c := range all {
		if safeName(c.schema) || c.schema == "" {
			if safeName(c.table) && safeName(c.name) {
				cols = append(cols, c)
				continue
			}
		}
		skipped++
	}
	if len(cols) > maxScanColumns {
		skipped += int64(len(cols) - maxScanColumns)
		cols = cols[:maxScanColumns]
	}
	p.set(PhaseScanning, int64(len(cols)), 0)
	var out bytes.Buffer
	if err := s.run(ctx, s.countScript(cols, prefixes), prefixes, false, &limited{w: &out, n: 16 << 20}); err != nil {
		return nil, nil, 0, 0, fmt.Errorf("scanning the database: %w", err)
	}
	sep := "|"
	if s.engine != state.EnginePostgres {
		sep = "\t"
	}
	seen := map[int]bool{}
	hit := map[int]bool{}
	for line := range strings.SplitSeq(out.String(), "\n") {
		f := strings.Split(strings.TrimSpace(line), sep)
		if len(f) != 3+len(prefixes) || f[0] != scanMarker {
			continue
		}
		i, err := strconv.Atoi(f[1])
		if err != nil || i < 0 || i >= len(cols) || seen[i] {
			continue
		}
		seen[i] = true
		total, _ := strconv.ParseInt(f[2], 10, 64)
		for j := range prefixes {
			n, _ := strconv.ParseInt(f[3+j], 10, 64)
			if n > 0 {
				hit[i] = true
				found = append(found, state.URLColumn{Table: state.Clip(cols[i].display(), 128), Column: state.Clip(cols[i].name, 64), Prefix: j, Rows: n, Capped: total >= scanRowCap})
			}
		}
	}
	p.add(int64(len(seen)), 0)
	scanned = int64(len(seen))
	skipped += int64(len(cols)) - scanned
	sort.SliceStable(found, func(a, b int) bool { return found[a].Rows > found[b].Rows })
	if len(found) > state.MaxURLColumns {
		found = found[:state.MaxURLColumns]
	}
	for i, c := range cols {
		if hit[i] {
			matched = append(matched, c)
		}
	}
	return found, matched, scanned, skipped, nil
}

func scan(ctx context.Context, o Options, spec *state.URLScanSpec, p *progress) (*state.ObjectCopyResult, error) {
	s, err := openScan(ctx, o, spec.Database)
	if err != nil {
		return nil, err
	}
	found, _, scanned, skipped, err := scanColumns(ctx, s, spec.Prefixes, p)
	if err != nil {
		return nil, err
	}
	return &state.ObjectCopyResult{Columns: found, ColumnsScanned: scanned, ColumnsSkipped: skipped}, nil
}

// distinctValues reads the distinct values of the matched columns that
// start with a prefix, at most limit+1 of them (one more tells the caller
// it passed the limit).
func distinctValues(ctx context.Context, s *dbScan, cols []column, prefixes []state.URLPrefix, limit int64) ([]string, error) {
	if len(cols) == 0 {
		return nil, nil
	}
	pr, pw := io.Pipe()
	errc := make(chan error, 1)
	go func() {
		err := s.run(ctx, s.valuesScript(cols, prefixes, limit+1), prefixes, true, pw)
		_ = pw.CloseWithError(err)
		errc <- err
	}()
	sc := bufio.NewScanner(pr)
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	split := splitNUL
	if s.engine != state.EnginePostgres {
		split = bufio.ScanLines
	}
	sc.Split(split)
	seen := map[string]bool{}
	var out []string
	for sc.Scan() {
		v := sc.Text()
		if v == "" || seen[v] || !hasPrefix(v, prefixes) {
			continue
		}
		seen[v] = true
		out = append(out, v)
		if int64(len(out)) > limit {
			break
		}
	}
	scanErr := sc.Err()
	_ = pr.Close()
	runErr := <-errc
	if int64(len(out)) > limit {
		return out, nil
	}
	if scanErr != nil {
		return nil, fmt.Errorf("reading the database's links: %w", scanErr)
	}
	if runErr != nil {
		return nil, fmt.Errorf("reading the database's links: %w", runErr)
	}
	return out, nil
}

func hasPrefix(v string, prefixes []state.URLPrefix) bool {
	for _, p := range prefixes {
		if strings.HasPrefix(v, string(p)) {
			return true
		}
	}
	return false
}

func splitNUL(data []byte, atEOF bool) (int, []byte, error) {
	if i := bytes.IndexByte(data, 0); i >= 0 {
		return i + 1, data[:i], nil
	}
	if atEOF && len(data) > 0 {
		return len(data), data, nil
	}
	return 0, nil, nil
}

// limited keeps the first n bytes written to it and drops the rest.
type limited struct {
	w io.Writer
	n int64
}

func (l *limited) Write(p []byte) (int, error) {
	if l.n > 0 {
		k := min(int64(len(p)), l.n)
		_, _ = l.w.Write(p[:k])
		l.n -= k
	}
	return len(p), nil
}
