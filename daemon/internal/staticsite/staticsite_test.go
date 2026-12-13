package staticsite

import (
	"archive/tar"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type entry struct {
	name, body, link string
	typ              byte
}

func tarOf(t *testing.T, entries ...entry) []byte {
	t.Helper()
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	mt := time.Date(2026, 12, 1, 10, 0, 0, 0, time.UTC)
	for _, e := range entries {
		h := &tar.Header{Name: e.name, Typeflag: e.typ, Mode: 0o644, ModTime: mt, Linkname: e.link}
		if e.typ == 0 {
			h.Typeflag = tar.TypeReg
		}
		if h.Typeflag == tar.TypeReg {
			h.Size = int64(len(e.body))
		}
		if h.Typeflag == tar.TypeDir {
			h.Mode = 0o755
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		if h.Typeflag == tar.TypeReg {
			if _, err := tw.Write([]byte(e.body)); err != nil {
				t.Fatal(err)
			}
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return buf.Bytes()
}

var big = strings.Repeat("console.log('launchroom');\n", 200)

func siteTar(t *testing.T) []byte {
	return tarOf(t,
		entry{name: "dist/", typ: tar.TypeDir},
		entry{name: "dist/index.html", body: "<!doctype html><title>x</title>" + strings.Repeat(" ", 300)},
		entry{name: "dist/assets/", typ: tar.TypeDir},
		entry{name: "dist/assets/app-1a2b.js", body: big},
		entry{name: "dist/assets/logo.png", body: "\x89PNG"},
		entry{name: "dist/assets/same.js", typ: tar.TypeLink, link: "dist/assets/app-1a2b.js"},
		entry{name: "dist/escape", typ: tar.TypeSymlink, link: "/etc/passwd"},
		entry{name: "dist/.env.production", body: "SECRET=1"},
		entry{name: "dist/.git/", typ: tar.TypeDir},
		entry{name: "dist/.git/config", body: "x"},
		entry{name: "dist/.well-known/security.txt", body: "Contact: a@b"},
	)
}

func TestExtract(t *testing.T) {
	dst := t.TempDir()
	c, err := extract(bytes.NewReader(siteTar(t)), dst, limits{MaxBytes: 1 << 20, MaxFiles: 100})
	if err != nil {
		t.Fatal(err)
	}
	if c.Files != 5 || c.Skipped != 4 {
		t.Fatalf("files %d skipped %d", c.Files, c.Skipped)
	}
	for _, f := range []string{"index.html", "assets/app-1a2b.js", "assets/logo.png", "assets/same.js", ".well-known/security.txt"} {
		if _, err := os.Stat(filepath.Join(dst, f)); err != nil {
			t.Errorf("%s: %v", f, err)
		}
	}
	for _, f := range []string{"escape", ".env.production", ".git"} {
		if _, err := os.Lstat(filepath.Join(dst, f)); err == nil {
			t.Errorf("%s was written", f)
		}
	}
	st, _ := os.Stat(filepath.Join(dst, "index.html"))
	if !st.ModTime().Equal(time.Date(2026, 12, 1, 10, 0, 0, 0, time.UTC)) {
		t.Errorf("mtime %v", st.ModTime())
	}

	if err := precompress(dst, &c, limits{}); err != nil {
		t.Fatal(err)
	}
	for f, want := range map[string]bool{
		"assets/app-1a2b.js.zst": true, "assets/app-1a2b.js.gz": true,
		"index.html.gz": true, "assets/logo.png.gz": false, ".well-known/security.txt.gz": false,
	} {
		if _, err := os.Stat(filepath.Join(dst, f)); (err == nil) != want {
			t.Errorf("%s exists=%v, want %v", f, err == nil, want)
		}
	}
	gz, _ := os.ReadFile(filepath.Join(dst, "assets/app-1a2b.js.gz"))
	if len(gz) >= len(big) {
		t.Errorf("gzip copy not smaller: %d", len(gz))
	}
}

func TestExtractRefuses(t *testing.T) {
	cases := map[string]struct {
		tar  []byte
		lim  limits
		want error
		msg  string
	}{
		"traversal":  {tar: tarOf(t, entry{name: "dist/../etc/passwd", body: "x"}), lim: limits{MaxBytes: 10, MaxFiles: 10}, msg: "unsafe name"},
		"absolute":   {tar: tarOf(t, entry{name: "/dist/x", body: "x"}), lim: limits{MaxBytes: 10, MaxFiles: 10}, msg: "unsafe name"},
		"other top":  {tar: tarOf(t, entry{name: "dist/a", body: "x"}, entry{name: "other/b", body: "x"}), lim: limits{MaxBytes: 10, MaxFiles: 10}, msg: "unsafe name"},
		"too large":  {tar: tarOf(t, entry{name: "dist/a", body: "0123456789x"}), lim: limits{MaxBytes: 10, MaxFiles: 10}, want: errTooLarge},
		"too many":   {tar: tarOf(t, entry{name: "dist/a", body: "x"}, entry{name: "dist/b", body: "y"}), lim: limits{MaxBytes: 10, MaxFiles: 1}, want: errTooManyFiles},
		"empty":      {tar: tarOf(t), lim: limits{MaxBytes: 10, MaxFiles: 10}, want: errNoRoot},
		"disk":       {tar: tarOf(t, entry{name: "dist/a", body: strings.Repeat("x", diskCheckEvery)}), lim: limits{MaxBytes: 1 << 30, MaxFiles: 10, Free: func() error { return errDisk }}, want: errDisk},
		"link first": {tar: tarOf(t, entry{name: "dist/a", typ: tar.TypeLink, link: "dist/missing"}), lim: limits{MaxBytes: 10, MaxFiles: 10}},
	}
	for name, c := range cases {
		_, err := extract(bytes.NewReader(c.tar), t.TempDir(), c.lim)
		switch {
		case c.want != nil && !errors.Is(err, c.want):
			t.Errorf("%s: %v, want %v", name, err, c.want)
		case c.msg != "" && (err == nil || !strings.Contains(err.Error(), c.msg)):
			t.Errorf("%s: %v, want %q", name, err, c.msg)
		case c.want == nil && c.msg == "" && err != nil:
			t.Errorf("%s: %v", name, err)
		}
	}
}

type fakeDocker struct {
	mu      sync.Mutex
	archive map[string][]byte // root -> tar
	pulled  []string
	created []*docker.ContainerCreate
	removed int
	pullErr error
	volumes []string
}

func (f *fakeDocker) ListContainers(context.Context, map[string]string) ([]docker.Container, error) {
	return nil, nil
}

func (f *fakeDocker) CreateContainer(_ context.Context, cc *docker.ContainerCreate) (string, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.created = append(f.created, cc)
	return "c1", nil
}

func (f *fakeDocker) RemoveContainer(context.Context, string) error {
	f.mu.Lock()
	f.removed++
	f.mu.Unlock()
	return nil
}

func (f *fakeDocker) CreateVolume(_ context.Context, v docker.VolumeCreate) error {
	f.volumes = append(f.volumes, v.Name)
	return nil
}

func (f *fakeDocker) ImagePresent(context.Context, string) (bool, error) { return false, nil }

func (f *fakeDocker) PullImage(_ context.Context, ref string) error {
	f.pulled = append(f.pulled, ref)
	return f.pullErr
}

func (f *fakeDocker) StreamFromContainer(_ context.Context, _ string, src string) (io.ReadCloser, error) {
	raw, ok := f.archive[src]
	if !ok {
		return nil, docker.ErrNotFound
	}
	return io.NopCloser(bytes.NewReader(raw)), nil
}

const img = state.ImageRef("127.0.0.1:5000/apps/svc_01j9z8x7w6v5t4s3r2q1p0n9n2@sha256:4b5e57f6eb2f42b9039b3d1e13929295f231749c510cbe341cd68036d9af97e2")

func spec(root state.ContainerPath) state.StaticSiteSpec {
	return state.StaticSiteSpec{ID: state.StaticSiteIDFor(img, root), Image: img, Root: root, Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9N2"}
}

func TestManagerCopiesAndCollects(t *testing.T) {
	dir := t.TempDir()
	fd := &fakeDocker{archive: map[string][]byte{"/app/dist": siteTar(t)}}
	now := time.Date(2026, 12, 13, 12, 0, 0, 0, time.UTC)
	changed := 0
	m, err := New(t.Context(), Options{ServerID: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", Docker: fd, Dir: dir, Now: func() time.Time { return now }, OnChange: func() { changed++ }})
	if err != nil {
		t.Fatal(err)
	}
	if len(m.Token()) != 32 {
		t.Fatalf("token %q", m.Token())
	}
	sp, missing := spec("/app/dist"), spec("/app/out")
	m.SetSites([]state.StaticSiteSpec{sp, missing})
	if st := m.Status(); len(st) != 2 || st[0].State != state.StaticSitePending {
		t.Fatalf("status %+v", st)
	}
	for {
		next, ok := m.next()
		if !ok {
			break
		}
		m.copy(t.Context(), next)
	}
	if root, ok := m.Root(sp.ID); !ok || root != names.CaddyStaticMount+"/sites/"+string(sp.ID)+"/files" {
		t.Fatalf("root %q %v", root, ok)
	}
	byID := map[state.StaticSiteID]state.StaticSiteStatus{}
	for _, s := range m.Status() {
		byID[s.ID] = s
	}
	if s := byID[sp.ID]; s.State != state.StaticSiteReady || s.Files != 5 {
		t.Fatalf("ready %+v", s)
	}
	if s := byID[missing.ID]; s.State != state.StaticSiteFailed || s.Failure != state.StaticFailureNoRoot {
		t.Fatalf("missing root %+v", s)
	}
	if changed != 2 || fd.removed != 2 {
		t.Fatalf("changed %d removed %d", changed, fd.removed)
	}
	cc := fd.created[0]
	if !names.ReStaticHelper.MatchString(cc.Name) || cc.Config.Labels[names.LabelHelper] != names.HelperStatic || cc.HostConfig.NetworkMode != "none" || !cc.Config.NetworkDisabled {
		t.Fatalf("helper %+v %+v", cc.Config, cc.HostConfig)
	}
	// A failed copy waits before the next try.
	if _, ok := m.next(); ok {
		t.Fatal("retried at once")
	}
	now = now.Add(retryFirst)
	if next, ok := m.next(); !ok || next.ID != missing.ID {
		t.Fatal("not retried after the backoff")
	}
	var md meta
	raw, _ := os.ReadFile(filepath.Join(dir, "sites", string(sp.ID), metaFile))
	if json.Unmarshal(raw, &md) != nil || md.Files != 5 || md.Root != "/app/dist" {
		t.Fatalf("meta %s", raw)
	}

	// A restart picks the finished site up without copying again.
	m2, err := New(t.Context(), Options{ServerID: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", Docker: fd, Dir: dir, Now: func() time.Time { return now }})
	if err != nil {
		t.Fatal(err)
	}
	if m2.Token() != m.Token() {
		t.Fatal("token changed")
	}
	m2.SetSites([]state.StaticSiteSpec{sp})
	if _, ok := m2.Root(sp.ID); !ok {
		t.Fatal("finished site not picked up")
	}
	if _, ok := m2.next(); ok {
		t.Fatal("finished site copied again")
	}

	// Unlisted: kept for the grace period, then deleted.
	m2.SetSites(nil)
	if len(m2.Status()) != 0 {
		t.Fatal("unlisted site still reported")
	}
	m2.collect()
	if _, err := os.Stat(filepath.Join(dir, "sites", string(sp.ID))); err != nil {
		t.Fatal("deleted before the grace period")
	}
	now = now.Add(unlistedGrace)
	m2.collect()
	if _, err := os.Stat(filepath.Join(dir, "sites", string(sp.ID))); !os.IsNotExist(err) {
		t.Fatalf("not deleted: %v", err)
	}
	// Listed again before the grace ends: kept.
}

func TestManagerKeepsSitesBeforeTheFirstState(t *testing.T) {
	dir := t.TempDir()
	fd := &fakeDocker{archive: map[string][]byte{"/app/dist": siteTar(t)}}
	now := time.Now()
	m, _ := New(t.Context(), Options{Docker: fd, Dir: dir, Now: func() time.Time { return now }})
	sp := spec("/app/dist")
	m.SetSites([]state.StaticSiteSpec{sp})
	next, _ := m.next()
	m.copy(t.Context(), next)
	m2, _ := New(t.Context(), Options{Docker: fd, Dir: dir, Now: func() time.Time { return now.Add(time.Hour) }})
	m2.collect()
	if _, ok := m2.Root(sp.ID); !ok {
		t.Fatal("a site was deleted before any NodeState listed sites")
	}
}

func TestManagerFailures(t *testing.T) {
	cases := map[string]struct {
		fd   *fakeDocker
		free func(string) (int64, bool)
		want state.StaticSiteFailure
	}{
		"pull":  {&fakeDocker{pullErr: errors.New("unauthorized")}, nil, state.StaticFailureImage},
		"disk":  {&fakeDocker{archive: map[string][]byte{}}, func(string) (int64, bool) { return 100, true }, state.StaticFailureDisk},
		"large": {&fakeDocker{archive: map[string][]byte{"/app/dist": tarOf(t, entry{name: "dist/a", body: "x"})}}, nil, ""},
	}
	for name, c := range cases {
		m, err := New(t.Context(), Options{Docker: c.fd, Dir: t.TempDir(), FreeMB: c.free})
		if err != nil {
			t.Fatal(err)
		}
		sp := spec("/app/dist")
		m.SetSites([]state.StaticSiteSpec{sp})
		m.copy(t.Context(), sp)
		st := m.Status()[0]
		if c.want == "" {
			if st.State != state.StaticSiteReady {
				t.Errorf("%s: %+v", name, st)
			}
			continue
		}
		if st.State != state.StaticSiteFailed || st.Failure != c.want || st.Message == "" {
			t.Errorf("%s: %+v", name, st)
		}
	}
	// A spec whose id isn't its image's is never copied.
	m, _ := New(t.Context(), Options{Docker: &fakeDocker{}, Dir: t.TempDir()})
	bad := spec("/app/dist")
	bad.Root = "/app/other"
	m.SetSites([]state.StaticSiteSpec{bad})
	m.copy(t.Context(), bad)
	if st := m.Status()[0]; st.Failure != state.StaticFailureInternal {
		t.Fatalf("bad id: %+v", st)
	}
}

func TestNewCreatesTheVolumeBesideDocker(t *testing.T) {
	fd := &fakeDocker{}
	dir := filepath.Join(t.TempDir(), "missing")
	// The fake can't create the folder like Docker would: New fails after
	// asking for the volume, which is what the test checks.
	_, _ = New(t.Context(), Options{Docker: fd, Dir: dir})
	if len(fd.volumes) != 1 || fd.volumes[0] != names.StaticVolume {
		t.Fatalf("volumes %v", fd.volumes)
	}
}
