//go:build linux

package storagetools

import (
	"bytes"
	"context"
	"crypto/rand"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func must(t *testing.T, errs ...error) {
	t.Helper()
	for _, err := range errs {
		if err != nil {
			t.Fatal(err)
		}
	}
}

type pair struct {
	t        *testing.T
	src, dst string
}

func newPair(t *testing.T) *pair {
	return &pair{t: t, src: t.TempDir(), dst: t.TempDir()}
}

func (p *pair) write(rel, content string) string {
	p.t.Helper()
	f := filepath.Join(p.src, rel)
	must(p.t, os.MkdirAll(filepath.Dir(f), 0o750), os.WriteFile(f, []byte(content), 0o640))
	return f
}

func (p *pair) read(rel string) string {
	p.t.Helper()
	b, err := os.ReadFile(filepath.Join(p.dst, rel))
	must(p.t, err)
	return string(b)
}

func (p *pair) run(pass state.VolumeCopyPass, fence time.Time) *storagevol.Copy {
	p.t.Helper()
	zero := int64(0)
	out, err := (&Copier{Source: p.src, Target: p.dst, Pass: pass, Fence: fence, Reserve: &zero}).Run(context.Background())
	must(p.t, err)
	return out
}

func (p *pair) verified(out *storagevol.Copy) {
	p.t.Helper()
	if !out.Verified || out.Refusal != "" {
		p.t.Fatalf("not verified: %+v", out)
	}
}

func TestCopyKeepsEverything(t *testing.T) {
	p := newPair(t)
	p.write("a/b/plain", "hello")
	p.write("empty", "")
	p.write("name with \n newline", "x")
	linked := p.write("one", "shared")
	must(t, os.Link(linked, filepath.Join(p.src, "a/two")), os.Symlink("/etc/passwd", filepath.Join(p.src, "sym")),
		os.Symlink("nowhere", filepath.Join(p.src, "dangling")), unix.Mkfifo(filepath.Join(p.src, "pipe"), 0o600),
		os.Mkdir(filepath.Join(p.src, "setgid"), 0o750), unix.Chmod(filepath.Join(p.src, "setgid"), 0o2770),
		unix.Chmod(p.write("tool", "#!"), 0o4755), os.Mkdir(filepath.Join(p.src, "closed"), 0o500))
	attr := unix.Setxattr(filepath.Join(p.src, "a/b/plain"), "user.note", []byte("kept"), 0) == nil
	fd, err := unix.Socket(unix.AF_UNIX, unix.SOCK_STREAM, 0)
	must(t, err)
	defer func() { _ = unix.Close(fd) }()
	must(t, os.Chdir(p.src), unix.Bind(fd, &unix.SockaddrUnix{Name: "sock"}))
	hole, err := os.Create(filepath.Join(p.src, "holes"))
	must(t, err)
	_, err = hole.WriteAt([]byte("start"), 0)
	must(t, err)
	_, err = hole.WriteAt([]byte("middle"), 64<<20)
	must(t, err, hole.Truncate(256<<20), hole.Close())
	old := time.Date(2001, 2, 3, 4, 5, 6, 789, time.UTC)
	must(t, os.Chtimes(filepath.Join(p.src, "a/b"), old, old), unix.UtimesNanoAt(unix.AT_FDCWD, filepath.Join(p.src, "sym"), []unix.Timespec{{Sec: 5}, {Sec: 7}}, unix.AT_SYMLINK_NOFOLLOW))

	out := p.run(state.CopyFinal, time.Time{})
	p.verified(out)
	if p.read("a/b/plain") != "hello" || p.read("name with \n newline") != "x" || p.read("a/two") != "shared" {
		t.Error("content differs")
	}
	stat := func(rel string) (st unix.Stat_t) {
		must(t, unix.Lstat(filepath.Join(p.dst, rel), &st))
		return st
	}
	if a, b := stat("one"), stat("a/two"); a.Ino != b.Ino || a.Nlink != 2 {
		t.Error("the hard link became two files")
	}
	if st := stat("tool"); st.Mode&0o7777 != 0o4755 {
		t.Errorf("setuid bit: %o", st.Mode)
	}
	if st := stat("setgid"); st.Mode&0o7777 != 0o2770 {
		t.Errorf("setgid folder: %o", st.Mode)
	}
	if st := stat("holes"); st.Size != 256<<20 || st.Blocks*512 > 8<<20 {
		t.Errorf("holes were filled: %d of %d", st.Blocks*512, st.Size)
	}
	if st := stat("a/b"); st.Mtim.Sec != old.Unix() {
		t.Error("folder time lost")
	}
	if st := stat("sym"); st.Mtim.Sec != 7 {
		t.Error("link time lost")
	}
	if to, _ := os.Readlink(filepath.Join(p.dst, "sym")); to != "/etc/passwd" {
		t.Errorf("link target %q", to)
	}
	if _, err := os.Lstat(filepath.Join(p.dst, "sock")); err == nil {
		t.Error("a socket was copied")
	}
	b := make([]byte, 16)
	if n, err := unix.Getxattr(filepath.Join(p.dst, "a/b/plain"), "user.note", b); attr && (err != nil || string(b[:n]) != "kept") {
		t.Errorf("attribute lost: %v", err)
	}
	if again := p.run(state.CopyFinal, time.Now().Add(time.Hour)); again.CopiedBytes != 0 || !again.Verified {
		t.Errorf("an unchanged volume was copied again: %+v", again)
	}
}

// TestCopyFence: a file changed without a new size or mtime is only visible
// by its ctime, or by its content when there is no fence.
func TestCopyFence(t *testing.T) {
	for name, fence := range map[string]func(start time.Time) time.Time{
		"fence": func(s time.Time) time.Time { return s }, "content": func(time.Time) time.Time { return time.Time{} },
	} {
		t.Run(name, func(t *testing.T) {
			p := newPair(t)
			f := p.write("db", "old content")
			at := time.Unix(1e9, 0)
			must(t, os.Chtimes(f, at, at))
			start := time.Now()
			if out := p.run(state.CopyLive, time.Time{}); out.Verified || out.Refusal != "" {
				t.Fatalf("live pass: %+v", out)
			}
			must(t, os.WriteFile(f, []byte("new content"), 0o600), os.Chtimes(f, at, at))
			p.verified(p.run(state.CopyFinal, fence(start)))
			if got := p.read("db"); got != "new content" {
				t.Fatalf("the change was missed: %q", got)
			}
		})
	}
}

func TestCopyFollowsChanges(t *testing.T) {
	p := newPair(t)
	p.write("gone", "x")
	p.write("dir/file", "x")
	p.write("becomes-dir", "x")
	p.write("becomes-file/x", "x")
	one := p.write("h1", "same")
	must(t, os.Link(one, filepath.Join(p.src, "h2")))
	p.run(state.CopyLive, time.Time{})
	must(t, os.WriteFile(filepath.Join(p.dst, tempPrefix+"0011"), []byte("left"), 0o600))
	must(t, os.Remove(filepath.Join(p.src, "gone")), os.RemoveAll(filepath.Join(p.src, "dir")), os.Remove(filepath.Join(p.src, "becomes-dir")),
		os.RemoveAll(filepath.Join(p.src, "becomes-file")), os.Remove(filepath.Join(p.src, "h2")))
	p.write("becomes-dir/x", "y")
	p.write("becomes-file", "y")
	// The link is split into two files with equal size and time.
	st, err := os.Stat(one)
	must(t, err)
	must(t, os.Chtimes(p.write("h2", "same"), st.ModTime(), st.ModTime()))
	if out := p.run(state.CopyLive, time.Time{}); out.Refusal != "" {
		t.Fatalf("%+v", out)
	}
	if _, err := os.Stat(filepath.Join(p.dst, "gone")); err != nil {
		t.Error("a live pass deletes files")
	}
	if _, err := os.Stat(filepath.Join(p.dst, tempPrefix+"0011")); err == nil {
		t.Error("an interrupted file stayed")
	}
	p.verified(p.run(state.CopyFinal, time.Time{}))
	for _, rel := range []string{"gone", "dir"} {
		if _, err := os.Stat(filepath.Join(p.dst, rel)); err == nil {
			t.Errorf("%s stayed", rel)
		}
	}
	a, errA := os.Stat(filepath.Join(p.dst, "h1"))
	b, errB := os.Stat(filepath.Join(p.dst, "h2"))
	must(t, errA, errB)
	if os.SameFile(a, b) {
		t.Error("two files share one copy")
	}
}

func TestCopyRefusals(t *testing.T) {
	p := newPair(t)
	p.write("f", strings.Repeat("x", 1<<20))
	huge := int64(1) << 60
	out, err := (&Copier{Source: p.src, Target: p.dst, Pass: state.CopyLive, Reserve: &huge}).Run(context.Background())
	must(t, err)
	if out.Refusal != state.CopyNoSpace || out.NeededBytes < huge || out.FreeBytes <= 0 {
		t.Errorf("%+v", out)
	}
	if list, _ := os.ReadDir(p.dst); len(list) != 0 {
		t.Error("something was written before the refusal")
	}
	c := &Copier{out: &storagevol.Copy{}, reserve: huge}
	fd, err := unix.Open(p.dst, openDirFlags, 0)
	must(t, err)
	c.target = fd
	if err := c.written(spaceEvery); err == nil {
		t.Error("the copy went on below the reserve")
	}
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if _, err := (&Copier{Source: p.src, Target: p.dst, Pass: state.CopyLive}).Run(ctx); err == nil {
		t.Error("a cancelled copy succeeded")
	}
}

// TestCopySourceChanged writes while the final pass runs.
func TestCopySourceChanged(t *testing.T) {
	p := newPair(t)
	for i := range 40 {
		p.write("f"+string(rune('a'+i)), strings.Repeat("x", 1<<20))
	}
	f, err := os.OpenFile(filepath.Join(p.src, "fa"), os.O_WRONLY, 0)
	must(t, err)
	stop, done := make(chan struct{}), make(chan struct{})
	go func() {
		defer close(done)
		for i := 0; ; i++ {
			select {
			case <-stop:
				return
			default:
				_, _ = f.WriteAt([]byte{byte(i)}, 0)
				time.Sleep(time.Millisecond)
			}
		}
	}()
	out := p.run(state.CopyFinal, time.Time{})
	close(stop)
	<-done
	if out.Refusal != state.CopySourceChanged || out.Verified {
		t.Fatalf("%+v", out)
	}
}

func TestVerifyNotices(t *testing.T) {
	for name, damage := range map[string]func(dst string) error{
		"missing": func(d string) error { return os.Remove(filepath.Join(d, "f")) },
		"extra":   func(d string) error { return os.WriteFile(filepath.Join(d, "x"), nil, 0o600) },
		"mode":    func(d string) error { return os.Chmod(filepath.Join(d, "f"), 0o600) },
		"size":    func(d string) error { return os.Truncate(filepath.Join(d, "f"), 1) },
		"type":    func(d string) error { return os.Remove(filepath.Join(d, "l")) },
	} {
		t.Run(name, func(t *testing.T) {
			p := newPair(t)
			p.write("f", "abc")
			must(t, os.Symlink("f", filepath.Join(p.src, "l")))
			p.verified(p.run(state.CopyFinal, time.Time{}))
			must(t, damage(p.dst))
			src, err := openRoot(p.src)
			must(t, err)
			defer src.close()
			dst, err := openRoot(p.dst)
			must(t, err)
			defer dst.close()
			c := &Copier{granularity: 1, out: &storagevol.Copy{}}
			if err := c.verify(context.Background(), src, dst, map[inode]inode{}, map[inode]inode{}); err == nil {
				t.Error("not noticed")
			}
		})
	}
}

func TestEmptyAndMeasure(t *testing.T) {
	p := newPair(t)
	outside := p.write("keep/me", "x")
	big := make([]byte, 1<<20)
	_, _ = rand.Read(big)
	must(t, os.MkdirAll(filepath.Join(p.dst, "a/b/c"), 0o700), os.WriteFile(filepath.Join(p.dst, "a/f"), big, 0o600),
		os.Link(filepath.Join(p.dst, "a/f"), filepath.Join(p.dst, "g")), os.Symlink(filepath.Dir(outside), filepath.Join(p.dst, "a/out")))
	s, err := Measure(context.Background(), p.dst)
	must(t, err)
	if s.Files != 2 || s.Bytes < 1<<20 || s.Bytes > 1<<20+64<<10 {
		t.Errorf("%+v", s)
	}
	if os.Getuid() == 0 {
		must(t, Empty(context.Background(), p.dst))
	} else {
		d, err := openRoot(p.dst)
		must(t, err)
		defer d.close()
		must(t, removeContents(context.Background(), d))
	}
	if list, _ := os.ReadDir(p.dst); len(list) != 0 {
		t.Errorf("left: %v", list)
	}
	if _, err := os.Stat(outside); err != nil {
		t.Error("a link was followed")
	}
}

// badDisk is a blank disk of size bytes with data at some places and one
// place that can't be read (0: none).
type badDisk struct {
	size int64
	data map[int64]string
	bad  int64
}

func (d badDisk) ReadAt(b []byte, off int64) (int, error) {
	if off < 0 || off+int64(len(b)) > d.size {
		return 0, io.EOF
	}
	if d.bad > 0 && off <= d.bad && d.bad < off+int64(len(b)) {
		return 0, unix.EIO
	}
	clear(b)
	for at, s := range d.data {
		for i := range len(s) {
			if p := at + int64(i) - off; p >= 0 && p < int64(len(b)) {
				b[p] = s[i]
			}
		}
	}
	return len(b), nil
}

// The look and the format decide the same: only what a format would accept
// is reported without a filesystem and without blocked.
func TestNotBlank(t *testing.T) {
	const size = 128 << 20
	if what, err := blank(badDisk{size: size}, size); err != nil || what != "" {
		t.Fatalf("a blank disk has %q, %v", what, err)
	}
	if id, err := identify(badDisk{size: size}, size); err != nil || id != (storagevol.Identity{}) {
		t.Fatalf("a blank disk is %+v, %v", id, err)
	}
	type place struct {
		off     int64
		data    string
		what    string
		blocked state.StorageBlock
	}
	places := []place{
		{700, "x", "raw data in the first MiB", state.BlockFilesystem},
		{size - 100, "x", "raw data in the last MiB", state.BlockFilesystem},
		{(128 << 10) + 5<<10, "\x0c\xb1\xba\x00\x00\x00\x00\x00", "ZFS", state.BlockInUse},
		{size - (512 << 10) + (130 << 10), "\x00\x00\x00\x00\x00\xba\xb1\x0c", "ZFS at the end", state.BlockInUse},
	}
	for _, s := range append(slices.Clone(signatures), bootSector) {
		off := s.off
		if off < 0 {
			off += size
		}
		want := state.BlockFilesystem
		if s.member {
			want = state.BlockInUse
		}
		if s.fs == "ext2" || s.fs == "xfs" || s.fs == "btrfs" {
			want = "" // named with its UUID instead
		}
		places = append(places, place{off, s.sig, s.what, want})
	}
	for _, p := range places {
		d := badDisk{size: size, data: map[int64]string{p.off: p.data}}
		if what, err := blank(d, size); what == "" || err != nil {
			t.Errorf("%s at %d isn't seen (%v)", p.what, p.off, err)
		}
		id, err := identify(d, size)
		if err != nil || id.Blocked != p.blocked || id.Filesystem == "" && id.Blocked == "" {
			t.Errorf("%s at %d: %+v %v", p.what, p.off, id, err)
		}
	}
	// NTFS and FAT carry the boot sector's mark too.
	d := badDisk{size: size, data: map[int64]string{3: "NTFS    ", 510: "\x55\xaa"}}
	if id, _ := identify(d, size); id.Filesystem != "ntfs" {
		t.Errorf("%+v", id)
	}
}

func TestUnreadableIsNotBlank(t *testing.T) {
	const size = 128 << 20
	for _, bad := range []int64{0x10040, 0x4000040, 1, 510, 1080, size - 8192, size - 300<<10} {
		d := badDisk{size: size, bad: bad}
		if what, err := blank(d, size); err == nil {
			t.Errorf("%d: blank says %q", bad, what)
		}
		if id, err := identify(d, size); err == nil {
			t.Errorf("%d: identify says %+v", bad, id)
		}
	}
	// A place behind the end of a small disk is no match and no error.
	const small = 32 << 20
	if what, err := blank(badDisk{size: small}, small); what != "" || err != nil {
		t.Errorf("small disk: %q %v", what, err)
	}
}

// FuzzExt4Marker: a crafted disk may give nothing, but never hangs or panics.
func FuzzExt4Marker(f *testing.F) {
	b := make([]byte, 64<<10)
	copy(b[1024+0x38:], "\x53\xef")
	b[1024], b[1024+0x28], b[1024+0x59], b[1024+0x18] = 100, 100, 1, 0
	f.Add(b)
	f.Fuzz(func(_ *testing.T, b []byte) {
		_, _ = ext4Marker(bytes.NewReader(b))
		_, _ = identify(bytes.NewReader(b), int64(len(b)))
	})
}

// The disks of one btrfs have one UUID and tell apart by their own.
func TestIdentifyBtrfsMember(t *testing.T) {
	const size = 1 << 20
	disk := func(member byte) []byte {
		b := make([]byte, size)
		sb := b[0x10000:]
		copy(sb[0x40:], "_BHRfS_M")
		for i := range 16 {
			sb[0x20+i], sb[0x10b+i] = 0x11, member
		}
		return b
	}
	a, err := identify(bytes.NewReader(disk(0x22)), size)
	if err != nil {
		t.Fatal(err)
	}
	b, err := identify(bytes.NewReader(disk(0x33)), size)
	if err != nil {
		t.Fatal(err)
	}
	if a.Filesystem != "btrfs" || a.UUID != b.UUID || a.Member == "" || a.Member == b.Member || a.Member != "22222222-2222-2222-2222-222222222222" {
		t.Fatalf("%+v %+v", a, b)
	}
}
