package backup

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"hash/fnv"
	"io"
	"net"
	"net/url"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/importrelay"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Redis and Valkey imports (docs/14 §12.3). Every source ends as RESTORE
// commands sent into the running database through its own client in
// --pipe mode (`redis-cli --pipe`, exec'd in the database container, the
// password in the exec env): an RDB file (uploaded, remote, or a
// replication snapshot of a source pulled with SYNC) is read key by key
// (rdb.go); a source that refuses SYNC is copied key by key with
// SCAN + DUMP + PTTL. The database keeps running and persisting the way it
// is configured (AOF), so nothing on its volume is replaced and no restart
// is needed. launchroomd writes every command itself; nothing from the
// file or the source reaches a shell or a client's own commands.

const (
	// redisCopyBatch is how many keys one pipelined DUMP/PTTL round asks for.
	redisCopyBatch = 200
	redisTimeout   = time.Minute
	redisSyncIdle  = 2 * time.Minute
)

// redisTarget is the Redis or Valkey database an import writes into.
type redisTarget struct {
	engine    state.DatabaseEngine
	container string
	cli       string
	env       []string
	pw        string
}

func (t *redisTarget) family() string { return redisFamily(t.engine) }

func (e *Engine) redisTargetFor(ctx context.Context, spec *state.DbImportSpec) (*redisTarget, error) {
	env, err := e.workloadEnv(spec.Workload)
	if err != nil {
		return nil, err
	}
	l, err := dbengine.LoginOf(spec.Engine, env)
	if err != nil {
		return nil, err
	}
	t := &redisTarget{engine: spec.Engine, cli: dbengine.Client(spec.Engine), pw: l.Password, env: []string{"REDISCLI_AUTH=" + l.Password}}
	if t.container, err = e.container(ctx, spec.Workload); err != nil {
		return nil, err
	}
	return t, nil
}

// cli runs the database's client with args and returns its raw stdout.
func (e *Engine) cli(ctx context.Context, t *redisTarget, args ...string) ([]byte, error) {
	var out bytes.Buffer
	argv := append([]string{t.cli}, args...)
	res, err := e.o.Docker.ExecStream(ctx, t.container, docker.ExecOptions{Argv: argv, Env: t.env, Stdout: &limitedWriter{w: &out, n: 4 << 20}})
	if err != nil {
		return nil, fmt.Errorf("backup: running %s: %w", t.cli, err)
	}
	if res.ExitCode != 0 {
		return nil, fmt.Errorf("%s %s failed (exit %d): %s", t.cli, args[0], res.ExitCode, maskTail(res.Stderr, t.env))
	}
	return out.Bytes(), nil
}

// redisInfo is what INFO says about a server.
type redisInfo struct {
	keys    map[int]int64
	expires map[int]int64
	version Version
	valkey  bool
	memory  int64
}

var reKeyspace = regexp.MustCompile(`^db([0-9]+):keys=([0-9]+),expires=([0-9]+)`)

func parseRedisInfo(text string) redisInfo {
	in := redisInfo{keys: map[int]int64{}, expires: map[int]int64{}}
	fields := map[string]string{}
	for _, line := range strings.Split(text, "\n") {
		line = strings.TrimSpace(line)
		if m := reKeyspace.FindStringSubmatch(line); m != nil {
			db, _ := strconv.Atoi(m[1])
			in.keys[db], _ = strconv.ParseInt(m[2], 10, 64)
			in.expires[db], _ = strconv.ParseInt(m[3], 10, 64)
			continue
		}
		if k, v, ok := strings.Cut(line, ":"); ok {
			fields[k] = v
		}
	}
	in.valkey = fields["valkey_version"] != "" || fields["server_name"] == "valkey"
	in.version = ParseVersion(fields["redis_version"])
	if v := fields["valkey_version"]; v != "" {
		in.version = ParseVersion(v)
	}
	mem := fields["used_memory_dataset"]
	if mem == "" {
		mem = fields["used_memory"]
	}
	in.memory, _ = strconv.ParseInt(mem, 10, 64)
	return in
}

func (in redisInfo) total() int64 {
	var n int64
	for _, k := range in.keys {
		n += k
	}
	return n
}

// describe is "Redis 7.2.4" / "Valkey 8.1.1" ("" when unknown).
func (in redisInfo) describe() string {
	if !in.version.Known() {
		return ""
	}
	if in.valkey {
		return familyValkey + " " + in.version.String()
	}
	return familyRedis + " " + in.version.String()
}

func describeKeys(n int64) string {
	if n == 1 {
		return "1 key"
	}
	return strconv.FormatInt(n, 10) + " keys"
}

func (e *Engine) targetInfo(ctx context.Context, t *redisTarget) (redisInfo, error) {
	out, err := e.cli(ctx, t, "INFO")
	if err != nil {
		return redisInfo{}, err
	}
	return parseRedisInfo(string(out)), nil
}

// targetRDB reads the target's RDB version from a DUMP of a short-lived
// probe key (its payload ends with the server's version and a CRC).
func (e *Engine) targetRDB(ctx context.Context, t *redisTarget) (rdbTarget, error) {
	key := "launchroom:import-probe:" + randomSuffix()
	out, err := e.cli(ctx, t, "SET", key, "x", "PX", "60000")
	if err != nil {
		return rdbTarget{}, err
	}
	if strings.TrimSpace(string(out)) != "OK" {
		return rdbTarget{}, fmt.Errorf("the database didn't accept a write: %s", state.Clip(strings.TrimSpace(string(out)), 128))
	}
	dump, err := e.cli(ctx, t, "DUMP", key)
	_, _ = e.cli(ctx, t, "DEL", key)
	if err != nil {
		return rdbTarget{}, err
	}
	dump = bytes.TrimSuffix(dump, []byte("\n"))
	if len(dump) < 11 {
		return rdbTarget{}, errors.New("couldn't read the database's RDB version")
	}
	v := int(dump[len(dump)-10]) | int(dump[len(dump)-9])<<8
	return rdbTarget{version: v, valkey: t.engine == state.EngineValkey}, nil
}

// targetDatabases is the target's number of databases (CONFIG GET databases; 16 when unreadable).
func (e *Engine) targetDatabases(ctx context.Context, t *redisTarget) int {
	out, err := e.cli(ctx, t, "CONFIG", "GET", "databases")
	if err == nil {
		if n, err := strconv.Atoi(lastLine(strings.TrimSpace(string(out)))); err == nil && n > 0 {
			return n
		}
	}
	return 16
}

// pipeInto streams the commands produce writes into the target through
// its client's --pipe mode and checks that none was refused.
func (e *Engine) pipeInto(ctx context.Context, t *redisTarget, produce func(w *bufio.Writer) error) error {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		bw := bufio.NewWriterSize(pw, 1<<20)
		err := produce(bw)
		if err == nil {
			err = bw.Flush()
		}
		_ = pw.CloseWithError(err)
		done <- err
	}()
	var out bytes.Buffer
	res, err := e.o.Docker.ExecStream(ctx, t.container, docker.ExecOptions{
		Argv: []string{t.cli, "--pipe", "--pipe-timeout", "0"}, Env: t.env, Stdin: pr, Stdout: &limitedWriter{w: &out, n: 64 << 10},
	})
	_ = pr.CloseWithError(errPipeStopped)
	perr := <-done
	if perr != nil && !errors.Is(perr, io.ErrClosedPipe) && !errors.Is(perr, errPipeStopped) {
		return perr
	}
	if err != nil {
		return fmt.Errorf("backup: running %s --pipe: %w", t.cli, err)
	}
	if res.ExitCode != 0 {
		return pipeError(t, out.String(), maskTail(res.Stderr, t.env))
	}
	return nil
}

var errPipeStopped = errors.New("the database stopped reading the import")

var rePipeCounts = regexp.MustCompile(`errors: ([0-9]+), replies: ([0-9]+)`)

// pipeError explains refused commands by the server's first error.
func pipeError(t *redisTarget, stdout, stderr string) error {
	first := strings.TrimSpace(strings.SplitN(strings.TrimSpace(stderr), "\n", 2)[0])
	reason := first
	switch {
	case strings.Contains(first, "DUMP payload version or checksum"):
		reason = "it refused a key's data as too new or damaged (" + first + ")"
	case strings.HasPrefix(first, "OOM"):
		reason = "it ran out of memory (maxmemory) during the import"
	case strings.Contains(first, "DB index is out of range"):
		reason = "a key is in a database number it doesn't have"
	}
	if m := rePipeCounts.FindStringSubmatch(stdout); m != nil {
		return fmt.Errorf("%s refused %s of %s commands: %s. The database holds what arrived before", t.family(), m[1], m[2], state.Clip(reason, 256))
	}
	return fmt.Errorf("%s --pipe failed: %s", t.cli, state.Clip(reason, 256))
}

// restoreCommand writes one RESTORE (absolute expiry, replacing a key of the same name).
func restoreCommand(w *bufio.Writer, key, payload []byte, expireAt int64) error {
	return writeCommand(w, []byte("RESTORE"), key, strconv.AppendInt(nil, expireAt, 10), payload, []byte("REPLACE"), []byte("ABSTTL"))
}

func selectCommand(w *bufio.Writer, db int) error {
	return writeCommand(w, []byte("SELECT"), []byte(strconv.Itoa(db)))
}

// keyCounts are the keys sent per database (and of those, the ones with an
// expiry, which may be gone by the time they are counted).
type keyCounts struct {
	sent, withTTL map[int]int64
	expired       int64
	bytes         int64
}

func newKeyCounts() *keyCounts {
	return &keyCounts{sent: map[int]int64{}, withTTL: map[int]int64{}}
}

func (c *keyCounts) add(db int, expireAt int64, size int) {
	c.sent[db]++
	if expireAt > 0 {
		c.withTTL[db]++
	}
	c.bytes += int64(size)
}

func (c *keyCounts) total() int64 {
	var n int64
	for _, k := range c.sent {
		n += k
	}
	return n
}

// verify checks every key sent arrived (keys with an expiry may have expired since).
func (c *keyCounts) verify(after redisInfo) error {
	dbs := make([]int, 0, len(c.sent))
	for db := range c.sent {
		dbs = append(dbs, db)
	}
	slices.Sort(dbs)
	for _, db := range dbs {
		if got := after.keys[db]; got < c.sent[db]-c.withTTL[db] {
			return fmt.Errorf("only %d of %d keys arrived in database %d", got, c.sent[db], db)
		}
	}
	return nil
}

// rdbPlan is what a first read of an RDB file found (before anything changes).
type rdbPlan struct {
	header    rdbHeader
	keys      *keyCounts
	maxDB     int
	functions [][]byte
}

// readRDBFile reads an RDB file (gzipped or not) once and hands each key
// that hasn't expired to f (nil: only check it). read counts the file's
// bytes (nil: not counted).
func readRDBFile(path string, target rdbTarget, now func() time.Time, read *atomic.Int64, f func(rdbEntry) error) (rdbPlan, error) {
	file, err := os.Open(path) //nolint:gosec // generated path inside the data dir
	if err != nil {
		return rdbPlan{}, err
	}
	defer func() { _ = file.Close() }()
	var raw io.Reader = file
	if read != nil {
		raw = &addingReader{r: file, n: read}
	}
	br := bufio.NewReaderSize(raw, 256<<10)
	var src io.Reader = br
	if m, _ := br.Peek(2); len(m) == 2 && m[0] == 0x1f && m[1] == 0x8b {
		zr, err := gzip.NewReader(br)
		if err != nil {
			return rdbPlan{}, fmt.Errorf("the file looks gzipped but isn't readable: %w", err)
		}
		defer func() { _ = zr.Close() }()
		src = zr
	}
	r, _, err := newRDBReader(src)
	if err != nil {
		return rdbPlan{}, err
	}
	if err := r.readAux(); err != nil {
		return rdbPlan{}, r.damaged(err)
	}
	plan := rdbPlan{header: r.header, keys: newKeyCounts()}
	for {
		en, err := r.next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return rdbPlan{}, err
		}
		if err := target.accepts(en.typ); err != nil {
			return rdbPlan{}, fmt.Errorf("this RDB file can't be imported into %s: %w", target.family(), err)
		}
		if en.expireAt > 0 && en.expireAt <= now().UnixMilli() {
			plan.keys.expired++
			continue
		}
		plan.maxDB = max(plan.maxDB, en.db)
		plan.keys.add(en.db, en.expireAt, len(en.value))
		if f != nil {
			if err := f(en); err != nil {
				return rdbPlan{}, err
			}
		}
	}
	plan.functions = r.functions
	return plan, nil
}

// addingReader adds the bytes read to n.
type addingReader struct {
	r io.Reader
	n *atomic.Int64
}

func (c *addingReader) Read(p []byte) (int, error) {
	k, err := c.r.Read(p)
	c.n.Add(int64(k))
	return k, err
}

// redisSource is a parsed redis:// or rediss:// URL. It holds a secret: never log it.
type redisSource struct {
	scheme, host, port, user, pw string
	insecure                     bool
	raw                          string
	// sameHost is the foreign container of a same_host source (D142):
	// launchroomd dials the address it resolved itself, so the address
	// rules of remote sources don't apply.
	sameHost *importrelay.Source
}

// display is the URL without user, password or query ("rediss://cache.example.com:6379"),
// or the container of a same-host source.
func (s *redisSource) display() string {
	if s.sameHost != nil {
		return s.sameHost.Container + " on this server"
	}
	return s.scheme + "://" + net.JoinHostPort(s.host, s.port)
}

func (s *redisSource) mask(err error) error {
	if err == nil {
		return nil
	}
	m := secret.NewMasker(s.raw, s.pw).Mask(err.Error())
	if m == err.Error() {
		return err
	}
	return errors.New(m)
}

// parseRedisURL reads a redis:// or rediss:// URL. A path is an optional
// database index; every database is copied either way. ssl_cert_reqs=none
// skips certificate checks (Heroku Key-Value uses self-signed certificates).
func parseRedisURL(raw string) (*redisSource, error) {
	bad := errors.New("the connection URL isn't valid; use redis://user:password@host:6379 or rediss://… for TLS")
	u, err := url.Parse(strings.TrimSpace(raw))
	if err != nil || u.Opaque != "" || u.Hostname() == "" || strings.ContainsAny(u.Host, " \\") {
		return nil, bad
	}
	s := &redisSource{scheme: strings.ToLower(u.Scheme), host: u.Hostname(), port: u.Port(), raw: raw}
	if s.scheme != "redis" && s.scheme != "rediss" {
		return nil, errors.New("a Redis or Valkey source needs a redis:// or rediss:// URL")
	}
	if s.port == "" {
		s.port = "6379"
	}
	if p, err := strconv.Atoi(s.port); err != nil || p < 1 || p > 65535 {
		return nil, bad
	}
	if path := strings.Trim(u.Path, "/"); path != "" {
		if _, err := strconv.Atoi(path); err != nil {
			return nil, errors.New("the path of a Redis URL can only be a database number (…/0)")
		}
	}
	if u.User != nil {
		s.user = u.User.Username()
		s.pw, _ = u.User.Password()
		if s.pw == "" && s.user != "" {
			// redis://:password@host and redis://password@host both mean the default user.
			s.user, s.pw = "", s.user
		}
	}
	if strings.ContainsAny(s.user+s.pw, "\r\n") {
		return nil, bad
	}
	switch strings.ToLower(u.Query().Get("ssl_cert_reqs")) {
	case "none", "cert_none":
		s.insecure = true
	}
	return s, nil
}

// redisReachError explains a failed connection in the source's terms.
func redisReachError(s *redisSource, err error) error {
	var msg string
	switch {
	case errors.Is(err, errRemotePrivate):
		msg = "its host resolves to a private, local or reserved address, which imports can't reach. Allow the range locally with LR_FIREWALL_ALLOW_PRIVATE to use it"
	case errors.Is(err, errRemoteResolve):
		msg = "its host name could not be resolved"
	case errors.Is(err, errRemoteTLS):
		msg = "its TLS certificate was not accepted. If it is self-signed (Heroku Key-Value), add ?ssl_cert_reqs=none to the URL"
	case errors.Is(err, errRemoteTimeout):
		msg = "it didn't answer in time"
	default:
		msg = "the connection failed"
	}
	return fmt.Errorf("couldn't reach the source at %s from this server: %s", s.display(), msg)
}

// dialRedis connects (address rules of remote files, remotefile.go), does
// TLS for rediss and logs in.
func (e *Engine) dialRedis(ctx context.Context, s *redisSource) (*respConn, error) {
	dctx, cancel := context.WithTimeout(ctx, remoteConnectTimeout)
	defer cancel()
	var c net.Conn
	var err error
	if s.sameHost != nil {
		d := net.Dialer{}
		c, err = d.DialContext(dctx, "tcp", s.sameHost.Addr.String())
	} else {
		c, err = e.o.Remote.dialChecked(dctx, "redis", s.host, s.port)
	}
	if err != nil {
		return nil, redisReachError(s, err)
	}
	if s.scheme == "rediss" {
		tc := tls.Client(c, &tls.Config{ServerName: s.host, MinVersion: tls.VersionTLS12, RootCAs: e.o.Remote.RootCAs, InsecureSkipVerify: s.insecure}) //nolint:gosec // opt-in per URL (ssl_cert_reqs=none)
		if err := tc.HandshakeContext(dctx); err != nil {
			_ = c.Close()
			return nil, redisReachError(s, classifyRemote(err))
		}
		c = tc
	}
	rc := newRespConn(c, redisTimeout)
	if s.pw != "" {
		args := []string{"AUTH", s.pw}
		if s.user != "" {
			args = []string{"AUTH", s.user, s.pw}
		}
		v, err := rc.do(args...)
		if err == nil {
			err = v.err()
		}
		if err != nil {
			_ = rc.Close()
			var re respError
			if errors.As(err, &re) {
				return nil, fmt.Errorf("the source at %s refused the login: %s", s.display(), state.Clip(s.mask(err).Error(), 200))
			}
			return nil, redisReachError(s, err)
		}
	}
	if v, err := rc.do("PING"); err != nil || v.err() != nil {
		_ = rc.Close()
		if err == nil {
			return nil, fmt.Errorf("the source at %s answered PING with %s", s.display(), state.Clip(s.mask(v.err()).Error(), 200))
		}
		return nil, redisReachError(s, err)
	}
	return rc, nil
}

// sourceInfo reads INFO (or only DBSIZE where INFO isn't allowed).
func sourceInfo(c *respConn) (redisInfo, error) {
	v, err := c.do("INFO")
	if err != nil {
		return redisInfo{}, err
	}
	if v.err() == nil && v.kind == '$' {
		return parseRedisInfo(string(v.str)), nil
	}
	in := redisInfo{keys: map[int]int64{}, expires: map[int]int64{}}
	d, err := c.do("DBSIZE")
	if err != nil {
		return redisInfo{}, err
	}
	if d.kind == ':' {
		in.keys[0] = d.int
	}
	return in, nil
}

// syncRDB pulls a replication snapshot (an RDB) of the source into the
// task's transfer file. denied is the source's reason when it doesn't
// allow SYNC (the copy then goes key by key).
func (e *Engine) syncRDB(ctx context.Context, task state.TaskID, s *redisSource, tr *tracker) (path string, size int64, denied string, err error) {
	c, err := e.dialRedis(ctx, s)
	if err != nil {
		return "", 0, "", err
	}
	defer func() { _ = c.Close() }()
	stop := context.AfterFunc(ctx, func() { _ = c.Close() })
	defer stop()
	// Without replication afterwards (Redis 7+; older servers refuse it, which is fine).
	if _, err := c.do("REPLCONF", "rdb-only", "1"); err != nil {
		return "", 0, "", redisReachError(s, err)
	}
	if err := c.send("SYNC"); err != nil {
		return "", 0, "", err
	}
	if err := c.flush(); err != nil {
		return "", 0, "", redisReachError(s, err)
	}
	in := &idleConn{c: c, idle: redisSyncIdle}
	var first byte
	for {
		b, err := in.ReadByte()
		if err != nil {
			if errors.Is(err, io.EOF) {
				return "", 0, "the source closed the connection", nil
			}
			return "", 0, "", redisReachError(s, err)
		}
		if b != '\n' { // keep-alives while the source writes its snapshot
			first = b
			break
		}
	}
	line, err := c.line()
	if err != nil {
		return "", 0, "", redisReachError(s, err)
	}
	switch first {
	case '-':
		return "", 0, state.Clip(s.mask(errors.New(string(line))).Error(), 200), nil
	case '$':
	default:
		return "", 0, "the source answered SYNC with something else than a snapshot", nil
	}
	n, err := strconv.ParseInt(string(line), 10, 64)
	if err != nil || n < 0 || n > state.MaxTransferBytes {
		return "", 0, "", errors.New("the source announced a snapshot launchroom can't read")
	}
	free := e.o.Free
	if free == nil {
		free = func(p string) (int64, bool) {
			fs, ok := hostinfo.Filesystem(p)
			return fs.FreeMB << 20, ok
		}
	}
	if f, ok := free(e.o.TransferDir); ok && f < n+transfer.DiskMargin {
		return "", 0, "", fmt.Errorf("not enough disk space on this server: the snapshot needs %s and %s must stay free, %s are free",
			transfer.HumanBytes(n), transfer.HumanBytes(transfer.DiskMargin), transfer.HumanBytes(f))
	}
	if err := os.MkdirAll(e.o.TransferDir, 0o700); err != nil {
		return "", 0, "", fmt.Errorf("backup: %w", err)
	}
	path = transfer.PartPath(e.o.TransferDir, task)
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600) //nolint:gosec // generated path inside the data dir
	if err != nil {
		return "", 0, "", fmt.Errorf("backup: %w", err)
	}
	defer func() { _ = f.Close() }()
	counted := &progressReader{r: io.LimitReader(in, n)}
	tr.phase(PhaseDownloading, counted.n.Load, n)
	tr.ticking()
	written, err := io.Copy(f, counted)
	if err != nil || written != n {
		if ctx.Err() != nil {
			return "", 0, "", ctx.Err()
		}
		return "", 0, "", fmt.Errorf("the snapshot from %s ended after %s of %s", s.display(), transfer.HumanBytes(written), transfer.HumanBytes(n))
	}
	if err := f.Sync(); err != nil {
		return "", 0, "", fmt.Errorf("backup: %w", err)
	}
	return path, n, "", nil
}

// idleConn reads from a source connection, allowing redisSyncIdle between bytes.
type idleConn struct {
	c    *respConn
	idle time.Duration
}

func (i *idleConn) Read(p []byte) (int, error) {
	_ = i.c.c.SetReadDeadline(time.Now().Add(i.idle))
	return i.c.r.Read(p)
}

func (i *idleConn) ReadByte() (byte, error) {
	_ = i.c.c.SetReadDeadline(time.Now().Add(i.idle))
	return i.c.r.ReadByte()
}

// copyKeys reads every key of every database of the source (SCAN, DUMP,
// PTTL, pipelined) and writes RESTOREs for the target. A source changing
// while it is read isn't a point-in-time copy (docs/14 §12.8).
func (e *Engine) copyKeys(ctx context.Context, s *redisSource, info redisInfo, target rdbTarget, databases int, counts *keyCounts, progress Progress) func(w *bufio.Writer) error {
	return func(w *bufio.Writer) error {
		c, err := e.dialRedis(ctx, s)
		if err != nil {
			return err
		}
		defer func() { _ = c.Close() }()
		stop := context.AfterFunc(ctx, func() { _ = c.Close() })
		defer stop()
		dbs := make([]int, 0, len(info.keys))
		for db, n := range info.keys {
			if n > 0 {
				dbs = append(dbs, db)
			}
		}
		if len(dbs) == 0 {
			dbs = []int{0}
		}
		slices.Sort(dbs)
		expected := info.total()
		last := time.Now()
		for _, db := range dbs {
			if db >= databases {
				return fmt.Errorf("the source has keys in database %d, but this %s has %d databases (0 to %d)", db, target.family(), databases, databases-1)
			}
			if v, err := c.do("SELECT", strconv.Itoa(db)); err != nil || v.err() != nil {
				if err == nil {
					err = v.err()
				}
				return fmt.Errorf("the source doesn't let launchroom read database %d: %s", db, state.Clip(s.mask(err).Error(), 200))
			}
			if err := selectCommand(w, db); err != nil {
				return err
			}
			seen := map[uint64]struct{}{}
			cursor := "0"
			for {
				if err := ctx.Err(); err != nil {
					return err
				}
				v, err := c.do("SCAN", cursor, "COUNT", "1000")
				if err == nil {
					err = v.err()
				}
				if err != nil {
					return fmt.Errorf("the source refused SCAN: %s", state.Clip(s.mask(err).Error(), 200))
				}
				if len(v.arr) != 2 {
					return errors.New("the source answered SCAN with something launchroom can't read")
				}
				cursor = string(v.arr[0].str)
				keys := v.arr[1].arr
				for i := 0; i < len(keys); i += redisCopyBatch {
					batch := keys[i:min(i+redisCopyBatch, len(keys))]
					if err := copyBatch(c, s, w, db, batch, target, seen, counts); err != nil {
						return err
					}
				}
				if time.Since(last) > 2*time.Second {
					last = time.Now()
					progress(fmt.Sprintf("Copied %d of %d keys", counts.total(), expected))
				}
				if cursor == "0" {
					break
				}
			}
		}
		return nil
	}
}

func copyBatch(c *respConn, s *redisSource, w *bufio.Writer, db int, batch []respValue, target rdbTarget, seen map[uint64]struct{}, counts *keyCounts) error {
	for _, k := range batch {
		if err := c.send("DUMP", string(k.str)); err != nil {
			return err
		}
		if err := c.send("PTTL", string(k.str)); err != nil {
			return err
		}
	}
	if err := c.flush(); err != nil {
		return err
	}
	now := time.Now().UnixMilli()
	for _, k := range batch {
		dump, err := c.read()
		if err != nil {
			return err
		}
		ttl, err := c.read()
		if err != nil {
			return err
		}
		if err := dump.err(); err != nil {
			return fmt.Errorf("the source refused DUMP, so its keys can't be copied: %s", state.Clip(s.mask(err).Error(), 200))
		}
		if dump.null || ttl.kind != ':' || ttl.int == -2 || ttl.int == 0 {
			continue // gone (or expiring) since SCAN listed it
		}
		h := fnv.New64a()
		_, _ = h.Write(k.str)
		sum := h.Sum64()
		if _, dup := seen[sum]; dup {
			continue
		}
		seen[sum] = struct{}{}
		payload, err := restamp(dump.str, target)
		if err != nil {
			return fmt.Errorf("the source's data can't be imported into %s: %w", target.family(), err)
		}
		var expireAt int64
		if ttl.int > 0 {
			expireAt = now + ttl.int
		}
		if err := restoreCommand(w, k.str, payload, expireAt); err != nil {
			return err
		}
		counts.add(db, expireAt, len(payload))
	}
	return nil
}

// importRedis runs a db_import task into Redis or Valkey (both modes).
func (e *Engine) importRedis(ctx context.Context, task state.TaskID, spec *state.DbImportSpec, sourceURL secret.Secret, remote *remoteURL, logf Logf, progress Progress) (*state.DataImportResult, error) {
	start := e.o.Now()
	var src *redisSource
	if spec.Source != nil && (spec.Source.Kind == state.SourceURL || spec.Source.Kind == state.SourceSameHost) {
		var err error
		if src, err = parseRedisURL(sourceURL.Reveal()); err != nil {
			return nil, err
		}
	}
	if src != nil && spec.Source.Kind == state.SourceSameHost {
		sh, err := e.resolveSameHost(ctx, spec)
		if err != nil {
			return nil, err
		}
		src.sameHost = &sh.Source
	}
	t, err := e.redisTargetFor(ctx, spec)
	if err != nil {
		return nil, err
	}
	before, err := e.targetInfo(ctx, t)
	if err != nil {
		return nil, err
	}
	res := &state.DataImportResult{Mode: spec.Mode, Empty: before.total() == 0, Keys: before.total(), SizeBytes: before.memory, ServerVersion: before.version.String()}

	if spec.Mode == state.ImportInspect {
		switch {
		case src != nil:
			c, err := e.dialRedis(ctx, src)
			if err != nil {
				return nil, src.mask(err)
			}
			info, err := sourceInfo(c)
			_ = c.Close()
			if err != nil {
				return nil, src.mask(redisReachError(src, err))
			}
			res.SourceVersion, res.SourceKeys = info.describe(), info.total()
		case remote != nil:
			head, total, err := e.peekRemote(ctx, remote)
			if err != nil {
				return nil, err
			}
			sniffed, err := Sniff(bytes.NewReader(head))
			if err != nil {
				return nil, err
			}
			if _, err := checkCompatible(sniffed, spec.Engine, before.version, t.family()); err != nil {
				return nil, err
			}
			res.Format, res.Compressed, res.SourceVersion, res.SourceBytes, res.ReadBytes = sniffed.Format, sniffed.Compressed, sniffed.SourceVersion(), total, int64(len(head))
		}
		res.DurationMs = e.o.Now().Sub(start).Milliseconds()
		return res, nil
	}

	if before.total() > 0 && !spec.Replace {
		return nil, fmt.Errorf("this %s database isn't empty (%s). Choose Replace everything to import into it", t.family(), describeKeys(before.total()))
	}
	tr := e.track(ctx, "import", logf)
	defer tr.stopTicker()
	var (
		path     string
		size     int64
		info     redisInfo
		warnings []string
	)
	switch {
	case src != nil:
		logf("Connecting to %s", src.display())
		c, err := e.dialRedis(ctx, src)
		if err != nil {
			return nil, src.mask(err)
		}
		info, err = sourceInfo(c)
		_ = c.Close()
		if err != nil {
			return nil, src.mask(redisReachError(src, err))
		}
		res.SourceVersion, res.SourceKeys = info.describe(), info.total()
		logf("Asking %s for a replication snapshot", src.display())
		progress("Fetching a snapshot of the source")
		var denied string
		path, size, denied, err = e.syncRDB(ctx, task, src, tr)
		defer transfer.Remove(e.o.TransferDir, task)
		if err != nil {
			return nil, src.mask(err)
		}
		if denied != "" {
			logf("The source doesn't allow SYNC (%s); copying key by key", denied)
			warnings = append(warnings, "The source doesn't allow a replication snapshot, so launchroom copied its keys one by one: "+denied)
		} else {
			logf("Received a snapshot of %s", transfer.HumanBytes(size))
		}
	case remote != nil:
		logf("Downloading the file from %s", remote.display())
		tr.expectStages(2) // the download and the restore are one transfer bar
		path, size, err = e.downloadRemote(ctx, task, remote, spec.Source.MaxBytes, tr)
		defer transfer.Remove(e.o.TransferDir, task)
		if err != nil {
			return nil, err
		}
		res.SourceBytes = size
	default:
		ref := *spec.Source.File
		if e.o.Transfers == nil {
			return nil, fmt.Errorf("backup: imports: %w", ErrUnsupported)
		}
		logf("Fetching the file (%s)", transfer.HumanBytes(ref.SizeBytes))
		path, err = transfer.Fetch(ctx, e.o.Transfers, ref, task, transfer.Options{Dir: e.o.TransferDir, Free: e.o.Free}, func(done, total int64) {
			progress(fmt.Sprintf("Fetching %s of %s", transfer.HumanBytes(done), transfer.HumanBytes(total)))
		})
		if err != nil {
			return nil, err
		}
		defer transfer.Remove(e.o.TransferDir, task)
		size = ref.SizeBytes
	}

	target, err := e.targetRDB(ctx, t)
	if err != nil {
		return nil, err
	}
	databases := e.targetDatabases(ctx, t)
	counts := newKeyCounts()
	var produce func(w *bufio.Writer) error
	if path != "" {
		sniffed, err := SniffFile(path)
		if err != nil {
			return nil, err
		}
		if _, err := checkCompatible(sniffed, spec.Engine, before.version, t.family()); err != nil {
			return nil, err
		}
		if src == nil {
			res.SourceVersion = sniffed.SourceVersion()
		}
		res.Format, res.Compressed = sniffed.Format, sniffed.Compressed
		// A first read checks the whole file (structure, checksum, types,
		// database numbers) before anything changes.
		logf("Checking the RDB file (RDB %d)", sniffed.RDB)
		plan, err := readRDBFile(path, target, e.o.Now, nil, nil)
		if err != nil {
			return nil, err
		}
		if plan.maxDB >= databases {
			return nil, fmt.Errorf("the file has keys in database %d, but this %s has %d databases (0 to %d)", plan.maxDB, t.family(), databases, databases-1)
		}
		if src == nil {
			res.SourceKeys = plan.keys.total()
		}
		if plan.keys.expired > 0 {
			warnings = append(warnings, fmt.Sprintf("Left out %s that had expired", describeKeys(plan.keys.expired)))
		}
		if len(plan.functions) > 0 {
			warnings = append(warnings, fmt.Sprintf("The file has %d function libraries, which weren't imported; load them again with FUNCTION LOAD", len(plan.functions)))
		}
		if plan.header.version > target.version {
			warnings = append(warnings, fmt.Sprintf("The data is RDB %d and this %s writes RDB %d; every key uses a type it knows, so all were imported", plan.header.version, t.family(), target.version))
		}
		var fileRead atomic.Int64
		tr.phase(PhaseRestoring, fileRead.Load, size)
		tr.ticking()
		produce = e.fileKeys(path, target, &fileRead, counts)
	} else {
		produce = e.copyKeys(ctx, src, info, target, databases, counts, progress)
	}

	if spec.Replace && before.total() > 0 {
		logf("Removing the %s keys %s holds now", strconv.FormatInt(before.total(), 10), t.family())
		progress("Replacing the database")
		if err := e.emptyRedis(ctx, t); err != nil {
			return nil, err
		}
	}
	progress("Importing")
	logf("Importing into %s", t.family())
	if err := e.pipeInto(ctx, t, produce); err != nil {
		if src != nil {
			return nil, src.mask(err)
		}
		return nil, err
	}
	after, err := e.targetInfo(ctx, t)
	if err != nil {
		return nil, err
	}
	if err := counts.verify(after); err != nil {
		return nil, err
	}
	res.Empty, res.Keys, res.SizeBytes, res.ServerVersion = after.total() == 0, after.total(), after.memory, after.version.String()
	res.ReadBytes = size
	if path == "" {
		res.ReadBytes = counts.bytes
	}
	res.Warnings = limitWarnings(warnings)
	res.DurationMs = e.o.Now().Sub(start).Milliseconds()
	tr.finish(res.ReadBytes)
	logf("Imported %s (%s)", describeKeys(after.total()), humanBytes(after.memory))
	return res, nil
}

// fileKeys writes one RESTORE per key of an RDB file.
func (e *Engine) fileKeys(path string, target rdbTarget, read *atomic.Int64, counts *keyCounts) func(w *bufio.Writer) error {
	return func(w *bufio.Writer) error {
		cur := 0
		_, err := readRDBFile(path, target, e.o.Now, read, func(en rdbEntry) error {
			if en.db != cur {
				cur = en.db
				if err := selectCommand(w, en.db); err != nil {
					return err
				}
			}
			payload := dumpPayload(en.typ, en.value, target.version)
			counts.add(en.db, en.expireAt, len(payload))
			return restoreCommand(w, en.key, payload, en.expireAt)
		})
		return err
	}
}

func (e *Engine) emptyRedis(ctx context.Context, t *redisTarget) error {
	out, err := e.cli(ctx, t, "FLUSHALL")
	if err != nil {
		return fmt.Errorf("replacing the data: %w", err)
	}
	if strings.TrimSpace(string(out)) != "OK" {
		return fmt.Errorf("replacing the data: %s", state.Clip(strings.TrimSpace(string(out)), 128))
	}
	return nil
}

// restoreRedis puts a snapshot's RDB file into the running database key by
// key, like an import (D194): loading the file itself would need the server
// stopped and its append-only file replaced. The file is checked as a whole
// before anything is removed. Its function libraries come back too.
func (e *Engine) restoreRedis(target state.BackupTarget, file string) func(ctx context.Context, r *repo, snapID, id string, env map[string]secret.Secret) (int64, error) {
	return func(ctx context.Context, r *repo, snapID, _ string, _ map[string]secret.Secret) (int64, error) {
		t, err := e.redisTargetFor(ctx, &state.DbImportSpec{Engine: target.Engine, Workload: target.Workload})
		if err != nil {
			return 0, err
		}
		if err := os.MkdirAll(e.o.TransferDir, 0o700); err != nil {
			return 0, err
		}
		f, err := os.CreateTemp(e.o.TransferDir, "restore-*.rdb")
		if err != nil {
			return 0, err
		}
		defer func() { _ = os.Remove(f.Name()) }()
		var size int64
		err = r.streamFile(ctx, snapID, file, func(src io.Reader) error {
			var cerr error
			size, cerr = io.Copy(f, src)
			return cerr
		})
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			return 0, err
		}

		before, err := e.targetInfo(ctx, t)
		if err != nil {
			return 0, err
		}
		accepts, err := e.targetRDB(ctx, t)
		if err != nil {
			return 0, err
		}
		plan, err := readRDBFile(f.Name(), accepts, e.o.Now, nil, nil)
		if err != nil {
			return 0, err
		}
		if databases := e.targetDatabases(ctx, t); plan.maxDB >= databases {
			return 0, fmt.Errorf("the backup has keys in database %d, but this %s has %d databases (0 to %d)", plan.maxDB, t.family(), databases, databases-1)
		}
		if before.total() > 0 {
			if err := e.emptyRedis(ctx, t); err != nil {
				return 0, err
			}
		}
		counts := newKeyCounts()
		keys := e.fileKeys(f.Name(), accepts, nil, counts)
		if err := e.pipeInto(ctx, t, func(w *bufio.Writer) error {
			for _, library := range plan.functions {
				if err := writeCommand(w, []byte("FUNCTION"), []byte("LOAD"), []byte("REPLACE"), library); err != nil {
					return err
				}
			}
			return keys(w)
		}); err != nil {
			return 0, err
		}
		after, err := e.targetInfo(ctx, t)
		if err != nil {
			return 0, err
		}
		return size, counts.verify(after)
	}
}
