package backup

import (
	"bufio"
	"bytes"
	"errors"
	"io"
	"net"
	"net/netip"
	"os"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestParseRedisURL(t *testing.T) {
	cases := []struct {
		raw, user, pw, display string
		insecure               bool
		err                    string
	}{
		{raw: "redis://default:pw@cache.example.com:6380/0", user: "default", pw: "pw", display: "redis://cache.example.com:6380"},
		{raw: "rediss://:secret@ec2-1-2-3-4.compute-1.amazonaws.com:7480?ssl_cert_reqs=none", pw: "secret", display: "rediss://ec2-1-2-3-4.compute-1.amazonaws.com:7480", insecure: true},
		{raw: "redis://justapassword@10.0.0.5", pw: "justapassword", display: "redis://10.0.0.5:6379"},
		{raw: "redis://host", display: "redis://host:6379"},
		{raw: "postgres://u:p@host/db", err: "redis:// or rediss://"},
		{raw: "redis://host/app", err: "database number"},
		{raw: "redis://host:99999", err: "isn't valid"},
		{raw: "redis://", err: "isn't valid"},
	}
	for _, c := range cases {
		s, err := parseRedisURL(c.raw)
		if c.err != "" {
			if err == nil || !strings.Contains(err.Error(), c.err) {
				t.Errorf("%s: %v, want %q", c.raw, err, c.err)
			}
			continue
		}
		if err != nil || s.user != c.user || s.pw != c.pw || s.display() != c.display || s.insecure != c.insecure {
			t.Errorf("%s: %+v %v", c.raw, s, err)
		}
	}
}

func TestParseRedisInfo(t *testing.T) {
	valkey := parseRedisInfo("# Server\r\nredis_version:7.2.4\r\nserver_name:valkey\r\nvalkey_version:8.1.10\r\n# Memory\r\nused_memory:1000\r\nused_memory_dataset:420\r\n# Keyspace\r\ndb0:keys=12,expires=3,avg_ttl=100\r\ndb3:keys=1,expires=0,avg_ttl=0\r\n")
	if !valkey.valkey || valkey.describe() != "Valkey 8.1.10" || valkey.total() != 13 || valkey.keys[3] != 1 || valkey.expires[0] != 3 || valkey.memory != 420 {
		t.Fatalf("%+v", valkey)
	}
	redis := parseRedisInfo("redis_version:7.4.11\nused_memory:2048\n")
	if redis.valkey || redis.describe() != "Redis 7.4.11" || redis.total() != 0 || redis.memory != 2048 {
		t.Fatalf("%+v", redis)
	}
}

func TestPipeError(t *testing.T) {
	tgt := &redisTarget{engine: state.EngineValkey, cli: "valkey-cli"}
	err := pipeError(tgt, "All data transferred.\nerrors: 2, replies: 40\n", "ERR DUMP payload version or checksum are wrong\nERR DUMP payload version or checksum are wrong")
	if err == nil || !strings.Contains(err.Error(), "Valkey refused 2 of 40 commands") || !strings.Contains(err.Error(), "too new or damaged") {
		t.Fatal(err)
	}
	if err := pipeError(tgt, "", "OOM command not allowed"); !strings.Contains(err.Error(), "maxmemory") {
		t.Fatal(err)
	}
}

func TestReadRDBFileGzippedAndExpired(t *testing.T) {
	data, err := os.ReadFile("testdata/rdb/redis72.rdb")
	if err != nil {
		t.Fatal(err)
	}
	path := t.TempDir() + "/dump.rdb.gz"
	if err := os.WriteFile(path, gz(t, data), 0o600); err != nil {
		t.Fatal(err)
	}
	// Far in the future, the key with a TTL has expired and is left out.
	later := func() time.Time { return time.Now().Add(48 * time.Hour) }
	var keys []string
	plan, err := readRDBFile(path, rdbTarget{version: 11, valkey: true}, later, nil, func(e rdbEntry) error {
		keys = append(keys, string(e.key))
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if plan.keys.expired != 1 || plan.keys.total() != 14 || len(keys) != 14 || plan.maxDB != 3 || plan.keys.sent[3] != 1 {
		t.Fatalf("%+v %v", plan, keys)
	}
	// Valkey refuses Redis 7.4's field expirations before anything changes.
	if _, err := readRDBFile("testdata/rdb/redis74hfe.rdb", rdbTarget{version: 11, valkey: true}, time.Now, nil, nil); err == nil || !strings.Contains(err.Error(), "can't be imported into Valkey") {
		t.Fatal(err)
	}
	// An RDB 12 file of Redis 7.4 without such types goes into Valkey 8 (RDB 11).
	if _, err := readRDBFile("testdata/rdb/redis74.rdb", rdbTarget{version: 11, valkey: true}, time.Now, nil, nil); err != nil {
		t.Fatal(err)
	}
}

func TestKeyCountsVerify(t *testing.T) {
	c := newKeyCounts()
	for range 10 {
		c.add(0, 0, 1)
	}
	c.add(0, time.Now().UnixMilli()+10, 1)
	c.add(2, 0, 1)
	if err := c.verify(redisInfo{keys: map[int]int64{0: 10, 2: 1}}); err != nil {
		t.Fatal(err) // the key with a TTL may have expired
	}
	if err := c.verify(redisInfo{keys: map[int]int64{0: 9, 2: 1}}); err == nil || !strings.Contains(err.Error(), "only 9 of 11 keys arrived in database 0") {
		t.Fatal(err)
	}
}

// fakeRedis is a source server speaking RESP: logins, INFO, SYNC (allowed
// or denied), SELECT, SCAN, DUMP and PTTL.
type fakeRedis struct {
	pw       string
	syncDeny string
	rdb      []byte
	dbs      map[int]map[string]fakeKey
	mu       sync.Mutex
	commands []string
}

type fakeKey struct {
	payload []byte
	pttl    int64
}

func (f *fakeRedis) serve(t *testing.T) string {
	t.Helper()
	l, err := (&net.ListenConfig{}).Listen(t.Context(), "tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = l.Close() })
	go func() {
		for {
			c, err := l.Accept()
			if err != nil {
				return
			}
			go f.conn(c)
		}
	}()
	return l.Addr().String()
}

func (f *fakeRedis) conn(c net.Conn) {
	defer func() { _ = c.Close() }()
	rc := newRespConn(c, 5*time.Second)
	db := 0
	authed := f.pw == ""
	for {
		v, err := rc.readValue(0)
		if err != nil {
			return
		}
		args := make([]string, len(v.arr))
		for i, a := range v.arr {
			args[i] = string(a.str)
		}
		f.mu.Lock()
		f.commands = append(f.commands, strings.ToUpper(args[0]))
		f.mu.Unlock()
		w := rc.w
		reply := func(s string) { _, _ = w.WriteString(s) }
		bulk := func(b []byte) { reply("$" + strconv.Itoa(len(b)) + "\r\n" + string(b) + "\r\n") }
		cmd := strings.ToUpper(args[0])
		switch {
		case cmd == "AUTH":
			if args[len(args)-1] == f.pw {
				authed = true
				reply("+OK\r\n")
			} else {
				reply("-WRONGPASS invalid username-password pair or user is disabled.\r\n")
			}
		case !authed:
			reply("-NOAUTH Authentication required.\r\n")
		case cmd == "PING":
			reply("+PONG\r\n")
		case cmd == "INFO":
			info := "# Server\r\nredis_version:7.2.17\r\n# Keyspace\r\n"
			for n, keys := range f.dbs {
				info += "db" + strconv.Itoa(n) + ":keys=" + strconv.Itoa(len(keys)) + ",expires=0,avg_ttl=0\r\n"
			}
			bulk([]byte(info))
		case cmd == "REPLCONF":
			reply("+OK\r\n")
		case cmd == "SYNC":
			if f.syncDeny != "" {
				reply("-" + f.syncDeny + "\r\n")
			} else {
				reply("\n\n$" + strconv.Itoa(len(f.rdb)) + "\r\n" + string(f.rdb))
			}
		case cmd == "SELECT":
			db, _ = strconv.Atoi(args[1])
			reply("+OK\r\n")
		case cmd == "SCAN":
			// Two pages, the second repeating a key (SCAN may return duplicates).
			var keys []string
			for k := range f.dbs[db] {
				keys = append(keys, k)
			}
			page, next := keys, "0"
			if args[1] == "0" && len(keys) > 1 {
				page, next = keys[:1], "7"
			} else if len(keys) > 1 {
				page = keys
			}
			reply("*2\r\n")
			bulk([]byte(next))
			reply("*" + strconv.Itoa(len(page)) + "\r\n")
			for _, k := range page {
				bulk([]byte(k))
			}
		case cmd == "DUMP":
			k, ok := f.dbs[db][args[1]]
			if !ok {
				reply("$-1\r\n")
			} else {
				bulk(k.payload)
			}
		case cmd == "PTTL":
			k, ok := f.dbs[db][args[1]]
			switch {
			case !ok:
				reply(":-2\r\n")
			default:
				reply(":" + strconv.FormatInt(k.pttl, 10) + "\r\n")
			}
		default:
			reply("-ERR unknown command\r\n")
		}
		if rc.r.Buffered() == 0 {
			_ = w.Flush()
		}
	}
}

func localEngine(t *testing.T) *Engine {
	t.Helper()
	return New(Options{
		DataDir: t.TempDir(),
		Remote:  RemoteOptions{AllowPrivate: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")}, LocalAddrs: func() []netip.Addr { return nil }},
		Free:    func(string) (int64, bool) { return 1 << 40, true },
	})
}

func TestSyncRDBFromSource(t *testing.T) {
	rdb, err := os.ReadFile("testdata/rdb/redis72.rdb")
	if err != nil {
		t.Fatal(err)
	}
	f := &fakeRedis{pw: "source-pw-1", rdb: rdb}
	addr := f.serve(t)
	e := localEngine(t)
	src, err := parseRedisURL("redis://default:source-pw-1@" + addr)
	if err != nil {
		t.Fatal(err)
	}
	tr := e.track(t.Context(), "import", nil)
	defer tr.stopTicker()
	path, size, denied, err := e.syncRDB(t.Context(), "tsk_01J9Z8X7W6V5T4S3R2Q1P0ABCD", src, tr)
	if err != nil || denied != "" || size != int64(len(rdb)) {
		t.Fatalf("%q %d %q %v", path, size, denied, err)
	}
	got, _ := os.ReadFile(path)
	if !bytes.Equal(got, rdb) {
		t.Fatal("the snapshot differs")
	}

	// Denied: the reason comes back and nothing is written.
	f.syncDeny = "NOPERM User default has no permissions to run the 'sync' command"
	_, _, denied, err = e.syncRDB(t.Context(), "tsk_01J9Z8X7W6V5T4S3R2Q1P0ABCE", src, tr)
	if err != nil || !strings.Contains(denied, "NOPERM") {
		t.Fatalf("%q %v", denied, err)
	}

	// A wrong password is a login error, never echoing the URL.
	bad, _ := parseRedisURL("redis://default:wrong-pw-9@" + addr)
	if _, err := e.dialRedis(t.Context(), bad); err == nil || !strings.Contains(err.Error(), "refused the login") || strings.Contains(err.Error(), "wrong-pw-9") {
		t.Fatal(err)
	}
}

func TestDialRedisRefusesPrivateAddresses(t *testing.T) {
	e := New(Options{Remote: RemoteOptions{LocalAddrs: func() []netip.Addr { return nil }}})
	src, _ := parseRedisURL("redis://:pw@127.0.0.1:6379")
	if _, err := e.dialRedis(t.Context(), src); err == nil || !strings.Contains(err.Error(), "LR_FIREWALL_ALLOW_PRIVATE") {
		t.Fatal(err)
	}
}

func TestCopyKeysRestampsAndDeduplicates(t *testing.T) {
	newer := func(v string) []byte { return dumpPayload(0, append([]byte{0x01}, v...), 12) } // one-byte values
	f := &fakeRedis{pw: "pw-abcdef", dbs: map[int]map[string]fakeKey{
		0: {"a": {payload: newer("1"), pttl: -1}, "b": {payload: newer("2"), pttl: 60000}},
		2: {"c": {payload: newer("3"), pttl: -1}},
	}}
	addr := f.serve(t)
	e := localEngine(t)
	src, _ := parseRedisURL("redis://:pw-abcdef@" + addr)
	info := redisInfo{keys: map[int]int64{0: 2, 2: 1}}
	counts := newKeyCounts()
	var out bytes.Buffer
	w := bufio.NewWriter(&out)
	target := rdbTarget{version: 11, valkey: true}
	if err := e.copyKeys(t.Context(), src, info, target, 16, counts, nopProgress)(w); err != nil {
		t.Fatal(err)
	}
	_ = w.Flush()
	if counts.sent[0] != 2 || counts.sent[2] != 1 || counts.withTTL[0] != 1 {
		t.Fatalf("%+v", counts)
	}
	// The commands are SELECT and RESTORE with payloads relabelled RDB 11.
	rc := newRespConn(fakeConn{r: &out}, time.Second)
	var restores int
	for {
		v, err := rc.readValue(0)
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		if string(v.arr[0].str) == "RESTORE" {
			restores++
			p := v.arr[3].str
			if p[len(p)-10] != 11 || string(v.arr[4].str) != "REPLACE" || string(v.arr[5].str) != "ABSTTL" {
				t.Fatalf("restore %v", v.arr)
			}
		}
	}
	if restores != 3 {
		t.Fatalf("%d restores", restores)
	}
	// A source key of a type the target doesn't know stops the copy.
	f.dbs[0]["h"] = fakeKey{payload: dumpPayload(25, []byte{0}, 12), pttl: -1}
	info.keys[0] = 3
	err := e.copyKeys(t.Context(), src, info, target, 16, newKeyCounts(), nopProgress)(bufio.NewWriter(io.Discard))
	if err == nil || !strings.Contains(err.Error(), "Valkey doesn't have") {
		t.Fatal(err)
	}
	// More databases at the source than the target has.
	err = e.copyKeys(t.Context(), src, redisInfo{keys: map[int]int64{20: 1}}, target, 16, newKeyCounts(), nopProgress)(bufio.NewWriter(io.Discard))
	if err == nil || !strings.Contains(err.Error(), "database 20") {
		t.Fatal(err)
	}
}

// fakeConn reads from a buffer (for parsing written commands back).
type fakeConn struct {
	net.Conn
	r io.Reader
}

func (c fakeConn) Read(p []byte) (int, error)       { return c.r.Read(p) }
func (c fakeConn) SetReadDeadline(time.Time) error  { return nil }
func (c fakeConn) SetDeadline(time.Time) error      { return nil }
func (c fakeConn) Close() error                     { return nil }
func (c fakeConn) Write(p []byte) (int, error)      { return len(p), nil }
func (c fakeConn) SetWriteDeadline(time.Time) error { return nil }
func (c fakeConn) LocalAddr() net.Addr              { return nil }
func (c fakeConn) RemoteAddr() net.Addr             { return nil }
