package state

import (
	"strings"
	"testing"
)

func TestDbImportSpecWorkloadSource(t *testing.T) {
	res := Resources{CPUs: 1, MemoryMB: 512, Pids: 256}
	const target, old = WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7"), WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8")
	sealed := &Sealed{Sealed: SealedBox(strings.Repeat("A", 96))}
	spec := func(mode DataImportMode, engine DatabaseEngine, src *DbImportSource) *DbImportSpec {
		return &DbImportSpec{Mode: mode, Engine: engine, Workload: target, Source: src, Replace: true, Resources: res}
	}
	workload := &DbImportSource{Kind: SourceWorkload, Workload: old}
	cases := map[string]struct {
		spec *DbImportSpec
		ok   bool
	}{
		"postgres copy":       {spec(ImportRun, EnginePostgres, workload), true},
		"mysql copy":          {spec(ImportRun, EngineMySQL, workload), true},
		"mariadb copy":        {spec(ImportRun, EngineMariaDB, workload), true},
		"parallel postgres":   {func() *DbImportSpec { s := spec(ImportRun, EnginePostgres, workload); s.Parallel = true; return s }(), true},
		"mongodb":             {spec(ImportRun, EngineMongoDB, workload), false},
		"valkey":              {spec(ImportRun, EngineValkey, workload), false},
		"inspection":          {spec(ImportInspect, EnginePostgres, workload), false},
		"itself":              {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceWorkload, Workload: target}), false},
		"without a workload":  {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceWorkload}), false},
		"bad workload id":     {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceWorkload, Workload: "postgres"}), false},
		"with a url":          {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceWorkload, Workload: old, URL: sealed}), false},
		"url with a workload": {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceURL, URL: sealed, Workload: old}), false},
		"named target database": {func() *DbImportSpec {
			s := spec(ImportRun, EnginePostgres, workload)
			s.TargetDatabase = "app2"
			return s
		}(), false},
		"with a profile": {func() *DbImportSpec {
			s := spec(ImportRun, EnginePostgres, workload)
			s.Profile = ProfileSupabase
			return s
		}(), false},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			if err := c.spec.Validate(); (err == nil) != c.ok {
				t.Fatalf("Validate() = %v, want ok=%v", err, c.ok)
			}
		})
	}
}
