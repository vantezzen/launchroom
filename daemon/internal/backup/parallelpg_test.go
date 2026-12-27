package backup

import (
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

func TestParallelJobs(t *testing.T) {
	src := &sourceConn{}
	spec := func(mut func(*state.DbImportSpec)) *state.DbImportSpec {
		s := &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EnginePostgres, Parallel: true, Resources: state.Resources{CPUs: 4}}
		if mut != nil {
			mut(s)
		}
		return s
	}
	cases := []struct {
		name       string
		configured int
		spec       *state.DbImportSpec
		src        *sourceConn
		want       int
	}{
		{"configured jobs", 4, spec(nil), src, 4},
		{"capped by the protocol", 16, spec(func(s *state.DbImportSpec) { s.Resources.CPUs = 8 }), src, state.MaxImportJobs},
		{"two per CPU of the throwaway", 4, spec(func(s *state.DbImportSpec) { s.Resources.CPUs = 1 }), src, 2},
		{"half a CPU is one stream", 4, spec(func(s *state.DbImportSpec) { s.Resources.CPUs = 0.5 }), src, 0},
		{"one job configured", 1, spec(nil), src, 0},
		{"not asked for", 4, spec(func(s *state.DbImportSpec) { s.Parallel = false }), src, 0},
		{"a file", 4, spec(nil), nil, 0},
		{"mysql", 4, spec(func(s *state.DbImportSpec) { s.Engine = state.EngineMySQL }), src, 0},
		{"supabase", 4, spec(func(s *state.DbImportSpec) { s.Profile = state.ProfileSupabase }), src, 0},
	}
	for _, c := range cases {
		e := New(Options{ImportJobs: c.configured})
		if got := e.parallelJobs(c.spec, c.src); got != c.want {
			t.Errorf("%s: %d jobs, want %d", c.name, got, c.want)
		}
	}
}

func TestStageRoom(t *testing.T) {
	free := int64(5 << 30)
	e := New(Options{StageFree: func() (int64, bool) { return free, true }})
	if why := e.stageRoom("", 2<<30); why != "" {
		t.Errorf("2 GiB in 5 GiB free refused: %s", why)
	}
	if why := e.stageRoom("", free-transfer.DiskMargin+1); !strings.Contains(why, "must stay free") {
		t.Errorf("a dump that leaves less than the margin: %q", why)
	}
	unknown := New(Options{StageFree: func() (int64, bool) { return 0, false }})
	if why := unknown.stageRoom("", 100<<30); why != "" {
		t.Errorf("unknown free space refused: %s", why)
	}
}

func TestRestoreLines(t *testing.T) {
	var ticks []int64
	r := &restoreLines{tick: func(n int64) { ticks = append(ticks, n) }}
	stderr := "pg_restore: connecting to database for restore\n" +
		"pg_restore: processing data for table \"public.orders\"\n" +
		"pg_restore: processing data for table \"public.us"
	if _, err := r.Write([]byte(stderr)); err != nil {
		t.Fatal(err)
	}
	if _, err := r.Write([]byte("ers\"\npg_restore: error: could not execute query: ERROR:  relation \"x\" already exists\n")); err != nil {
		t.Fatal(err)
	}
	if got := r.tables.Load(); got != 2 {
		t.Errorf("tables = %d, want 2", got)
	}
	if len(ticks) != 1 {
		t.Errorf("ticks = %v, want one (throttled)", ticks)
	}
	if !strings.Contains(r.errorText(), "already exists") || strings.Contains(r.errorText(), "processing data") {
		t.Errorf("error text = %q", r.errorText())
	}
	for range maxRestoreErrorLines + 3 {
		_, _ = r.Write([]byte("pg_restore: error: again\n"))
	}
	if n := strings.Count(r.errorText(), "\n") + 1; n != maxRestoreErrorLines {
		t.Errorf("kept %d error lines, want %d", n, maxRestoreErrorLines)
	}
}
