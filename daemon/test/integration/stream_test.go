//go:build integration

package integration

import (
	"archive/tar"
	"context"
	"crypto/rand"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
	"github.com/vantezzen/launchroom/daemon/internal/transfer/transfertest"
)

// streamCopy sends one volume into another through a stream. Both sides run
// on this Docker, as two servers would, each with an engine of its own.
func streamCopy(ctx context.Context, d *transfertest.Dashboard, src, dst *transferEnv, from, to state.VolumeID, attempt int) (*state.DataExportResult, *state.DataImportResult, error) {
	var (
		wg   sync.WaitGroup
		sent *state.DataExportResult
		serr error
	)
	id := state.TransferID("dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R0")
	wg.Go(func() {
		if sent, serr = src.eng.SendVolume(ctx, &state.VolumeExportSpec{Volume: from, Transfer: state.TransferTarget{ID: id, ChunkBytes: d.ChunkBytes, Stream: true}}, src.logf, func(string) {}); serr != nil {
			d.Fail()
			return
		}
		d.Complete(transfer.Result{SizeBytes: sent.SizeBytes, Chunks: sent.Chunks, SHA256: string(sent.SHA256)})
	})
	got, err := dst.eng.ReceiveVolume(ctx, attempt, &state.VolumeImportSpec{Mode: state.ImportRun, Volume: to, Replace: true,
		Stream: &state.TransferStreamRef{ID: id, ChunkBytes: d.ChunkBytes, ExpectBytes: 1 << 20}}, dst.logf, func(string) {})
	wg.Wait()
	return sent, got, errors.Join(serr, err)
}

// dataOf is the folder of a volume on Docker's own disk.
func dataOf(volume string) string {
	return filepath.Join("/var/lib/docker/volumes", volume, "_data")
}

func check(t *testing.T, errs ...error) {
	t.Helper()
	if err := errors.Join(errs...); err != nil {
		t.Fatal(err)
	}
}

// tree describes everything in a folder but its files' content (fileSums).
func tree(t *testing.T, dir string) []string {
	t.Helper()
	var out []string
	check(t, filepath.WalkDir(dir, func(p string, _ fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		var st unix.Stat_t
		if err := unix.Lstat(p, &st); err != nil {
			return err
		}
		rel, _ := filepath.Rel(dir, p)
		link, _ := os.Readlink(p)
		line := fmt.Sprintf("%s %o %d:%d %q", rel, st.Mode, st.Uid, st.Gid, link)
		if st.Mode&unix.S_IFMT != unix.S_IFDIR {
			line += fmt.Sprintf(" %d links, %d bytes, %d", st.Nlink, st.Size, st.Mtim.Sec)
		}
		out = append(out, line)
		return nil
	}))
	return out
}

func TestVolumeStreamBetweenServers(t *testing.T) {
	with := func(d *transfertest.Dashboard) *transferEnv {
		return setupTransfersWith(t, func(o *backup.Options) {
			o.Attributes = storageTools(t, o.Docker.(*docker.Engine), state.ServerID(o.ServerID))
			o.Streams = d
		})
	}
	d := &transfertest.Dashboard{ChunkBytes: transferChunk, Window: 4}
	te := with(d)
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Minute)
	defer cancel()

	// A Bucket with content types, and files like a database has them.
	fromID, from := te.serviceVolume(ctx, t)
	id, c := te.bucketOn(ctx, t, from)
	if err := c.CreateBucket(ctx, "uploads", "us-east-1"); err != nil {
		t.Fatal(err)
	}
	for i := range 200 {
		if _, err := c.PutObject(ctx, "uploads", fmt.Sprintf("2026/%03d.svg", i), strings.NewReader("<svg/>"), 6, s3.Info{ContentType: "image/svg+xml", Meta: map[string]string{"n": fmt.Sprint(i)}}); err != nil {
			t.Fatal(err)
		}
	}
	want, err := c.HeadObject(ctx, "uploads", "2026/123.svg")
	if err != nil {
		t.Fatal(err)
	}
	// It still runs: refused, and the target keeps nothing it could start with.
	short, stop := context.WithTimeout(ctx, 2*time.Second)
	if _, err := te.eng.SendVolume(short, &state.VolumeExportSpec{Volume: fromID, Transfer: state.TransferTarget{ID: "dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R0", ChunkBytes: d.ChunkBytes, Stream: true}}, te.logf, func(string) {}); err == nil || d.Sent != 0 {
		t.Fatalf("sent the volume of a running service: %v", err)
	}
	stop()
	if err := te.engine.RemoveContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	db, random := filepath.Join(dataOf(from), "db"), make([]byte, 60<<20)
	_, _ = rand.Read(random)
	check(t, os.Mkdir(db, 0o700), os.WriteFile(filepath.Join(db, "1"), random, 0o600), os.Truncate(filepath.Join(db, "1"), 100<<20),
		os.Link(filepath.Join(db, "1"), filepath.Join(db, "2")), os.Symlink("/var/run/x.sock", filepath.Join(db, "sock")))
	for _, n := range []string{"", "1", "sock"} {
		check(t, os.Lchown(filepath.Join(db, n), 70, 70))
	}
	check(t, unix.Chmod(dataOf(from), 0o1770))

	toID, to := te.serviceVolume(ctx, t)
	check(t, os.WriteFile(filepath.Join(dataOf(to), "old"), []byte("old"), 0o600))
	sent, got, err := streamCopy(ctx, d, te, te, fromID, toID, 1)
	if err != nil {
		t.Fatal(err)
	}
	if !got.Verified || got.SHA256 != sent.SHA256 || got.SizeBytes != sent.SizeBytes || got.Chunks != sent.Chunks || got.Files != sent.Files || got.ContentBytes != sent.ContentBytes {
		t.Fatalf("sent %+v\nreceived %+v", sent, got)
	}
	if got.FileDetails.Missing != "" || got.FileDetails.Skipped != 0 || got.FileDetails.Files < 200 || got.FileDetails.Files != sent.FileDetails.Files {
		t.Fatalf("details: sent %+v, received %+v", sent.FileDetails, got.FileDetails)
	}
	if d.Held > d.Window {
		t.Errorf("%d chunks were kept at once", d.Held)
	}
	if a, b := tree(t, dataOf(from)), tree(t, dataOf(to)); !slices.Equal(a, b) {
		t.Errorf("the copy differs:\n%s\n---\n%s", strings.Join(a, "\n"), strings.Join(b, "\n"))
	}
	if !maps.Equal(fileSums(t, dataOf(from)), fileSums(t, dataOf(to))) {
		t.Error("the content differs")
	}
	_, c = te.bucketOn(ctx, t, to)
	if o, err := c.HeadObject(ctx, "uploads", "2026/123.svg"); err != nil || o.ContentType != want.ContentType || o.ETag != want.ETag || !maps.Equal(o.Meta, want.Meta) {
		t.Errorf("object: %+v %v, want %+v", o, err, want)
	}
}

// Docker locks a container while its archive is read or written. A copy can
// take hours, and the rest of the server has to go on meanwhile.
func TestContainersAreListedDuringACopy(t *testing.T) {
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Minute)
	defer cancel()
	_, name := te.serviceVolume(ctx, t)
	check(t, os.WriteFile(filepath.Join(dataOf(name), "big"), make([]byte, 50<<20), 0o600))
	if err := te.engine.EnsureHelperImage(ctx); err != nil {
		t.Fatal(err)
	}
	labels := docker.ManagedLabels(string(te.serverID))
	labels[names.LabelHelper] = names.HelperVolume
	hc := policy.BaseHostConfig()
	hc.NetworkMode = "none"
	hc.Mounts = []mount.Mount{docker.Volume{Name: name}.Mount(names.HelperMount, false)}
	id, err := te.engine.CreateContainer(ctx, &docker.ContainerCreate{Name: names.VolumeHelper(),
		Config: &container.Config{Image: names.VolumeHelperImage, Labels: labels, Cmd: []string{"/launchroom-volume-helper"}, NetworkDisabled: true}, HostConfig: hc})
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = te.engine.RemoveContainer(context.WithoutCancel(ctx), id) }()
	listed := func(how string) {
		t.Helper()
		start := time.Now()
		cs, err := te.engine.ListContainers(ctx, nil)
		i := slices.IndexFunc(cs, func(c docker.Container) bool { return c.ID == id })
		if err != nil || i < 0 || !slices.Contains(cs[i].Volumes, name) || cs[i].Running() || !strings.HasPrefix(cs[i].Name, "lr-vol-") {
			t.Fatalf("%s: after %s: %v %+v", how, time.Since(start), err, cs)
		}
	}
	src, err := te.engine.StreamFromContainer(ctx, id, names.HelperMount)
	if err != nil {
		t.Fatal(err)
	}
	listed("reading")
	_ = src.Close()

	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() { done <- te.engine.StreamToContainer(ctx, id, "/", pr) }()
	tw := tar.NewWriter(pw)
	if err := tw.WriteHeader(&tar.Header{Name: "data/new", Typeflag: tar.TypeReg, Size: 1 << 20, Mode: 0o644}); err != nil {
		t.Fatal(err)
	}
	if _, err := tw.Write(make([]byte, 1<<19)); err != nil {
		t.Fatal(err)
	}
	time.Sleep(time.Second)
	listed("writing")
	if _, err := tw.Write(make([]byte, 1<<19)); err != nil {
		t.Fatal(err)
	}
	_ = pw.CloseWithError(tw.Close())
	if err := <-done; err != nil {
		t.Fatal(err)
	}
}
