//go:build integration

package integration

import (
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Another server's claim on a storage both reach stops a database here, and
// this server's own claim is in its file before the database runs. The other
// server is only its file: one Docker can't be two servers.
func TestStorageClaimedByAnotherServer(t *testing.T) {
	d := newLoopDisk(t, 1200<<20)
	s := setupStorage(t, d)
	ctx := t.Context()
	disk := s.format(t, d)
	at := "/mnt/lr-itest-" + randomID("m")[2:10]
	if err := os.MkdirAll(at, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := unix.Mount("/dev/"+d.name, at, "ext4", 0, ""); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = unix.Unmount(at, unix.MNT_DETACH); _ = os.Remove(at) })
	sto := state.StorageSpec{ID: disk.ID, Installation: disk.Installation, Kind: state.StorageMount, Filesystem: "ext4", MountPoint: state.HostMountPath(at)}
	if res, err := s.m.Setup(ctx, &state.StorageSetupSpec{Action: state.StorageAdopt, Storage: sto, Expect: &state.StorageMarkerRef{Storage: sto.ID, Installation: sto.Installation}}); err != nil || res.Refusal != "" {
		t.Fatalf("%+v %v", res, err)
	}
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName(), Storage: sto.ID, Claim: &state.VolumeClaim{Mode: state.ClaimExclusive, Epoch: 1}}
	w := s.postgres(t, vol.ID)
	vol.Service = w.Service
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}, w)

	folder := filepath.Join(at, names.StorageFolder)
	other := state.ServerID(randomID("srv"))
	path := func(id state.ServerID) string { return filepath.Join(folder, names.StorageServerFile(id)) }
	write := func(claims ...state.StorageFileClaim) {
		t.Helper()
		b, err := json.Marshal(state.StorageServerFile{Version: state.StorageServerFileVersion, Storage: sto.ID, Server: other, Claims: claims})
		if err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path(other), b, 0o644); err != nil { //nolint:gosec // like launchroomd's own
			t.Fatal(err)
		}
	}
	own := func() []state.StorageFileClaim {
		t.Helper()
		b, err := os.ReadFile(path(s.serverID))
		if os.IsNotExist(err) {
			return nil
		}
		if err != nil {
			t.Fatal(err)
		}
		f := storagevol.ReadServerFile(names.StorageServerFile(s.serverID), b)
		if f.File == nil {
			t.Fatalf("this server's file can't be used: %s", b)
		}
		return f.File.Claims
	}

	write(state.StorageFileClaim{Volume: vol.ID, Name: vol.Name, Mode: state.ClaimExclusive, Epoch: 1})
	s.use(t, ns)
	for range 3 {
		_ = s.rec.Reconcile(ctx, ns)
		time.Sleep(time.Second)
	}
	if st := status(s.rec, w.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageClaimed {
		t.Fatalf("while another server uses it: %+v", st)
	}
	if c := own(); len(c) != 0 {
		t.Fatalf("claimed although refused: %+v", c)
	}
	if !s.gone(w.ID)() {
		t.Fatal("the database runs")
	}

	// The other server gives it back.
	write()
	s.m.Check(ctx, sto)
	converge(t, s.env, ns, s.ready(w.ID))
	if c := own(); len(c) != 1 || c[0].Volume != vol.ID || c[0].Epoch != 1 {
		t.Fatalf("own claims: %+v", c)
	}
	if _, err := s.sql(w.ID, "CREATE TABLE t AS SELECT generate_series(1, 10) AS id"); err != nil {
		t.Fatal(err)
	}

	// Removed here: the claim goes, so that another server may start.
	s.run(t, s.state([]state.StorageSpec{sto}, nil), s.gone(w.ID))
	eventuallyTrue(t, "the claim is given back", func() bool { return len(own()) == 0 })
	if e, err := os.ReadDir(filepath.Join(folder, string(vol.Name))); err != nil || len(e) == 0 {
		t.Fatalf("the data went with it: %v", err)
	}
}
