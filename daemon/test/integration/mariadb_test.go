//go:build integration

package integration

import (
	"bytes"
	"context"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// mariadbImage is the dashboard's default MariaDB (config
// launchroom.database_engines, D135).
const mariadbImage = "docker.io/library/mariadb@sha256:627879448e584e4483ca080e2278c504e222324a745185b4e313a4e9a5ae3bba" // 12.3.4

// mariaEnv is the env the dashboard's MariaDB driver sets.
func mariaEnv(pw string) map[string]secret.Secret {
	return map[string]secret.Secret{
		"MARIADB_USER": "app", "MARIADB_PASSWORD": secret.Secret(pw), "MARIADB_DATABASE": "app",
		"MARIADB_ROOT_PASSWORD": secret.Secret("root-" + pw), "MARIADB_AUTO_UPGRADE": "1",
	}
}

func (te *transferEnv) mariadb(ctx context.Context, t *testing.T, id, user, pw, sql string) string {
	t.Helper()
	out, code := te.exec(ctx, t, id, []string{"mariadb", "--protocol=tcp", "--host=127.0.0.1", "--user=" + user, "--database=app", "-N", "-B", "-e", sql}, "MYSQL_PWD="+pw)
	if code != 0 {
		t.Fatalf("mariadb %q: %s", sql, out)
	}
	return strings.TrimSpace(out)
}

func (te *transferEnv) waitMariaDB(ctx context.Context, t *testing.T, id, pw string) {
	t.Helper()
	waitExec(ctx, t, te.pitrEnv, id, []string{"mariadb", "--protocol=tcp", "--host=127.0.0.1", "--user=app", "--database=app", "-e", "SELECT 1"}, "MYSQL_PWD="+pw)
}

// addedLater is a deployment after the backup, leftLater what is left of it
// (and the events that came back).
const (
	addedLater = "DELETE FROM orders; DROP EVENT nightly; CREATE TABLE `new``name` (id INT PRIMARY KEY); " +
		"CREATE TABLE child (id INT, FOREIGN KEY (id) REFERENCES `new``name` (id)); CREATE VIEW later AS SELECT * FROM child"
	leftLater = "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'app' AND table_name NOT IN ('orders', 'big')), " +
		"(SELECT COUNT(*) FROM information_schema.events WHERE event_schema = 'app')"
)

// mariaDB11Dump is what mariadb-dump of a MariaDB 11.8 server writes, with
// tables in MariaDB's own utf8mb4_uca1400_ai_ci collation (MySQL has none).
const mariaDB11Dump = "/*M!999999\\- enable the sandbox mode */ \n" +
	"-- MariaDB dump 10.19-11.8.2-MariaDB, for debian-linux-gnu (x86_64)\n--\n" +
	"-- Host: localhost    Database: wiki\n-- ------------------------------------------------------\n" +
	"-- Server version\t11.8.2-MariaDB-ubu2404\n\n" +
	"/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!40101 SET NAMES utf8mb4 */;\n" +
	"/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n\n" +
	"DROP TABLE IF EXISTS `pages`;\n" +
	"CREATE TABLE `pages` (\n  `id` int(11) NOT NULL AUTO_INCREMENT,\n  `title` varchar(255) NOT NULL,\n  PRIMARY KEY (`id`)\n" +
	") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;\n\n" +
	"LOCK TABLES `pages` WRITE;\n/*!40000 ALTER TABLE `pages` DISABLE KEYS */;\n" +
	"INSERT INTO `pages` VALUES\n(1,'Straße'),\n(2,'Home'),\n(3,'Über uns');\n" +
	"/*!40000 ALTER TABLE `pages` ENABLE KEYS */;\nUNLOCK TABLES;\n" +
	"/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n" +
	"/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;\n\n-- Dump completed on 2026-12-01 10:00:00\n"

// mysqlDumpHeader is the start of a mysqldump of a MySQL 8.4 server.
const mysqlDumpHeader = "-- MySQL dump 10.13  Distrib 8.4.3, for Linux (x86_64)\n--\n-- Host: localhost    Database: app\n" +
	"-- ------------------------------------------------------\n-- Server version\t8.4.3\n\n" +
	"CREATE TABLE `t` (`id` int NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;\n"

// TestMariaDB (D135): a managed MariaDB with the driver's env is backed up,
// restored in place and verified; takes a MariaDB 11 dump with
// utf8mb4_uca1400_ai_ci tables (D55), an import by mariadb:// URL, a
// remote dump into another logical database (targetDatabase, granted to
// the service's user) and exports that import again. MySQL data never goes
// into it, and its data never goes into MySQL when it uses MariaDB-only
// collations or comes from its snapshots.
func TestMariaDB(t *testing.T) {
	files := newFileServer(t)
	te := setupTransfers(t, files.remote())
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Minute)
	defer cancel()

	swl, src := te.db(ctx, t, mariadbImage, mariaEnv("src-pw-123456"))
	twl, tgt := te.db(ctx, t, mariadbImage, mariaEnv("tgt-pw-654321"))
	te.waitMariaDB(ctx, t, src, "src-pw-123456")
	te.waitMariaDB(ctx, t, tgt, "tgt-pw-654321")
	te.mariadb(ctx, t, src, "root", "root-src-pw-123456", "CREATE TABLE app.orders (id INT PRIMARY KEY, total INT); INSERT INTO app.orders VALUES (1, 10), (2, 20); "+
		"CREATE DEFINER=`root`@`%` SQL SECURITY DEFINER VIEW app.big AS SELECT * FROM app.orders WHERE total > 15; CREATE EVENT app.nightly ON SCHEDULE EVERY 1 DAY DO DELETE FROM app.orders WHERE total < 0")

	// Backup, in-place restore, verification.
	b, err := te.eng.Backup(ctx, &state.BackupSpec{Kind: state.BackupDatabase, Target: state.BackupTarget{Engine: state.EngineMariaDB, Workload: swl},
		Destination: te.dest, Tags: []state.BackupTag{"kind:database"}}, te.creds, te.logf)
	if err != nil {
		t.Fatal(err)
	}
	te.mariadb(ctx, t, src, "app", "src-pw-123456", addedLater)
	if _, err := te.eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: te.dest,
		Target: state.BackupTarget{Engine: state.EngineMariaDB, Workload: swl}, Mode: state.RestoreInPlace}, te.creds, te.logf); err != nil {
		t.Fatal(err)
	}
	if got := te.mariadb(ctx, t, src, "app", "src-pw-123456", "SELECT id FROM big"); got != "2" {
		t.Fatalf("after the in-place restore: %q", got)
	}
	if got := te.mariadb(ctx, t, src, "app", "src-pw-123456", leftLater); got != "0\t1" {
		t.Fatalf("tables from after the backup, events: %q", got)
	}
	vres, err := te.eng.Verify(ctx, &state.VerifyRestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: te.dest, Engine: state.EngineMariaDB,
		Image: mariadbImage, DataPath: "/var/lib/mysql", Resources: state.Resources{CPUs: 1, MemoryMB: 1024, Pids: 512}}, te.creds, te.logf)
	if err != nil {
		t.Fatal(err)
	}
	if !vres.Passed || vres.Tables != 1 {
		t.Fatalf("mariadb verification %+v", vres)
	}

	// A MariaDB 11 dump with uca1400 collations (D55).
	res, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMariaDB, Workload: twl,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: ptrRef(te.fake.upload(gzipped([]byte(mariaDB11Dump))))}}, "")
	if err != nil {
		t.Fatal(err)
	}
	if res.Format != state.FormatMySQLSQL || res.SourceVersion != "MariaDB 11.8.2" || len(res.Warnings) != 0 ||
		te.mariadb(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT title FROM pages WHERE title = 'strasse'") != "Straße" ||
		te.mariadb(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT table_collation FROM information_schema.tables WHERE table_schema = 'app' AND table_name = 'pages'") != "utf8mb4_uca1400_ai_ci" {
		t.Fatalf("mariadb 11 dump import %+v", res)
	}

	// By mariadb:// URL, replacing it.
	url := "mariadb://app:src-pw-123456@" + te.ip(ctx, t, src) + ":3306/app"
	res, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMariaDB, Workload: twl, Replace: true,
		Source: &state.DbImportSource{Kind: state.SourceURL, URL: &state.Sealed{}}}, url)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(res.SourceVersion, "MariaDB 12.3") || te.mariadb(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT SUM(total) FROM orders") != "30" {
		t.Fatalf("url import %+v", res)
	}

	// Another logical database from a remote dump (targetDatabase).
	wiki := files.put("backups/wiki.sql.gz", gzipped([]byte(mariaDB11Dump)))
	if _, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMariaDB, Workload: twl, Source: remoteSource(1 << 30), TargetDatabase: "wiki"}, wiki); err != nil {
		t.Fatal(err)
	}
	if te.mariadb(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT COUNT(*) FROM wiki.pages") != "3" ||
		te.mariadb(ctx, t, tgt, "app", "tgt-pw-654321", "SELECT COUNT(*) FROM app.orders") != "2" {
		t.Fatal("the named database isn't readable by the service's user, or app changed")
	}

	// Export (gzipped mariadb-dump SQL) and import into a fresh MariaDB.
	target := state.TransferTarget{ID: te.fake.id(), ChunkBytes: transferChunk}
	eres, err := te.eng.ExportDatabase(ctx, &state.DbExportSpec{Engine: state.EngineMariaDB, Workload: twl, Transfer: target}, backup.Credentials{}, te.logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	export := te.fake.exported(t, target.ID, eres)
	if eres.Format != state.FormatMySQLSQL || !bytes.HasPrefix(export, []byte{0x1f, 0x8b}) {
		t.Fatalf("export %+v", eres)
	}
	fwl, fresh := te.db(ctx, t, mariadbImage, mariaEnv("new-pw-333333"))
	te.waitMariaDB(ctx, t, fresh, "new-pw-333333")
	if _, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMariaDB, Workload: fwl,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: ptrRef(te.fake.upload(export))}}, ""); err != nil {
		t.Fatal(err)
	}
	if te.mariadb(ctx, t, fresh, "app", "new-pw-333333", "SELECT id FROM big") != "2" {
		t.Fatal("the exported dump didn't import into a fresh MariaDB")
	}

	// MySQL data never goes into MariaDB.
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMariaDB, Workload: fwl, Replace: true,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: ptrRef(te.fake.upload([]byte(mysqlDumpHeader)))}}, "")
	if err == nil || !strings.Contains(err.Error(), "comes from MySQL 8.4.3, but app is MariaDB") {
		t.Fatalf("mysql dump into mariadb: %v", err)
	}
	if te.mariadb(ctx, t, fresh, "app", "new-pw-333333", "SELECT id FROM big") != "2" {
		t.Fatal("a refused import changed the database")
	}

	// MariaDB-only data never goes into MySQL: dumps with uca1400, snapshots.
	mwl, my := te.db(ctx, t, mysqlImage, myEnv("my-pw-555555"))
	te.waitMySQL(ctx, t, my, "my-pw-555555")
	_, err = te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMySQL, Workload: mwl,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: ptrRef(te.fake.upload([]byte(mariaDB11Dump)))}}, "")
	if err == nil || !strings.Contains(err.Error(), "collations MySQL doesn't have") {
		t.Fatalf("mariadb dump into mysql: %v", err)
	}
	_, err = te.eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: te.dest,
		Target: state.BackupTarget{Engine: state.EngineMySQL, Workload: mwl}, Mode: state.RestoreInPlace}, te.creds, te.logf)
	if err == nil || !strings.Contains(err.Error(), "backup is of a MariaDB database, but the target is MySQL") {
		t.Fatalf("mariadb snapshot into mysql: %v", err)
	}
	assertNoImportLeftovers(ctx, t, te)
}

// TestMySQLRestoreRootView (D135): a MySQL backup holding a view root
// created (DEFINER=`root`@`%`) restores in place and verifies; before,
// the restore ran as the service's user and failed with ERROR 1227
// (SYSTEM_USER).
func TestMySQLRestoreRootView(t *testing.T) {
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Minute)
	defer cancel()

	t.Run("8.4", func(t *testing.T) { mysqlRestoreRootView(ctx, t, te, mysqlImage) })
	// GTIDs are on by default (D194).
	t.Run("9.7", func(t *testing.T) { mysqlRestoreRootView(ctx, t, te, mysql97Image) })
}

func mysqlRestoreRootView(ctx context.Context, t *testing.T, te *transferEnv, image string) {
	t.Helper()
	wl, id := te.db(ctx, t, image, myEnv("src-pw-123456"))
	te.waitMySQL(ctx, t, id, "src-pw-123456")
	te.mysql(ctx, t, id, "root", "root-src-pw-123456", "CREATE TABLE app.orders (id INT PRIMARY KEY, total INT); INSERT INTO app.orders VALUES (1, 10), (2, 20); "+
		"CREATE DEFINER=`root`@`%` SQL SECURITY DEFINER VIEW app.big AS SELECT * FROM app.orders WHERE total > 15; CREATE EVENT app.nightly ON SCHEDULE EVERY 1 DAY DO DELETE FROM app.orders WHERE total < 0")
	b, err := te.eng.Backup(ctx, &state.BackupSpec{Kind: state.BackupDatabase, Target: state.BackupTarget{Engine: state.EngineMySQL, Workload: wl},
		Destination: te.dest, Tags: []state.BackupTag{"kind:database"}}, te.creds, te.logf)
	if err != nil {
		t.Fatal(err)
	}
	te.mysql(ctx, t, id, "root", "root-src-pw-123456", "USE app; "+addedLater)
	if _, err := te.eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: te.dest,
		Target: state.BackupTarget{Engine: state.EngineMySQL, Workload: wl}, Mode: state.RestoreInPlace}, te.creds, te.logf); err != nil {
		t.Fatal(err)
	}
	if got := te.mysql(ctx, t, id, "app", "src-pw-123456", "SELECT id FROM big"); got != "2" {
		t.Fatalf("after the in-place restore: %q", got)
	}
	if got := te.mysql(ctx, t, id, "app", "src-pw-123456", leftLater); got != "0\t1" {
		t.Fatalf("tables from after the backup, events: %q", got)
	}
	if got := te.mysql(ctx, t, id, "root", "root-src-pw-123456", "SELECT definer FROM information_schema.views WHERE table_schema = 'app' AND table_name = 'big'"); got != "root@%" {
		t.Fatalf("definer after the restore: %q", got)
	}
	vres, err := te.eng.Verify(ctx, &state.VerifyRestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: te.dest, Engine: state.EngineMySQL,
		Image: state.ImageRef(image), DataPath: "/var/lib/mysql", Resources: state.Resources{CPUs: 1, MemoryMB: 1024, Pids: 512}}, te.creds, te.logf)
	if err != nil {
		t.Fatal(err)
	}
	if !vres.Passed || vres.Tables != 1 {
		t.Fatalf("mysql verification %+v", vres)
	}
}
