package dbmaint

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const wl = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9MA")

type call struct {
	argv, env []string
	script    string
}

// fakePG answers psql and df like a container with one large table.
type fakePG struct {
	mu     sync.Mutex
	calls  []call
	cat    catalog
	freeKB string
	noDF   bool
	// vacuum runs instead of the VACUUM statement.
	vacuum func(ctx context.Context) (docker.ExecResult, error)
}

func (f *fakePG) ListContainers(context.Context, map[string]string) ([]docker.Container, error) {
	return []docker.Container{{ID: "c1", State: "running", Labels: map[string]string{names.LabelManaged: "true", names.LabelWorkload: string(wl)}}}, nil
}

func (f *fakePG) ExecStream(ctx context.Context, _ string, o docker.ExecOptions) (docker.ExecResult, error) {
	script := ""
	if o.Stdin != nil {
		b, _ := io.ReadAll(o.Stdin)
		script = string(b)
	}
	f.mu.Lock()
	f.calls = append(f.calls, call{o.Argv, o.Env, script})
	free, noDF := f.freeKB, f.noDF
	f.mu.Unlock()
	switch {
	case o.Argv[0] == "df":
		if noDF || strings.HasSuffix(o.Argv[3], "/docker") {
			return docker.ExecResult{ExitCode: 1}, nil // closed to nobody
		}
		_, _ = io.WriteString(o.Stdout, "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 104857600 1 "+free+" 1% /var/lib/postgresql\n")
	case script == inspectSQL:
		_ = json.NewEncoder(o.Stdout).Encode(f.cat)
	case strings.HasPrefix(script, "SHOW data_directory"):
		_, _ = io.WriteString(o.Stdout, f.cat.DataDir+"\n")
	case strings.HasPrefix(script, "VACUUM"):
		if f.vacuum != nil {
			return f.vacuum(ctx)
		}
	case strings.Contains(script, "pg_terminate_backend"):
		_, _ = io.WriteString(o.Stdout, "0\n")
	}
	return docker.ExecResult{}, nil
}

func (f *fakePG) scripts(prefix string) []call {
	f.mu.Lock()
	defer f.mu.Unlock()
	return slices.DeleteFunc(slices.Clone(f.calls), func(c call) bool { return !strings.Contains(c.script, prefix) })
}

func newFake() *fakePG {
	w := 100.0
	return &fakePG{freeKB: "52428800", cat: catalog{Version: 170004, DatabaseBytes: 11 * gb, DataDir: "/var/lib/postgresql/18/docker", WalLevel: "replica", MaxWalBytes: gb, TableCount: 2,
		Tables: []table{
			{Schema: "public", Name: `odd'name`, TotalBytes: 10 * mb, HeapBytes: 10 * mb},
			{Schema: "public", Name: "events", TotalBytes: 10 * gb, HeapBytes: 8 * gb, IndexBytes: 2 * gb, LiveRows: 1e6, DeadRows: 7e7, RowBytes: &w},
		}}}
}

func do(ctx context.Context, t *testing.T, f *fakePG, spec state.DbMaintenanceSpec) (*state.DbMaintenanceResult, error) {
	t.Helper()
	spec.Workload, spec.Engine = wl, state.EnginePostgres
	h := Handler(Options{Docker: f, Watch: 5 * time.Millisecond, Env: func(state.WorkloadID) (map[string]secret.Secret, error) {
		return map[string]secret.Secret{"POSTGRES_USER": "app", "POSTGRES_PASSWORD": "s3cret-pw"}, nil
	}})
	res, err := h(ctx, state.Task{Spec: &spec})
	for _, c := range f.calls {
		if strings.Contains(strings.Join(c.argv, " ")+c.script, "s3cret-pw") {
			t.Fatal("password outside the environment")
		}
	}
	return res.DbMaintenance, err
}

func events() *state.TableRef { return &state.TableRef{Schema: "public", Name: "events"} }

func refusal(t *testing.T, err error) state.DBMaintenanceRefusal {
	t.Helper()
	var r *Refusal
	if !errors.As(err, &r) {
		t.Fatalf("not a refusal: %v", err)
	}
	return r.Reason
}

func TestInspect(t *testing.T) {
	f := newFake()
	res, err := do(t.Context(), t, f, state.DbMaintenanceSpec{Action: state.DBInspect})
	if err != nil {
		t.Fatal(err)
	}
	e := res.Tables[0]
	if e.Name != "events" || e.ReclaimableBytes == nil || *e.ReclaimableBytes < 9*gb || res.FreeBytes == nil || *res.FreeBytes != 50*gb || res.TableCount != 2 {
		t.Fatalf("%+v", res)
	}
	if res.Tables[1].ReclaimableBytes != nil {
		t.Error("an estimate without statistics")
	}
	if len(f.scripts("VACUUM")) != 0 {
		t.Error("inspect cleaned")
	}
}

func TestVacuum(t *testing.T) {
	f := newFake()
	if _, err := do(t.Context(), t, f, state.DbMaintenanceSpec{Action: state.DBVacuum}); err != nil {
		t.Fatal(err)
	}
	if v := f.scripts("VACUUM"); len(v) != 1 || v[0].script != "VACUUM (ANALYZE);\n" {
		t.Fatalf("%+v", v)
	}
	// The name only selects a catalog row; SQL carries the catalog's, quoted.
	f = newFake()
	if _, err := do(t.Context(), t, f, state.DbMaintenanceSpec{Action: state.DBVacuum, Table: &state.TableRef{Name: "odd'name"}}); err != nil {
		t.Fatal(err)
	}
	if v := f.scripts("VACUUM"); len(v) != 1 || v[0].script != `VACUUM (ANALYZE) "public"."odd'name";`+"\n" {
		t.Fatalf("%+v", v)
	}
	f = newFake()
	_, err := do(t.Context(), t, f, state.DbMaintenanceSpec{Action: state.DBVacuum, Table: &state.TableRef{Name: "events; DROP TABLE x"}})
	if refusal(t, err) != state.DBRefusedTableMissing || len(f.scripts("VACUUM")) != 0 {
		t.Fatalf("%v", err)
	}
}

func TestVacuumFull(t *testing.T) {
	f := newFake()
	f.vacuum = func(context.Context) (docker.ExecResult, error) {
		f.cat.Tables[1].TotalBytes = gb
		return docker.ExecResult{}, nil
	}
	res, err := do(t.Context(), t, f, state.DbMaintenanceSpec{Action: state.DBVacuumFull, Table: events()})
	if err != nil {
		t.Fatal(err)
	}
	v := f.scripts("VACUUM")
	if len(v) != 1 || v[0].script != `VACUUM (FULL, ANALYZE) "public"."events";`+"\n" ||
		!slices.ContainsFunc(v[0].env, func(e string) bool {
			return strings.Contains(e, "max_parallel_maintenance_workers=0") && strings.Contains(e, "lock_timeout=10000")
		}) {
		t.Fatalf("%+v", v)
	}
	if res.BeforeBytes == nil || *res.BeforeBytes != 10*gb || res.AfterBytes == nil || *res.AfterBytes != gb || res.NeededBytes == nil || *res.NeededBytes > 3*gb {
		t.Fatalf("%+v", res)
	}
}

func TestVacuumFullRefusals(t *testing.T) {
	full := state.DbMaintenanceSpec{Action: state.DBVacuumFull, Table: events()}

	f := newFake()
	f.freeKB = "102400"
	res, err := do(t.Context(), t, f, full)
	if refusal(t, err) != state.DBRefusedNoSpace || res.NeededBytes == nil || *res.FreeBytes != 100*mb || len(f.scripts("VACUUM")) != 0 {
		t.Fatalf("%v %+v", err, res)
	}
	f = newFake()
	f.noDF = true
	if _, err = do(t.Context(), t, f, full); refusal(t, err) != state.DBRefusedFreeUnknown || len(f.scripts("VACUUM")) != 0 {
		t.Fatal(err)
	}
	f = newFake()
	f.cat.Running = 1
	if _, err = do(t.Context(), t, f, full); refusal(t, err) != state.DBRefusedBusy {
		t.Fatal(err)
	}
	f = newFake()
	f.vacuum = func(context.Context) (docker.ExecResult, error) {
		return docker.ExecResult{ExitCode: 3, Stderr: "ERROR:  canceling statement due to lock timeout"}, nil
	}
	if _, err = do(t.Context(), t, f, full); refusal(t, err) != state.DBRefusedLocked {
		t.Fatal(err)
	}
	// Space runs low while it runs: the backend is ended.
	f = newFake()
	f.vacuum = func(ctx context.Context) (docker.ExecResult, error) {
		f.mu.Lock()
		f.freeKB = "1024"
		f.mu.Unlock()
		<-ctx.Done()
		return docker.ExecResult{}, ctx.Err()
	}
	if _, err = do(t.Context(), t, f, full); refusal(t, err) != state.DBRefusedSpaceRanOut || len(f.scripts("pg_terminate_backend")) == 0 {
		t.Fatal(err)
	}
}

func TestCancelEndsTheBackend(t *testing.T) {
	f := newFake()
	ctx, cancel := context.WithCancel(t.Context())
	f.vacuum = func(ctx context.Context) (docker.ExecResult, error) {
		cancel()
		<-ctx.Done()
		return docker.ExecResult{}, ctx.Err()
	}
	_, err := do(ctx, t, f, state.DbMaintenanceSpec{Action: state.DBVacuumFull, Table: events()})
	if !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
	stops := f.scripts("pg_terminate_backend")
	if len(stops) == 0 || !slices.ContainsFunc(stops[0].argv, func(a string) bool { return strings.HasPrefix(a, "lr_app="+appPrefix+"-") }) {
		t.Fatalf("%+v", stops)
	}
}

// The reserve stays above the floor at which a running rewrite is stopped.
// After VACUUM the indexes keep their size: what they hold for the rows left
// comes from their key width, not from the table's shrinking.
func TestIndexBloatCounts(t *testing.T) {
	row, key := 150.0, 8.0
	bloated := table{TotalBytes: 190 * mb, HeapBytes: 30 * mb, IndexBytes: 160 * mb, LiveRows: 200_000, RowBytes: &row, Indexes: []index{{Bytes: 160 * mb, KeyBytes: &key}}}
	if r := bloated.reclaimable(); r == nil || *r < 150*mb || *r > 160*mb {
		t.Fatalf("%v", *r)
	}
	bloated.Indexes[0].KeyBytes = nil
	if r := bloated.reclaimable(); r == nil || *r > 10*mb {
		t.Fatalf("an unknown index is taken to match the table: %v", *r)
	}
}

func TestNeedCoversTheFloor(t *testing.T) {
	disk := 500 * gb
	c := newFake().cat
	small := table{TotalBytes: mb}
	if n := c.need(&small, &disk); n <= reserve(&disk)/2 {
		t.Errorf("need %d under the floor", n)
	}
	// Without statistics the whole table counts, twice while WAL is kept.
	big := table{TotalBytes: 10 * gb, HeapBytes: 10 * gb}
	c.WalKept = true
	if n := c.need(&big, nil); n != 20*gb+512*mb {
		t.Errorf("need %d", n)
	}
}
