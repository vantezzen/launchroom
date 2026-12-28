//go:build integration

package integration

import (
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/dbconn"
	"github.com/vantezzen/launchroom/daemon/internal/dbpasswd"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// passwordEngine is one engine with the driver's env and a client that signs
// in over the container's own address, like an app does.
type passwordEngine struct {
	name, image string
	engine      state.DatabaseEngine
	env         func(pw string) map[string]secret.Secret
	cmd         func(pw string) []string
	login       func(host, pw string) (argv, env []string)
	// both: two passwords can be valid at once.
	both bool
}

func redisEngine(name, image, client string, engine state.DatabaseEngine) passwordEngine {
	return passwordEngine{
		name: name, image: image, engine: engine, both: true,
		env: func(pw string) map[string]secret.Secret {
			return map[string]secret.Secret{"REDIS_PASSWORD": secret.Secret(pw)}
		},
		cmd: func(pw string) []string {
			return []string{strings.TrimSuffix(client, "-cli") + "-server", "--requirepass", pw}
		},
		login: func(host, pw string) ([]string, []string) {
			return []string{client, "-h", host, "PING"}, []string{"REDISCLI_AUTH=" + pw}
		},
	}
}

var passwordEngines = []passwordEngine{
	{
		name: "postgres", image: postgresImage, engine: state.EnginePostgres,
		env: func(pw string) map[string]secret.Secret {
			return map[string]secret.Secret{"POSTGRES_USER": "app", "POSTGRES_DB": "app", "POSTGRES_PASSWORD": secret.Secret(pw)}
		},
		login: func(host, pw string) ([]string, []string) {
			return []string{"psql", "--host=" + host, "--username=app", "--dbname=app", "-tAc", "SELECT 'PONG'"}, []string{"PGPASSWORD=" + pw}
		},
	},
	{
		name: "mysql", image: mysqlImage, engine: state.EngineMySQL, env: myEnv, both: true,
		login: func(host, pw string) ([]string, []string) {
			return []string{"mysql", "--protocol=tcp", "--host=" + host, "--user=app", "--database=app", "-N", "-e", "SELECT 'PONG'"}, []string{"MYSQL_PWD=" + pw}
		},
	},
	{
		name: "mariadb", image: mariadbImage, engine: state.EngineMariaDB, env: mariaEnv, both: true,
		login: func(host, pw string) ([]string, []string) {
			return []string{"mariadb", "--protocol=tcp", "--host=" + host, "--user=app", "--database=app", "-N", "-e", "SELECT 'PONG'"}, []string{"MYSQL_PWD=" + pw}
		},
	},
	redisEngine("redis", redisImage, "redis-cli", state.EngineRedis),
	redisEngine("valkey", valkeyImage, "valkey-cli", state.EngineValkey),
	{
		name: "mongodb", image: mongoImage, engine: state.EngineMongoDB,
		env: func(pw string) map[string]secret.Secret {
			return map[string]secret.Secret{"MONGO_INITDB_ROOT_USERNAME": "app", "MONGO_INITDB_ROOT_PASSWORD": secret.Secret(pw), "MONGO_INITDB_DATABASE": "app"}
		},
		login: func(host, pw string) ([]string, []string) {
			return []string{"mongosh", "--quiet", "--norc", "mongodb://" + host + ":27017/app?authSource=admin", "--username", "app", "--password", pw, "--eval", "db.runCommand({ping: 1}) && print('PONG')"}, nil
		},
	},
}

// TestDatabasePassword (D180) changes the password of a real container of
// every engine: the new one signs in over the network, the old one as well
// where the engine knows two, a repeated task changes nothing, putting the
// old one back works, and the last step ends the old one.
func TestDatabasePassword(t *testing.T) {
	e := setup(t)
	b := &backupEnv{env: e, envs: map[state.WorkloadID]map[string]secret.Secret{}}
	key, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	const second = "second-pw-abcdefgh12345678"

	for _, pe := range passwordEngines {
		t.Run(pe.name, func(t *testing.T) {
			first := `first'pw\with"quotes`
			if pe.engine == state.EngineMySQL {
				first = `first"pw-with$signs` // its image's first start doesn't quote ' and \
			}
			ctx, cancel := context.WithTimeout(context.Background(), 8*time.Minute)
			defer cancel()
			wl := state.WorkloadID(randomID("wl"))
			env := pe.env(first)
			var cmd []string
			if pe.cmd != nil {
				cmd = pe.cmd(first)
			}
			id := b.run(ctx, t, wl, pe.image, env, cmd)
			c, err := e.engine.InspectContainer(ctx, id)
			if err != nil {
				t.Fatal(err)
			}
			host := ""
			for _, a := range c.Networks {
				host = a.String()
			}
			signsIn := func(pw string) bool {
				argv, kv := pe.login(host, pw)
				out, code := b.exec(ctx, t, id, argv, kv...)
				return code == 0 && strings.HasSuffix(out, "PONG")
			}
			deadline := time.Now().Add(4 * time.Minute)
			for !signsIn(first) {
				if time.Now().After(deadline) {
					t.Fatal("the database never accepted its first password")
				}
				time.Sleep(time.Second)
			}

			h := dbpasswd.Handler(dbpasswd.Options{ServerID: e.serverID, SealingKey: key, Docker: e.engine,
				Env: func(state.WorkloadID) (map[string]secret.Secret, error) { return env, nil }})
			run := func(password, other string, keep bool) (*state.DbPasswordResult, error) {
				task := state.TaskID(randomID("tsk"))
				seal := func(p state.TokenPurpose, v string) state.Sealed {
					s, err := sealed.SealJSON(state.TaskToken{ServerID: e.serverID, TaskID: task, Purpose: p, Token: secret.Secret(v)}, key.PublicKey(), rand.Reader)
					if err != nil {
						t.Fatal(err)
					}
					return s
				}
				res, err := h(ctx, state.Task{ID: task, Spec: &state.DbPasswordSpec{Workload: wl, Engine: pe.engine, KeepOther: keep,
					Password: seal(state.PurposeDbPassword, password), Other: seal(state.PurposeDbPasswordOther, other)}})
				return res.DbPassword, err
			}
			expect := func(step string, password, other string, keep, otherValid bool) {
				t.Helper()
				res, err := run(password, other, keep)
				if err != nil {
					t.Fatalf("%s: %v", step, err)
				}
				if res.OtherValid != otherValid || !signsIn(password) || signsIn(other) != otherValid {
					t.Fatalf("%s: otherValid %v; new signs in: %v, other signs in: %v", step, res.OtherValid, signsIn(password), signsIn(other))
				}
			}
			expect("change", second, first, true, pe.both)
			expect("the same again", second, first, true, pe.both)
			expect("put back", first, second, true, pe.both)
			expect("change again", second, first, true, pe.both)
			expect("finish", second, first, false, false)
			expect("finish again", second, first, false, false)
			expect("put back after the finish", first, second, true, pe.both)

			if pe.engine == state.EnginePostgres {
				return // loopback is trusted: there is no wrong password
			}
			res, err := run("wrong-pw-1-abcdefgh", "wrong-pw-2-abcdefgh", true)
			var ref *dbpasswd.Refusal
			if !errors.As(err, &ref) || res.Refusal != state.DBPasswordLoginRefused || !signsIn(first) {
				t.Fatalf("two wrong passwords: %+v %v", res, err)
			}
		})
	}
}

// TestDatabaseConnections (D180) counts the connections of real databases,
// also when every one of them is taken.
func TestDatabaseConnections(t *testing.T) {
	e := setup(t)
	b := &backupEnv{env: e, envs: map[state.WorkloadID]map[string]secret.Secret{}}
	const limit = 10 // the least MariaDB allows
	for _, tc := range []struct {
		pe   passwordEngine
		port state.Port
		cmd  []string
		hold string
	}{
		{passwordEngines[0], 5432, []string{"postgres", "-c", "max_connections=10"}, "SELECT pg_sleep(120)"},
		{passwordEngines[1], 3306, []string{"mysqld", "--max-connections=10"}, "SELECT SLEEP(120)"},
		{passwordEngines[2], 3306, []string{"mariadbd", "--max-connections=10"}, "SELECT SLEEP(120)"},
	} {
		t.Run(tc.pe.name, func(t *testing.T) {
			ctx, cancel := context.WithTimeout(context.Background(), 8*time.Minute)
			defer cancel()
			wl := state.WorkloadID(randomID("wl"))
			env := tc.pe.env("conn-pw-123456")
			id := b.run(ctx, t, wl, tc.pe.image, env, tc.cmd)
			argv, kv := tc.pe.login("127.0.0.1", "conn-pw-123456")
			waitExec(ctx, t, &pitrEnv{backupEnv: b}, id, argv, kv...)

			var used, most int64
			newReader := func() *dbconn.Reader {
				return dbconn.New(dbconn.Options{Docker: e.engine,
					State: func() *state.NodeState {
						return &state.NodeState{Workloads: []state.WorkloadSpec{{ID: wl, Image: state.ImageRef(tc.pe.image), Port: &tc.port}}}
					},
					Env:    func(state.WorkloadID) (map[string]secret.Secret, error) { return env, nil },
					Record: func(_ state.WorkloadID, u, m int64) { used, most = u, m },
				})
			}
			read := func(r *dbconn.Reader) (int64, int64) {
				used, most = -1, -1
				r.Read(ctx)
				return used, most
			}
			r := newReader()
			if u, m := read(r); u != 0 || m != limit {
				t.Fatalf("idle: %d of %d", u, m)
			}
			hctx, release := context.WithCancel(ctx)
			defer release()
			hold := append([]string(nil), argv...)
			hold[len(hold)-1] = tc.hold
			open := func(n int) {
				for range n {
					go func() { _, _ = e.engine.ExecStream(hctx, id, docker.ExecOptions{Argv: hold, Env: kv}) }()
				}
			}
			until := func(want int64, reader func() *dbconn.Reader) {
				t.Helper()
				deadline := time.Now().Add(time.Minute)
				for {
					u, m := read(reader())
					if u == want && m == limit {
						return
					}
					if time.Now().After(deadline) {
						t.Fatalf("%d of %d, want %d of %d", u, m, want, limit)
					}
					time.Sleep(500 * time.Millisecond)
					if want == limit {
						open(1) // one that met the reader's own connection was refused
					}
				}
			}
			same := func() *dbconn.Reader { return r }
			open(3)
			until(3, same)
			open(limit - 3)
			until(limit, same)
			// A daemon that just started never read the limit. MySQL may have
			// counted the reader's previous connection, which was closing.
			until(limit, newReader)
		})
	}
}
