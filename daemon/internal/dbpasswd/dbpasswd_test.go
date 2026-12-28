package dbpasswd

import (
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"errors"
	"io"
	"net/netip"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	wl      = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9MA")
	srv     = state.ServerID("srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK")
	task    = state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9Y1")
	newPass = "new-secret-value-1"
	oldPass = "old'secret\\value-2"
	rootPw  = "root-secret-value-3"
)

type call struct {
	argv, env []string
	script    string
}

func (c call) has(env string) bool { return slices.Contains(c.env, env) }

type fake struct {
	calls  []call
	answer func(call) (stdout, stderr string, code int)
}

func (f *fake) ListContainers(context.Context, map[string]string) ([]docker.Container, error) {
	return []docker.Container{{ID: "c1", State: "running", Networks: map[string]netip.Addr{"n": netip.MustParseAddr("10.1.0.5")},
		Labels: map[string]string{names.LabelManaged: "true", names.LabelWorkload: string(wl)}}}, nil
}

func (f *fake) ExecStream(_ context.Context, _ string, o docker.ExecOptions) (docker.ExecResult, error) {
	b, _ := io.ReadAll(o.Stdin)
	c := call{o.Argv, o.Env, string(b)}
	f.calls = append(f.calls, c)
	out, stderr, code := f.answer(c)
	_, _ = io.WriteString(o.Stdout, out)
	return docker.ExecResult{ExitCode: code, Stderr: stderr}, nil
}

func (f *fake) scripts() string {
	var b strings.Builder
	for _, c := range f.calls {
		b.WriteString(c.script)
	}
	return b.String()
}

func do(t *testing.T, f *fake, engine state.DatabaseEngine, keep bool) (*state.DbPasswordResult, error) {
	t.Helper()
	key, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	seal := func(p state.TokenPurpose, v string) state.Sealed {
		s, err := sealed.SealJSON(state.TaskToken{ServerID: srv, TaskID: task, Purpose: p, Token: secret.Secret(v)}, key.PublicKey(), rand.Reader)
		if err != nil {
			t.Fatal(err)
		}
		return s
	}
	h := Handler(Options{ServerID: srv, SealingKey: key, Docker: f, Env: func(state.WorkloadID) (map[string]secret.Secret, error) {
		return map[string]secret.Secret{
			"POSTGRES_USER": "app", "POSTGRES_PASSWORD": oldPass, "REDIS_PASSWORD": oldPass,
			"MYSQL_USER": "app", "MYSQL_DATABASE": "app", "MYSQL_PASSWORD": oldPass, "MYSQL_ROOT_PASSWORD": rootPw,
			"MONGO_INITDB_ROOT_USERNAME": "app", "MONGO_INITDB_ROOT_PASSWORD": oldPass,
		}, nil
	}})
	res, err := h(t.Context(), state.Task{ID: task, Spec: &state.DbPasswordSpec{Workload: wl, Engine: engine, KeepOther: keep,
		Password: seal(state.PurposeDbPassword, newPass), Other: seal(state.PurposeDbPasswordOther, oldPass)}})
	for _, c := range f.calls {
		for _, p := range []string{newPass, oldPass, rootPw} {
			if strings.Contains(strings.Join(c.argv, " "), p) {
				t.Fatalf("password in argv: %v", c.argv)
			}
		}
	}
	if err != nil && (strings.Contains(err.Error(), newPass) || strings.Contains(err.Error(), oldPass)) {
		t.Fatalf("password in the error: %v", err)
	}
	return res.DbPassword, err
}

func refusal(t *testing.T, res *state.DbPasswordResult, err error) state.DBPasswordRefusal {
	t.Helper()
	var r *Refusal
	if !errors.As(err, &r) || res == nil || res.Refusal != r.Reason {
		t.Fatalf("not a refusal: %+v, %v", res, err)
	}
	return r.Reason
}

func TestPostgresSendsOnlyAVerifier(t *testing.T) {
	f := &fake{answer: func(call) (string, string, int) { return "1\n", "", 0 }}
	res, err := do(t, f, state.EnginePostgres, true)
	if err != nil || res.OtherValid {
		t.Fatalf("%+v %v", res, err)
	}
	s := f.scripts()
	if !strings.Contains(s, `ALTER ROLE "app" PASSWORD 'SCRAM-SHA-256$4096:`) || strings.Contains(s, newPass) {
		t.Fatalf("script %q", s)
	}
	last := f.calls[len(f.calls)-1]
	if !slices.Contains(last.argv, "--host=10.1.0.5") || !last.has("PGPASSWORD="+newPass) {
		t.Fatalf("the new password wasn't checked over the network: %v", last.argv)
	}
}

func TestLoginRefused(t *testing.T) {
	for engine, stderr := range map[state.DatabaseEngine]string{
		state.EnginePostgres: `FATAL:  password authentication failed for user "app"`,
		state.EngineMySQL:    "ERROR 1045 (28000): Access denied for user 'app'@'localhost' (using password: YES)",
		state.EngineMariaDB:  "ERROR 1045 (28000): Access denied for user 'app'@'localhost' (using password: YES)",
		state.EngineRedis:    "AUTH failed: WRONGPASS invalid username-password pair or user is disabled.",
	} {
		f := &fake{answer: func(call) (string, string, int) {
			if engine == state.EngineRedis {
				return "NOAUTH Authentication required.\n", stderr, 0
			}
			return "", stderr, 1
		}}
		res, err := do(t, f, engine, true)
		if refusal(t, res, err) != state.DBPasswordLoginRefused {
			t.Errorf("%s: %v", engine, err)
		}
	}
}

// mysqlFake accepts the app's valid passwords and root's.
func mysqlFake(root string, valid ...string) *fake {
	f := &fake{}
	f.answer = func(c call) (string, string, int) {
		denied := "ERROR 1045 (28000): Access denied"
		if slices.Contains(c.argv, "--user=root") {
			if !c.has("MYSQL_PWD=" + root) {
				return "", denied, 1
			}
			if strings.Contains(c.script, "ALTER USER") {
				valid = []string{newPass, oldPass}
			}
			return "1\n", "", 0
		}
		for _, p := range valid {
			if c.has("MYSQL_PWD=" + p) {
				return "1\n", "", 0
			}
		}
		return "", denied, 1
	}
	return f
}

func TestMySQLKeepsBothPasswords(t *testing.T) {
	f := mysqlFake(rootPw, oldPass)
	res, err := do(t, f, state.EngineMySQL, true)
	if err != nil || !res.OtherValid || !strings.Contains(f.scripts(), `ALTER USER 'app'@'%' IDENTIFIED BY 'new-secret-value-1' RETAIN CURRENT PASSWORD;`) {
		t.Fatalf("%+v %v %s", res, err, f.scripts())
	}
	// A repeated attempt changes nothing.
	f = mysqlFake(rootPw, oldPass, newPass)
	if res, err = do(t, f, state.EngineMySQL, true); err != nil || !res.OtherValid || strings.Contains(f.scripts(), "ALTER") {
		t.Fatalf("%+v %v %s", res, err, f.scripts())
	}
	// Only the new one is left: the other becomes valid again.
	f = mysqlFake(rootPw, newPass)
	if res, err = do(t, f, state.EngineMySQL, true); err != nil || !res.OtherValid || !strings.Contains(f.scripts(), `IDENTIFIED BY 'old''secret\\value-2' RETAIN`) {
		t.Fatalf("%+v %v %s", res, err, f.scripts())
	}
	f = mysqlFake(rootPw, newPass, oldPass)
	if res, err = do(t, f, state.EngineMySQL, false); err != nil || res.OtherValid || !strings.Contains(f.scripts(), "DISCARD OLD PASSWORD") {
		t.Fatalf("%+v %v %s", res, err, f.scripts())
	}
}

func TestRootRefused(t *testing.T) {
	for _, engine := range []state.DatabaseEngine{state.EngineMySQL, state.EngineMariaDB} {
		res, err := do(t, mysqlFake("another", oldPass), engine, true)
		if refusal(t, res, err) != state.DBPasswordRootRefused {
			t.Errorf("%s: %v", engine, err)
		}
	}
}

func TestMariaDBAccountHasBothHashes(t *testing.T) {
	f := mysqlFake(rootPw, oldPass)
	res, err := do(t, f, state.EngineMariaDB, true)
	if err != nil || !res.OtherValid || strings.Count(f.scripts(), "mysql_native_password USING '*") != 2 || strings.Contains(f.scripts(), newPass) {
		t.Fatalf("%+v %v %s", res, err, f.scripts())
	}
	// SELECT PASSWORD('password') on a server.
	if nativeHash("password") != "'*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'" {
		t.Fatal(nativeHash("password"))
	}
}

func TestRedisSendsHashes(t *testing.T) {
	f := &fake{answer: func(c call) (string, string, int) {
		if strings.HasPrefix(c.script, "PING") {
			return "PONG\n", "", 0
		}
		return "OK\n", "", 0
	}}
	res, err := do(t, f, state.EngineRedis, true)
	if err != nil || !res.OtherValid || strings.Count(f.calls[0].script, " #") != 2 || strings.Contains(f.scripts(), newPass) {
		t.Fatalf("%+v %v %s", res, err, f.scripts())
	}
	if _, err = do(t, f, state.EngineRedis, false); err != nil || strings.Count(f.calls[2].script, " #") != 1 {
		t.Fatalf("%v %s", err, f.calls[2].script)
	}
}

func TestMongoAnswers(t *testing.T) {
	f := &fake{answer: func(call) (string, string, int) { return mongoMarker + "refused\n", "", 0 }}
	res, err := do(t, f, state.EngineMongoDB, true)
	if refusal(t, res, err) != state.DBPasswordLoginRefused {
		t.Fatal(err)
	}
	f.answer = func(call) (string, string, int) { return mongoMarker + "error no " + newPass + "\n", "", 0 }
	if _, err = do(t, f, state.EngineMongoDB, true); err == nil {
		t.Fatal("an error was taken for success")
	}
	f.answer = func(call) (string, string, int) { return mongoMarker + "ok\n", "", 0 }
	if res, err = do(t, f, state.EngineMongoDB, true); err != nil || res.OtherValid {
		t.Fatalf("%+v %v", res, err)
	}
}
