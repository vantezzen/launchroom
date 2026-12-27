package backup

import (
	"archive/tar"
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// fakeAttributes is a volume's attributes in memory.
type fakeAttributes struct {
	files             []storagevol.FileAttributes
	prepare, read, wr error
	wrote             []storagevol.FileAttributes
	volumes           *fakeVolumes
	contents          []storagevol.FileContent
	differs           []byte
}

func (f *fakeAttributes) PrepareAttributes(context.Context) error { return f.prepare }

func (f *fakeAttributes) ReadAttributes(_ context.Context, v docker.Volume, file func(storagevol.FileAttributes) error) (storagevol.AttributesDone, error) {
	f.volumes.log("read-details " + v.Name)
	for _, a := range f.files {
		if err := file(a); err != nil {
			return storagevol.AttributesDone{}, err
		}
	}
	return storagevol.AttributesDone{Files: int64(len(f.files))}, f.read
}

func (f *fakeAttributes) WriteAttributes(_ context.Context, v docker.Volume, list io.Reader) (storagevol.AttributesDone, error) {
	f.volumes.log("write-details " + v.Name)
	sc := bufio.NewScanner(list)
	for sc.Scan() {
		var a storagevol.FileAttributes
		if err := json.Unmarshal(sc.Bytes(), &a); err != nil {
			return storagevol.AttributesDone{}, err
		}
		f.wrote = append(f.wrote, a)
	}
	return storagevol.AttributesDone{Files: int64(len(f.wrote))}, errors.Join(f.wr, sc.Err())
}

func (f *fakeAttributes) VerifyVolume(_ context.Context, v docker.Volume, list io.Reader, progress func(int64)) (storagevol.Verified, error) {
	f.volumes.log("verify " + v.Name)
	out := storagevol.Verified{Differs: f.differs}
	sc := bufio.NewScanner(list)
	for sc.Scan() {
		var c storagevol.FileContent
		if err := errors.Join(json.Unmarshal(sc.Bytes(), &c), c.Validate()); err != nil {
			return out, err
		}
		f.contents = append(f.contents, c)
		out.Files++
	}
	progress(1)
	return out, sc.Err()
}

func file(path string, size int64, attrs ...string) storagevol.FileAttributes {
	f := storagevol.FileAttributes{Path: []byte(path), Size: size, Modified: time.Time{}.Unix()}
	if strings.HasSuffix(path, "/") {
		f.Path, f.Folder = []byte(strings.TrimSuffix(path, "/")), true
	}
	for i := 0; i+1 < len(attrs); i += 2 {
		f.Attributes = append(f.Attributes, storagevol.Attribute{Name: []byte(attrs[i]), Value: []byte(attrs[i+1])})
	}
	return f
}

func detailsHarness(t *testing.T, script map[string]fakeStep) (*harness, *fakeVolumes, *fakeAttributes) {
	t.Helper()
	h, v := volumeHarness(t, script)
	f := &fakeAttributes{volumes: v}
	h.e.o.Attributes, h.e.o.TransferDir = f, t.TempDir()
	return h, v, f
}

func bucketTar(t *testing.T) string {
	return tarOf(t,
		tarEntry{Typeflag: tar.TypeDir, Name: "data/", Mode: 0o755}, tarEntry{Typeflag: tar.TypeDir, Name: "data/b/", Mode: 0o755},
		tarEntry{Typeflag: tar.TypeReg, Name: "data/b/changed", Mode: 0o644, Body: "longer now"}, tarEntry{Typeflag: tar.TypeReg, Name: "data/b/o", Mode: 0o644, Body: "hi"},
		tarEntry{Typeflag: tar.TypeLink, Name: "data/b/same", Linkname: "data/b/o"}, tarEntry{Typeflag: tar.TypeReg, Name: "data/b.x", Mode: 0o600, Body: "x"},
	)
}

func collect(logs *[]string) Logf {
	return func(f string, a ...any) { *logs = append(*logs, fmt.Sprintf(f, a...)) }
}

func TestVolumeBackupKeepsDetails(t *testing.T) {
	t.Parallel()
	h, v, f := detailsHarness(t, map[string]fakeStep{"backup": {Stdout: summaryLine}})
	v.Archive = bucketTar(t)
	v.Users = []docker.Container{{ID: "app", State: docker.StateRunning, Volumes: []string{"lr-v_0123456789abcdef"}}}
	at := readTar(t, v.Archive)[0].ModTime.Unix()
	f.files = []storagevol.FileAttributes{
		file("b/", 0, "user.acl", "private"), file("b/changed", 2, "user.etag", "old"), file("b/gone", 2, "user.etag", "1"),
		file("b/o", 2, "user.etag", "e\x00tag", "user.type", "image/png"), file("b/same", 2, "user.etag", "e\x00tag"), file("z", 1, "user.etag", "1"),
	}
	for i := range f.files {
		f.files[i].Modified = at
	}
	var logs []string
	res, err := h.e.Backup(context.Background(), volumeSpec(state.ConsistencyPause), creds, collect(&logs))
	if err != nil {
		t.Fatal(err)
	}
	if d := res.FileDetails; d == nil || *d != (state.FileDetails{Files: 2, Skipped: 3}) {
		t.Errorf("result %+v", res.FileDetails)
	}
	call := h.calls()[1]
	if !strings.Contains(strings.Join(call.Args, " "), "--tag "+string(detailsTag)) {
		t.Errorf("untagged: %v", call.Args)
	}
	got := map[string]map[string]string{}
	for _, e := range readTar(t, call.Stdin) {
		delete(e.PAXRecords, "mtime")
		got[e.Name] = e.PAXRecords
	}
	if len(got) != 6 || got["data/b/o"]["SCHILY.xattr.user.etag"] != "e\x00tag" || got["data/b/o"]["SCHILY.xattr.user.type"] != "image/png" ||
		got["data/b/"]["SCHILY.xattr.user.acl"] != "private" || len(got["data/b/changed"])+len(got["data/b/same"])+len(got["data/b.x"]) != 0 {
		t.Errorf("%q", got)
	}
	// Read while the service is paused, like the files.
	p, r, u := slices.Index(v.Events, "pause app"), slices.Index(v.Events, "read-details lr-v_0123456789abcdef"), slices.Index(v.Events, "unpause app")
	if p < 0 || r < p || u < r {
		t.Errorf("events %v", v.Events)
	}

	// An older launchroomd restores the files of it: its filter knows no
	// attributes and must find the same archive.
	old, err := sanitize(t, call.Stdin)
	if err != nil {
		t.Fatal(err)
	}
	if plain, _ := sanitize(t, v.Archive); old != plain {
		t.Error("an older launchroomd would restore something else")
	}
}

// Without attributes the snapshot is Docker's stream, byte for byte.
func TestVolumeBackupWithoutAttributesIsUnchanged(t *testing.T) {
	t.Parallel()
	h, _, _ := detailsHarness(t, map[string]fakeStep{"backup": {Stdout: summaryLine}})
	res, err := h.e.Backup(context.Background(), volumeSpec(state.ConsistencyLive), creds, nil)
	if err != nil || h.calls()[1].Stdin != "TARSTREAM" || res.FileDetails == nil || *res.FileDetails != (state.FileDetails{}) {
		t.Fatalf("%+v %v", res, err)
	}
}

func TestVolumeBackupContinuesWithoutDetails(t *testing.T) {
	t.Parallel()
	for name, set := range map[string]func(*Engine, *fakeAttributes){
		"no tools":  func(e *Engine, _ *fakeAttributes) { e.o.Attributes = nil },
		"no image":  func(_ *Engine, f *fakeAttributes) { f.prepare = errors.New("can't pull the image") },
		"cut off":   func(_ *Engine, f *fakeAttributes) { f.read = errors.New("helper ended") },
		"no folder": func(e *Engine, _ *fakeAttributes) { e.o.TransferDir = filepath.Join(os.DevNull, "x") },
	} {
		h, _, f := detailsHarness(t, map[string]fakeStep{"backup": {Stdout: summaryLine}})
		f.files = []storagevol.FileAttributes{file("a", 1, "user.x", "y")}
		set(h.e, f)
		var logs []string
		res, err := h.e.Backup(context.Background(), volumeSpec(state.ConsistencyLive), creds, collect(&logs))
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		if c := h.calls()[1]; c.Stdin != "TARSTREAM" || strings.Contains(strings.Join(c.Args, " "), string(detailsTag)) {
			t.Errorf("%s: %v", name, c.Args)
		}
		if res.FileDetails.Missing != state.DetailsUnavailable || !strings.Contains(strings.Join(logs, "\n"), "Continuing without file details") {
			t.Errorf("%s: %+v %q", name, res.FileDetails, logs)
		}
	}
}

func detailsSnapshot() string {
	return strings.Replace(volumeSnapshots, `"kind:volume"`, `"kind:volume","`+string(detailsTag)+`"`, 1)
}

func restoreDetails(t *testing.T, snapshot string, set func(*fakeAttributes), entries ...tarEntry) (*state.RestoreResult, *fakeVolumes, *fakeAttributes, string) {
	t.Helper()
	h, v, f := detailsHarness(t, map[string]fakeStep{"snapshots": {Stdout: snapshot}, "dump": {Stdout: tarOf(t, entries...)}})
	if set != nil {
		set(f)
	}
	var logs []string
	res, err := h.e.Restore(context.Background(), &state.RestoreSpec{
		Kind: state.BackupVolume, Snapshot: snapshotID, Mode: state.RestoreInPlace, Target: state.BackupTarget{Volume: volumeID}, Destination: dest,
	}, creds, collect(&logs))
	if err != nil {
		t.Fatal(err)
	}
	return res, v, f, strings.Join(logs, "\n")
}

func TestVolumeRestoreSetsDetails(t *testing.T) {
	t.Parallel()
	entries := []tarEntry{
		{Typeflag: tar.TypeDir, Name: "data/", Mode: 0o755, Xattrs: map[string]string{"user.root": "1"}},
		{Typeflag: tar.TypeReg, Name: "data/a", Body: "hi", Xattrs: map[string]string{"user.b": "2", "user.a": "1", "security.capability": "x", "trusted.x": "x"}},
		{Typeflag: tar.TypeReg, Name: "data/big", Xattrs: map[string]string{"user.x": strings.Repeat("x", storagevol.MaxAttributeBytes)}},
		{Typeflag: tar.TypeSymlink, Name: "data/s", Linkname: "/etc/passwd", Xattrs: map[string]string{"user.x": "x"}},
	}
	res, v, f, _ := restoreDetails(t, detailsSnapshot(), nil, entries...)
	want := []storagevol.FileAttributes{file("./", 0, "user.root", "1"), file("a", 0, "user.a", "1", "user.b", "2")}
	for i := range want {
		want[i].Modified = 0
	}
	a, _ := json.Marshal(f.wrote)
	if b, _ := json.Marshal(want); !bytes.Equal(a, b) {
		t.Errorf("wrote %s, want %s", a, b)
	}
	if *res.FileDetails != (state.FileDetails{Files: 2, Skipped: 1}) {
		t.Errorf("%+v", res.FileDetails)
	}
	for _, h := range readTar(t, v.Extracted) {
		if len(h.PAXRecords) != 0 {
			t.Errorf("Docker got %q", h.PAXRecords)
		}
	}
	// The files' helper is gone before the volume is written again.
	if n := len(v.Events); v.Events[n-1] != "write-details lr-v_0123456789abcdef" || v.Events[n-2] != "remove-helper" {
		t.Errorf("events %v", v.Events)
	}

	res, _, _, logs := restoreDetails(t, detailsSnapshot(), func(f *fakeAttributes) { f.prepare = errors.New("no image") }, entries...)
	if res.FileDetails.Missing != state.DetailsUnavailable || !strings.Contains(logs, "but not their details") {
		t.Errorf("%+v %s", res.FileDetails, logs)
	}

	// A backup from before: as today, and it says so.
	res, _, f, logs = restoreDetails(t, volumeSnapshots, nil, entries[0], tarEntry{Typeflag: tar.TypeReg, Name: "data/a", Body: "hi"})
	if res.FileDetails.Missing != state.DetailsNotInBackup || !strings.Contains(logs, "This backup has no file details") || len(f.wrote) != 0 {
		t.Errorf("%+v %s", res.FileDetails, logs)
	}
}

func TestExportAndImportCarryDetails(t *testing.T) {
	t.Parallel()
	// From a snapshot: the records of its tar.
	var out bytes.Buffer
	var kept int64
	in := tarOf(t, tarEntry{Typeflag: tar.TypeDir, Name: "data/", Mode: 0o755, Xattrs: map[string]string{"user.root": "1"}},
		tarEntry{Typeflag: tar.TypeReg, Name: "data/a", Body: "hi", Xattrs: map[string]string{"user.a": "1", "security.capability": "x"}})
	if err := rerootVolumeTar(&out, strings.NewReader(in), tarExtras{kept: &kept}); err != nil || kept != 2 {
		t.Fatal(kept, err)
	}
	hs := readTar(t, out.String())
	if hs[1].Name != "a" || hs[1].PAXRecords["SCHILY.xattr.user.a"] != "1" || hs[1].PAXRecords["SCHILY.xattr.security.capability"] != "" {
		t.Errorf("%+v", hs[1])
	}
	p := filepath.Join(t.TempDir(), "a.tar")
	if err := os.WriteFile(p, out.Bytes(), 0o600); err != nil {
		t.Fatal(err)
	}
	h, _, _ := detailsHarness(t, nil)
	c := h.e.collectAttributes()
	defer c.close()
	if _, err := convertArchive(io.Discard, p, archiveOptions{MaxBytes: 1 << 20, Keep: c}); err != nil || c.valid != 2 || c.err != nil {
		t.Fatal(c.valid, c.err, err)
	}
	r, err := c.list.reader()
	if err != nil {
		t.Fatal(err)
	}
	b, _ := io.ReadAll(r)
	if got := strings.Count(string(b), "\n"); got != 2 {
		t.Errorf("%s", b)
	}
}

// A Bucket can hold a million objects: the list and the join stay on disk.
func TestDetailsOfManyFilesNeedLittleMemory(t *testing.T) {
	n := 200_000 // with 1,000,000: 25 MiB of heap, 6 MiB of list
	if testing.Short() {
		n = 50_000
	}
	h, _, _ := detailsHarness(t, nil)
	l, err := h.e.newFileList()
	if err != nil {
		t.Fatal(err)
	}
	defer l.close()
	for i := range n {
		f := file(fmt.Sprintf("b/%07d", i), 0, "user.etag", fmt.Sprintf("%032d", i), "user.content-type", "image/png")
		f.Modified = 7
		if err := l.add(f); err != nil {
			t.Fatal(err)
		}
	}
	pr, pw := io.Pipe()
	go func() {
		tw := tar.NewWriter(pw)
		_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: "data/b/"})
		for i := range n {
			_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: fmt.Sprintf("data/b/%07d", i), ModTime: time.Unix(7, 0)})
		}
		_ = pw.CloseWithError(tw.Close())
	}()
	var peak uint64
	var written int64
	d := &state.FileDetails{}
	if err := copyVolumeTar(writerFunc(func(p []byte) (int, error) {
		if before := written >> 27; (written+int64(len(p)))>>27 != before {
			var m runtime.MemStats
			runtime.ReadMemStats(&m)
			peak = max(peak, m.HeapAlloc)
		}
		written += int64(len(p))
		return len(p), nil
	}), pr, l, d, nopLog); err != nil {
		t.Fatal(err)
	}
	t.Logf("%d files, list %d MiB on disk, tar %d MiB, heap at most %d MiB", n, l.size>>20, written>>20, peak>>20)
	if d.Files != int64(n) || d.Skipped != 0 || peak > 64<<20 {
		t.Errorf("%+v, heap %d", d, peak)
	}
}
