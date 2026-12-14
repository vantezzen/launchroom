package state

import (
	"strings"
	"testing"
)

func TestMeilisearchSpecValidation(t *testing.T) {
	ok := MeilisearchSpec{Port: 7700, MasterKeyEnv: "MEILI_MASTER_KEY", Keys: []MeilisearchKey{
		{UID: "6c61756e-6368-4000-8000-000000000001", Access: AccessSearch},
		{UID: "6c61756e-6368-4000-8000-000000000002", Access: AccessAdmin},
	}}
	var e errs
	ok.validate(&e, "m")
	if e.err() != nil {
		t.Fatal(e.err())
	}
	for name, mut := range map[string]func(*MeilisearchSpec){
		"no keys":    func(s *MeilisearchSpec) { s.Keys = nil },
		"bad uid":    func(s *MeilisearchSpec) { s.Keys[0].UID = "NOT-A-UUID" },
		"duplicate":  func(s *MeilisearchSpec) { s.Keys[1].UID = s.Keys[0].UID },
		"bad access": func(s *MeilisearchSpec) { s.Keys[0].Access = "owner" },
		"bad env":    func(s *MeilisearchSpec) { s.MasterKeyEnv = "1X" },
	} {
		s := ok
		s.Keys = append([]MeilisearchKey(nil), ok.Keys...)
		mut(&s)
		var e errs
		s.validate(&e, "m")
		if e.err() == nil {
			t.Errorf("%s accepted", name)
		}
	}
}

func TestMeilisearchImportsTakeFilesAndWorkloads(t *testing.T) {
	spec := DbImportSpec{Mode: ImportRun, Engine: EngineMeilisearch, Workload: "wl_01J0000000000000000000000A",
		Source: &DbImportSource{Kind: SourceURL}, Resources: Resources{CPUs: 1, MemoryMB: 512, Pids: 256}}
	if err := spec.Validate(); err == nil || !strings.Contains(err.Error(), "meilisearch imports take a dump file") {
		t.Fatalf("%v", err)
	}
	spec.TargetDatabase = "other"
	if err := spec.Validate(); err == nil || !strings.Contains(err.Error(), "no named databases") {
		t.Fatalf("%v", err)
	}
	if AccessSearch.Actions()[0] != "search" || AccessAdmin.Actions()[0] != "*" {
		t.Fatal("actions")
	}
}
