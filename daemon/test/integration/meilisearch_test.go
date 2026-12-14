//go:build integration

package integration

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/netip"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Meilisearch (D161; dashboard config launchroom.database_engines): the
// current release and the one before it, so an upgrade is one step.
const (
	meiliImage    = "docker.io/getmeili/meilisearch@sha256:886ac790377daf1aa13a837c59591bd763c3d4917c22e098fa86d684dfdba9e3" // v1.60.1
	meiliOldImage = "docker.io/getmeili/meilisearch@sha256:159db8c7967f7443f7f4b73fe0382e31cbdc27727641d9867d246c71685ad0e5" // v1.59.0
	meiliSearchID = "6c61756e-6368-4000-8000-000000000001"
	meiliAdminID  = "6c61756e-6368-4000-8000-000000000002"
)

type meiliEnv struct {
	*transferEnv
	ctx context.Context
}

// setupMeili is setupTransfers with the getmeili registry allowed and a
// HoldStopped that stops and starts the container (no reconciler here).
func setupMeili(t *testing.T) *meiliEnv {
	t.Helper()
	var te *transferEnv
	te = setupTransfersWith(t, func(o *backup.Options) {
		o.Policy.AllowedRegistries = append(o.Policy.AllowedRegistries, "docker.io/getmeili/")
		o.HoldStopped = func(ctx context.Context, wl state.WorkloadID) (func(context.Context) error, error) {
			c, err := docker.WorkloadContainer(ctx, te.engine, wl)
			if err != nil || c == nil {
				return nil, err
			}
			if err := te.engine.StopContainer(ctx, c.ID, 30*time.Second); err != nil {
				return nil, err
			}
			return func(ctx context.Context) error { return te.engine.StartContainer(ctx, c.ID) }, nil
		}
	})
	return &meiliEnv{transferEnv: te}
}

func meiliEnvFor(master string) map[string]secret.Secret {
	return map[string]secret.Secret{
		"MEILI_MASTER_KEY": secret.Secret(master), "MEILI_ENV": "production", "MEILI_NO_ANALYTICS": "true",
		"MEILI_DB_PATH": "/meili_data/data.ms", "MEILI_DUMP_DIR": "/meili_data/dumps",
	}
}

// search starts a Meilisearch workload on its own volume like the dashboard
// renders it and waits until it answers.
func (m *meiliEnv) search(t *testing.T, image, master string) (state.WorkloadID, string) {
	t.Helper()
	_, vol := m.serviceVolume(m.ctx, t)
	wl := state.WorkloadID(randomID("wl"))
	id := m.runMounted(m.ctx, t, wl, image, meiliEnvFor(master), nil, []mount.Mount{{Type: mount.TypeVolume, Source: vol, Target: "/meili_data"}})
	m.images[wl] = image
	m.waitHealthy(t, id)
	return wl, id
}

func (m *meiliEnv) waitHealthy(t *testing.T, id string) {
	t.Helper()
	waitExec(m.ctx, t, m.pitrEnv, id, []string{"curl", "-fsS", "http://127.0.0.1:7700/health"})
}

// api calls the Meilisearch in id (test code: the key may be in argv).
func (m *meiliEnv) api(t *testing.T, id, key, method, path, body string) (int, []byte) {
	t.Helper()
	argv := []string{"curl", "-sS", "-X", method, "-w", "\n%{http_code}", "-H", "Content-Type: application/json"}
	if key != "" {
		argv = append(argv, "-H", "Authorization: Bearer "+key)
	}
	if body != "" {
		argv = append(argv, "--data-binary", body)
	}
	out := m.output(m.ctx, t, id, append(argv, "http://127.0.0.1:7700"+path))
	i := bytes.LastIndexByte(out, '\n')
	code := 0
	_ = json.Unmarshal(bytes.TrimSpace(out[i+1:]), &code)
	return code, out[:i]
}

// seed adds n movies to the index "movies" and waits until they are searchable.
func (m *meiliEnv) seed(t *testing.T, id, key string, n int) {
	t.Helper()
	docs := make([]map[string]any, n)
	for i := range docs {
		docs[i] = map[string]any{"id": i + 1, "title": "Movie " + string(rune('A'+i%26)), "year": 1970 + i}
	}
	body, _ := json.Marshal(docs)
	if code, out := m.api(t, id, key, "PATCH", "/indexes/movies/settings", `{"filterableAttributes":["year"]}`); code != 202 {
		t.Fatalf("settings: %d %s", code, out)
	}
	if code, out := m.api(t, id, key, "POST", "/indexes/movies/documents?primaryKey=id", string(body)); code != 202 {
		t.Fatalf("documents: %d %s", code, out)
	}
	m.waitDocuments(t, id, key, int64(n))
}

func (m *meiliEnv) documents(t *testing.T, id, key string) int64 {
	t.Helper()
	code, out := m.api(t, id, key, "GET", "/stats", "")
	if code != 200 {
		t.Fatalf("stats: %d %s", code, out)
	}
	var st struct {
		Indexes map[string]struct {
			NumberOfDocuments int64 `json:"numberOfDocuments"`
			IsIndexing        bool  `json:"isIndexing"`
		} `json:"indexes"`
	}
	_ = json.Unmarshal(out, &st)
	var n int64
	for _, ix := range st.Indexes {
		if ix.IsIndexing {
			return -1
		}
		n += ix.NumberOfDocuments
	}
	return n
}

func (m *meiliEnv) waitDocuments(t *testing.T, id, key string, want int64) {
	t.Helper()
	deadline := time.Now().Add(2 * time.Minute)
	for m.documents(t, id, key) != want {
		if time.Now().After(deadline) {
			t.Fatalf("expected %d documents, have %d", want, m.documents(t, id, key))
		}
		time.Sleep(time.Second)
	}
}

func derivedKey(master, uid string) string {
	mac := hmac.New(sha256.New, []byte(master))
	mac.Write([]byte(uid))
	return hex.EncodeToString(mac.Sum(nil))
}

// TestMeilisearchKeysBackupRestoreVerify: launchroom's two keys are created
// under their uids and work with the values the dashboard derives; a dump
// backup leaves no file behind, restores in place after the index was
// deleted (the workload is stopped, the dump imported next to its data and
// swapped in), restores into another service with its own master key, and
// verifies in a throwaway.
func TestMeilisearchKeysBackupRestoreVerify(t *testing.T) {
	ctx, cancel := context.WithTimeout(t.Context(), 20*time.Minute)
	defer cancel()
	m := setupMeili(t)
	m.ctx = ctx
	const master = "master-key-one-0123456789"
	wl, id := m.search(t, meiliImage, master)

	ap := netip.AddrPortFrom(netip.MustParseAddr(m.ip(ctx, t, id)), 7700)
	spec := &state.MeilisearchSpec{Port: 7700, MasterKeyEnv: "MEILI_MASTER_KEY", Keys: []state.MeilisearchKey{
		{UID: meiliSearchID, Access: state.AccessSearch}, {UID: meiliAdminID, Access: state.AccessAdmin},
	}}
	if err := reconcile.SetupMeilisearch(ctx, ap, spec, master); err != nil {
		t.Fatal(err)
	}
	admin, search := derivedKey(master, meiliAdminID), derivedKey(master, meiliSearchID)
	m.seed(t, id, admin, 25)
	if code, out := m.api(t, id, search, "POST", "/indexes/movies/search", `{"q":"movie","filter":"year > 1990"}`); code != 200 || !strings.Contains(string(out), `"estimatedTotalHits":4`) {
		t.Fatalf("search key: %d %s", code, out)
	}
	if code, _ := m.api(t, id, search, "POST", "/indexes/movies/documents", `[{"id":99}]`); code != 403 {
		t.Fatalf("the search key may write: %d", code)
	}

	b, err := m.eng.Backup(ctx, &state.BackupSpec{Kind: state.BackupDatabase, Target: state.BackupTarget{Engine: state.EngineMeilisearch, Workload: wl},
		Destination: m.dest, Tags: []state.BackupTag{"kind:database"}}, m.creds, m.logf)
	if err != nil {
		t.Fatal(err)
	}
	if out, _ := m.exec(ctx, t, id, []string{"ls", "/meili_data/dumps"}); strings.TrimSpace(out) != "" {
		t.Fatalf("dump left behind: %q", out)
	}

	if code, out := m.api(t, id, admin, "DELETE", "/indexes/movies", ""); code != 202 {
		t.Fatalf("delete: %d %s", code, out)
	}
	m.waitDocuments(t, id, admin, 0)
	if _, err := m.eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: m.dest,
		Target: state.BackupTarget{Engine: state.EngineMeilisearch, Workload: wl}, Mode: state.RestoreInPlace}, m.creds, m.logf); err != nil {
		t.Fatal(err)
	}
	m.waitHealthy(t, id)
	if n := m.documents(t, id, admin); n != 25 {
		t.Fatalf("after the in-place restore: %d documents", n)
	}
	if out, _ := m.exec(ctx, t, id, []string{"ls", "-a", "/meili_data"}); strings.Contains(out, ".launchroom") {
		t.Fatalf("working folder left behind: %q", out)
	}

	// Into another service: its own master key, launchroom's keys from the dump.
	const copyMaster = "master-key-two-9876543210"
	cwl, cid := m.search(t, meiliImage, copyMaster)
	if _, err := m.eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: m.dest,
		Target: state.BackupTarget{Engine: state.EngineMeilisearch, Workload: cwl}, Mode: state.RestoreNewService}, m.creds, m.logf); err != nil {
		t.Fatal(err)
	}
	m.waitHealthy(t, cid)
	if n := m.documents(t, cid, copyMaster); n != 25 {
		t.Fatalf("the copy holds %d documents", n)
	}
	if code, _ := m.api(t, cid, derivedKey(copyMaster, meiliSearchID), "POST", "/indexes/movies/search", `{"q":"movie"}`); code != 200 {
		t.Fatalf("the copy's search key: %d", code)
	}
	if code, _ := m.api(t, cid, search, "POST", "/indexes/movies/search", `{"q":"movie"}`); code != 403 {
		t.Fatalf("the source's key works on the copy: %d", code)
	}

	res, err := m.eng.Verify(ctx, &state.VerifyRestoreSpec{Kind: state.BackupDatabase, Snapshot: b.SnapshotID, Destination: m.dest, Engine: state.EngineMeilisearch,
		Image: meiliImage, DataPath: "/meili_data", Resources: importResources}, m.creds, m.logf)
	if err != nil {
		t.Fatal(err)
	}
	if !res.Passed || res.Tables != 1 || res.Rows != 25 {
		t.Fatalf("verification %+v", res)
	}
}

// TestMeilisearchExportImportUpgrade: a live export is a dump the official
// --import-dump reads; it imports into an empty service, refuses a service
// with data unless replace, refuses an older release, and a 1.59 service
// is copied into a 1.60 one (the upgrade's copy, D148) with equal counts.
func TestMeilisearchExportImportUpgrade(t *testing.T) {
	ctx, cancel := context.WithTimeout(t.Context(), 20*time.Minute)
	defer cancel()
	m := setupMeili(t)
	m.ctx = ctx
	const master = "master-key-src-0123456789"
	swl, sid := m.search(t, meiliImage, master)
	m.seed(t, sid, master, 40)

	target := state.TransferTarget{ID: m.fake.id(), ChunkBytes: transferChunk}
	ex, err := m.eng.ExportDatabase(ctx, &state.DbExportSpec{Engine: state.EngineMeilisearch, Workload: swl, Transfer: target}, backup.Credentials{}, m.logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	dump := m.fake.exported(t, target.ID, ex)
	if ex.Format != state.FormatMeilisearchDump || !bytes.HasPrefix(dump, []byte{0x1f, 0x8b}) {
		t.Fatalf("export %+v", ex)
	}

	const tmaster = "master-key-dst-0123456789"
	twl, tid := m.search(t, meiliImage, tmaster)
	ins, err := m.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportInspect, Engine: state.EngineMeilisearch, Workload: twl}, "")
	if err != nil || !ins.Empty || ins.ServerVersion != "1.60.1" {
		t.Fatalf("inspection %+v %v", ins, err)
	}
	ref := m.fake.upload(dump)
	res, err := m.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMeilisearch, Workload: twl,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: &ref}}, "")
	if err != nil {
		t.Fatal(err)
	}
	if res.Tables != 1 || res.Rows != 40 || !res.Verified || res.SourceVersion != "Meilisearch 1.60.1" {
		t.Fatalf("import %+v", res)
	}
	m.waitHealthy(t, tid)
	if n := m.documents(t, tid, tmaster); n != 40 {
		t.Fatalf("after the import: %d", n)
	}
	ref = m.fake.upload(dump)
	if _, err := m.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMeilisearch, Workload: twl,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: &ref}}, ""); err == nil || !strings.Contains(err.Error(), "isn't empty") {
		t.Fatalf("import into a service with data: %v", err)
	}
	ref = m.fake.upload(dump)
	if _, err := m.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMeilisearch, Workload: twl, Replace: true,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: &ref}}, ""); err != nil {
		t.Fatal(err)
	}

	// Upgrade: 1.59 holds the data, 1.60 is new and empty.
	const omaster = "master-key-old-0123456789"
	owl, oid := m.search(t, meiliOldImage, omaster)
	m.seed(t, oid, omaster, 30)
	ref = m.fake.upload(dump)
	if _, err := m.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMeilisearch, Workload: owl, Replace: true,
		Source: &state.DbImportSource{Kind: state.SourceFile, File: &ref}}, ""); err == nil || !strings.Contains(err.Error(), "Pick 1.60") {
		t.Fatalf("a 1.60 dump into 1.59: %v", err)
	}
	const nmaster = "master-key-new-0123456789"
	nwl, nid := m.search(t, meiliImage, nmaster)
	up, err := m.importDB(ctx, taskID(), &state.DbImportSpec{Mode: state.ImportRun, Engine: state.EngineMeilisearch, Workload: nwl, Replace: true,
		Source: &state.DbImportSource{Kind: state.SourceWorkload, Workload: owl}}, "")
	if err != nil {
		t.Fatal(err)
	}
	if !up.Verified || up.Rows != 30 || up.SourceVersion != "Meilisearch 1.59.0" || up.ServerVersion != "1.60.1" {
		t.Fatalf("upgrade copy %+v", up)
	}
	m.waitHealthy(t, nid)
	if n := m.documents(t, nid, nmaster); n != 30 {
		t.Fatalf("the new version holds %d", n)
	}
	if n := m.documents(t, oid, omaster); n != 30 {
		t.Fatalf("the old version changed: %d", n)
	}
}
