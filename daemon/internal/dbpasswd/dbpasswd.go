// Package dbpasswd runs the db_password task (D180, docs/03 §7): it makes a
// password the one the service's own login signs in with, while the database
// runs.
//
// The task names the state to reach, not a step: "password is valid, and
// other too if it is kept". Every engine's change starts from whatever is
// valid now, so a retry after a lost answer is safe, and changing, putting
// back and dropping the old password are the same task.
//
// Both passwords arrive sealed for this server and task. They reach the
// client in the database's container only through its environment or stdin,
// as a verifier or hash where the engine takes one, and never argv or a log.
package dbpasswd

import (
	"bytes"
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"crypto/sha1" //nolint:gosec // MariaDB's mysql_native_password hash, not a choice made here
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/access"
	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

const (
	execUser    = "65534:65534"
	stepTimeout = 30 * time.Second
	maxOutput   = 64 << 10
	maxPassword = 256
)

// Docker is what the handler needs.
type Docker interface {
	docker.ContainerLister
	docker.Execer
}

// Options configures the handler.
type Options struct {
	ServerID   state.ServerID
	SealingKey *ecdh.PrivateKey
	Docker     Docker
	// Env opens a workload's environment: the user, the database and MySQL's
	// root password. Its password may be the old or the new one.
	Env func(state.WorkloadID) (map[string]secret.Secret, error)
	Log *slog.Logger
}

// Refusal is a password that wasn't changed, for a typed reason.
type Refusal struct {
	Reason state.DBPasswordRefusal
	Msg    string
}

func (r *Refusal) Error() string { return r.Msg }

var errLogin = errors.New("the password was refused")

type runner struct {
	o Options
	// one change at a time on this server: two for one database would mix.
	mu sync.Mutex
}

// Handler returns the task handler.
func Handler(o Options) tasks.Handler {
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	r := &runner{o: o}
	return r.task
}

func (r *runner) task(ctx context.Context, t state.Task) (state.TaskResults, error) {
	spec, ok := t.Spec.(*state.DbPasswordSpec)
	if !ok {
		return state.TaskResults{}, errors.New("db_password: unexpected spec")
	}
	if err := spec.Validate(); err != nil {
		return state.TaskResults{}, err
	}
	want, err := sealed.OpenTaskToken(spec.Password, r.o.SealingKey, r.o.ServerID, t.ID, state.PurposeDbPassword)
	if err != nil {
		return state.TaskResults{}, err
	}
	other, err := sealed.OpenTaskToken(spec.Other, r.o.SealingKey, r.o.ServerID, t.ID, state.PurposeDbPasswordOther)
	if err != nil {
		return state.TaskResults{}, err
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	both, err := r.run(ctx, spec, want.Reveal(), other.Reveal())
	var ref *Refusal
	switch {
	case errors.As(err, &ref):
		return state.TaskResults{DbPassword: &state.DbPasswordResult{Refusal: ref.Reason}}, err
	case err != nil:
		return state.TaskResults{}, err
	}
	r.o.Log.Info("database password changed", "workload", spec.Workload, "engine", spec.Engine, "otherValid", both)
	return state.TaskResults{DbPassword: &state.DbPasswordResult{OtherValid: both}}, nil
}

// plain reports whether p can be written into every engine's statements and
// read back unchanged: printable ASCII.
func plain(p string) bool {
	return p != "" && len(p) <= maxPassword && !strings.ContainsFunc(p, func(c rune) bool { return c < 0x20 || c > 0x7e })
}

func (r *runner) run(ctx context.Context, spec *state.DbPasswordSpec, want, other string) (both bool, err error) {
	if !plain(want) || !plain(other) || want == other {
		return false, errors.New("the passwords must be two different ones of 1 to 256 printable ASCII characters")
	}
	c, err := docker.WorkloadContainer(ctx, r.o.Docker, spec.Workload)
	if err != nil {
		return false, err
	}
	if c == nil || !c.Running() {
		return false, errors.New("the database isn't running on this server")
	}
	env, err := r.o.Env(spec.Workload)
	if err != nil {
		return false, err
	}
	l, err := dbengine.LoginOf(spec.Engine, env)
	if err != nil {
		return false, err
	}
	d := &database{docker: r.o.Docker, container: c, engine: spec.Engine, login: l, want: want, other: other, keep: spec.KeepOther,
		mask: secret.NewMasker(want, other, l.Password, l.Root)}
	switch spec.Engine {
	case state.EnginePostgres:
		return false, d.postgres(ctx)
	case state.EngineMySQL:
		return d.mysql(ctx)
	case state.EngineMariaDB:
		return d.mariadb(ctx)
	case state.EngineRedis, state.EngineValkey:
		return d.redis(ctx)
	case state.EngineMongoDB:
		return false, d.mongo(ctx)
	default:
		return false, fmt.Errorf("the password of %s can't be changed while it runs", spec.Engine)
	}
}

type database struct {
	docker      Docker
	container   *docker.Container
	engine      state.DatabaseEngine
	login       dbengine.Login
	want, other string
	keep        bool
	mask        *secret.Masker
}

func (d *database) loginRefused() error {
	return &Refusal{state.DBPasswordLoginRefused, "the database doesn't accept the password launchroom has for it"}
}

// exec runs one client. The error is its last stderr line, masked.
func (d *database) exec(ctx context.Context, argv, env []string, stdin string) (stdout, stderr string, err error) {
	ctx, cancel := context.WithTimeout(ctx, stepTimeout)
	defer cancel()
	out := &limited{}
	res, err := d.docker.ExecStream(ctx, d.container.ID, docker.ExecOptions{
		Argv: argv, User: execUser, Env: append([]string{"HOME=/tmp"}, env...), Stdin: strings.NewReader(stdin), Stdout: out,
	})
	if err != nil {
		return "", "", err
	}
	stderr = d.mask.Mask(res.Stderr)
	if res.ExitCode != 0 {
		return "", stderr, fmt.Errorf("%s: %s", argv[0], state.Clip(strings.TrimSpace(stderr), 500))
	}
	return out.b.String(), stderr, nil
}

// ---- Postgres ----

func (d *database) psql(ctx context.Context, host, password, script string) error {
	_, stderr, err := d.exec(ctx, []string{"psql", "-X", "-q", "-A", "-t", "-v", "ON_ERROR_STOP=1", "--host=" + host, "--username=" + d.login.User, "--dbname=" + d.login.Database},
		[]string{"PGPASSWORD=" + password, "PGAPPNAME=launchroom", "PGCONNECT_TIMEOUT=10", "PGOPTIONS=-c statement_timeout=15000 -c lock_timeout=10000"}, script)
	if err != nil && strings.Contains(stderr, "password authentication failed") {
		return errLogin
	}
	return err
}

// postgres sets the verifier of the new password. Postgres knows one password
// per role, so the other one ends with it. The official image trusts
// loopback connections: that works whatever the password is now, and says
// nothing about it, so the new one is checked over the container's address.
func (d *database) postgres(ctx context.Context) error {
	salt := make([]byte, 16)
	_, _ = rand.Read(salt)
	verifier, err := access.ScramVerifier(d.want, salt)
	if err != nil {
		return err
	}
	user, err := access.QuoteIdent(d.login.User)
	if err != nil {
		return err
	}
	lit, err := access.QuoteLiteral(verifier)
	if err != nil {
		return err
	}
	stmt := "ALTER ROLE " + user + " PASSWORD " + lit + ";\n"
	err = d.psql(ctx, "127.0.0.1", d.other, stmt)
	if errors.Is(err, errLogin) {
		err = d.psql(ctx, "127.0.0.1", d.want, stmt)
	}
	if errors.Is(err, errLogin) {
		return d.loginRefused()
	}
	if err != nil {
		return err
	}
	for _, addr := range d.container.Networks {
		if !addr.IsValid() {
			continue
		}
		if err := d.psql(ctx, addr.String(), d.want, "SELECT 1;\n"); errors.Is(err, errLogin) {
			return errors.New("the database refuses the new password after it was set")
		}
		break
	}
	return nil
}

// ---- MySQL and MariaDB ----

// The image creates the service's account for every host.
const accountHost = "@'%'"

func (d *database) sql(ctx context.Context, user, password, script string) error {
	// The first statement makes the literals below mean the same whatever
	// the server's sql_mode is.
	_, stderr, err := d.exec(ctx, []string{dbengine.Client(d.engine), "--protocol=tcp", "--host=127.0.0.1", "--user=" + user, "--connect-timeout=10", "--default-character-set=utf8mb4", "-N", "-B"},
		[]string{"MYSQL_PWD=" + password}, "SET SESSION sql_mode='';\n"+script)
	if err != nil && strings.Contains(stderr, "ERROR 1045") {
		return errLogin
	}
	return err
}

// valid reports whether the service's own login accepts a password.
func (d *database) valid(ctx context.Context, password string) (bool, error) {
	err := d.sql(ctx, d.login.User, password, "SELECT 1;\n")
	if errors.Is(err, errLogin) {
		return false, nil
	}
	return err == nil, err
}

func (d *database) root(ctx context.Context, script string) error {
	if d.login.Root == "" {
		return &Refusal{state.DBPasswordRootRefused, "the service has no root password, which changing a password needs"}
	}
	err := d.sql(ctx, "root", d.login.Root, script)
	if errors.Is(err, errLogin) {
		return &Refusal{state.DBPasswordRootRefused, "the database doesn't accept the root password of this service"}
	}
	return err
}

func (d *database) account() (string, error) {
	if err := state.DatabaseIdent(d.login.User).Validate(); err != nil {
		return "", err
	}
	return "'" + d.login.User + "'" + accountHost, nil
}

// mysqlLiteral quotes a string for MySQL without NO_BACKSLASH_ESCAPES.
func mysqlLiteral(s string) string {
	return "'" + strings.NewReplacer(`\`, `\\`, `'`, `''`).Replace(s) + "'"
}

// mysql uses the second password an account can have (MySQL 8.0.14 on).
func (d *database) mysql(ctx context.Context) (bool, error) {
	user, err := d.account()
	if err != nil {
		return false, err
	}
	want, other := mysqlLiteral(d.want), mysqlLiteral(d.other)
	if !d.keep {
		return false, d.check(ctx, d.root(ctx, "ALTER USER "+user+" IDENTIFIED BY "+want+";\nALTER USER "+user+" DISCARD OLD PASSWORD;\n"))
	}
	wantValid, err := d.valid(ctx, d.want)
	if err != nil {
		return false, err
	}
	otherValid, err := d.valid(ctx, d.other)
	if err != nil {
		return false, err
	}
	switch {
	case wantValid && otherValid:
		// A repeated attempt still needs root to be right for the last step.
		return true, d.root(ctx, "SELECT 1;\n")
	case !wantValid && !otherValid:
		return false, d.loginRefused()
	}
	// The current password becomes the second one. When that isn't the other
	// one (it was dropped before), it is set first.
	script := "ALTER USER " + user + " IDENTIFIED BY " + want + " RETAIN CURRENT PASSWORD;\n"
	if !otherValid {
		script = "ALTER USER " + user + " IDENTIFIED BY " + other + " RETAIN CURRENT PASSWORD;\n"
	}
	return true, d.check(ctx, d.root(ctx, script))
}

// check signs in with the new password after a change.
func (d *database) check(ctx context.Context, changed error) error {
	if changed != nil {
		return changed
	}
	ok, err := d.valid(ctx, d.want)
	if err == nil && !ok {
		err = errors.New("the database refuses the new password after it was set")
	}
	return err
}

// nativeHash is the stored form of mysql_native_password.
func nativeHash(p string) string {
	a := sha1.Sum([]byte(p)) //nolint:gosec // see the import
	b := sha1.Sum(a[:])      //nolint:gosec // see the import
	return "'*" + strings.ToUpper(hex.EncodeToString(b[:])) + "'"
}

// mariadb gives the account two ways to sign in, one per password (10.4 on).
func (d *database) mariadb(ctx context.Context) (bool, error) {
	user, err := d.account()
	if err != nil {
		return false, err
	}
	wantValid, err := d.valid(ctx, d.want)
	if err != nil {
		return false, err
	}
	otherValid := false
	if !wantValid || d.keep {
		if otherValid, err = d.valid(ctx, d.other); err != nil {
			return false, err
		}
	}
	if !wantValid && !otherValid {
		return false, d.loginRefused()
	}
	script := "ALTER USER " + user + " IDENTIFIED VIA mysql_native_password USING " + nativeHash(d.want)
	if d.keep {
		script += " OR mysql_native_password USING " + nativeHash(d.other)
	}
	return d.keep, d.check(ctx, d.root(ctx, script+";\n"))
}

// ---- Redis and Valkey ----

// redis sets the passwords of the default user. They last until the next
// start, which reads the password from the service's environment.
func (d *database) redis(ctx context.Context) (bool, error) {
	hash := func(p string) string {
		h := sha256.Sum256([]byte(p))
		return " #" + hex.EncodeToString(h[:])
	}
	script := "ACL SETUSER default resetpass" + hash(d.want)
	if d.keep {
		script += hash(d.other)
	}
	for _, p := range []string{d.other, d.want} {
		out, err := d.redisCLI(ctx, p, script+"\n")
		if errors.Is(err, errLogin) {
			continue
		}
		if err != nil {
			return false, err
		}
		if out != "OK" {
			return false, fmt.Errorf("unexpected answer: %s", state.Clip(d.mask.Mask(out), 200))
		}
		if out, err = d.redisCLI(ctx, d.want, "PING\n"); err != nil || out != "PONG" {
			return false, errors.New("the database refuses the new password after it was set")
		}
		return d.keep, nil
	}
	return false, d.loginRefused()
}

// redisCLI runs one command from stdin. redis-cli exits 0 on errors.
func (d *database) redisCLI(ctx context.Context, password, command string) (string, error) {
	out, stderr, err := d.exec(ctx, []string{dbengine.Client(d.engine), "-h", "127.0.0.1"}, []string{"REDISCLI_AUTH=" + password}, command)
	out = strings.TrimSpace(out)
	if strings.Contains(stderr, "WRONGPASS") || strings.HasPrefix(out, "NOAUTH") || strings.HasPrefix(out, "WRONGPASS") {
		return "", errLogin
	}
	return out, err
}

// ---- MongoDB ----

const mongoMarker = "__lr_password__"

// mongoScript is fixed; what varies is read from the environment. mongosh
// awaits a call only where its value is used: a call that is returned from
// inside try throws after the catch, so every result gets a name first.
const mongoScript = `const env = process.env;
const refused = (e) => e && (e.code === 18 || e.codeName === "AuthenticationFailed" || /Authentication failed/.test(String(e.message)));
const attempt = (pw) => {
  const uri = "mongodb://" + encodeURIComponent(env.LR_MONGO_USER) + ":" + encodeURIComponent(pw) +
    "@127.0.0.1:27017/?authSource=admin&directConnection=true&serverSelectionTimeoutMS=10000&appName=launchroom";
  let found = null;
  try {
    const client = new Mongo(uri);
    const admin = client.getDB("admin");
    const pong = admin.runCommand({ping: 1});
    if (pong.ok === 1) { found = admin; }
  } catch (e) {
    if (!refused(e)) { throw e; }
  }
  return found;
};
try {
  let d = attempt(env.LR_MONGO_OTHER);
  if (!d) { d = attempt(env.LR_MONGO_WANT); }
  if (!d) {
    print("` + mongoMarker + `refused");
  } else {
    const r = d.runCommand({updateUser: env.LR_MONGO_USER, pwd: env.LR_MONGO_WANT});
    if (!r || r.ok !== 1) { throw new Error(r && r.errmsg ? r.errmsg : "updateUser failed"); }
    const check = attempt(env.LR_MONGO_WANT);
    print("` + mongoMarker + `" + (check ? "ok" : "unusable"));
  }
} catch (e) {
  print("` + mongoMarker + `error " + String(e && e.message ? e.message : e).slice(0, 400));
}`

func (d *database) mongo(ctx context.Context) error {
	out, _, err := d.exec(ctx, []string{"mongosh", "--quiet", "--nodb", "--norc", "--eval", mongoScript},
		[]string{"LR_MONGO_USER=" + d.login.User, "LR_MONGO_WANT=" + d.want, "LR_MONGO_OTHER=" + d.other}, "")
	if err != nil {
		return err
	}
	_, answer, ok := strings.Cut(out, mongoMarker)
	answer = strings.TrimSpace(answer)
	switch {
	case !ok:
		return errors.New("unexpected answer from mongosh")
	case answer == "ok":
		return nil
	case answer == "refused":
		return d.loginRefused()
	case answer == "unusable":
		return errors.New("the database refuses the new password after it was set")
	}
	return errors.New(d.mask.Mask(state.Clip(strings.TrimPrefix(answer, "error "), 500)))
}

type limited struct{ b bytes.Buffer }

func (l *limited) Write(p []byte) (int, error) {
	if l.b.Len()+len(p) > maxOutput {
		return 0, errors.New("the answer is too long")
	}
	return l.b.Write(p)
}
