package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// meiliDumpFile builds a small dump the way Meilisearch 1.60 lays one out
// (metadata.json last).
func meiliDumpFile(t *testing.T, version string, padding int) []byte {
	t.Helper()
	var buf bytes.Buffer
	zw := gzip.NewWriter(&buf)
	tw := tar.NewWriter(zw)
	add := func(name string, body []byte) {
		if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: name, Mode: 0o644, Size: int64(len(body))}); err != nil {
			t.Fatal(err)
		}
		_, _ = tw.Write(body)
	}
	_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: "./", Mode: 0o755})
	add("./webhooks.json", []byte(`{"webhooks":{}}`))
	add("./keys.jsonl", []byte(`{"uid":"6c61756e-6368-4000-8000-000000000001","actions":["search"]}`+"\n"))
	add("./indexes/movies/documents.jsonl", bytes.Repeat([]byte(`{"id":1,"title":"Alien"}`+"\n"), padding))
	add("./metadata.json", []byte(`{"dumpVersion":"V6","dbVersion":"`+version+`","dumpDate":"2026-12-13T17:47:10Z"}`))
	_ = tw.Close()
	_ = zw.Close()
	return buf.Bytes()
}

func TestSniffRecognisesMeilisearchDumps(t *testing.T) {
	s, err := Sniff(bytes.NewReader(meiliDumpFile(t, "1.60.1", 1)))
	if err != nil {
		t.Fatal(err)
	}
	if s.Format != state.FormatMeilisearchDump || !s.Compressed || s.Family != familyMeili || s.Server.String() != "1.60.1" || s.SourceVersion() != "Meilisearch 1.60.1" {
		t.Fatalf("%+v", s)
	}
	// metadata.json beyond the sniffed head: recognised, version unknown.
	s, err = Sniff(bytes.NewReader(meiliDumpFile(t, "1.60.1", 80000)))
	if err != nil || s.Format != state.FormatMeilisearchDump || s.Server.Known() {
		t.Fatalf("%+v %v", s, err)
	}
	// A tar that isn't a dump stays unrecognised.
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: "notes.txt", Size: 2, Mode: 0o644})
	_, _ = tw.Write([]byte("hi"))
	_ = tw.Close()
	if _, err := Sniff(bytes.NewReader(buf.Bytes())); err == nil {
		t.Fatal("a plain tar was recognised")
	}
}

func TestMeiliDumpVersionReadsTheWholeFile(t *testing.T) {
	p := filepath.Join(t.TempDir(), "x.dump")
	if err := os.WriteFile(p, meiliDumpFile(t, "1.59.0", 80000), 0o600); err != nil {
		t.Fatal(err)
	}
	m, err := meiliDumpVersion(p)
	if err != nil || m.DumpVersion != "V6" || m.DBVersion != "1.59.0" {
		t.Fatalf("%+v %v", m, err)
	}
}

func TestMeiliCompatibleRefusesNewerDumps(t *testing.T) {
	if err := meiliCompatible(ParseVersion("1.59.0"), ParseVersion("1.60.1"), "search"); err != nil {
		t.Fatal(err)
	}
	if err := meiliCompatible(ParseVersion("1.60.0"), ParseVersion("1.60.1"), "search"); err != nil {
		t.Fatal(err)
	}
	err := meiliCompatible(ParseVersion("1.61.0"), ParseVersion("1.60.1"), "search")
	if err == nil || !strings.Contains(err.Error(), "Meilisearch 1.61.0") || !strings.Contains(err.Error(), "Pick 1.61") {
		t.Fatalf("%v", err)
	}
}

func TestMeiliKeyAndPathsFromTheWorkloadEnv(t *testing.T) {
	if _, err := meiliKey(map[string]secret.Secret{"MEILI_MASTER_KEY": "short"}); err == nil {
		t.Fatal("short key accepted")
	}
	if _, err := meiliKey(map[string]secret.Secret{"MEILI_MASTER_KEY": `abcdefghijklmnop"q`}); err == nil {
		t.Fatal("a quote would break curl's config")
	}
	if k, err := meiliKey(map[string]secret.Secret{"MEILI_MASTER_KEY": "abcdefghijklmnopq"}); err != nil || k != "abcdefghijklmnopq" {
		t.Fatal(k, err)
	}
	for in, want := range map[string]string{
		"": meiliDBPath, "/meili_data/data.ms": "/meili_data/data.ms", "/meili_data/db": "/meili_data/db",
		"/etc/x": meiliDBPath, "/meili_data/../x": meiliDBPath, "/meili_data/.launchroom/x": meiliDBPath,
	} {
		env := map[string]secret.Secret{}
		if in != "" {
			env["MEILI_DB_PATH"] = secret.Secret(in)
		}
		if got := meiliDBPathOf(env); got != want {
			t.Errorf("%q: %q", in, got)
		}
	}
}

func TestMeilisearchSnapshotFile(t *testing.T) {
	f, err := SnapshotFile(state.EngineMeilisearch)
	if err != nil || f != MeilisearchFile || !native(state.EngineMeilisearch) || dumpsOf(state.EngineMeilisearch).export != state.FormatMeilisearchDump {
		t.Fatal(f, err)
	}
}
