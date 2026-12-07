package backup

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Supabase restores (D134, docs/14 §12.3, DbImportSpec.profile "supabase"):
// a Supabase project's database is read from a connection URL the way
// Supabase documents its move to self-hosting (`supabase db dump
// --role-only`, the schema without the schemas the Supabase image creates
// itself, then `--data-only` with auth and storage data) and restored into
// the Supabase template's Postgres in one transaction, keeping owners,
// grants and RLS policies. The schema lists and line rules follow the
// Supabase CLI's dump scripts (apps/cli/src/command-internal/pg-dump.*).

// supabaseInternalSchemas are left out of the schema dump: the Supabase
// image (or an extension) creates them itself (the CLI's INTERNAL_SCHEMAS).
var supabaseInternalSchemas = []string{
	"information_schema", "pg_*",
	"_analytics", "_realtime", "_supavisor", "auth", "etl", "extensions", "pgbouncer", "realtime", "storage",
	"supabase_functions", "supabase_migrations",
	"cron", "dbdev", "graphql", "graphql_public", "net", "pgmq", "pgsodium", "pgsodium_masks", "pgtle", "repack",
	"tiger", "tiger_data", "timescaledb_*", "_timescaledb_*", "topology", "vault",
}

// supabaseDataExcludedSchemas are left out of the data dump (the CLI's
// EXCLUDED_SCHEMAS): auth, storage, supabase_functions, cron, net, pgmq and
// dbdev data comes along.
var supabaseDataExcludedSchemas = []string{
	"information_schema", "pg_*",
	"graphql", "graphql_public", "pgsodium", "pgsodium_masks", "pgtle", "repack", "tiger", "tiger_data",
	"timescaledb_*", "_timescaledb_*", "topology", "vault",
	"etl", "extensions", "pgbouncer", "realtime", "supabase_migrations",
	"_analytics", "_realtime", "_supavisor",
}

// supabaseDataExcludedTables are the platform's migration histories.
var supabaseDataExcludedTables = []string{`"auth"."schema_migrations"`, `"storage"."migrations"`, `"supabase_functions"."migrations"`}

var (
	// reSupabaseReserved are roles the Supabase image owns (the CLI's RESERVED_ROLES).
	reSupabaseReserved = regexp.MustCompile(`^(?:anon|authenticated|authenticator|cli_login_.*|dashboard_user|pgbouncer|postgres|service_role|supabase_.*|pgsodium_keyholder|pgsodium_keyiduser|pgsodium_keymaker|pgtle_admin)$`)
	// reSupabaseAllowedConfigs are settings a reserved role keeps (the CLI's ALLOWED_CONFIGS).
	reSupabaseAllowedConfigs = regexp.MustCompile(`^(?:pgaudit.*|pgrst.*|session_replication_role|statement_timeout|track_io_timing)$`)
)

// supabaseDataSchemas are the internal schemas whose data the dump carries:
// their tables exist on the target already, so their rows are checked
// against the target's columns.
func supabaseDataSchemas() []string {
	var out []string
	for _, s := range supabaseInternalSchemas {
		if !strings.Contains(s, "*") && !slices.Contains(supabaseDataExcludedSchemas, s) {
			out = append(out, s)
		}
	}
	return out
}

// globMatch matches a pg_dump schema pattern (only * is special here).
func globMatch(pattern, name string) bool {
	head, tail, star := strings.Cut(pattern, "*")
	if !star {
		return pattern == name
	}
	return strings.HasPrefix(name, head) && strings.HasSuffix(name[len(head):], tail)
}

func supabaseInternal(schema string) bool {
	for _, p := range supabaseInternalSchemas {
		if globMatch(p, schema) {
			return true
		}
	}
	return false
}

// sqlLikeList is an ARRAY of LIKE patterns for the schema patterns.
func sqlLikeList(patterns []string) string {
	q := make([]string, len(patterns))
	for i, p := range patterns {
		p = strings.NewReplacer(`\`, `\\`, `_`, `\_`, `%`, `\%`, `*`, `%`).Replace(p)
		q[i] = "'" + p + "'"
	}
	return "ARRAY[" + strings.Join(q, ",") + "]"
}

func sqlTextList(names []string) string {
	q := make([]string, len(names))
	for i, n := range names {
		q[i] = "'" + strings.ReplaceAll(n, "'", "''") + "'"
	}
	return "ARRAY[" + strings.Join(q, ",") + "]"
}

// userSchemaPredicate: col names a schema of the user's (not internal).
func userSchemaPredicate(col string) string {
	return col + " NOT LIKE ALL (" + sqlLikeList(supabaseInternalSchemas) + ")"
}

// supabaseInspectQuery: objects (user tables + auth users + storage
// buckets), user tables, size, version: the layout of pgInspectQuery.
func supabaseInspectQuery() string {
	count := func(table string) string {
		return `(SELECT CASE WHEN to_regclass('` + table + `') IS NULL THEN 0 ELSE ` +
			`(xpath('/row/c/text()', query_to_xml('SELECT count(*) AS c FROM ` + table + `', false, true, '')))[1]::text::bigint END)`
	}
	tables := `(SELECT count(*) FROM pg_catalog.pg_tables WHERE ` + userSchemaPredicate("schemaname") + `)`
	return `SELECT ` + tables + ` + ` + count("auth.users") + ` + ` + count("storage.buckets") + `, ` + tables + `, ` +
		`pg_database_size(current_database()), current_setting('server_version')`
}

// supabaseTargetQuery reads the tables (with their columns) and sequences
// of the internal schemas whose data the dump carries, as one JSON object.
func supabaseTargetQuery() string {
	schemas := sqlTextList(supabaseDataSchemas())
	return `SELECT json_build_object(` +
		`'tables', (SELECT coalesce(json_object_agg(k, cols), '{}') FROM (` +
		`SELECT n.nspname || '.' || c.relname AS k, json_agg(a.attname ORDER BY a.attnum) AS cols ` +
		`FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace ` +
		`JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped ` +
		`WHERE c.relkind IN ('r','p') AND n.nspname = ANY (` + schemas + `) GROUP BY 1) x), ` +
		`'sequences', (SELECT coalesce(json_agg(n.nspname || '.' || c.relname), '[]') ` +
		`FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace ` +
		`WHERE c.relkind = 'S' AND n.nspname = ANY (` + schemas + `)))`
}

// supabaseClearSQL empties the target for a replace (one DO block, part of
// the restore's transaction): every object of the user's schemas the
// restoring role may drop (public stays, with its grants), the user's other
// schemas, and the rows of the internal tables the data dump fills.
func supabaseClearSQL() string {
	user := userSchemaPredicate("n.nspname")
	data := sqlTextList(supabaseDataSchemas())
	excluded := `ARRAY['auth.schema_migrations','storage.migrations','supabase_functions.migrations']`
	usable := `pg_catalog.pg_has_role(current_user, %s, 'USAGE')`
	notExt := `NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend d WHERE d.objid = %s AND d.deptype = 'e')`
	return `DO $lr$
DECLARE r record;
BEGIN
  FOR r IN SELECT n.nspname, c.relname, c.relkind FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
    WHERE ` + user + ` AND c.relkind IN ('r','p','v','m','S','f') AND ` + fmt.Sprintf(usable, "c.relowner") + ` AND ` + fmt.Sprintf(notExt, "c.oid") + `
      AND NOT (c.relkind = 'S' AND EXISTS (SELECT 1 FROM pg_catalog.pg_depend d WHERE d.objid = c.oid AND d.deptype IN ('a','i')))
  LOOP
    EXECUTE format('DROP %s IF EXISTS %I.%I CASCADE', CASE r.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END, r.nspname, r.relname);
  END LOOP;
  FOR r IN SELECT p.oid::pg_catalog.regprocedure AS sig, p.prokind FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
    WHERE ` + user + ` AND ` + fmt.Sprintf(usable, "p.proowner") + ` AND ` + fmt.Sprintf(notExt, "p.oid") + `
  LOOP
    EXECUTE format('DROP %s IF EXISTS %s CASCADE', CASE r.prokind WHEN 'a' THEN 'AGGREGATE' WHEN 'p' THEN 'PROCEDURE' ELSE 'FUNCTION' END, r.sig);
  END LOOP;
  FOR r IN SELECT n.nspname, t.typname, t.typtype FROM pg_catalog.pg_type t JOIN pg_catalog.pg_namespace n ON n.oid = t.typnamespace
    WHERE ` + user + ` AND t.typtype IN ('e','d','c','r') AND (t.typrelid = 0 OR (SELECT c.relkind FROM pg_catalog.pg_class c WHERE c.oid = t.typrelid) = 'c')
      AND ` + fmt.Sprintf(usable, "t.typowner") + ` AND ` + fmt.Sprintf(notExt, "t.oid") + `
  LOOP
    EXECUTE format('DROP %s IF EXISTS %I.%I CASCADE', CASE r.typtype WHEN 'd' THEN 'DOMAIN' ELSE 'TYPE' END, r.nspname, r.typname);
  END LOOP;
  FOR r IN SELECT n.nspname FROM pg_catalog.pg_namespace n WHERE ` + user + ` AND n.nspname <> 'public' AND ` + fmt.Sprintf(usable, "n.nspowner") + `
      AND ` + fmt.Sprintf(notExt, "n.oid") + `
  LOOP
    EXECUTE format('DROP SCHEMA IF EXISTS %I CASCADE', r.nspname);
  END LOOP;
  FOR r IN SELECT n.nspname, c.relname FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname = ANY (` + data + `) AND c.relkind IN ('r','p') AND NOT (n.nspname || '.' || c.relname = ANY (` + excluded + `))
  LOOP
    EXECUTE format('TRUNCATE %I.%I CASCADE', r.nspname, r.relname);
  END LOOP;
END
$lr$;
`
}

// Extras the CLI's dumps miss, read from the source with every name
// qualified: RLS policies on auth and storage tables (the user's own, such
// as storage upload rules) and the user's triggers on those tables (the
// usual on_auth_user_created).
const supabasePoliciesQuery = `SELECT format('DROP POLICY IF EXISTS %I ON %I.%I;', policyname, schemaname, tablename) || E'\n' || ` +
	`format('CREATE POLICY %I ON %I.%I AS %s FOR %s TO %s%s%s;', policyname, schemaname, tablename, permissive, cmd, ` +
	`(SELECT string_agg(CASE WHEN r = 'public' THEN 'public' ELSE quote_ident(r) END, ', ') FROM unnest(roles) r), ` +
	`CASE WHEN qual IS NULL THEN '' ELSE ' USING (' || qual || ')' END, ` +
	`CASE WHEN with_check IS NULL THEN '' ELSE ' WITH CHECK (' || with_check || ')' END) ` +
	`FROM pg_catalog.pg_policies WHERE schemaname IN ('auth', 'storage') ORDER BY schemaname, tablename, policyname`

func supabaseTriggersQuery() string {
	return `SELECT regexp_replace(pg_catalog.pg_get_triggerdef(t.oid), '^CREATE TRIGGER', 'CREATE OR REPLACE TRIGGER') || ';' ` +
		`FROM pg_catalog.pg_trigger t JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace ` +
		`JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid JOIN pg_catalog.pg_namespace pn ON pn.oid = p.pronamespace ` +
		`WHERE NOT t.tgisinternal AND t.tgconstraint = 0 AND n.nspname IN ('auth', 'storage') AND ` + userSchemaPredicate("pn.nspname") + ` ORDER BY 1`
}

// The restore connects as the Supabase image's superuser (its password is
// the workload's POSTGRES_PASSWORD, like the template's Realtime uses it):
// the platform's own auth and storage tables only take rows from it. The
// user's schema is created as supabaseOwner.
const (
	supabaseAdmin = "supabase_admin"
	supabaseOwner = "postgres"
)

// supabaseStep is one source read of the restore stream.
type supabaseStep string

const (
	stepRoles  supabaseStep = "roles"
	stepSchema supabaseStep = "schema"
	stepExtras supabaseStep = "extras"
	stepData   supabaseStep = "data"
)

// assembleSupabase writes the restore's whole input: one explicit
// transaction that is only committed once every source read succeeded (a
// failed read ends the input without COMMIT, so psql leaves and the target
// rolls back).
func assembleSupabase(ctx context.Context, w io.Writer, replace bool, run func(context.Context, supabaseStep, io.Writer) error) error {
	put := func(s string) error { _, err := io.WriteString(w, s); return err }
	if err := put("BEGIN;\n"); err != nil {
		return err
	}
	if replace {
		if err := put(supabaseClearSQL()); err != nil {
			return err
		}
	}
	for _, step := range []supabaseStep{stepRoles, stepSchema, stepExtras} {
		// The user's objects are created by postgres, as on Supabase Cloud
		// (its default privileges apply); the rest needs the image's superuser.
		if step == stepSchema {
			if err := put("SET ROLE " + supabaseOwner + ";\n"); err != nil {
				return err
			}
		}
		if err := run(ctx, step, w); err != nil {
			return err
		}
		if err := put("\n"); err != nil {
			return err
		}
		if step == stepSchema {
			if err := put("RESET ROLE;\n"); err != nil {
				return err
			}
		}
	}
	// Triggers stay off while the rows go in, like the CLI's data dump.
	if err := put("SET session_replication_role = replica;\n"); err != nil {
		return err
	}
	if err := run(ctx, stepData, w); err != nil {
		return err
	}
	return put("\nRESET ALL;\nCOMMIT;\n")
}

// ── Roles ────────────────────────────────────────────────────────────

var (
	reCreateRole  = regexp.MustCompile(`^CREATE ROLE "((?:[^"]|"")+)";$`)
	reAlterRole   = regexp.MustCompile(`^ALTER ROLE "((?:[^"]|"")+)"`)
	reRoleSet     = regexp.MustCompile(` SET "((?:[^"]|"")+)" `)
	reGrantRole   = regexp.MustCompile(`^GRANT ".*" TO "((?:[^"]|"")+)"`)
	reGrantParam  = regexp.MustCompile(`^GRANT [A-Z ,]+ ON PARAMETER .* TO "((?:[^"]|"")+)"`)
	reGrantedBy   = regexp.MustCompile(` GRANTED BY "(?:[^"]|"")+"`)
	reRoleNoAttrs = regexp.MustCompile(` (?:NOSUPERUSER|NOREPLICATION)\b`)
)

func unquoteIdent(s string) string { return strings.ReplaceAll(s, `""`, `"`) }

func commented(line string) string { return "-- " + line }

// supabaseRolesFilter turns pg_dumpall --roles-only into what the Supabase
// image accepts: reserved roles are the image's own (only their safe
// settings carry over), superuser-only attributes and grantors go, and
// CREATE ROLE doesn't fail for a role that exists (a second copy).
type supabaseRolesFilter struct{ skipped []string }

func (f *supabaseRolesFilter) line(t string) string {
	reserved := func(name string) bool { return reSupabaseReserved.MatchString(unquoteIdent(name)) }
	if m := reCreateRole.FindStringSubmatch(t); m != nil {
		switch {
		case reserved(m[1]):
			return commented(t)
		case strings.Contains(m[1], "$"):
			f.skipped = append(f.skipped, unquoteIdent(m[1]))
			return commented(t)
		}
		return `DO $lr$ BEGIN CREATE ROLE "` + m[1] + `"; EXCEPTION WHEN duplicate_object THEN NULL; END $lr$;`
	}
	if m := reAlterRole.FindStringSubmatch(t); m != nil {
		if strings.Contains(m[1], "$") && !reserved(m[1]) {
			return commented(t)
		}
		if reserved(m[1]) {
			if s := reRoleSet.FindStringSubmatch(t); s == nil || !reSupabaseAllowedConfigs.MatchString(unquoteIdent(s[1])) {
				return commented(t)
			}
		}
	}
	if m := reGrantParam.FindStringSubmatch(t); m != nil && reserved(m[1]) {
		return commented(t)
	}
	if m := reGrantRole.FindStringSubmatch(t); m != nil && reserved(m[1]) {
		return commented(t)
	}
	t = reRoleNoAttrs.ReplaceAllString(t, "")
	return reGrantedBy.ReplaceAllString(t, "")
}

// ── Schema ───────────────────────────────────────────────────────────

var (
	reSchemaGrant = regexp.MustCompile(`^(?:GRANT|REVOKE) .+ ON [A-Z ]+ "((?:[^"]|"")+)"[. ]`)
	reFDWOwner    = regexp.MustCompile(`^ALTER FOREIGN DATA WRAPPER .+ OWNER TO `)
	reFDWGrant    = regexp.MustCompile(`^GRANT ALL ON FOREIGN DATA WRAPPER .+ TO "postgres" WITH GRANT OPTION`)
	// The schema is created as postgres, which can't give objects to the superuser: they stay postgres'.
	reOwnerToAdmin   = regexp.MustCompile(`^ALTER .+ OWNER TO "supabase_admin";$`)
	reTrimExtensions = regexp.MustCompile(`^(CREATE EXTENSION IF NOT EXISTS "(?:pg_tle|pgsodium|pgmq)").+`)
)

var schemaRewrites = []struct{ from, to string }{
	{`CREATE SCHEMA "`, `CREATE SCHEMA IF NOT EXISTS "`},
	{`CREATE TABLE "`, `CREATE TABLE IF NOT EXISTS "`},
	{`CREATE SEQUENCE "`, `CREATE SEQUENCE IF NOT EXISTS "`},
	{`CREATE VIEW "`, `CREATE OR REPLACE VIEW "`},
	{`CREATE FUNCTION "`, `CREATE OR REPLACE FUNCTION "`},
	{`CREATE TRIGGER "`, `CREATE OR REPLACE TRIGGER "`},
}

var schemaCommentPrefixes = []string{
	`CREATE PUBLICATION "supabase_realtime`,
	`CREATE EVENT TRIGGER `,
	`         WHEN TAG IN `,
	`   EXECUTE FUNCTION `,
	`ALTER EVENT TRIGGER `,
	`ALTER PUBLICATION "supabase_realtime_`,
	`ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin"`,
	`COMMENT ON EXTENSION `,
	`CREATE POLICY "cron_job_`,
	`ALTER TABLE "cron"`,
	`SET transaction_timeout = 0;`,
}

// supabaseSchemaLine applies the CLI's schema dump rules: statements made
// idempotent, the platform's publications, event triggers, wrappers and
// grants on its schemas left to the target.
func supabaseSchemaLine(t string) string {
	for _, p := range schemaCommentPrefixes {
		if strings.HasPrefix(t, p) {
			return commented(t)
		}
	}
	if reFDWOwner.MatchString(t) || reFDWGrant.MatchString(t) || reOwnerToAdmin.MatchString(t) {
		return commented(t)
	}
	if m := reSchemaGrant.FindStringSubmatch(t); m != nil && supabaseInternal(unquoteIdent(m[1])) {
		return commented(t)
	}
	if m := reTrimExtensions.FindStringSubmatch(t); m != nil {
		return m[1] + ";"
	}
	for _, r := range schemaRewrites {
		if strings.HasPrefix(t, r.from) {
			return r.to + t[len(r.from):]
		}
	}
	if reInternalAttOpts.MatchString(t) {
		return ""
	}
	return t
}

// ── Data ─────────────────────────────────────────────────────────────

var (
	reCopyHeader = regexp.MustCompile(`^COPY "((?:[^"]|"")+)"\."((?:[^"]|"")+)" \((.*)\) FROM stdin;$`)
	reSetval     = regexp.MustCompile(`^SELECT pg_catalog\.setval\('((?:[^']|'')+)', `)
	reQuotedPair = regexp.MustCompile(`^"((?:[^"]|"")+)"\."((?:[^"]|"")+)"$`)
)

// supabaseTarget is what the target holds in the internal schemas.
type supabaseTarget struct {
	Tables    map[string][]string `json:"tables"`
	Sequences []string            `json:"sequences"`
}

// supabaseDataFilter fits the data of the internal schemas (auth, storage,
// …) to the target's tables: the target's Supabase services may be older
// or newer than the project's, so a table the target doesn't have is
// skipped and columns it doesn't have are dropped from every row. The
// user's own schemas pass untouched (the schema dump created them).
type supabaseDataFilter struct {
	target   supabaseTarget
	internal map[string]bool
	// Inside a COPY block: skip it, or keep only these field indexes (nil: all).
	inCopy  bool
	skip    bool
	keep    []int
	skipped []string
	dropped []string
	setvals int
}

func newSupabaseDataFilter(t supabaseTarget) *supabaseDataFilter {
	f := &supabaseDataFilter{target: t, internal: map[string]bool{}}
	for _, s := range supabaseDataSchemas() {
		f.internal[s] = true
	}
	return f
}

func splitIdentList(s string) ([]string, bool) {
	var out []string
	for s = strings.TrimSpace(s); s != ""; {
		if s[0] != '"' {
			return nil, false
		}
		i := 1
		var b strings.Builder
		for {
			if i >= len(s) {
				return nil, false
			}
			if s[i] == '"' {
				if i+1 < len(s) && s[i+1] == '"' {
					b.WriteByte('"')
					i += 2
					continue
				}
				break
			}
			b.WriteByte(s[i])
			i++
		}
		out = append(out, b.String())
		s = strings.TrimSpace(s[i+1:])
		if s == "" {
			break
		}
		if s[0] != ',' {
			return nil, false
		}
		s = strings.TrimSpace(s[1:])
	}
	return out, true
}

func quoteIdent(s string) string { return `"` + strings.ReplaceAll(s, `"`, `""`) + `"` }

// header decides a COPY line outside a block.
func (f *supabaseDataFilter) header(t string) string {
	m := reCopyHeader.FindStringSubmatch(t)
	if m == nil {
		return t
	}
	f.inCopy, f.skip, f.keep = true, false, nil
	schema, table := unquoteIdent(m[1]), unquoteIdent(m[2])
	if !f.internal[schema] {
		return t
	}
	name := schema + "." + table
	have, ok := f.target.Tables[name]
	if !ok {
		f.skip = true
		f.skipped = append(f.skipped, name)
		return ""
	}
	cols, ok := splitIdentList(m[3])
	if !ok {
		return t
	}
	var kept []string
	for i, c := range cols {
		if slices.Contains(have, c) {
			f.keep = append(f.keep, i)
			kept = append(kept, quoteIdent(c))
		} else {
			f.dropped = append(f.dropped, name+"."+c)
		}
	}
	if len(f.keep) == len(cols) {
		f.keep = nil
		return t
	}
	if len(kept) == 0 {
		f.skip = true
		f.skipped = append(f.skipped, name)
		return ""
	}
	return fmt.Sprintf(`COPY %s.%s (%s) FROM stdin;`, quoteIdent(schema), quoteIdent(table), strings.Join(kept, ", "))
}

// row decides a line inside a COPY block.
func (f *supabaseDataFilter) row(t string) (string, bool) {
	if t == `\.` {
		f.inCopy = false
		if f.skip {
			f.skip = false
			return "", false
		}
		return t, true
	}
	if f.skip {
		return "", false
	}
	if f.keep == nil {
		return t, true
	}
	fields := strings.Split(t, "\t")
	out := make([]string, 0, len(f.keep))
	for _, i := range f.keep {
		if i < len(fields) {
			out = append(out, fields[i])
		}
	}
	return strings.Join(out, "\t"), true
}

// setval comments out a sequence position of an internal sequence the target lacks.
func (f *supabaseDataFilter) setval(t string) string {
	m := reSetval.FindStringSubmatch(t)
	if m == nil {
		return t
	}
	p := reQuotedPair.FindStringSubmatch(strings.ReplaceAll(m[1], "''", "'"))
	if p == nil {
		return t
	}
	schema, seq := unquoteIdent(p[1]), unquoteIdent(p[2])
	if f.internal[schema] && !slices.Contains(f.target.Sequences, schema+"."+seq) {
		f.setvals++
		return commented(t)
	}
	return t
}

func (f *supabaseDataFilter) warnings() []string {
	var w []string
	if len(f.skipped) > 0 {
		w = append(w, "Skipped rows of tables this Supabase doesn't have: "+strings.Join(clipList(f.skipped), ", "))
	}
	if len(f.dropped) > 0 {
		w = append(w, "Left out columns this Supabase doesn't have: "+strings.Join(clipList(f.dropped), ", "))
	}
	return w
}

func clipList(l []string) []string {
	if len(l) > 6 {
		return append(slices.Clone(l[:6]), fmt.Sprintf("and %d more", len(l)-6))
	}
	return l
}

// maxSupabaseLine bounds one line the data filter has to rewrite (a row of
// a table whose columns it drops); other long lines stream through.
const maxSupabaseLine = 256 << 20

// filterLines streams src to dst line by line through decide; a line whose
// decision is "" is dropped. Long lines are read whole only when whole is
// true for them (needWhole), else passed through as they come.
func filterLines(dst io.Writer, src io.Reader, decide func(string) (string, bool), needWhole func() bool) error {
	br := bufio.NewReaderSize(src, filterBuffer)
	bw := bufio.NewWriterSize(dst, 256<<10)
	for {
		chunk, err := br.ReadSlice('\n')
		if errors.Is(err, bufio.ErrBufferFull) {
			if needWhole == nil || !needWhole() {
				// A long line passes through as it is.
				if _, werr := bw.Write(chunk); werr != nil {
					return werr
				}
				for errors.Is(err, bufio.ErrBufferFull) {
					chunk, err = br.ReadSlice('\n')
					if _, werr := bw.Write(chunk); werr != nil {
						return werr
					}
				}
				if err != nil && !errors.Is(err, io.EOF) {
					return err
				}
				if errors.Is(err, io.EOF) {
					return bw.Flush()
				}
				continue
			}
			whole := append([]byte(nil), chunk...)
			for errors.Is(err, bufio.ErrBufferFull) {
				chunk, err = br.ReadSlice('\n')
				whole = append(whole, chunk...)
				if len(whole) > maxSupabaseLine {
					return errors.New("a row of the data is too long to adjust")
				}
			}
			chunk = whole
		}
		if err != nil && !errors.Is(err, io.EOF) {
			return err
		}
		if len(chunk) > 0 {
			line := strings.TrimSuffix(string(chunk), "\n")
			if out, keep := decide(line); keep {
				if _, werr := bw.WriteString(out + "\n"); werr != nil {
					return werr
				}
			}
		}
		if errors.Is(err, io.EOF) {
			return bw.Flush()
		}
	}
}

func (f *supabaseDataFilter) run(dst io.Writer, src io.Reader) error {
	return filterLines(dst, src, func(t string) (string, bool) {
		if f.inCopy {
			return f.row(t)
		}
		if strings.HasPrefix(t, "COPY ") {
			out := f.header(t)
			return out, out != ""
		}
		return f.setval(t), true
	}, func() bool { return f.inCopy && (f.keep != nil || f.skip) })
}

func (f *supabaseRolesFilter) run(dst io.Writer, src io.Reader) error {
	return filterLines(dst, src, func(t string) (string, bool) { return f.line(t), true }, nil)
}

// supabaseSchemaFilter tracks COPY-free schema text; function bodies pass
// through the same rules, as with the CLI.
func supabaseSchemaFilter(dst io.Writer, src io.Reader) error {
	return filterLines(dst, src, func(t string) (string, bool) {
		out := supabaseSchemaLine(t)
		return out, out != "" || t == ""
	}, nil)
}

// ── The task ─────────────────────────────────────────────────────────

// supabaseProbeAttempts and supabaseProbeDelay: the pooler takes a moment to
// accept a login role minted just before the task.
var (
	supabaseProbeAttempts = 6
	supabaseProbeDelay    = 5 * time.Second
)

func (e *Engine) inspectSupabase(ctx context.Context, t *importTarget) (inspection, error) {
	out, err := e.execOut(ctx, t.container, []string{"PGPASSWORD=" + t.pw, "PGAPPNAME=launchroom"},
		[]string{"psql", "-X", "-A", "-t", "-F", "|", "--host=127.0.0.1", "--username=" + t.user, "--dbname=" + t.db, "-c", supabaseInspectQuery()})
	if err != nil {
		return inspection{}, err
	}
	f := strings.Split(lastLine(out), "|")
	if len(f) < 4 {
		return inspection{}, fmt.Errorf("backup: unexpected answer from the database: %q", state.Clip(out, 128))
	}
	var in inspection
	in.objects, _ = strconv.ParseInt(strings.TrimSpace(f[0]), 10, 64)
	in.tables, _ = strconv.ParseInt(strings.TrimSpace(f[1]), 10, 64)
	in.size, _ = strconv.ParseInt(strings.TrimSpace(f[2]), 10, 64)
	in.version = ParseVersion(f[3])
	return in, nil
}

func (e *Engine) supabaseTargetTables(ctx context.Context, t *importTarget) (supabaseTarget, error) {
	var out bytes.Buffer
	env := []string{"PGPASSWORD=" + t.pw, "PGAPPNAME=launchroom"}
	argv := []string{"psql", "-X", "-A", "-t", "--host=127.0.0.1", "--username=" + t.user, "--dbname=" + t.db, "-c", supabaseTargetQuery()}
	res, err := e.o.Docker.ExecStream(ctx, t.container, docker.ExecOptions{Argv: argv, Env: env, Stdout: &limitedWriter{w: &out, n: 16 << 20}})
	if err != nil {
		return supabaseTarget{}, fmt.Errorf("backup: running psql: %w", err)
	}
	if res.ExitCode != 0 {
		return supabaseTarget{}, fmt.Errorf("psql failed (exit %d): %s", res.ExitCode, maskTail(res.Stderr, env))
	}
	var st supabaseTarget
	if err := json.Unmarshal(bytes.TrimSpace(out.Bytes()), &st); err != nil {
		return supabaseTarget{}, fmt.Errorf("backup: unexpected answer about the target's tables: %w", err)
	}
	return st, nil
}

func (e *Engine) probeSupabase(ctx context.Context, id string, src *sourceConn, logf Logf) (Version, int64, error) {
	var lastErr error
	for i := range supabaseProbeAttempts {
		v, n, _, err := e.probeSource(ctx, id, state.EnginePostgres, src)
		if err == nil {
			return v, n, nil
		}
		lastErr = err
		if i == supabaseProbeAttempts-1 {
			break
		}
		logf("The database didn't accept the login yet; trying again")
		select {
		case <-ctx.Done():
			return Version{}, 0, ctx.Err()
		case <-time.After(supabaseProbeDelay):
		}
	}
	return Version{}, 0, lastErr
}

// importSupabase runs a db_import task with profile supabase (both modes).
func (e *Engine) importSupabase(ctx context.Context, spec *state.DbImportSpec, sourceURL secret.Secret, logf Logf, progress Progress) (*state.DataImportResult, error) {
	start := e.o.Now()
	var src *sourceConn
	if spec.Source != nil && spec.Source.Kind == state.SourceURL {
		var err error
		if src, err = parseSourceURL(state.EnginePostgres, sourceURL.Reveal()); err != nil {
			return nil, err
		}
	}
	if spec.Mode == state.ImportRun && src == nil {
		return nil, errors.New("a Supabase restore needs the project's connection URL")
	}
	t, err := e.importTarget(ctx, spec, src != nil)
	if err != nil {
		return nil, err
	}
	before, err := e.inspectSupabase(ctx, t)
	if err != nil {
		return nil, err
	}
	res := &state.DataImportResult{Mode: spec.Mode, Empty: before.objects == 0, Tables: before.tables, SizeBytes: before.size, ServerVersion: before.version.String()}
	if src == nil {
		res.DurationMs = e.o.Now().Sub(start).Milliseconds()
		return res, nil
	}
	purpose := helperImportCheck
	if spec.Mode == state.ImportRun {
		if !before.empty() && !spec.Replace {
			return nil, fmt.Errorf("%s isn't empty (%s). Choose Replace everything to import into it", t.name, describeContents(t.engine, before))
		}
		e.sweepImports(ctx)
		purpose = helperImport
	}
	id, remove, err := e.importThrowaway(ctx, t, spec, purpose, src)
	if err != nil {
		return nil, err
	}
	defer remove()
	if spec.Mode == state.ImportRun {
		logf("Connecting to %s", src.display())
	}
	v, _, err := e.probeSupabase(ctx, id, src, logf)
	if err != nil {
		return nil, err
	}
	sniffed := Sniffed{Format: state.FormatPostgresSQL, Family: dumpsOf(state.EnginePostgres).family, Server: v}
	res.SourceVersion = sniffed.SourceVersion()
	warnings, err := checkCompatible(sniffed, state.EnginePostgres, before.version, t.name)
	if err != nil {
		return nil, err
	}
	role, err := e.supabaseReader(ctx, id, src)
	if err != nil {
		return nil, err
	}
	if spec.Mode == state.ImportInspect {
		res.DurationMs = e.o.Now().Sub(start).Milliseconds()
		return res, nil
	}
	res.Format = state.FormatPostgresSQL
	target, err := e.supabaseTargetTables(ctx, t)
	if err != nil {
		return nil, err
	}
	tr := e.track(ctx, "import", logf)
	defer tr.stopTicker()
	progress("Importing")
	logf("Restoring roles, schema and data into %s", t.name)
	read, w, err := e.restoreSupabase(ctx, id, t, src, role, target, spec.Replace, tr, progress)
	if err != nil {
		return nil, err
	}
	warnings = append(warnings, w...)
	after, err := e.inspectSupabase(ctx, t)
	if err != nil {
		return nil, err
	}
	res.Empty, res.Tables, res.SizeBytes, res.ReadBytes = after.objects == 0, after.tables, after.size, read
	res.ServerVersion = after.version.String()
	res.Warnings = limitWarnings(warnings)
	res.DurationMs = e.o.Now().Sub(start).Milliseconds()
	tr.finish(read)
	logf("Imported %s (%s)", describeContents(t.engine, after), humanBytes(after.size))
	return res, nil
}

// supabaseReaderQuery names the role the dumps run as: Supabase's temporary
// read-only login role reads everything through pg_read_all_data, but only
// a role with BYPASSRLS reads the rows behind row level security, and that
// attribute doesn't pass to members. ” : the login itself bypasses RLS;
// a name: a BYPASSRLS role it may become; NULL (no line): none.
const supabaseReaderQuery = `SELECT x IS NOT NULL, coalesce(x, '') FROM (SELECT CASE ` +
	`WHEN (SELECT rolbypassrls FROM pg_catalog.pg_roles WHERE rolname = current_user) THEN '' ` +
	`ELSE (SELECT r.rolname FROM pg_catalog.pg_roles r WHERE r.rolbypassrls AND r.rolname IN ('supabase_read_only_user', 'postgres') ` +
	`AND pg_catalog.pg_has_role(current_user, r.oid, 'MEMBER') ORDER BY r.rolname = 'supabase_read_only_user' DESC LIMIT 1) END AS x) q`

// errSupabaseRLS: the login can't read rows behind row level security
// (a dump with --enable-row-security would silently miss rows: never).
var errSupabaseRLS = errors.New("the database login can’t read rows behind row level security at the source")

// supabaseReader runs supabaseReaderQuery against the source.
func (e *Engine) supabaseReader(ctx context.Context, id string, src *sourceConn) (string, error) {
	var out bytes.Buffer
	env := src.pgEnv()
	res, err := e.o.Runtime.ExecStream(ctx, id, docker.ExecOptions{Argv: []string{"psql", "-X", "-A", "-t", "-F", "|", "-c", supabaseReaderQuery}, Env: env, Stdout: &limitedWriter{w: &out, n: 4096}})
	if err == nil && res.ExitCode != 0 {
		err = errors.New(maskTail(res.Stderr, env, src.raw, src.pw))
	}
	if err != nil {
		return "", fmt.Errorf("reading the source's roles: %s", secret.NewMasker(src.raw, src.pw).Mask(err.Error()))
	}
	return parseSupabaseReader(lastLine(out.String()))
}

// parseSupabaseReader reads "<found>|<role>" ("t|", "t|supabase_read_only_user", "f|").
func parseSupabaseReader(line string) (string, error) {
	found, role, ok := strings.Cut(strings.TrimSpace(line), "|")
	switch {
	case !ok:
		return "", fmt.Errorf("backup: unexpected answer about the source's roles: %q", state.Clip(line, 64))
	case found != "t":
		return "", errSupabaseRLS
	case role == "":
		return "", nil
	case state.DatabaseIdent(role).Validate() != nil:
		return "", fmt.Errorf("backup: the source names a role launchroom doesn't use: %q", state.Clip(role, 64))
	}
	return role, nil
}

// supabaseDumpCommand is the source read of one step, run in the throwaway,
// as role (when not empty) for the rows behind row level security.
func supabaseDumpCommand(step supabaseStep, src *sourceConn, role string) command {
	env := src.pgEnv()
	var as []string
	if role != "" {
		as = []string{"--role=" + role}
	}
	switch step {
	case stepRoles:
		return command{argv: append([]string{"pg_dumpall", "--roles-only", "--quote-all-identifier", "--no-role-passwords", "--no-comments", "--database=" + src.db}, as...), env: env}
	case stepSchema:
		argv := append([]string{"pg_dump", "--schema-only", "--quote-all-identifier"}, as...)
		for _, s := range supabaseInternalSchemas {
			argv = append(argv, "--exclude-schema="+s)
		}
		return command{argv: argv, env: env}
	case stepExtras:
		argv := []string{"psql", "-X", "-q", "-A", "-t", "-v", "ON_ERROR_STOP=1"}
		if role != "" {
			argv = append(argv, "-c", `SET ROLE "`+role+`"`)
		}
		return command{argv: append(argv, "-c", "SET search_path = ''", "-c", supabasePoliciesQuery, "-c", supabaseTriggersQuery()), env: env}
	case stepData:
		argv := append([]string{"pg_dump", "--data-only", "--quote-all-identifier"}, as...)
		for _, s := range supabaseDataExcludedSchemas {
			argv = append(argv, "--exclude-schema="+s)
		}
		for _, tb := range supabaseDataExcludedTables {
			argv = append(argv, "--exclude-table="+tb)
		}
		return command{argv: argv, env: env}
	}
	return command{}
}

// restoreSupabase streams the source's roles, schema, extras and data
// through their filters into one psql transaction on the target.
func (e *Engine) restoreSupabase(ctx context.Context, id string, t *importTarget, src *sourceConn, role string, target supabaseTarget, replace bool, tr *tracker, progress Progress) (int64, []string, error) {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	roles := &supabaseRolesFilter{}
	data := newSupabaseDataFilter(target)
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := assembleSupabase(ctx, pw, replace, func(ctx context.Context, step supabaseStep, w io.Writer) error {
			var filter func(io.Writer, io.Reader) error
			switch step {
			case stepRoles:
				filter = roles.run
			case stepSchema:
				filter = supabaseSchemaFilter
			case stepData:
				filter = data.run
			}
			return e.runSupabaseStep(ctx, id, supabaseDumpCommand(step, src, role), filter, w, src)
		})
		_ = pw.CloseWithError(err)
		done <- err
	}()
	in := &progressReader{r: pr, tick: func(n int64) { progress("Importing " + transfer.HumanBytes(n)) }}
	tr.phase(PhaseRestoring, in.n.Load, 0)
	tr.ticking()
	restore := command{argv: []string{"psql", "-X", "-q", "-v", "ON_ERROR_STOP=1", "--file=-",
		"--host=" + t.host, "--port=" + dbengine.Of(state.EnginePostgres).PortText(), "--username=" + supabaseAdmin, "--dbname=" + t.db},
		env: []string{"PGPASSWORD=" + t.pw, "PGAPPNAME=launchroom-import"}}
	restoreErr := e.runRestore(ctx, id, restore, in, src.raw, src.pw)
	if restoreErr != nil {
		cancel()
	}
	_ = pr.CloseWithError(errors.New("restore stopped reading"))
	dumpErr := <-done
	switch {
	case dumpErr != nil && !errors.Is(dumpErr, context.Canceled) && !errors.Is(dumpErr, io.ErrClosedPipe):
		return 0, nil, dumpErr
	case restoreErr != nil:
		return 0, nil, restoreErr
	case dumpErr != nil:
		return 0, nil, dumpErr
	}
	var warnings []string
	if len(roles.skipped) > 0 {
		warnings = append(warnings, "Skipped roles whose names launchroom can't recreate safely: "+strings.Join(clipList(roles.skipped), ", "))
	}
	warnings = append(warnings, data.warnings()...)
	warnings = append(warnings, "Roles were recreated without passwords: set a password for any role your apps sign in with")
	return in.n.Load(), warnings, nil
}

// runSupabaseStep runs one source read in the throwaway, through filter
// (nil: as it is) into w.
func (e *Engine) runSupabaseStep(ctx context.Context, id string, cmd command, filter func(io.Writer, io.Reader) error, w io.Writer, src *sourceConn) error {
	out := w
	var fr *io.PipeReader
	var fw *io.PipeWriter
	filterDone := make(chan error, 1)
	if filter != nil {
		fr, fw = io.Pipe()
		out = fw
		go func() {
			err := filter(w, fr)
			_ = fr.CloseWithError(err)
			filterDone <- err
		}()
	} else {
		filterDone <- nil
	}
	res, err := e.o.Runtime.ExecStream(ctx, id, docker.ExecOptions{Argv: cmd.argv, Env: cmd.env, Stdin: cmd.input(nil), Stdout: out})
	switch {
	case err != nil:
		err = fmt.Errorf("backup: running %s: %w", cmd.argv[0], err)
	case res.ExitCode != 0:
		err = fmt.Errorf("%s failed (exit %d): %s", cmd.argv[0], res.ExitCode, maskTail(res.Stderr, cmd.env, src.raw, src.pw))
	}
	if fw != nil {
		_ = fw.CloseWithError(err)
	}
	ferr := <-filterDone
	if err != nil {
		return err
	}
	return ferr
}
