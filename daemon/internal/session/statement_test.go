package session

import (
	"context"
	"slices"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// recordingExec records the exec options and runs nothing.
type recordingExec struct{ got []docker.ExecOptions }

func (r *recordingExec) ExecStream(_ context.Context, _ string, o docker.ExecOptions) (docker.ExecResult, error) {
	r.got = append(r.got, o)
	return docker.ExecResult{}, nil
}

func TestPostgresRefusal(t *testing.T) {
	for stmt, refused := range map[string]bool{
		`\! id`:                              true,
		"  \n\t\\! env":                      true,
		`\copy users to '/tmp/x'`:            true,
		`\o /tmp/x`:                          true,
		`COPY (SELECT 1) TO PROGRAM 'id'`:    true,
		"copy t from\nprogram 'curl x | sh'": true,
		`DO $$ BEGIN EXECUTE 'COPY t TO PROGRAM ''id'''; END $$`: true,
		`SELECT 1`:                       false,
		`SELECT program FROM courses`:    false,
		`COPY (SELECT 1) TO STDOUT`:      false,
		`SELECT '\! not a command'`:      false,
		`-- comment` + "\n" + `SELECT 1`: false,
	} {
		if got := postgresRefusal(stmt) != ""; got != refused {
			t.Errorf("%q: refused = %v, want %v", stmt, got, refused)
		}
	}
}

func TestClickHouseRefusal(t *testing.T) {
	for stmt, refused := range map[string]bool{
		`SELECT 1 INTO OUTFILE '/etc/clickhouse-server/users.d/x.xml' TRUNCATE FORMAT RawBLOB`: true,
		`select 1 into /* x */ outfile 'x'`:                                                    true,
		`INSERT INTO t FROM INFILE '/proc/1/environ' FORMAT LineAsString`:                      true,
		`\q`:                          true,
		`SELECT * FROM t`:             false,
		`SELECT outfile_count FROM t`: false,
	} {
		if got := clickhouseRefusal(stmt) != ""; got != refused {
			t.Errorf("%q: refused = %v, want %v", stmt, got, refused)
		}
	}
}

func TestRedisOptionInjectionRefused(t *testing.T) {
	for _, line := range []string{
		`-n 0 ACL SETUSER backdoor on >pw ~* +@all`,
		`-n 0 SHUTDOWN NOSAVE`,
		`-h attacker.example -p 6379 PING`,
		`--eval /etc/passwd`,
		`-x SET k`,
		`"" GET k`,
		`1GET k`,
	} {
		args, err := splitRedisArgs(line)
		if err != nil {
			t.Fatalf("%q: %v", line, err)
		}
		if redisCommandAllowed(args, true) == "" {
			t.Errorf("%q was allowed with writes on", line)
		}
	}
	for _, line := range []string{`GET k`, `SET k -1`, `JSON.GET doc $`, `ZADD z -5 m`} {
		args, _ := splitRedisArgs(line)
		if msg := redisCommandAllowed(args, true); msg != "" {
			t.Errorf("%q refused: %s", line, msg)
		}
	}
}

func TestRedisArgvPinsHost(t *testing.T) {
	ex := &recordingExec{}
	r := &redis{p: newProc(ex, "c1", "REDISCLI_AUTH=pw"), engine: state.EngineRedis}
	r.query(context.Background(), `GET -k`, false)
	if len(ex.got) != 1 {
		t.Fatalf("execs %d", len(ex.got))
	}
	argv := ex.got[0].Argv
	if !slices.Equal(argv[:5], []string{"redis-cli", "--no-auth-warning", "--json", "-h", "127.0.0.1"}) || argv[5] != "GET" {
		t.Fatalf("argv %v", argv)
	}
}

func TestMySQLArgvDisablesClientCommands(t *testing.T) {
	for _, mariadb := range []bool{false, true} {
		m := &mysql{bin: "mysql", mariadb: mariadb, user: "app", db: "app"}
		argv := m.argv("system id", false)
		if !slices.Contains(argv, "--binary-mode") || !slices.Contains(argv, "--local-infile=0") {
			t.Fatalf("argv %v", argv)
		}
		if argv[len(argv)-2] != "-e" || argv[len(argv)-1] != "system id" {
			t.Fatalf("statement not last: %v", argv)
		}
	}
	m := &mysql{bin: "mysql"}
	if r := m.query(context.Background(), `\! id`, true); r.Status != state.CommandRefused {
		t.Fatalf("leading backslash: %+v", r)
	}
}

// Every data client runs as nobody with HOME=/tmp, never as the image's
// default user (root in the official images).
func TestDataClientsRunAsNobody(t *testing.T) {
	env := map[string]secret.Secret{
		"POSTGRES_PASSWORD": secret.Secret("pw"), "MYSQL_ROOT_PASSWORD": secret.Secret("pw"), "MYSQL_PASSWORD": secret.Secret("pw"),
		"REDIS_PASSWORD": secret.Secret("pw"), "CLICKHOUSE_PASSWORD": secret.Secret("pw"), "MONGO_INITDB_ROOT_PASSWORD": secret.Secret("pw"),
		"MONGO_INITDB_ROOT_USERNAME": secret.Secret("root"), "MYSQL_USER": secret.Secret("app"), "MYSQL_DATABASE": secret.Secret("app"),
	}
	for _, e := range []state.DatabaseEngine{state.EnginePostgres, state.EngineMySQL, state.EngineMariaDB, state.EngineRedis, state.EngineClickHouse, state.EngineMongoDB} {
		ex := &recordingExec{}
		r, err := newEngineRunner(e, env, ex, "c1")
		if err != nil {
			t.Fatalf("%s: %v", e, err)
		}
		r.impl.schema(context.Background(), true)
		if len(ex.got) == 0 {
			t.Fatalf("%s: no exec", e)
		}
		for _, o := range ex.got {
			if o.User != dataExecUser || !slices.Contains(o.Env, "HOME=/tmp") {
				t.Errorf("%s: user %q env %v", e, o.User, o.Env)
			}
		}
	}
}
