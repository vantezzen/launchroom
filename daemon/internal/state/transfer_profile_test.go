package state

import (
	"strings"
	"testing"
)

func TestDbImportSpecProfile(t *testing.T) {
	sealed := &Sealed{Sealed: SealedBox(strings.Repeat("A", 96))}
	res := Resources{CPUs: 1, MemoryMB: 512, Pids: 256}
	url := &DbImportSource{Kind: SourceURL, URL: sealed}
	spec := func(mode DataImportMode, engine DatabaseEngine, src *DbImportSource, target DatabaseIdent, profile DbImportProfile) *DbImportSpec {
		return &DbImportSpec{Mode: mode, Engine: engine, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7", Source: src, TargetDatabase: target, Profile: profile, Resources: res, Replace: mode == ImportRun}
	}
	cases := map[string]struct {
		spec *DbImportSpec
		ok   bool
	}{
		"supabase import from a url":   {spec(ImportRun, EnginePostgres, url, "", ProfileSupabase), true},
		"supabase inspection of a url": {spec(ImportInspect, EnginePostgres, url, "", ProfileSupabase), true},
		"supabase target inspection":   {spec(ImportInspect, EnginePostgres, nil, "", ProfileSupabase), true},
		"unknown profile":              {spec(ImportRun, EnginePostgres, url, "firebase", ""), true},
		"another unknown profile":      {spec(ImportRun, EnginePostgres, url, "", "firebase"), false},
		"supabase into mysql":          {spec(ImportRun, EngineMySQL, url, "", ProfileSupabase), false},
		"supabase with a target db":    {spec(ImportRun, EnginePostgres, url, "app2", ProfileSupabase), false},
		"supabase from a file":         {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceFile, File: &TransferRef{ID: "dtr_01J9Z8X7W6V5T4S3R2Q1P0N9N7", SizeBytes: 10, ChunkBytes: 1 << 20, Chunks: 1, SHA256: SHA256Hex(strings.Repeat("a", 64))}}, "", ProfileSupabase), false},
		"supabase from a remote file":  {spec(ImportRun, EnginePostgres, &DbImportSource{Kind: SourceRemoteFile, URL: sealed, MaxBytes: 1}, "", ProfileSupabase), false},
	}
	// "unknown profile" above sets the target "firebase", a valid database name, without a profile.
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			if err := c.spec.Validate(); (err == nil) != c.ok {
				t.Fatalf("Validate() = %v, want ok=%v", err, c.ok)
			}
		})
	}
}
