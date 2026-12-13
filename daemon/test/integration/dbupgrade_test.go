//go:build integration

package integration

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Major version upgrades (D148, docs/14 §15): a db_import with a workload
// source copies every database of the old major's workload into the new
// one (started next to it on its own volume), verifies exact counts, and
// never changes the old workload or its volume, which is what a roll back
// starts again.

const (
	pgvector16Image = "docker.io/pgvector/pgvector@sha256:484e838076e04939d27d3e176e91c86eea96236126023be8d3059761122e579f" // pg16 (dashboard config)
	pgvector17Image = "docker.io/pgvector/pgvector@sha256:b513c48566e4777cd3370451400000c78eda6a08131d68f4c31d4a76f27bd8fd" // pg17 (dashboard config)
	mysql97Image    = "docker.io/library/mysql@sha256:b0007ee20ed1ad58819dda860ec0c5959bb649f2bcfaf5f772ba568a7b950afb"     // 9.7.4 (dashboard config)
	mariadb118Image = "docker.io/library/mariadb@sha256:f9c8e1499321d4fef75cd16828bfa6e64a108710ab50c27a27e27812f22afc24"   // 11.8.10 (dashboard config)
)

const upgradeSourcePG = `CREATE EXTENSION vector;
CREATE TABLE items (id bigserial PRIMARY KEY, name text NOT NULL, embedding vector(3));
INSERT INTO items (name, embedding) SELECT 'item ' || g, ARRAY[g % 7, g % 11, g % 13]::vector FROM generate_series(1, 20000) g;
CREATE INDEX items_embedding ON items USING hnsw (embedding vector_l2_ops);
CREATE TABLE notes (id int PRIMARY KEY, body text);
INSERT INTO notes SELECT g, repeat('n', g % 50) FROM generate_series(1, 500) g;
CREATE VIEW recent AS SELECT * FROM items WHERE id > 19990;
SELECT setval('items_id_seq', 90000);`

const upgradeCountsPG = `SELECT (SELECT count(*) FROM items) || '/' || (SELECT count(*) FROM notes) || '/' || (SELECT count(*) FROM recent) || '/' ||
(SELECT last_value FROM items_id_seq) || '/' || (SELECT name FROM items ORDER BY embedding <-> '[3,1,2]', id LIMIT 1)`

func setupUpgrades(t *testing.T) *transferEnv {
	t.Helper()
	return setupTransfersWith(t, func(o *backup.Options) {
		o.ImportJobs = 2
		o.StageFree = func() (int64, bool) { return 1 << 40, true }
		o.Policy.AllowedRegistries = append(o.Policy.AllowedRegistries, "docker.io/pgvector/")
	})
}

// upgradeDB starts a database workload on its own volume (a service's
// data directory) and remembers its image.
func (te *transferEnv) upgradeDB(ctx context.Context, t *testing.T, image, path string, env map[string]string) (state.WorkloadID, string, []mount.Mount) {
	t.Helper()
	_, volume := te.serviceVolume(ctx, t)
	mounts := []mount.Mount{{Type: mount.TypeVolume, Source: volume, Target: path}}
	wl := state.WorkloadID(randomID("wl"))
	id := te.runMounted(ctx, t, wl, image, secrets(env), nil, mounts)
	te.images[wl] = image
	return wl, id, mounts
}

func copySpec(engine state.DatabaseEngine, target, source state.WorkloadID, parallel bool) *state.DbImportSpec {
	return &state.DbImportSpec{Mode: state.ImportRun, Engine: engine, Workload: target, Replace: true, Parallel: parallel, Resources: withCPUs(2),
		Source: &state.DbImportSource{Kind: state.SourceWorkload, Workload: source}}
}

func withCPUs(cpus float64) state.Resources {
	r := importResources
	r.CPUs = cpus
	return r
}

// TestDatabaseUpgradePostgres: pgvector 16 → 17 with a second database, in
// parallel; the extension and its index come along, counts are exact; a
// target without the extension fails and leaves the old database as it
// was; the old volume starts again as it was (the roll back).
func TestDatabaseUpgradePostgres(t *testing.T) {
	te := setupUpgrades(t)
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	defer cancel()

	env := map[string]string{"POSTGRES_USER": "app", "POSTGRES_DB": "app", "POSTGRES_PASSWORD": "db-pw-123456"}
	swl, src, oldMounts := te.upgradeDB(ctx, t, pgvector16Image, "/var/lib/postgresql/data", env)
	te.waitPG(ctx, t, src, "db-pw-123456")
	te.psql(ctx, t, src, "db-pw-123456", upgradeSourcePG)
	te.psql(ctx, t, src, "db-pw-123456", "CREATE DATABASE reports")
	te.exec(ctx, t, src, []string{"psql", "--host=127.0.0.1", "--username=app", "--dbname=reports", "-c",
		"CREATE TABLE daily (day date PRIMARY KEY, visits int); INSERT INTO daily SELECT d::date, 7 FROM generate_series('2026-01-01'::date, '2026-03-31'::date, '1 day') d"}, "PGPASSWORD=db-pw-123456")
	want := te.psql(ctx, t, src, "db-pw-123456", upgradeCountsPG)

	// A target without pgvector can't take the extension: the copy fails, the old database is untouched.
	plainWL, plain, _ := te.upgradeDB(ctx, t, postgres17Image, "/var/lib/postgresql/data", env)
	te.waitPG(ctx, t, plain, "db-pw-123456")
	if _, err := te.eng.ImportDatabase(ctx, state.TaskID(taskID()), copySpec(state.EnginePostgres, plainWL, swl, false), "", te.logf, nil); err == nil || !strings.Contains(err.Error(), "vector") {
		t.Fatalf("copy into a target without pgvector: %v", err)
	}
	if got := te.psql(ctx, t, src, "db-pw-123456", upgradeCountsPG); got != want {
		t.Fatalf("the failed copy changed the old database: %s, was %s", got, want)
	}

	twl, tgt, _ := te.upgradeDB(ctx, t, pgvector17Image, "/var/lib/postgresql/data", env)
	te.waitPG(ctx, t, tgt, "db-pw-123456")
	res, err := te.eng.ImportDatabase(ctx, state.TaskID(taskID()), copySpec(state.EnginePostgres, twl, swl, true), "", te.logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !res.Verified || res.Databases != 2 || res.Jobs != 2 || res.Tables != 3 || res.Rows != 20000+500+90 || !strings.HasPrefix(res.ServerVersion, "17.") || !strings.Contains(res.SourceVersion, "16.") {
		t.Fatalf("copy %+v", res)
	}
	if got := te.psql(ctx, t, tgt, "db-pw-123456", upgradeCountsPG); got != want {
		t.Fatalf("the new database has %s, the old one %s", got, want)
	}
	if got := te.psql(ctx, t, tgt, "db-pw-123456", "SELECT count(*) FROM pg_indexes WHERE indexname = 'items_embedding'"); got != "1" {
		t.Fatal("the vector index wasn't copied")
	}
	out, _ := te.exec(ctx, t, tgt, []string{"psql", "--host=127.0.0.1", "--username=app", "--dbname=reports", "-tAc", "SELECT count(*) FROM daily"}, "PGPASSWORD=db-pw-123456")
	if strings.TrimSpace(out) != "90" {
		t.Fatalf("reports.daily in the new database: %q", out)
	}
	te.noStageLeft(ctx, t)

	// The roll back: the old workload goes, a new one on the old volume finds everything as it was.
	if err := te.engine.StopContainer(ctx, src, time.Minute); err != nil {
		t.Fatal(err)
	}
	back := te.runMounted(ctx, t, state.WorkloadID(randomID("wl")), pgvector16Image, secrets(env), nil, oldMounts)
	te.waitPG(ctx, t, back, "db-pw-123456")
	if got := te.psql(ctx, t, back, "db-pw-123456", upgradeCountsPG); got != want || !strings.HasPrefix(te.psql(ctx, t, back, "db-pw-123456", "SHOW server_version"), "16.") {
		t.Fatalf("the old volume after the roll back: %s", got)
	}
}

// TestDatabaseUpgradeMySQL: MySQL 8.4 → 9.7 and MariaDB 11.8 → 12.3, one
// step each, with a second schema, a view and a trigger.
func TestDatabaseUpgradeMySQL(t *testing.T) {
	te := setupUpgrades(t)
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	defer cancel()

	const seed = "CREATE TABLE orders (id int AUTO_INCREMENT PRIMARY KEY, total decimal(10,2), note varchar(64)); " +
		"CREATE TABLE digits (i int); INSERT INTO digits VALUES (0), (1), (2), (3), (4), (5), (6), (7), (8), (9); " +
		"INSERT INTO orders (total, note) SELECT (a.i * 100 + b.i * 10 + c.i + 1) * 0.25, CONCAT('order ', a.i, b.i, c.i) FROM digits a, digits b, digits c; " +
		"INSERT INTO orders (total, note) SELECT total + 250, note FROM orders WHERE id <= 1000; INSERT INTO orders (total, note) SELECT total + 500, note FROM orders WHERE id <= 1000; " +
		"DROP TABLE digits; " +
		"CREATE TABLE audit (id int AUTO_INCREMENT PRIMARY KEY, order_id int); " +
		"CREATE TRIGGER orders_audit AFTER INSERT ON orders FOR EACH ROW INSERT INTO audit (order_id) VALUES (NEW.id); " +
		"CREATE VIEW big AS SELECT * FROM orders WHERE total > 500"
	const counts = "SELECT CONCAT((SELECT COUNT(*) FROM orders), '/', (SELECT COUNT(*) FROM big), '/', (SELECT SUM(total) FROM orders))"

	for _, c := range []struct {
		name          string
		engine        state.DatabaseEngine
		from, to, ver string
		env           map[string]string
	}{
		{"mysql", state.EngineMySQL, mysqlImage, mysql97Image, "9.7.", map[string]string{"MYSQL_USER": "app", "MYSQL_PASSWORD": "db-pw-123456", "MYSQL_DATABASE": "app", "MYSQL_ROOT_PASSWORD": "root-db-pw-123456"}},
		{"mariadb", state.EngineMariaDB, mariadb118Image, mariadbImage, "12.3.", map[string]string{"MARIADB_USER": "app", "MARIADB_PASSWORD": "db-pw-123456", "MARIADB_DATABASE": "app", "MARIADB_ROOT_PASSWORD": "root-db-pw-123456", "MARIADB_AUTO_UPGRADE": "1"}},
	} {
		t.Run(c.name, func(t *testing.T) {
			cli := "mysql"
			if c.engine == state.EngineMariaDB {
				cli = "mariadb"
			}
			sql := func(id, db, q string) string {
				t.Helper()
				out, code := te.exec(ctx, t, id, []string{cli, "--protocol=tcp", "--host=127.0.0.1", "--user=root", "--database=" + db, "-N", "-B", "-e", q}, "MYSQL_PWD=root-db-pw-123456")
				if code != 0 {
					t.Fatalf("%s %q: %s", cli, q, out)
				}
				return strings.TrimSpace(out)
			}
			wait := func(id string) {
				waitExec(ctx, t, te.pitrEnv, id, []string{cli, "--protocol=tcp", "--host=127.0.0.1", "--user=app", "--database=app", "-e", "SELECT 1"}, "MYSQL_PWD=db-pw-123456")
			}
			swl, src, _ := te.upgradeDB(ctx, t, c.from, "/var/lib/mysql", c.env)
			wait(src)
			sql(src, "app", seed)
			sql(src, "app", "CREATE DATABASE shop; CREATE TABLE shop.carts (id int PRIMARY KEY); INSERT INTO shop.carts VALUES (1), (2), (3)")
			want := sql(src, "app", counts)

			twl, tgt, _ := te.upgradeDB(ctx, t, c.to, "/var/lib/mysql", c.env)
			wait(tgt)
			res, err := te.eng.ImportDatabase(ctx, state.TaskID(taskID()), copySpec(c.engine, twl, swl, false), "", te.logf, nil)
			if err != nil {
				t.Fatal(err)
			}
			if !res.Verified || res.Databases != 2 || res.Tables != 3 || res.Rows != 3000+3 || !strings.HasPrefix(res.ServerVersion, c.ver) {
				t.Fatalf("copy %+v", res)
			}
			if got := sql(tgt, "app", counts); got != want {
				t.Fatalf("the new database has %s, the old one %s", got, want)
			}
			// The trigger came along and still fires as the app's user.
			sql(tgt, "app", "INSERT INTO orders (total) VALUES (1)")
			if got := sql(tgt, "app", "SELECT COUNT(*) FROM audit"); got != "1" {
				t.Fatalf("audit after an insert: %s", got)
			}
			if got := sql(tgt, "shop", "SELECT COUNT(*) FROM carts"); got != "3" {
				t.Fatalf("shop.carts: %s", got)
			}
			te.noStageLeft(ctx, t)
		})
	}
}

func secrets(env map[string]string) map[string]secret.Secret {
	out := make(map[string]secret.Secret, len(env))
	for k, v := range env {
		out[k] = secret.Secret(v)
	}
	return out
}
