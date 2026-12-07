//go:build integration

package integration

import (
	"context"
	"net/netip"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Redis and Valkey imports (docs/14 §12.3) against real servers: an RDB
// written by Redis 7.2 into Valkey 8 and Redis 7.4 targets, and a live
// Redis 7.2 copied by URL, through SYNC and, for a user whose ACL denies
// SYNC, key by key with DUMP/RESTORE.

const redis72Image = "docker.io/library/redis@sha256:2f66de68111e64c3927859f158f8e666066dae2b97d9f82770a6f37a5aa1c335" // 7.2-alpine

// redisSourceRemote lets launchroomd reach sources on the dind's bridge
// networks (LR_FIREWALL_ALLOW_PRIVATE in production).
func redisSourceRemote() backup.RemoteOptions {
	return backup.RemoteOptions{
		AllowPrivate: []netip.Prefix{netip.MustParsePrefix("10.0.0.0/8"), netip.MustParsePrefix("172.16.0.0/12"), netip.MustParsePrefix("192.168.0.0/16")},
		LocalAddrs:   func() []netip.Addr { return nil },
	}
}

func redisCLI(image string) string {
	if strings.Contains(image, "valkey") {
		return "valkey-cli"
	}
	return "redis-cli"
}

// rcli runs the server's client with the password in the env.
func (te *transferEnv) rcli(ctx context.Context, t *testing.T, id, cli, pw string, args ...string) string {
	t.Helper()
	out, code := te.exec(ctx, t, id, append([]string{cli}, args...), "REDISCLI_AUTH="+pw)
	if code != 0 {
		t.Fatalf("%s %v: %s", cli, args, out)
	}
	return strings.TrimSpace(out)
}

func (te *transferEnv) startRedis(ctx context.Context, t *testing.T, image, pw string) (state.WorkloadID, string) {
	t.Helper()
	server := strings.Replace(redisCLI(image), "-cli", "-server", 1)
	wl := state.WorkloadID(randomID("wl"))
	id := te.run(ctx, t, wl, image, map[string]secret.Secret{"REDIS_PASSWORD": secret.Secret(pw)}, []string{server, "--requirepass", pw, "--appendonly", "yes"})
	te.images[wl] = image
	waitExec(ctx, t, te.pitrEnv, id, []string{redisCLI(image), "ping"}, "REDISCLI_AUTH="+pw)
	return wl, id
}

// seedRedis writes ten keys: every type, a TTL, a consumer group and a key in database 3.
func (te *transferEnv) seedRedis(ctx context.Context, t *testing.T, id, pw string) {
	t.Helper()
	c := func(args ...string) { te.rcli(ctx, t, id, "redis-cli", pw, args...) }
	c("SET", "greeting", "hello")
	c("SET", "counter", "41")
	c("SET", "session:1", "abc", "EX", "3600")
	c("RPUSH", "queue", "a", "b", "c")
	c("SADD", "tags", "x", "y")
	c("ZADD", "scores", "1", "ann", "2.5", "bob")
	c("HSET", "user:1", "name", "Ann", "plan", "pro")
	c("XADD", "events", "*", "kind", "signup")
	c("XGROUP", "CREATE", "events", "mailer", "0")
	c("-n", "3", "SET", "jobs:last", "ok")
	for i := range 150 {
		c("RPUSH", "biglist", "item"+strconv.Itoa(i))
	}
}

// checkRedisCopy checks a target holds the seeded keys.
func (te *transferEnv) checkRedisCopy(ctx context.Context, t *testing.T, id, cli, pw string) {
	t.Helper()
	c := func(args ...string) string { return te.rcli(ctx, t, id, cli, pw, args...) }
	if c("GET", "greeting") != "hello" || c("INCR", "counter") != "42" || c("LLEN", "queue") != "3" || c("SCARD", "tags") != "2" ||
		c("ZSCORE", "scores", "bob") != "2.5" || c("HGET", "user:1", "plan") != "pro" || c("XLEN", "events") != "1" ||
		c("LLEN", "biglist") != "150" || c("-n", "3", "GET", "jobs:last") != "ok" {
		t.Fatal("the copy differs from the source")
	}
	ttl, _ := strconv.Atoi(c("TTL", "session:1"))
	if ttl < 3000 || ttl > 3600 {
		t.Fatalf("TTL of session:1 is %d", ttl)
	}
	if !strings.Contains(c("XINFO", "GROUPS", "events"), "mailer") {
		t.Fatal("the stream's consumer group is missing")
	}
}

func TestRedisImportRDB(t *testing.T) {
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Minute)
	defer cancel()

	_, src := te.startRedis(ctx, t, redis72Image, "src-pw-123456")
	te.seedRedis(ctx, t, src, "src-pw-123456")
	rdb := te.output(ctx, t, src, []string{"redis-cli", "--rdb", "-"}, "REDISCLI_AUTH=src-pw-123456")

	for _, target := range []struct{ name, image string }{{"valkey", valkeyImage}, {"redis", redisImage}} {
		t.Run(target.name, func(t *testing.T) {
			engine := state.EngineValkey
			if target.name == "redis" {
				engine = state.EngineRedis
			}
			cli := redisCLI(target.image)
			wl, tgt := te.startRedis(ctx, t, target.image, "tgt-pw-654321")
			spec := func(replace bool) *state.DbImportSpec {
				return &state.DbImportSpec{Mode: state.ImportRun, Engine: engine, Workload: wl, Replace: replace,
					Source: &state.DbImportSource{Kind: state.SourceFile, File: ptrRef(te.fake.upload(gzipped(rdb)))}}
			}
			res, err := te.importDB(ctx, taskID(), spec(false), "")
			if err != nil {
				t.Fatal(err)
			}
			if res.Keys != 10 || res.SourceKeys != 10 || res.Format != state.FormatRedisRDB || !res.Compressed || !strings.HasPrefix(res.SourceVersion, "Redis 7.2.") {
				t.Fatalf("rdb import %+v", res)
			}
			te.checkRedisCopy(ctx, t, tgt, cli, "tgt-pw-654321")

			// Not empty: refused without replace; replace removes what was there.
			te.rcli(ctx, t, tgt, cli, "tgt-pw-654321", "SET", "stray", "1")
			if _, err := te.importDB(ctx, taskID(), spec(false), ""); err == nil || !strings.Contains(err.Error(), "isn't empty") {
				t.Fatalf("import into a full database: %v", err)
			}
			res, err = te.importDB(ctx, taskID(), spec(true), "")
			if err != nil || res.Keys != 10 || te.rcli(ctx, t, tgt, cli, "tgt-pw-654321", "EXISTS", "stray") != "0" {
				t.Fatalf("replace %+v %v", res, err)
			}

			// Inspection of the target.
			res, err = te.eng.ImportDatabase(ctx, state.TaskID(taskID()), &state.DbImportSpec{Mode: state.ImportInspect, Engine: engine, Workload: wl, Resources: importResources}, "", te.logf, nil)
			if err != nil || res.Empty || res.Keys != 10 || res.ServerVersion == "" {
				t.Fatalf("inspect %+v %v", res, err)
			}
		})
	}

	// A wrong file is refused before anything changes.
	wl, _ := te.startRedis(ctx, t, valkeyImage, "tgt-pw-111111")
	_, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineValkey, Workload: wl,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: ptrRef(te.fake.upload([]byte("-- PostgreSQL database dump\nSELECT 1;\n")))}}, "")
	if err == nil || !strings.Contains(err.Error(), "use its RDB file") {
		t.Fatalf("sql into valkey: %v", err)
	}
}

// TestRedisImportURL: a live Redis 7.2 copied by URL into Valkey 8 with a
// replication snapshot, and key by key for a user whose ACL denies SYNC.
func TestRedisImportURL(t *testing.T) {
	te := setupTransfers(t, redisSourceRemote())
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Minute)
	defer cancel()

	_, src := te.startRedis(ctx, t, redis72Image, "src-pw-123456")
	te.seedRedis(ctx, t, src, "src-pw-123456")
	te.rcli(ctx, t, src, "redis-cli", "src-pw-123456", "ACL", "SETUSER", "copier", "on", ">copier-pw-1", "~*", "+@all")
	te.rcli(ctx, t, src, "redis-cli", "src-pw-123456", "ACL", "SETUSER", "nosync", "on", ">nosync-pw-1", "~*", "+@all", "-sync", "-psync")
	ip := te.ip(ctx, t, src)
	wl, tgt := te.startRedis(ctx, t, valkeyImage, "tgt-pw-654321")
	spec := func(replace bool) *state.DbImportSpec {
		return &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineValkey, Workload: wl, Replace: replace,
			Source: &state.DbImportSource{Kind: state.SourceURL, URL: &state.Sealed{}}}
	}

	// Inspect: reachable, version and keys.
	res, err := te.eng.ImportDatabase(ctx, state.TaskID(taskID()), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EngineValkey, Workload: wl,
		Source: &state.DbImportSource{Kind: state.SourceURL, URL: &state.Sealed{}}, Resources: importResources}, secret.Secret("redis://copier:copier-pw-1@"+ip+":6379"), te.logf, nil)
	if err != nil || !res.Empty || res.SourceKeys != 10 || !strings.HasPrefix(res.SourceVersion, "Redis 7.2.") {
		t.Fatalf("inspect %+v %v", res, err)
	}

	// SYNC allowed: a replication snapshot.
	res, err = te.importDB(ctx, taskID(), spec(false), "redis://copier:copier-pw-1@"+ip+":6379/0")
	if err != nil {
		t.Fatal(err)
	}
	if res.Keys != 10 || res.Format != state.FormatRedisRDB || len(res.Warnings) != 0 {
		t.Fatalf("sync import %+v", res)
	}
	te.checkRedisCopy(ctx, t, tgt, "valkey-cli", "tgt-pw-654321")

	// SYNC denied by ACL: key by key, TTLs and databases kept.
	te.rcli(ctx, t, src, "redis-cli", "src-pw-123456", "SET", "later", "added")
	res, err = te.importDB(ctx, taskID(), spec(true), "redis://nosync:nosync-pw-1@"+ip+":6379")
	if err != nil {
		t.Fatal(err)
	}
	if res.Keys != 11 || res.SourceKeys != 11 || res.Format != "" || len(res.Warnings) != 1 || !strings.Contains(res.Warnings[0], "one by one") {
		t.Fatalf("key copy %+v", res)
	}
	te.checkRedisCopy(ctx, t, tgt, "valkey-cli", "tgt-pw-654321")
	if te.rcli(ctx, t, tgt, "valkey-cli", "tgt-pw-654321", "GET", "later") != "added" {
		t.Fatal("the key added later is missing")
	}

	// A wrong password names the source, never the password.
	_, err = te.importDB(ctx, taskID(), spec(true), "redis://copier:wrong-pw-777@"+ip+":6379")
	if err == nil || !strings.Contains(err.Error(), "refused the login") || strings.Contains(err.Error(), "wrong-pw-777") {
		t.Fatalf("wrong password: %v", err)
	}
}
