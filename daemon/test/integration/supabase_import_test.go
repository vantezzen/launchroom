//go:build integration

package integration

import (
	"bytes"
	"context"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Supabase restores (D134, docs/14 §12.3, profile "supabase"): a
// Supabase-shaped source (supabase/postgres with GoTrue's and storage-api's
// schemas, dev/import-sources/data/supabase-platform.sql, and a project,
// supabase.sql) read through a read-only login role like Supabase's
// temporary CLI role, restored into a workload of the template's image.

// supabaseImage is the Supabase template's database image (dashboard/resources/templates/supabase.yaml).
// 17.6.1.136, digest only like a NodeState image.
const supabaseImage = "docker.io/supabase/postgres@sha256:f371b5f3f2ac0a05703f33d6e6134515fb2498cab708fb948a0aeb7481467c00"

const supabaseFixtures = "/opt/launchroom/bin/fixtures"

func (te *transferEnv) supabaseSQL(ctx context.Context, t *testing.T, id, user, pw, sql string) string {
	t.Helper()
	out, code := te.exec(ctx, t, id, []string{"psql", "-X", "--host=127.0.0.1", "--username=" + user, "--dbname=postgres", "-v", "ON_ERROR_STOP=1", "-tAc", sql}, "PGPASSWORD="+pw)
	if code != 0 {
		t.Fatalf("psql %q: %s", sql, out)
	}
	return strings.TrimSpace(out)
}

func (te *transferEnv) supabaseFile(ctx context.Context, t *testing.T, id, pw, name string) {
	t.Helper()
	data, err := os.ReadFile(supabaseFixtures + "/" + name)
	if err != nil {
		t.Fatal(err)
	}
	var out bytes.Buffer
	res, err := te.engine.ExecStream(ctx, id, docker.ExecOptions{
		Argv: []string{"psql", "-X", "-q", "--host=127.0.0.1", "--username=supabase_admin", "--dbname=postgres", "-v", "ON_ERROR_STOP=1", "--file=-"},
		Env:  []string{"PGPASSWORD=" + pw}, Stdin: bytes.NewReader(data), Stdout: &out,
	})
	if err != nil || res.ExitCode != 0 {
		t.Fatalf("%s: %v %d %s", name, err, res.ExitCode, res.Stderr)
	}
}

// supabaseDB starts a supabase/postgres workload with the template's
// environment and waits until its init finished.
func (te *transferEnv) supabaseDB(ctx context.Context, t *testing.T, pw string) (state.WorkloadID, string) {
	t.Helper()
	wl, id := te.db(ctx, t, supabaseImage, map[string]secret.Secret{
		"POSTGRES_PASSWORD": secret.Secret(pw), "PGPASSWORD": secret.Secret(pw), "PGDATABASE": "postgres", "POSTGRES_DB": "postgres", "PGPORT": "5432", "POSTGRES_PORT": "5432",
	})
	deadline := time.Now().Add(4 * time.Minute)
	for {
		// The image restarts once after its init scripts; ask twice in a row.
		if _, code := te.exec(ctx, t, id, []string{"psql", "-X", "--host=127.0.0.1", "--username=postgres", "--dbname=postgres", "-tAc", "SELECT 1 FROM pg_roles WHERE rolname = 'supabase_read_only_user'"}, "PGPASSWORD="+pw); code == 0 {
			time.Sleep(3 * time.Second)
			if _, code := te.exec(ctx, t, id, []string{"psql", "-X", "--host=127.0.0.1", "--username=postgres", "--dbname=postgres", "-tAc", "SELECT 1"}, "PGPASSWORD="+pw); code == 0 {
				return wl, id
			}
		}
		if time.Now().After(deadline) {
			t.Fatal("supabase/postgres did not become ready")
		}
		time.Sleep(2 * time.Second)
	}
}

func TestSupabaseImport(t *testing.T) {
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Minute)
	defer cancel()

	const srcPW, tgtPW, loginPW = "src-supa-pw-123456", "tgt-supa-pw-654321", "cli-login-pw-112233"
	_, src := te.supabaseDB(ctx, t, srcPW)
	te.supabaseFile(ctx, t, src, srcPW, "supabase-platform.sql")
	te.supabaseFile(ctx, t, src, srcPW, "supabase.sql")
	// What the cloud has and this Supabase doesn't: a newer table and column.
	te.supabaseSQL(ctx, t, src, "supabase_admin", srcPW, `CREATE TABLE auth.cloud_only (id int); INSERT INTO auth.cloud_only VALUES (1);
		ALTER TABLE auth.users ADD COLUMN cloud_flag text DEFAULT 'x'`)
	// Supabase's temporary read-only CLI role: a member of supabase_read_only_user
	// (pg_read_all_data, BYPASSRLS), without BYPASSRLS itself (it doesn't pass to
	// members): the dumps run as supabase_read_only_user. It owns nothing.
	te.supabaseSQL(ctx, t, src, "supabase_admin", srcPW, `CREATE ROLE "cli_login_postgres" LOGIN PASSWORD '`+loginPW+`' IN ROLE supabase_read_only_user`)
	hashes := te.supabaseSQL(ctx, t, src, "postgres", srcPW, "SELECT string_agg(encrypted_password, ',' ORDER BY email) FROM auth.users")

	twl, tgt := te.supabaseDB(ctx, t, tgtPW)
	te.supabaseFile(ctx, t, tgt, tgtPW, "supabase-platform.sql")

	url := "postgresql://cli_login_postgres:" + loginPW + "@" + te.ip(ctx, t, src) + ":5432/postgres?sslmode=disable"
	urlSource := func() *state.DbImportSource {
		return &state.DbImportSource{Kind: state.SourceURL, URL: &state.Sealed{}}
	}

	// Inspect: the fresh target counts as empty; the source answers with its version.
	in, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EnginePostgres, Workload: twl, Source: urlSource(), Profile: state.ProfileSupabase}, url)
	if err != nil {
		t.Fatal(err)
	}
	if !in.Empty || in.Tables != 0 || !strings.HasPrefix(in.SourceVersion, "PostgreSQL 17.") {
		t.Fatalf("inspection %+v", in)
	}

	check := func(label string, res *state.DataImportResult, anonNotes string) {
		t.Helper()
		if res.Tables != 3 || res.Empty || res.Format != state.FormatPostgresSQL {
			t.Fatalf("%s: result %+v", label, res)
		}
		q := func(sql string) string { return te.supabaseSQL(ctx, t, tgt, "postgres", tgtPW, sql) }
		for sql, want := range map[string]string{
			"SELECT count(*) FROM auth.users":                                                                            "2",
			"SELECT string_agg(encrypted_password, ',' ORDER BY email) FROM auth.users":                                  hashes,
			"SELECT count(*) FROM auth.identities":                                                                       "2",
			"SELECT count(*) FROM public.todos":                                                                          "5",
			"SELECT count(*) FROM public.profiles":                                                                       "2",
			"SELECT count(*) FROM storage.buckets":                                                                       "1",
			"SELECT count(*) FROM storage.objects":                                                                       "1",
			"SELECT relrowsecurity FROM pg_class WHERE oid = 'public.todos'::regclass":                                   "t",
			"SELECT count(*) FROM pg_policies WHERE tablename = 'todos' AND policyname = 'own todos'":                    "1",
			"SELECT count(*) FROM pg_policies WHERE schemaname = 'storage' AND policyname = 'avatar owners'":             "1",
			"SELECT count(*) FROM pg_trigger WHERE tgname = 'on_auth_user_created' AND tgrelid = 'auth.users'::regclass": "1",
			"SELECT count(*) FROM pg_roles WHERE rolname = 'reporting'":                                                  "1",
			"SELECT has_table_privilege('anon', 'public.notes', 'SELECT')":                                               "t",
			"SELECT has_table_privilege('reporting', 'public.notes', 'SELECT')":                                          "t",
			"SELECT pg_get_userbyid(relowner) FROM pg_class WHERE oid = 'public.todos'::regclass":                        "postgres",
			"SELECT count(*) FROM pg_roles WHERE rolname LIKE 'cli_login%'":                                              "0",
			"SELECT to_regclass('auth.cloud_only') IS NULL":                                                              "t",
		} {
			if got := q(sql); got != want {
				t.Errorf("%s: %s = %q, want %q", label, sql, got, want)
			}
		}
		// RLS works for the restored roles: anon sees the published notes only.
		if got := q("SET ROLE anon; SELECT count(*) FROM public.notes"); !strings.HasSuffix(got, anonNotes) {
			t.Errorf("%s: anon reads %q notes", label, got)
		}
		joined := strings.Join(res.Warnings, " | ")
		if !strings.Contains(joined, "auth.cloud_only") || !strings.Contains(joined, "auth.users.cloud_flag") {
			t.Errorf("%s: warnings %v", label, res.Warnings)
		}
	}

	res, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: urlSource(), Replace: true, Profile: state.ProfileSupabase}, url)
	if err != nil {
		t.Fatal(err)
	}
	check("first copy", res, "2")

	// Without replace a restored target is refused.
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: urlSource(), Profile: state.ProfileSupabase}, url)
	if err == nil || !strings.Contains(err.Error(), "isn't empty") {
		t.Fatalf("non-empty target: %v", err)
	}

	// Copy latest data: the same again, nothing doubled.
	te.supabaseSQL(ctx, t, src, "postgres", srcPW, "INSERT INTO public.notes (body) VALUES ('Written after the first copy.')")
	res, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: urlSource(), Replace: true, Profile: state.ProfileSupabase}, url)
	if err != nil {
		t.Fatal(err)
	}
	check("second copy", res, "3")
	if got := te.supabaseSQL(ctx, t, tgt, "postgres", tgtPW, "SELECT count(*) FROM public.notes"); got != "4" {
		t.Fatalf("second copy has %s notes", got)
	}

	// A login that can't get past row level security is refused at once.
	te.supabaseSQL(ctx, t, src, "supabase_admin", srcPW, `CREATE ROLE "cli_login_plain" LOGIN PASSWORD '`+loginPW+`' IN ROLE pg_read_all_data`)
	plain := strings.Replace(url, "cli_login_postgres:", "cli_login_plain:", 1)
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EnginePostgres, Workload: twl, Source: urlSource(), Profile: state.ProfileSupabase}, plain)
	if err == nil || !strings.Contains(err.Error(), "row level security") {
		t.Fatalf("login without RLS bypass: %v", err)
	}

	// A source that refuses the login fails before anything changes (after its retries).
	bad := strings.Replace(url, loginPW, "wrong-password-0000", 1)
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EnginePostgres, Workload: twl, Source: urlSource(), Profile: state.ProfileSupabase}, bad)
	if err == nil || !strings.Contains(err.Error(), "couldn't reach the source database") || strings.Contains(err.Error(), "wrong-password-0000") {
		t.Fatalf("refused login: %v", err)
	}
	assertNoImportLeftovers(ctx, t, te)
}
