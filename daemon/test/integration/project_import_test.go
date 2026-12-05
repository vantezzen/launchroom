//go:build integration

package integration

import (
	"bytes"
	"context"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Project imports (D134, docs/14 §12.3): dump files downloaded from an
// https URL (an in-process test server standing in for object storage,
// reached on loopback through the LR_FIREWALL_ALLOW_PRIVATE allow-list) and
// several logical databases imported into one database service.

const fileSignature = "X-Amz-Signature=itest0123456789secret"

// fileServer serves dumps at https://127.0.0.1/<name>?<fileSignature>.
type fileServer struct {
	srv   *httptest.Server
	mu    sync.Mutex
	files map[string][]byte
}

func newFileServer(t *testing.T) *fileServer {
	t.Helper()
	fs := &fileServer{files: map[string][]byte{}}
	fs.srv = httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		fs.mu.Lock()
		data, ok := fs.files[strings.TrimPrefix(r.URL.Path, "/")]
		fs.mu.Unlock()
		if !ok || r.URL.RawQuery != fileSignature {
			http.Error(w, "AccessDenied", http.StatusForbidden)
			return
		}
		http.ServeContent(w, r, r.URL.Path, time.Time{}, bytes.NewReader(data))
	}))
	t.Cleanup(fs.srv.Close)
	return fs
}

func (fs *fileServer) put(name string, data []byte) string {
	fs.mu.Lock()
	defer fs.mu.Unlock()
	fs.files[name] = data
	return fs.srv.URL + "/" + name + "?" + fileSignature
}

func (fs *fileServer) remote() backup.RemoteOptions {
	return backup.RemoteOptions{
		AllowPrivate: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")},
		RootCAs:      fs.srv.Client().Transport.(*http.Transport).TLSClientConfig.RootCAs, //nolint:forcetypeassert // httptest's client
	}
}

func remoteSource(maxBytes int64) *state.DbImportSource {
	return &state.DbImportSource{Kind: state.SourceRemoteFile, URL: &state.Sealed{}, MaxBytes: maxBytes}
}

func (te *transferEnv) psqlDB(ctx context.Context, t *testing.T, id, pw, db, sql string) string {
	t.Helper()
	out, code := te.exec(ctx, t, id, []string{"psql", "--host=127.0.0.1", "--username=app", "--dbname=" + db, "-tAc", sql}, "PGPASSWORD="+pw)
	if code != 0 {
		t.Fatalf("psql %s %q: %s", db, sql, out)
	}
	return strings.TrimSpace(out)
}

// TestProjectImportPostgres: a central Postgres with two logical databases
// becomes one service holding both. app1 arrives as a gzipped custom dump
// named .sql.gz (how Dokploy stores backups) at an https URL, app2 by its
// connection URL; replacing app1 leaves app2 and the service's own
// database alone.
func TestProjectImportPostgres(t *testing.T) {
	files := newFileServer(t)
	te := setupTransfers(t, files.remote())
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	defer cancel()

	_, src := te.db(ctx, t, postgres16Image, pgEnv("src-pw-123456"))
	te.waitPG(ctx, t, src, "src-pw-123456")
	te.psql(ctx, t, src, "src-pw-123456", "CREATE DATABASE app1")
	te.psql(ctx, t, src, "src-pw-123456", "CREATE DATABASE app2")
	te.psqlDB(ctx, t, src, "src-pw-123456", "app1", "CREATE TABLE posts (id serial PRIMARY KEY, title text); INSERT INTO posts (title) VALUES ('hello'), ('world')")
	te.psqlDB(ctx, t, src, "src-pw-123456", "app2", "CREATE TABLE carts (id serial PRIMARY KEY); INSERT INTO carts DEFAULT VALUES")

	twl, tgt := te.db(ctx, t, postgres17Image, pgEnv("tgt-pw-654321"))
	te.waitPG(ctx, t, tgt, "tgt-pw-654321")
	te.psql(ctx, t, tgt, "tgt-pw-654321", "CREATE TABLE own (x int)")

	dump := te.output(ctx, t, src, []string{"pg_dump", "-Fc", "--host=127.0.0.1", "--username=app", "--dbname=app1"}, "PGPASSWORD=src-pw-123456")
	served := gzipped(dump)
	link := files.put("backups/app1-2026-12-05.sql.gz", served)

	// Inspect: the target database doesn't exist yet (empty), the file is a
	// compressed custom dump from 16, read from its first bytes.
	in, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EnginePostgres, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "app1"}, link)
	if err != nil {
		t.Fatal(err)
	}
	if !in.Empty || in.Format != state.FormatPostgresCustom || !in.Compressed || !strings.HasPrefix(in.SourceVersion, "PostgreSQL 16.") ||
		in.SourceBytes != int64(len(served)) || !strings.HasPrefix(in.ServerVersion, "17.") {
		t.Fatalf("inspection %+v", in)
	}
	// An expired link fails without the signature in the error.
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EnginePostgres, Workload: twl, Source: remoteSource(1 << 30)},
		files.srv.URL+"/backups/gone.sql.gz?"+fileSignature)
	if err == nil || !strings.Contains(err.Error(), "HTTP 403") || strings.Contains(err.Error(), "itest0123456789secret") {
		t.Fatalf("expired link: %v", err)
	}
	// A cap below the file's size: refused before anything changes.
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: remoteSource(64), TargetDatabase: "app1"}, link)
	if err == nil || !strings.Contains(err.Error(), "this import allows") {
		t.Fatalf("over the cap: %v", err)
	}

	// app1 from the remote file, created and owned by the service's user.
	res, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "app1"}, link)
	if err != nil {
		t.Fatal(err)
	}
	if res.Tables != 1 || res.Format != state.FormatPostgresCustom || !res.Compressed || res.SourceBytes != int64(len(served)) ||
		te.psqlDB(ctx, t, tgt, "tgt-pw-654321", "app1", "SELECT string_agg(title, ',' ORDER BY id) FROM posts") != "hello,world" {
		t.Fatalf("remote import %+v", res)
	}
	if owner := te.psql(ctx, t, tgt, "tgt-pw-654321", "SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname = 'app1'"); owner != "app" {
		t.Fatalf("app1 is owned by %q", owner)
	}

	// app2 by its connection URL into the same service.
	url2 := "postgres://app:src-pw-123456@" + te.ip(ctx, t, src) + ":5432/app2?sslmode=disable"
	if _, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl,
		Source: &state.DbImportSource{Kind: state.SourceURL, URL: &state.Sealed{}}, TargetDatabase: "app2"}, url2); err != nil {
		t.Fatal(err)
	}
	if te.psqlDB(ctx, t, tgt, "tgt-pw-654321", "app2", "SELECT count(*) FROM carts") != "1" {
		t.Fatal("app2 not imported")
	}

	// app1 holds data now: without replace it is refused, with replace only app1 changes.
	te.psqlDB(ctx, t, src, "src-pw-123456", "app1", "INSERT INTO posts (title) VALUES ('again')")
	dump = te.output(ctx, t, src, []string{"pg_dump", "-Fc", "--host=127.0.0.1", "--username=app", "--dbname=app1"}, "PGPASSWORD=src-pw-123456")
	link = files.put("backups/app1-2026-12-06.sql.gz", gzipped(dump))
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "app1"}, link)
	if err == nil || !strings.Contains(err.Error(), "app1 isn't empty") {
		t.Fatalf("non-empty target database: %v", err)
	}
	if _, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "app1", Replace: true}, link); err != nil {
		t.Fatal(err)
	}
	if te.psqlDB(ctx, t, tgt, "tgt-pw-654321", "app1", "SELECT count(*) FROM posts") != "3" ||
		te.psqlDB(ctx, t, tgt, "tgt-pw-654321", "app2", "SELECT count(*) FROM carts") != "1" ||
		te.psql(ctx, t, tgt, "tgt-pw-654321", "SELECT count(*) FROM pg_tables WHERE tablename = 'own'") != "1" {
		t.Fatal("replace touched more than app1")
	}
	assertNoImportLeftovers(ctx, t, te)
}

// TestProjectImportMySQL: a gzipped mysqldump of one database at an https
// URL into a named database of a MySQL service (created as root, granted to
// the service's user); a second database beside it; replace scoped to one.
func TestProjectImportMySQL(t *testing.T) {
	files := newFileServer(t)
	te := setupTransfers(t, files.remote())
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	defer cancel()

	_, src := te.db(ctx, t, mysqlImage, myEnv("src-pw-123456"))
	twl, tgt := te.db(ctx, t, mysqlImage, myEnv("tgt-pw-654321"))
	te.waitMySQL(ctx, t, src, "src-pw-123456")
	te.waitMySQL(ctx, t, tgt, "tgt-pw-654321")
	te.mysql(ctx, t, src, "root", "root-src-pw-123456", "CREATE DATABASE shop; CREATE TABLE shop.orders (id INT PRIMARY KEY, total INT); INSERT INTO shop.orders VALUES (1, 10), (2, 20); "+
		"CREATE DATABASE blog; CREATE TABLE blog.posts (id INT PRIMARY KEY); INSERT INTO blog.posts VALUES (7)")
	te.mysql(ctx, t, tgt, "app", "tgt-pw-654321", "CREATE TABLE own (x INT)")

	dumpOf := func(db string) []byte {
		return gzipped(te.output(ctx, t, src, []string{"mysqldump", "--protocol=tcp", "--host=127.0.0.1", "--user=root", "--single-transaction", "--databases", db}, "MYSQL_PWD=root-src-pw-123456"))
	}
	shop := files.put("backups/shop.sql.gz", dumpOf("shop"))
	in, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EngineMySQL, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "shop"}, shop)
	if err != nil || !in.Empty || in.Format != state.FormatMySQLSQL || !in.Compressed {
		t.Fatalf("inspection %+v %v", in, err)
	}
	for db, link := range map[string]string{"shop": shop, "blog": files.put("backups/blog.sql.gz", dumpOf("blog"))} {
		if _, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMySQL, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: state.DatabaseIdent(db)}, link); err != nil {
			t.Fatalf("%s: %v", db, err)
		}
	}
	// The service's user reaches both.
	if te.mysql(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT SUM(total) FROM shop.orders") != "30" || te.mysql(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT id FROM blog.posts") != "7" {
		t.Fatal("imported databases not readable by the service's user")
	}

	te.mysql(ctx, t, src, "root", "root-src-pw-123456", "INSERT INTO shop.orders VALUES (3, 30)")
	if _, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMySQL, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "shop", Replace: true},
		files.put("backups/shop-2.sql.gz", dumpOf("shop"))); err != nil {
		t.Fatal(err)
	}
	if te.mysql(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT COUNT(*) FROM shop.orders") != "3" ||
		te.mysql(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT COUNT(*) FROM blog.posts") != "1" ||
		te.mysql(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'app' AND table_name = 'own'") != "1" {
		t.Fatal("replace touched more than shop")
	}

	// Without the root password another database can't be created.
	env := myEnv("nr-pw-777777")
	delete(env, "MYSQL_ROOT_PASSWORD")
	env["MYSQL_RANDOM_ROOT_PASSWORD"] = secret.Secret("yes")
	nwl, nr := te.db(ctx, t, mysqlImage, env)
	te.waitMySQL(ctx, t, nr, "nr-pw-777777")
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EngineMySQL, Workload: nwl, TargetDatabase: "shop"}, "")
	if err == nil || !strings.Contains(err.Error(), "root password") {
		t.Fatalf("no root password: %v", err)
	}
	assertNoImportLeftovers(ctx, t, te)
}
