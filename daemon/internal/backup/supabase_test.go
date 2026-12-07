package backup

import (
	"bytes"
	"context"
	"errors"
	"io"
	"strings"
	"testing"
)

func filterString(t *testing.T, run func(io.Writer, io.Reader) error, in string) string {
	t.Helper()
	var out bytes.Buffer
	if err := run(&out, strings.NewReader(in)); err != nil {
		t.Fatal(err)
	}
	return out.String()
}

func TestSupabaseRolesFilter(t *testing.T) {
	f := &supabaseRolesFilter{}
	in := strings.Join([]string{
		`\restrict abc`,
		`CREATE ROLE "anon";`,
		`ALTER ROLE "anon" WITH NOSUPERUSER INHERIT NOCREATEROLE NOCREATEDB NOLOGIN NOREPLICATION NOBYPASSRLS;`,
		`CREATE ROLE "reporting";`,
		`ALTER ROLE "reporting" WITH NOSUPERUSER INHERIT NOCREATEROLE NOCREATEDB NOLOGIN NOREPLICATION NOBYPASSRLS;`,
		`CREATE ROLE "cli_login_postgres.abcdefghijklmnopqrst";`,
		`CREATE ROLE "bad$role";`,
		`ALTER ROLE "authenticator" SET "pgrst.db_schemas" TO 'public, graphql_public';`,
		`ALTER ROLE "authenticator" SET "search_path" TO 'public';`,
		`ALTER ROLE "reporting" SET "search_path" TO 'public';`,
		`GRANT "reporting" TO "postgres" WITH INHERIT TRUE GRANTED BY "supabase_admin";`,
		`GRANT "anon" TO "reporting" WITH INHERIT TRUE GRANTED BY "supabase_admin";`,
		`GRANT SET ON PARAMETER "session_replication_role" TO "authenticated";`,
		`\unrestrict abc`,
	}, "\n") + "\n"
	want := strings.Join([]string{
		`\restrict abc`,
		`-- CREATE ROLE "anon";`,
		`-- ALTER ROLE "anon" WITH NOSUPERUSER INHERIT NOCREATEROLE NOCREATEDB NOLOGIN NOREPLICATION NOBYPASSRLS;`,
		`DO $lr$ BEGIN CREATE ROLE "reporting"; EXCEPTION WHEN duplicate_object THEN NULL; END $lr$;`,
		`ALTER ROLE "reporting" WITH INHERIT NOCREATEROLE NOCREATEDB NOLOGIN NOBYPASSRLS;`,
		`-- CREATE ROLE "cli_login_postgres.abcdefghijklmnopqrst";`,
		`-- CREATE ROLE "bad$role";`,
		`ALTER ROLE "authenticator" SET "pgrst.db_schemas" TO 'public, graphql_public';`,
		`-- ALTER ROLE "authenticator" SET "search_path" TO 'public';`,
		`ALTER ROLE "reporting" SET "search_path" TO 'public';`,
		`-- GRANT "reporting" TO "postgres" WITH INHERIT TRUE GRANTED BY "supabase_admin";`,
		`GRANT "anon" TO "reporting" WITH INHERIT TRUE;`,
		`-- GRANT SET ON PARAMETER "session_replication_role" TO "authenticated";`,
		`\unrestrict abc`,
	}, "\n") + "\n"
	if got := filterString(t, f.run, in); got != want {
		t.Fatalf("roles:\n%s\nwant:\n%s", got, want)
	}
	if len(f.skipped) != 1 || f.skipped[0] != "bad$role" {
		t.Fatalf("skipped = %v", f.skipped)
	}
}

func TestSupabaseSchemaFilter(t *testing.T) {
	cases := map[string]string{
		`CREATE SCHEMA "app";`:                                                                                 `CREATE SCHEMA IF NOT EXISTS "app";`,
		`CREATE TABLE "public"."todos" (`:                                                                      `CREATE TABLE IF NOT EXISTS "public"."todos" (`,
		`CREATE SEQUENCE "public"."s"`:                                                                         `CREATE SEQUENCE IF NOT EXISTS "public"."s"`,
		`CREATE VIEW "public"."v" AS`:                                                                          `CREATE OR REPLACE VIEW "public"."v" AS`,
		`CREATE FUNCTION "public"."f"() RETURNS trigger`:                                                       `CREATE OR REPLACE FUNCTION "public"."f"() RETURNS trigger`,
		`CREATE TRIGGER "t" AFTER INSERT ON "public"."x"`:                                                      `CREATE OR REPLACE TRIGGER "t" AFTER INSERT ON "public"."x"`,
		`CREATE PUBLICATION "supabase_realtime" WITH (publish = 'insert');`:                                    `-- CREATE PUBLICATION "supabase_realtime" WITH (publish = 'insert');`,
		`ALTER PUBLICATION "supabase_realtime" ADD TABLE ONLY "public"."todos";`:                               `ALTER PUBLICATION "supabase_realtime" ADD TABLE ONLY "public"."todos";`,
		`ALTER PUBLICATION "supabase_realtime_messages_publication" ADD TABLE ONLY "realtime"."messages";`:     `-- ALTER PUBLICATION "supabase_realtime_messages_publication" ADD TABLE ONLY "realtime"."messages";`,
		`CREATE EVENT TRIGGER "issue_pg_net_access" ON "ddl_command_end"`:                                      `-- CREATE EVENT TRIGGER "issue_pg_net_access" ON "ddl_command_end"`,
		`         WHEN TAG IN ('CREATE EXTENSION')`:                                                            `--          WHEN TAG IN ('CREATE EXTENSION')`,
		`   EXECUTE FUNCTION "extensions"."grant_pg_net_access"();`:                                            `--    EXECUTE FUNCTION "extensions"."grant_pg_net_access"();`,
		`ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin" IN SCHEMA "public" GRANT ALL ON TABLES TO "anon";`: `-- ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin" IN SCHEMA "public" GRANT ALL ON TABLES TO "anon";`,
		`ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON TABLES TO "anon";`:       `ALTER DEFAULT PRIVILEGES FOR ROLE "postgres" IN SCHEMA "public" GRANT ALL ON TABLES TO "anon";`,
		`GRANT USAGE ON SCHEMA "public" TO "anon";`:                                                            `GRANT USAGE ON SCHEMA "public" TO "anon";`,
		`GRANT ALL ON TABLE "public"."todos" TO "anon";`:                                                       `GRANT ALL ON TABLE "public"."todos" TO "anon";`,
		`GRANT USAGE ON SCHEMA "auth" TO "anon";`:                                                              `-- GRANT USAGE ON SCHEMA "auth" TO "anon";`,
		`REVOKE ALL ON FUNCTION "storage"."x"() FROM PUBLIC;`:                                                  `-- REVOKE ALL ON FUNCTION "storage"."x"() FROM PUBLIC;`,
		`CREATE EXTENSION IF NOT EXISTS "pgsodium" WITH SCHEMA "pgsodium";`:                                    `CREATE EXTENSION IF NOT EXISTS "pgsodium";`,
		`CREATE EXTENSION IF NOT EXISTS "pgcrypto" WITH SCHEMA "extensions";`:                                  `CREATE EXTENSION IF NOT EXISTS "pgcrypto" WITH SCHEMA "extensions";`,
		`COMMENT ON EXTENSION "pgcrypto" IS 'x';`:                                                              `-- COMMENT ON EXTENSION "pgcrypto" IS 'x';`,
		`CREATE POLICY "cron_job_policy" ON "cron"."job" USING (true);`:                                        `-- CREATE POLICY "cron_job_policy" ON "cron"."job" USING (true);`,
		`ALTER TABLE "cron"."job" ENABLE ROW LEVEL SECURITY;`:                                                  `-- ALTER TABLE "cron"."job" ENABLE ROW LEVEL SECURITY;`,
		`SET transaction_timeout = 0;`:                                                                         `-- SET transaction_timeout = 0;`,
		`ALTER FOREIGN DATA WRAPPER "x" OWNER TO "supabase_admin";`:                                            `-- ALTER FOREIGN DATA WRAPPER "x" OWNER TO "supabase_admin";`,
		`ALTER FUNCTION "public"."f"() OWNER TO "supabase_admin";`:                                             `-- ALTER FUNCTION "public"."f"() OWNER TO "supabase_admin";`,
		`ALTER TABLE "public"."todos" OWNER TO "postgres";`:                                                    `ALTER TABLE "public"."todos" OWNER TO "postgres";`,
		`\restrict xyz`: `\restrict xyz`,
	}
	for in, want := range cases {
		if got := supabaseSchemaLine(in); got != want {
			t.Errorf("%q → %q, want %q", in, got, want)
		}
	}
	if got := filterString(t, supabaseSchemaFilter, "a\n\nALTER TABLE ONLY public.t ALTER COLUMN c SET (pg_attver = 1);\nb\n"); got != "a\n\nb\n" {
		t.Fatalf("blank lines and pg_attver: %q", got)
	}
}

func TestSupabaseDataFilter(t *testing.T) {
	f := newSupabaseDataFilter(supabaseTarget{
		Tables:    map[string][]string{"auth.users": {"id", "email"}, "storage.buckets": {"id", "name"}},
		Sequences: []string{"auth.refresh_tokens_id_seq"},
	})
	in := strings.Join([]string{
		`SET row_security = off;`,
		`COPY "auth"."users" ("id", "email", "is_sso_user") FROM stdin;`,
		"u1\tada@example.com\tf",
		"u2\talan@example.com\t\\N",
		`\.`,
		`COPY "auth"."oauth_clients" ("id", "name") FROM stdin;`,
		"c1\tx",
		`\.`,
		`COPY "storage"."buckets" ("id", "name") FROM stdin;`,
		"avatars\tavatars",
		`\.`,
		`COPY "public"."todos" ("id", "title", "extra") FROM stdin;`,
		"1\tbuy\tx",
		`\.`,
		`SELECT pg_catalog.setval('"auth"."refresh_tokens_id_seq"', 5, true);`,
		`SELECT pg_catalog.setval('"auth"."gone_seq"', 5, true);`,
		`SELECT pg_catalog.setval('"public"."todos_id_seq"', 2, true);`,
	}, "\n") + "\n"
	want := strings.Join([]string{
		`SET row_security = off;`,
		`COPY "auth"."users" ("id", "email") FROM stdin;`,
		"u1\tada@example.com",
		"u2\talan@example.com",
		`\.`,
		`COPY "storage"."buckets" ("id", "name") FROM stdin;`,
		"avatars\tavatars",
		`\.`,
		`COPY "public"."todos" ("id", "title", "extra") FROM stdin;`,
		"1\tbuy\tx",
		`\.`,
		`SELECT pg_catalog.setval('"auth"."refresh_tokens_id_seq"', 5, true);`,
		`-- SELECT pg_catalog.setval('"auth"."gone_seq"', 5, true);`,
		`SELECT pg_catalog.setval('"public"."todos_id_seq"', 2, true);`,
	}, "\n") + "\n"
	if got := filterString(t, f.run, in); got != want {
		t.Fatalf("data:\n%s\nwant:\n%s", got, want)
	}
	w := f.warnings()
	if len(w) != 2 || !strings.Contains(w[0], "auth.oauth_clients") || !strings.Contains(w[1], "auth.users.is_sso_user") {
		t.Fatalf("warnings = %v", w)
	}
}

func TestSupabaseDataFilterLongRows(t *testing.T) {
	long := strings.Repeat("x", 200<<10)
	f := newSupabaseDataFilter(supabaseTarget{Tables: map[string][]string{"auth.users": {"id"}}})
	in := "COPY \"auth\".\"users\" (\"id\", \"raw\") FROM stdin;\nu1\t" + long + "\n\\.\n" +
		"COPY \"auth\".\"gone\" (\"id\") FROM stdin;\n" + long + "\n\\.\n" +
		"COPY \"public\".\"t\" (\"v\") FROM stdin;\n" + long + "\n\\.\n"
	want := "COPY \"auth\".\"users\" (\"id\") FROM stdin;\nu1\n\\.\n" +
		"COPY \"public\".\"t\" (\"v\") FROM stdin;\n" + long + "\n\\.\n"
	if got := filterString(t, f.run, in); got != want {
		t.Fatalf("long rows: got %d bytes, want %d", len(got), len(want))
	}
}

func TestSupabaseStreamOrder(t *testing.T) {
	var out bytes.Buffer
	err := assembleSupabase(context.Background(), &out, true, func(_ context.Context, step supabaseStep, w io.Writer) error {
		_, err := io.WriteString(w, "<"+string(step)+">")
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	s := out.String()
	order := []string{"BEGIN;", "DO $lr$", "<roles>", "SET ROLE postgres;", "<schema>", "RESET ROLE;", "<extras>", "SET session_replication_role = replica;", "<data>", "RESET ALL;", "COMMIT;"}
	at := 0
	for _, part := range order {
		i := strings.Index(s[at:], part)
		if i < 0 {
			t.Fatalf("%q missing or out of order in %q", part, s)
		}
		at += i + len(part)
	}

	// A failed source read ends the input before COMMIT: psql leaves and the target rolls back.
	out.Reset()
	err = assembleSupabase(context.Background(), &out, false, func(_ context.Context, step supabaseStep, _ io.Writer) error {
		if step == stepSchema {
			return io.ErrUnexpectedEOF
		}
		return nil
	})
	if err == nil || strings.Contains(out.String(), "COMMIT") || strings.Contains(out.String(), "DO $lr$") {
		t.Fatalf("err = %v, input %q", err, out.String())
	}
}

func TestSupabaseSchemaLists(t *testing.T) {
	data := supabaseDataSchemas()
	for _, s := range []string{"auth", "storage", "supabase_functions", "cron", "net", "pgmq", "dbdev"} {
		if !strings.Contains(","+strings.Join(data, ",")+",", ","+s+",") {
			t.Errorf("data schemas %v lack %s", data, s)
		}
	}
	for _, s := range []string{"public", "app", "pgsql"} {
		if supabaseInternal(s) {
			t.Errorf("%s counted as internal", s)
		}
	}
	for _, s := range []string{"pg_catalog", "auth", "_timescaledb_catalog", "timescaledb_information", "information_schema"} {
		if !supabaseInternal(s) {
			t.Errorf("%s not counted as internal", s)
		}
	}
	if got := sqlLikeList([]string{"pg_*", "auth"}); got != `ARRAY['pg\_%','auth']` {
		t.Errorf("like list %s", got)
	}
}

func TestSupabaseReader(t *testing.T) {
	for line, want := range map[string]string{"t|": "", "t|supabase_read_only_user": "supabase_read_only_user", "t|postgres": "postgres"} {
		if got, err := parseSupabaseReader(line); err != nil || got != want {
			t.Errorf("%q → %q, %v", line, got, err)
		}
	}
	if _, err := parseSupabaseReader("f|"); !errors.Is(err, errSupabaseRLS) {
		t.Errorf("no reader: %v", err)
	}
	for _, line := range []string{"", "t|bad role\"", "garbage"} {
		if _, err := parseSupabaseReader(line); err == nil {
			t.Errorf("%q accepted", line)
		}
	}
	c := supabaseDumpCommand(stepData, &sourceConn{db: "postgres"}, "supabase_read_only_user")
	if !strings.Contains(strings.Join(c.argv, " "), "--role=supabase_read_only_user") {
		t.Errorf("data dump argv %v", c.argv)
	}
	c = supabaseDumpCommand(stepExtras, &sourceConn{db: "postgres"}, "supabase_read_only_user")
	if c.argv[8] != `SET ROLE "supabase_read_only_user"` {
		t.Errorf("extras argv %v", c.argv)
	}
}
