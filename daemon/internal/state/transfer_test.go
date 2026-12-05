package state

import (
	"strings"
	"testing"
)

func TestDbImportSpecSources(t *testing.T) {
	sealed := &Sealed{Sealed: SealedBox(strings.Repeat("A", 96))}
	res := Resources{CPUs: 1, MemoryMB: 512, Pids: 256}
	spec := func(mode DataImportMode, src *DbImportSource, target DatabaseIdent, engine DatabaseEngine) *DbImportSpec {
		return &DbImportSpec{Mode: mode, Engine: engine, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7", Source: src, TargetDatabase: target, Resources: res}
	}
	remote := func(maxBytes int64) *DbImportSource {
		return &DbImportSource{Kind: SourceRemoteFile, URL: sealed, MaxBytes: maxBytes}
	}
	cases := map[string]struct {
		spec *DbImportSpec
		ok   bool
	}{
		"remote file import":            {spec(ImportRun, remote(1<<30), "", EnginePostgres), true},
		"remote file inspection":        {spec(ImportInspect, remote(1<<30), "", EnginePostgres), true},
		"remote file without a cap":     {spec(ImportRun, remote(0), "", EnginePostgres), false},
		"remote file over 1 TiB":        {spec(ImportRun, remote(MaxTransferBytes+1), "", EnginePostgres), false},
		"remote file without url":       {spec(ImportRun, &DbImportSource{Kind: SourceRemoteFile, MaxBytes: 1}, "", EnginePostgres), false},
		"url source with a cap":         {spec(ImportRun, &DbImportSource{Kind: SourceURL, URL: sealed, MaxBytes: 1}, "", EnginePostgres), false},
		"named target":                  {spec(ImportRun, remote(1), "app2", EnginePostgres), true},
		"named target with url source":  {spec(ImportRun, &DbImportSource{Kind: SourceURL, URL: sealed}, "shop_db", EngineMySQL), true},
		"named target inspection":       {spec(ImportInspect, nil, "app2", EngineMongoDB), true},
		"target with a hyphen":          {spec(ImportRun, remote(1), "app-2", EnginePostgres), false},
		"target with a quote":           {spec(ImportRun, remote(1), `app"; DROP`, EnginePostgres), false},
		"target too long":               {spec(ImportRun, remote(1), DatabaseIdent(strings.Repeat("a", 64)), EnginePostgres), false},
		"postgres template":             {spec(ImportRun, remote(1), "template1", EnginePostgres), false},
		"postgres maintenance database": {spec(ImportRun, remote(1), "postgres", EnginePostgres), true},
		"mysql system schema":           {spec(ImportRun, remote(1), "MySQL", EngineMySQL), false},
		"mariadb sys":                   {spec(ImportRun, remote(1), "sys", EngineMariaDB), false},
		"mongodb admin":                 {spec(ImportRun, remote(1), "admin", EngineMongoDB), false},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			if err := c.spec.Validate(); (err == nil) != c.ok {
				t.Fatalf("Validate() = %v, want ok=%v", err, c.ok)
			}
		})
	}
}
