//go:build integration

package integration

import (
	"context"
	"net/http"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// The final copy of an import (D145): a large Postgres source copied with
// several jobs through a staging volume (here: any size, the dashboard
// decides by size and sets `parallel`), the fallback to one stream, and
// the maintenance page a held app's domain answers with meanwhile.

const finalCopySource = `CREATE ROLE reporting;
CREATE TABLE orders (id bigserial PRIMARY KEY, customer int NOT NULL, total numeric(10,2), note text);
INSERT INTO orders (customer, total, note) SELECT g % 97, g * 0.5, repeat('x', g % 40) FROM generate_series(1, 120000) g;
CREATE INDEX orders_customer ON orders (customer);
CREATE TABLE customers (id int PRIMARY KEY, name text);
INSERT INTO customers SELECT g, 'customer ' || g FROM generate_series(0, 96) g;
CREATE TABLE events (at timestamptz DEFAULT now(), kind text);
INSERT INTO events (kind) SELECT 'k' || (g % 5) FROM generate_series(1, 30000) g;
CREATE VIEW big_customers AS SELECT customer, sum(total) AS spent FROM orders GROUP BY customer;
CREATE FUNCTION order_count() RETURNS bigint LANGUAGE sql AS 'SELECT count(*) FROM orders';
GRANT SELECT ON orders TO reporting;
SELECT setval('orders_id_seq', 500000);`

// counts is what the test compares between source and target.
const finalCopyCounts = `SELECT (SELECT count(*) FROM orders) || '/' || (SELECT count(*) FROM customers) || '/' || (SELECT count(*) FROM events) || '/' ||
(SELECT sum(total) FROM orders) || '/' || (SELECT count(*) FROM big_customers) || '/' || order_count() || '/' || (SELECT last_value FROM orders_id_seq)`

func TestParallelPostgresCopy(t *testing.T) {
	stageFree := int64(1 << 40)
	te := setupTransfersWith(t, func(o *backup.Options) {
		o.ImportJobs = 3
		o.StageFree = func() (int64, bool) { return stageFree, true }
	})
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Minute)
	defer cancel()

	_, src := te.db(ctx, t, postgres16Image, pgEnv("src-pw-123456"))
	te.waitPG(ctx, t, src, "src-pw-123456")
	te.psql(ctx, t, src, "src-pw-123456", finalCopySource)
	want := te.psql(ctx, t, src, "src-pw-123456", finalCopyCounts)

	twl, tgt := te.db(ctx, t, postgres17Image, pgEnv("tgt-pw-654321"))
	te.waitPG(ctx, t, tgt, "tgt-pw-654321")
	te.psql(ctx, t, tgt, "tgt-pw-654321", "CREATE TABLE leftover (x int)")

	url := "postgres://app:src-pw-123456@" + te.ip(ctx, t, src) + ":5432/app?sslmode=disable"
	urlSource := &state.DbImportSource{Kind: state.SourceURL, URL: &state.Sealed{}}

	// The reach step reports the source's size: the dashboard decides with it.
	in, err := te.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EnginePostgres, Workload: twl, Source: urlSource}, url)
	if err != nil || in.SourceBytes < 1<<20 {
		t.Fatalf("inspection %+v %v", in, err)
	}

	// Parallel: three jobs within the throwaway's two CPUs (two per CPU, capped at the server's three).
	spec := func() *state.DbImportSpec {
		return &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Workload: twl, Source: urlSource, Replace: true, Parallel: true}
	}
	res, err := te.eng.ImportDatabase(ctx, state.TaskID(taskID()), withResources(spec(), 2), secret.Secret(url), te.logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Jobs != 3 || res.Tables != 3 || res.ReadBytes == 0 || res.Rows < 100000 {
		t.Fatalf("parallel copy %+v", res)
	}
	if got := te.psql(ctx, t, tgt, "tgt-pw-654321", finalCopyCounts); got != want {
		t.Fatalf("parallel copy brought %s, the source has %s", got, want)
	}
	if te.psql(ctx, t, tgt, "tgt-pw-654321", "SELECT count(*) FROM pg_tables WHERE tablename = 'leftover'") != "0" {
		t.Fatal("replace kept the old table")
	}
	// Owners and grants of the old server are left out, like the single stream.
	if owner := te.psql(ctx, t, tgt, "tgt-pw-654321", "SELECT tableowner FROM pg_tables WHERE tablename = 'orders'"); owner != "app" {
		t.Fatalf("orders owned by %q", owner)
	}
	if !strings.Contains(strings.Join(res.Warnings, "\n"), "Ownership and privileges") {
		t.Fatalf("warnings %v", res.Warnings)
	}
	te.noStageLeft(ctx, t)

	// Not enough room for the staging volume: one stream, same data.
	te.psql(ctx, t, src, "src-pw-123456", "INSERT INTO customers VALUES (1000, 'late')")
	want = te.psql(ctx, t, src, "src-pw-123456", finalCopyCounts)
	stageFree = 1 << 20
	res, err = te.importDB(ctx, taskID(), spec(), url)
	if err != nil {
		t.Fatal(err)
	}
	if res.Jobs != 0 || !strings.Contains(strings.Join(res.Warnings, "\n"), "Copied in one stream") {
		t.Fatalf("fallback %+v", res)
	}
	if got := te.psql(ctx, t, tgt, "tgt-pw-654321", finalCopyCounts); got != want {
		t.Fatalf("one stream brought %s, the source has %s", got, want)
	}
	te.noStageLeft(ctx, t)
}

func withResources(s *state.DbImportSpec, cpus float64) *state.DbImportSpec {
	s.Resources = importResources
	s.Resources.CPUs = cpus
	return s
}

// noStageLeft: neither a staging volume nor an import throwaway is left.
func (te *transferEnv) noStageLeft(ctx context.Context, t *testing.T) {
	t.Helper()
	vols, err := te.engine.ListVolumes(ctx)
	if err != nil {
		t.Fatal(err)
	}
	for _, v := range vols {
		if v.Labels[names.LabelHelper] == "import-stage" {
			t.Fatalf("staging volume %s left", v.Name)
		}
	}
	cs, err := te.engine.ListContainers(ctx, map[string]string{names.LabelHelper: names.HelperImport})
	if err != nil || len(cs) != 0 {
		t.Fatalf("throwaways left: %v %v", cs, err)
	}
}

// TestMaintenanceDuringHeldCopy: while Copy latest data holds an app, its
// route answers with the maintenance page (503, Retry-After, refreshing);
// when the copy ended the app is routed again.
func TestMaintenanceDuringHeldCopy(t *testing.T) {
	e := lifecycleEnv(t, nil)
	httpd := []string{"httpd", "-f", "-p", "8080", "-h", "/"}
	a := e.busyboxWorkload(t, state.WorkloadID(randomID("wl")), busyboxImage, httpd, true)
	watchUntil(t, e, e.lifecycleState(t, 1, "routed", a), 3*time.Minute, func() bool {
		_, _, ing := e.rec.Snapshot()
		return status(e.rec, a.ID).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})
	waitRoute(t, http.StatusNotFound, "The requested URL was not found")

	// Held: the workload is left out and the route is in maintenance.
	held := e.lifecycleState(t, 2, "maintenance")
	watchUntil(t, e, held, time.Minute, func() bool { return status(e.rec, a.ID).Phase == state.PhaseRemoved })
	waitRoute(t, http.StatusServiceUnavailable, "this site is being updated")
	code, hdr, body, err := get(t, lifecycleTLS, "https://"+lifecycleHost+"/", lifecycleHost)
	if err != nil || code != http.StatusServiceUnavailable || hdr.Get("Retry-After") != "30" || hdr.Get("Cache-Control") != "no-store" {
		t.Fatalf("maintenance answer %d %v %q %v", code, hdr, body, err)
	}

	// The copy ended: the app starts again and is routed.
	b := e.busyboxWorkload(t, state.WorkloadID(randomID("wl")), busyboxImage, httpd, true)
	watchUntil(t, e, e.lifecycleState(t, 3, "routed", b), 2*time.Minute, func() bool { return status(e.rec, b.ID).Phase == state.PhaseHealthy })
	watchUntil(t, e, e.lifecycleState(t, 3, "routed", b), time.Minute, func() bool { return true })
	waitRoute(t, http.StatusNotFound, "The requested URL was not found")
}
