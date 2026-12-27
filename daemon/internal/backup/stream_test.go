package backup

import (
	"archive/tar"
	"bytes"
	"context"
	"errors"
	"io"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
	"github.com/vantezzen/launchroom/daemon/internal/transfer/transfertest"
)

const streamVolume = "lr-v_0123456789abcdef"

type streamSide struct {
	h *harness
	v *fakeVolumes
	a *fakeAttributes
}

func newSide(t *testing.T, d *transfertest.Dashboard) streamSide {
	t.Helper()
	h, v, a := detailsHarness(t, nil)
	h.e.o.Streams = d
	h.e.o.StreamTimes = transfer.Times{First: time.Second, Stalled: time.Second, Poll: time.Millisecond, Backoff: time.Millisecond}
	return streamSide{h, v, a}
}

func (s streamSide) send(ctx context.Context, d *transfertest.Dashboard) (*state.DataExportResult, error) {
	r, err := s.h.e.SendVolume(ctx, &state.VolumeExportSpec{Volume: volumeID, Transfer: state.TransferTarget{ID: "dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R0", ChunkBytes: d.ChunkBytes, Stream: true}}, nopLog, nopProgress)
	if err != nil {
		d.Fail()
		return nil, err
	}
	d.Complete(transfer.Result{SizeBytes: r.SizeBytes, Chunks: r.Chunks, SHA256: string(r.SHA256)})
	return r, nil
}

func (s streamSide) receive(ctx context.Context, d *transfertest.Dashboard, expect int64) (*state.DataImportResult, error) {
	return s.h.e.ReceiveVolume(ctx, 1, &state.VolumeImportSpec{Mode: state.ImportRun, Volume: volumeID, Replace: true,
		Stream: &state.TransferStreamRef{ID: "dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R0", ChunkBytes: d.ChunkBytes, ExpectBytes: expect}}, nopLog, nopProgress)
}

func streamPair(t *testing.T) (*transfertest.Dashboard, streamSide, streamSide) {
	t.Helper()
	d := &transfertest.Dashboard{ChunkBytes: 700, Window: 3}
	src, dst := newSide(t, d), newSide(t, d)
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	for _, h := range []*tar.Header{
		{Name: "data/", Typeflag: tar.TypeDir, Mode: 0o700, Uid: 999, Gid: 999},
		{Name: "data/PG_VERSION", Typeflag: tar.TypeReg, Mode: 0o600, Uid: 999, Gid: 999, Size: 3},
		{Name: "data/base/", Typeflag: tar.TypeDir, Mode: 0o700, Uid: 999, Gid: 999},
		{Name: "data/base/1", Typeflag: tar.TypeReg, Mode: 0o600, Uid: 999, Gid: 999, Size: 5000},
		{Name: "data/base/2", Typeflag: tar.TypeLink, Linkname: "data/base/1"},
		{Name: "data/mysql.sock", Typeflag: tar.TypeSymlink, Linkname: "/var/run/mysqld/mysqld.sock"},
		{Name: "data/pipe", Typeflag: tar.TypeFifo},
	} {
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		_, _ = tw.Write(bytes.Repeat([]byte("x"), int(h.Size)))
	}
	_ = tw.Close()
	src.v.Archive = b.String()
	src.a.files = []storagevol.FileAttributes{file("PG_VERSION", 3, "user.a", "1")}
	src.a.files[0].Modified = 0
	return d, src, dst
}

func TestVolumeStream(t *testing.T) {
	d, src, dst := streamPair(t)
	type out struct {
		r   *state.DataExportResult
		err error
	}
	sent := make(chan out, 1)
	go func() {
		r, err := src.send(t.Context(), d)
		sent <- out{r, err}
	}()
	in, err := dst.receive(t.Context(), d, 6000)
	ex := <-sent
	if err != nil || ex.err != nil {
		t.Fatalf("%v, %v", ex.err, err)
	}
	if !in.Verified || in.SizeBytes != ex.r.SizeBytes || in.Chunks != ex.r.Chunks || in.SHA256 != ex.r.SHA256 || in.Files != ex.r.Files || in.ContentBytes != ex.r.ContentBytes {
		t.Fatalf("sent %+v\nreceived %+v", ex.r, in)
	}
	if in.Files != 5 || in.ContentBytes != 5003 || in.FileDetails.Files != 1 || in.FileDetails.Missing != "" || ex.r.FileDetails.Files != 1 {
		t.Fatalf("%+v %+v", in, in.FileDetails)
	}
	var got []string
	tr := tar.NewReader(strings.NewReader(dst.v.Extracted))
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		got = append(got, h.Name)
		if h.Name == "data/" && (h.Uid != 999 || h.Mode != 0o700) {
			t.Errorf("the volume's own folder: %+v", h)
		}
	}
	if want := []string{"data/", "data/PG_VERSION", "data/base/", "data/base/1", "data/base/2", "data/mysql.sock"}; !slices.Equal(got, want) {
		t.Errorf("extracted %v", got)
	}
	if len(dst.a.contents) != 2 || string(dst.a.contents[1].Path) != "base/1" || dst.a.contents[1].Size != 5000 {
		t.Errorf("checked %+v", dst.a.contents)
	}
	order := strings.Join(dst.v.Events, ",")
	if !strings.HasSuffix(order, "extract /,remove-helper,write-details "+streamVolume+",verify "+streamVolume) || !strings.Contains(order, "remove-volume "+streamVolume) {
		t.Errorf("order: %s", order)
	}
	if slices.Contains(src.v.ReadOnly, false) {
		t.Error("the source was mounted writable")
	}
}

func TestVolumeStreamRefusals(t *testing.T) {
	t.Run("in use at the start", func(t *testing.T) {
		d, src, _ := streamPair(t)
		src.v.Users = []docker.Container{{Name: "app", Volumes: []string{streamVolume}}}
		ctx, cancel := context.WithTimeout(t.Context(), 50*time.Millisecond)
		defer cancel()
		if _, err := src.send(ctx, d); err == nil || d.Sent != 0 {
			t.Fatalf("%v, %d sent", err, d.Sent)
		}
		if err := src.h.e.unused(t.Context(), docker.Volume{Name: streamVolume}, 0); refusalOf(err) != state.StreamSourceInUse {
			t.Fatalf("%v", err)
		}
		src.v.Users[0].Labels = map[string]string{names.LabelHelper: names.HelperStorageData}
		if err := src.h.e.unused(t.Context(), docker.Volume{Name: streamVolume}, 0); err != nil {
			t.Fatalf("a measuring helper counts: %v", err)
		}
	})
	t.Run("in use at the end", func(t *testing.T) {
		d, src, _ := streamPair(t)
		d.Window = 100
		d.After = func(op string, _ int) error {
			if op == "put" {
				src.v.mu.Lock()
				defer src.v.mu.Unlock()
				src.v.Users = []docker.Container{{Name: "app", Volumes: []string{streamVolume}}}
			}
			return nil
		}
		if _, err := src.send(t.Context(), d); refusalOf(err) != state.StreamSourceInUse {
			t.Fatalf("%v", err)
		}
	})
	t.Run("not on the disk", func(t *testing.T) {
		d, src, dst := streamPair(t)
		dst.a.differs = []byte("base/1")
		go func() { _, _ = src.send(t.Context(), d) }()
		if r, err := dst.receive(t.Context(), d, 6000); r != nil || refusalOf(err) != state.StreamTargetDiffers || !strings.Contains(err.Error(), "base/1") {
			t.Fatalf("%+v %v", r, err)
		}
	})
	t.Run("damaged on the way", func(t *testing.T) {
		d, src, dst := streamPair(t)
		d.Damage = func(n int, b []byte) []byte {
			if n == 4 { // in the middle of a file
				b[0] ^= 1
			}
			return b
		}
		go func() { _, _ = src.send(t.Context(), d) }()
		if _, err := dst.receive(t.Context(), d, 6000); refusalOf(err) != state.StreamDiffers || len(dst.a.contents) != 0 {
			t.Fatalf("%v", err)
		}
	})
	t.Run("a damaged entry", func(t *testing.T) {
		d, src, dst := streamPair(t)
		d.Damage = func(n int, b []byte) []byte {
			if n == 0 {
				clear(b[:600])
				b[3] = 'x'
			}
			return b
		}
		go func() { _, _ = src.send(t.Context(), d) }()
		if _, err := dst.receive(t.Context(), d, 6000); refusalOf(err) != state.StreamDiffers {
			t.Fatalf("%v", err)
		}
	})
	t.Run("no room", func(t *testing.T) {
		d, _, dst := streamPair(t)
		dst.h.e.o.StageFree = func() (int64, bool) { return transfer.DiskMargin + 100, true }
		if _, err := dst.receive(t.Context(), d, 6000); refusalOf(err) != state.StreamNoSpace || slices.Contains(dst.v.Events, "remove-volume "+streamVolume) {
			t.Fatalf("%v %v", err, dst.v.Events)
		}
	})
	t.Run("disk full", func(t *testing.T) {
		d, src, dst := streamPair(t)
		full := &fullVolumes{fakeVolumes: dst.v}
		dst.h.e.o.Volumes = full
		go func() { _, _ = src.send(t.Context(), d) }()
		if _, err := dst.receive(t.Context(), d, 6000); refusalOf(err) != state.StreamNoSpace {
			t.Fatalf("%v", err)
		}
	})
	t.Run("the source stops", func(t *testing.T) {
		d, src, dst := streamPair(t)
		src.v.Archive = src.v.Archive[:3000]
		go func() { _, _ = src.send(t.Context(), d) }()
		if r, err := dst.receive(t.Context(), d, 6000); err == nil || len(dst.a.contents) != 0 {
			t.Fatalf("%+v %v", r, err)
		}
	})
	t.Run("no helper to check with", func(t *testing.T) {
		d, _, dst := streamPair(t)
		dst.a.prepare = errors.New("no image")
		if _, err := dst.receive(t.Context(), d, 6000); err == nil || len(dst.v.Events) != 0 {
			t.Fatalf("%v %v", err, dst.v.Events)
		}
	})
}

// fullVolumes runs out of space while the archive is still coming.
type fullVolumes struct{ *fakeVolumes }

func (f *fullVolumes) StreamToContainer(_ context.Context, _, _ string, r io.Reader) error {
	_, _ = io.CopyN(io.Discard, r, 1000)
	return errors.New("Error response from daemon: write /data/base/1: no space left on device")
}
