package state

import (
	"strings"
	"testing"
)

// TestSameHostSources (D142): a same_host source has a sealed login and a
// container name with its port, never an address; a foreign volume copy
// names the volume and nothing else.
func TestSameHostSources(t *testing.T) {
	sealed := &Sealed{Sealed: SealedBox(strings.Repeat("A", 96))}
	res := Resources{CPUs: 1, MemoryMB: 512, Pids: 256}
	db := func(mode DataImportMode, src *DbImportSource, engine DatabaseEngine) *DbImportSpec {
		return &DbImportSpec{Mode: mode, Engine: engine, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7", Source: src, Resources: res}
	}
	same := func(name ForeignObjectName, port int) *DbImportSource {
		return &DbImportSource{Kind: SourceSameHost, URL: sealed, SameHost: &SameHostSource{Name: name, Port: port}}
	}
	for name, c := range map[string]struct {
		spec *DbImportSpec
		ok   bool
	}{
		"postgres":             {db(ImportRun, same("shop-db-1", 5432), EnginePostgres), true},
		"inspection":           {db(ImportInspect, same("shop-db-1", 5432), EnginePostgres), true},
		"swarm service":        {db(ImportRun, same("app-db.1.x7", 3306), EngineMariaDB), true},
		"redis":                {db(ImportRun, same("cache", 6379), EngineRedis), true},
		"an address":           {db(ImportRun, same("10.0.0.1:22", 5432), EnginePostgres), false},
		"a path":               {db(ImportRun, same("../etc", 5432), EnginePostgres), false},
		"no port":              {db(ImportRun, same("shop-db-1", 0), EnginePostgres), false},
		"port out of range":    {db(ImportRun, same("shop-db-1", 70000), EnginePostgres), false},
		"without login":        {db(ImportRun, &DbImportSource{Kind: SourceSameHost, SameHost: &SameHostSource{Name: "x", Port: 1}}, EnginePostgres), false},
		"without container":    {db(ImportRun, &DbImportSource{Kind: SourceSameHost, URL: sealed}, EnginePostgres), false},
		"url with a container": {db(ImportRun, &DbImportSource{Kind: SourceURL, URL: sealed, SameHost: &SameHostSource{Name: "x", Port: 1}}, EnginePostgres), false},
		"with a cap":           {db(ImportRun, &DbImportSource{Kind: SourceSameHost, URL: sealed, MaxBytes: 1, SameHost: &SameHostSource{Name: "x", Port: 1}}, EnginePostgres), false},
	} {
		t.Run(name, func(t *testing.T) {
			if err := c.spec.Validate(); (err == nil) != c.ok {
				t.Fatalf("Validate() = %v, want ok=%v", err, c.ok)
			}
		})
	}

	file := &TransferRef{ID: "dtr_01J9Z8X7W6V5T4S3R2Q1P0N9N7", SizeBytes: 1, ChunkBytes: MinTransferChunk, Chunks: 1, SHA256: SHA256Hex(strings.Repeat("a", 64))}
	vol := func(s VolumeImportSpec) *VolumeImportSpec {
		s.Volume = "vol_01J9Z8X7W6V5T4S3R2Q1P0N9N7"
		return &s
	}
	for name, c := range map[string]struct {
		spec *VolumeImportSpec
		ok   bool
	}{
		"foreign volume":          {vol(VolumeImportSpec{Mode: ImportRun, ForeignVolume: "shop_db-data", Replace: true}), true},
		"uploaded file":           {vol(VolumeImportSpec{Mode: ImportRun, File: file}), true},
		"both":                    {vol(VolumeImportSpec{Mode: ImportRun, File: file, ForeignVolume: "shop_db-data"}), false},
		"neither":                 {vol(VolumeImportSpec{Mode: ImportRun}), false},
		"a host path":             {vol(VolumeImportSpec{Mode: ImportRun, ForeignVolume: "/etc"}), false},
		"stripped foreign volume": {vol(VolumeImportSpec{Mode: ImportRun, ForeignVolume: "shop_db-data", StripComponents: 1}), false},
		"inspection with one":     {vol(VolumeImportSpec{Mode: ImportInspect, ForeignVolume: "shop_db-data"}), false},
	} {
		t.Run(name, func(t *testing.T) {
			if err := c.spec.Validate(); (err == nil) != c.ok {
				t.Fatalf("Validate() = %v, want ok=%v", err, c.ok)
			}
		})
	}
}
