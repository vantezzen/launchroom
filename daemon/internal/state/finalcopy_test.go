package state

import (
	"strings"
	"testing"
)

func TestDbImportSpecParallel(t *testing.T) {
	sealed := &Sealed{Sealed: SealedBox(strings.Repeat("A", 96))}
	res := Resources{CPUs: 1, MemoryMB: 512, Pids: 256}
	url := &DbImportSource{Kind: SourceURL, URL: sealed}
	remote := &DbImportSource{Kind: SourceRemoteFile, URL: sealed, MaxBytes: 1}
	spec := func(mode DataImportMode, engine DatabaseEngine, src *DbImportSource, profile DbImportProfile) *DbImportSpec {
		return &DbImportSpec{Mode: mode, Engine: engine, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7", Source: src, Profile: profile, Resources: res, Replace: mode == ImportRun, Parallel: true}
	}
	cases := map[string]struct {
		spec *DbImportSpec
		ok   bool
	}{
		"postgres from a url":    {spec(ImportRun, EnginePostgres, url, ""), true},
		"an inspection":          {spec(ImportInspect, EnginePostgres, url, ""), false},
		"mysql from a url":       {spec(ImportRun, EngineMySQL, url, ""), false},
		"a remote file":          {spec(ImportRun, EnginePostgres, remote, ""), false},
		"with the supabase path": {spec(ImportRun, EnginePostgres, url, ProfileSupabase), false},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			if err := c.spec.Validate(); (err == nil) != c.ok {
				t.Fatalf("Validate() = %v, want ok=%v", err, c.ok)
			}
		})
	}
}

func TestDataImportResultJobs(t *testing.T) {
	for jobs, ok := range map[int]bool{0: true, 4: true, MaxImportJobs: true, MaxImportJobs + 1: false, -1: false} {
		var e errs
		(&DataImportResult{Mode: ImportRun, Jobs: jobs, Rows: 10}).validate(&e)
		if (e.err() == nil) != ok {
			t.Errorf("jobs %d: %v, want ok=%v", jobs, e.err(), ok)
		}
	}
}
