//go:build linux

package storagetools

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"hash"
	"io"
	"maps"
	"path"
	"runtime"
	"slices"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	tempPrefix    = ".launchroom-copy-"
	copyBuffer    = 1 << 20
	spaceEvery    = 64 << 20
	progressEvery = 2 * time.Second
	maxDetails    = 20
	// fenceMargin covers the coarse clock the kernel stamps ctime with.
	fenceMargin = 2 * time.Second
)

// Copier makes Target what Source is (contract §5.2). It never writes to
// Source, which is mounted read-only as well.
type Copier struct {
	Source, Target string
	Pass           state.VolumeCopyPass
	// Fence is the start of the last pass everything before is known to be
	// copied for. Zero: compare the content of files that look equal.
	Fence    time.Time
	Progress func(state.CopyProgress)
	// Reserve overrides the free space to keep (tests).
	Reserve *int64

	out        *storagevol.Copy
	reserve    int64
	sinceCheck int64
	target     int
	// granularity is how exactly the target stores times.
	granularity int64
	done        int64
	reported    time.Time
	buf, cmp    []byte
	// batch is what was written and isn't in place yet (readback.go).
	batch   batch
	content *storagevol.Content
	// skipped are files of batches whose source vanished in the meantime.
	skipped map[string]bool
	// wrote is called when a file is on the disk, before it is read back
	// (tests).
	wrote func(dir int, name string)
	// links maps a source file with several names to its copy, and copies
	// the other way round: two source files never share one copy.
	links  map[inode]link
	copies map[inode]inode
}

type link struct {
	rel string
	ino inode
}

// refusal stops the copy with a typed outcome; the source is unchanged.
type refusal struct {
	r       state.VolumeCopyRefusal
	details []string
}

func (r *refusal) Error() string { return string(r.r) + ": " + strings.Join(r.details, ", ") }

func refuse(r state.VolumeCopyRefusal, details ...string) error {
	return &refusal{r: r, details: details}
}

// Run does one pass.
func (c *Copier) Run(ctx context.Context) (*storagevol.Copy, error) {
	// setfsgid is per thread (see restore).
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()
	c.out = &storagevol.Copy{}
	err := c.run(ctx)
	var r *refusal
	if errors.As(err, &r) {
		c.out.Verified, c.out.Refusal, c.out.Details = false, r.r, r.details
		return c.out, nil
	}
	if err != nil {
		return nil, err
	}
	return c.out, nil
}

func (c *Copier) run(ctx context.Context) error {
	src, err := openRoot(c.Source)
	if err != nil {
		return err
	}
	defer src.close()
	dst, err := openRoot(c.Target)
	if err != nil {
		return err
	}
	defer dst.close()
	c.target = dst.fd
	c.buf, c.cmp = make([]byte, copyBuffer), make([]byte, copyBuffer)
	c.links, c.copies, c.skipped = map[inode]link{}, map[inode]inode{}, map[string]bool{}
	c.content = storagevol.NewContent()
	defer c.abandon()

	// Flushed first, so that mapped memory has its new times.
	if err := unix.Syncfs(src.fd); err != nil && !errors.Is(err, unix.EROFS) {
		return fmt.Errorf("flush the source: %w", err)
	}
	before, err := c.scan(ctx, src)
	if err != nil {
		return err
	}
	if err := c.checkSpace(ctx, dst); err != nil {
		return err
	}
	if c.granularity, err = granularity(dst.fd); err != nil {
		return err
	}
	// So that comparing content reads it from the disk (see drop).
	if err := unix.Syncfs(dst.fd); err != nil {
		return fmt.Errorf("flush the target: %w", err)
	}
	if err := c.folder(ctx, src, dst); err != nil {
		return err
	}
	if err := c.settle(ctx); err != nil {
		return err
	}
	if err := unix.Syncfs(dst.fd); err != nil {
		return fmt.Errorf("flush the target: %w", err)
	}
	if c.Pass != state.CopyFinal {
		return nil
	}
	differs := c.verify(ctx, src, dst, map[inode]inode{}, map[inode]inode{})
	kept := *c.out
	after, err := c.scan(ctx, src)
	if err != nil {
		return err
	}
	if !bytes.Equal(before, after) {
		return refuse(state.CopySourceChanged)
	}
	if differs != nil {
		return differs
	}
	kept.Verified = true
	*c.out = kept
	return nil
}

// ---- before writing ----

// scan counts the source, refuses what can't be copied faithfully, and
// returns a digest of every entry's metadata. ctime is part of it, so any
// change to the source between two scans shows.
func (c *Copier) scan(ctx context.Context, src *folder) ([]byte, error) {
	c.out.SourceBytes, c.out.Files = 0, 0
	h := sha256.New()
	var unsupported []string
	if err := c.scanFolder(ctx, src, h, map[inode]bool{}, &unsupported); err != nil {
		return nil, err
	}
	if len(unsupported) > 0 {
		return nil, refuse(state.CopyUnsupportedFiles, unsupported...)
	}
	return h.Sum(nil), nil
}

func (c *Copier) scanFolder(ctx context.Context, d *folder, h hash.Hash, seen map[inode]bool, unsupported *[]string) error {
	var st unix.Stat_t
	if err := unix.Fstat(d.fd, &st); err != nil {
		return err
	}
	hashEntry(h, d.rel, &st)
	list, err := d.names()
	if err != nil {
		return err
	}
	for _, n := range list {
		if err := ctx.Err(); err != nil {
			return err
		}
		rel := path.Join(d.rel, n)
		st, err := statAt(d.fd, n)
		if errors.Is(err, unix.ENOENT) {
			if err := c.vanished(rel); err != nil {
				return err
			}
			continue
		}
		if err != nil {
			return fmt.Errorf("read %q: %w", rel, err)
		}
		if kind(st) == unix.S_IFDIR {
			c.out.SourceBytes += st.Blocks * 512
			sub, err := openFolder(d.fd, n, rel)
			if gone(err) {
				if err := c.vanished(rel); err != nil {
					return err
				}
				continue
			}
			if err != nil {
				return err
			}
			err = c.scanFolder(ctx, sub, h, seen, unsupported)
			sub.close()
			if err != nil {
				return err
			}
			continue
		}
		hashEntry(h, rel, st)
		what := ""
		switch kind(st) {
		case unix.S_IFSOCK:
			continue
		case unix.S_IFBLK, unix.S_IFCHR:
			what = "device node"
		case unix.S_IFREG:
			has, err := hasCapability(d.fd, n)
			if err != nil && !gone(err) {
				return fmt.Errorf("read %q: %w", rel, err)
			}
			if has {
				what = "file capability"
			}
		}
		if what != "" && len(*unsupported) < maxDetails {
			*unsupported = append(*unsupported, fmt.Sprintf("%q (%s)", rel, what))
		}
		if st.Nlink > 1 {
			if seen[inodeOf(st)] {
				continue
			}
			seen[inodeOf(st)] = true
		}
		c.out.Files++
		c.out.SourceBytes += st.Blocks * 512
	}
	return nil
}

func hashEntry(h hash.Hash, rel string, st *unix.Stat_t) {
	_, _ = fmt.Fprintf(h, "%q %d %d %d %d %d %d %d.%d %d.%d\n", rel, st.Dev, st.Ino, st.Mode, st.Uid, st.Gid, st.Size, st.Mtim.Sec, st.Mtim.Nsec, st.Ctim.Sec, st.Ctim.Nsec)
}

func gone(err error) bool {
	return errors.Is(err, unix.ENOENT) || errors.Is(err, unix.ENOTDIR) || errors.Is(err, unix.ELOOP)
}

// vanished: normal while the service runs, a refusal after it stopped.
func (c *Copier) vanished(rel string) error {
	if c.Pass == state.CopyFinal {
		return refuse(state.CopySourceChanged, fmt.Sprintf("%q", rel))
	}
	return nil
}

func hasCapability(dir int, name string) (bool, error) {
	fd, err := openFile(dir, name)
	if err != nil {
		return false, err
	}
	defer func() { _ = unix.Close(fd) }()
	list, err := attrNames(fd)
	return slices.Contains(list, capability), err
}

func openFile(dir int, name string) (int, error) {
	return unix.Openat(dir, name, unix.O_RDONLY|unix.O_CLOEXEC|unix.O_NOFOLLOW|unix.O_NONBLOCK, 0)
}

func (c *Copier) checkSpace(ctx context.Context, dst *folder) error {
	have := &storagevol.Size{}
	if err := measure(ctx, dst, have, map[inode]bool{}); err != nil {
		return err
	}
	total, free, err := space(dst.fd)
	if err != nil {
		return err
	}
	c.reserve = storagevol.Reserve(total)
	if c.Reserve != nil {
		c.reserve = *c.Reserve
	}
	c.out.FreeBytes = free
	c.out.NeededBytes = max(0, c.out.SourceBytes-have.Bytes) + c.reserve
	if free < c.out.NeededBytes {
		return refuse(state.CopyNoSpace)
	}
	return nil
}

// written keeps half the reserve free on a disk others write to as well.
func (c *Copier) written(n int64) error {
	c.out.CopiedBytes += n
	c.sinceCheck += n
	if c.sinceCheck < spaceEvery {
		return nil
	}
	c.sinceCheck = 0
	_, free, err := space(c.target)
	if err != nil {
		return err
	}
	c.out.FreeBytes = free
	if free < c.reserve/2 {
		return refuse(state.CopySpaceRanOut)
	}
	return nil
}

// credit counts up to n bytes of what is left of a file's share.
func (c *Copier) credit(left *int64, n int64) {
	n = min(n, *left)
	*left -= n
	c.advance(n)
}

func (c *Copier) advance(n int64) {
	c.done += n
	if c.Progress == nil || time.Since(c.reported) < progressEvery {
		return
	}
	c.reported = time.Now()
	c.Progress(state.CopyProgress{DoneBytes: min(c.done, c.out.SourceBytes), TotalBytes: c.out.SourceBytes})
}

// full turns a full disk into the refusal.
func full(err error) error {
	if errors.Is(err, unix.ENOSPC) || errors.Is(err, unix.EDQUOT) {
		return refuse(state.CopySpaceRanOut)
	}
	return err
}

func tempName() string {
	var b [8]byte
	_, _ = rand.Read(b[:])
	return tempPrefix + hex.EncodeToString(b[:])
}

// granularity finds out how exactly the target stores times: an older NFS
// server or filesystem cuts them off, and nothing would ever look equal.
func granularity(dir int) (int64, error) {
	name := tempName()
	fd, err := unix.Openat(dir, name, unix.O_CREAT|unix.O_EXCL|unix.O_WRONLY|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0o600)
	if err != nil {
		return 0, full(fmt.Errorf("write to the target: %w", err))
	}
	defer func() {
		_ = unix.Close(fd)
		_ = unix.Unlinkat(dir, name, 0)
	}()
	const ns = 123456789
	at := unix.Timespec{Sec: 1700000001, Nsec: ns}
	if err := setTimes(fd, at, at); err != nil {
		return 0, err
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil {
		return 0, err
	}
	for _, g := range []int64{1, 100, 1e3, 1e6, 1e9} {
		if int64(st.Mtim.Sec) == int64(at.Sec) && int64(st.Mtim.Nsec) == ns-ns%g { //nolint:unconvert // sizes differ by architecture
			return g, nil
		}
	}
	return 0, refuse(state.CopyUnsupportedFiles, "the target doesn't store modification times")
}

func setTimes(fd int, atime, mtime unix.Timespec) error {
	// An empty path with AT_EMPTY_PATH needs a newer kernel than Docker 26;
	// the descriptor's own entry works everywhere.
	return unix.UtimesNanoAt(unix.AT_FDCWD, fmt.Sprintf("/proc/self/fd/%d", fd), []unix.Timespec{atime, mtime}, 0)
}

// ---- comparing ----

func (c *Copier) sameTime(src, dst unix.Timespec) bool {
	return src.Sec == dst.Sec && int64(src.Nsec)-int64(src.Nsec)%c.granularity == int64(dst.Nsec) //nolint:unconvert // Nsec differs by architecture
}

// sameMeta compares what both sides must share.
func (c *Copier) sameMeta(s, d *unix.Stat_t) bool {
	if kind(s) != kind(d) || s.Uid != d.Uid || s.Gid != d.Gid {
		return false
	}
	switch kind(s) {
	case unix.S_IFLNK:
		return s.Size == d.Size && c.sameTime(s.Mtim, d.Mtim)
	case unix.S_IFREG:
		return s.Mode == d.Mode && s.Size == d.Size && c.sameTime(s.Mtim, d.Mtim)
	}
	return s.Mode == d.Mode && c.sameTime(s.Mtim, d.Mtim)
}

// afterFence: the file may have changed since it was copied. An app can set
// size and mtime back, but not ctime.
func (c *Copier) afterFence(st *unix.Stat_t) bool {
	return !c.Fence.IsZero() && !time.Unix(st.Ctim.Unix()).Before(c.Fence.Add(-fenceMargin))
}

// sameContent compares with what is on the target's disk, not in memory.
func (c *Copier) sameContent(ctx context.Context, sfd, dfd int, size int64) (bool, error) {
	if err := drop(dfd); err != nil {
		return false, err
	}
	for off := int64(0); off < size; {
		if err := ctx.Err(); err != nil {
			return false, err
		}
		c.advance(0)
		n, err := unix.Pread(sfd, c.buf, off)
		if err != nil {
			return false, fmt.Errorf("read the source: %w", err)
		}
		if n == 0 {
			return false, nil
		}
		for got := 0; got < n; {
			m, err := unix.Pread(dfd, c.cmp[got:n], off+int64(got))
			if err != nil {
				return false, fmt.Errorf("read the target: %w", err)
			}
			if m == 0 {
				return false, nil
			}
			got += m
		}
		if !bytes.Equal(c.buf[:n], c.cmp[:n]) {
			return false, nil
		}
		off += int64(n)
	}
	return true, nil
}

// ---- copying ----

func (c *Copier) folder(ctx context.Context, src, dst *folder) error {
	list, err := src.names()
	if err != nil {
		return err
	}
	old, err := dst.names()
	if err != nil {
		return err
	}
	for _, n := range old {
		_, inSource := slices.BinarySearch(list, n)
		if inSource || c.Pass != state.CopyFinal && !strings.HasPrefix(n, tempPrefix) {
			continue
		}
		if err := removeAt(ctx, dst.fd, n, path.Join(dst.rel, n)); err != nil {
			return err
		}
	}
	for _, n := range list {
		if err := ctx.Err(); err != nil {
			return err
		}
		if err := c.entry(ctx, src, dst, n); err != nil {
			if gone(err) {
				// Only the source changes under us; the target is ours alone.
				if err := c.vanished(path.Join(src.rel, n)); err != nil {
					return err
				}
				continue
			}
			return full(err)
		}
		if c.batch.full() {
			if err := c.settle(ctx); err != nil {
				return err
			}
		}
	}
	// Last, because every change below moved the folder's own times.
	return c.later(src, dst, func(src, dst *folder) error {
		var st unix.Stat_t
		if err := unix.Fstat(src.fd, &st); err != nil {
			return err
		}
		return full(c.restore(src.fd, dst.fd, &st, dst.rel))
	})
}

// errTarget keeps a missing target from passing for a source file that
// vanished.
var errTarget = errors.New("target")

func targetErr(what, rel string, err error) error {
	if gone(err) {
		return fmt.Errorf("%w: %s %q: %s", errTarget, what, rel, err.Error())
	}
	return fmt.Errorf("%s %q: %w", what, rel, err)
}

func (c *Copier) entry(ctx context.Context, src, dst *folder, name string) error {
	rel := path.Join(src.rel, name)
	s, err := statAt(src.fd, name)
	if err != nil {
		return err
	}
	d, err := statAt(dst.fd, name)
	if err != nil && !errors.Is(err, unix.ENOENT) {
		return targetErr("read", rel, err)
	}
	switch kind(s) {
	case unix.S_IFSOCK:
		if d != nil {
			return removeAt(ctx, dst.fd, name, rel)
		}
		return nil
	case unix.S_IFBLK, unix.S_IFCHR:
		return refuse(state.CopyUnsupportedFiles, fmt.Sprintf("%q (device node)", rel))
	case unix.S_IFDIR:
		c.advance(s.Blocks * 512)
		sub, err := openFolder(src.fd, name, rel)
		if err != nil {
			return err
		}
		defer sub.close()
		if d != nil && kind(d) != unix.S_IFDIR {
			if err := removeAt(ctx, dst.fd, name, rel); err != nil {
				return err
			}
			d = nil
		}
		if d == nil {
			if err := unix.Mkdirat(dst.fd, name, 0o700); err != nil {
				return targetErr("create folder", rel, err)
			}
		}
		tsub, err := openFolder(dst.fd, name, rel)
		if err != nil {
			return targetErr("open folder", rel, err)
		}
		defer tsub.close()
		return c.folder(ctx, sub, tsub)
	}
	// Everything below is replaced by rename, which a folder would refuse.
	if d != nil && kind(d) == unix.S_IFDIR {
		if err := removeAt(ctx, dst.fd, name, rel); err != nil {
			return err
		}
		d = nil
	}
	if s.Nlink > 1 {
		if l, ok := c.links[inodeOf(s)]; ok {
			if d != nil && inodeOf(d) == l.ino {
				return nil
			}
			return c.later(src, dst, func(_, dst *folder) error { return c.link(dst, name, rel, l) })
		}
	}
	same, err := c.unchanged(ctx, src, dst, name, s, d)
	if err != nil {
		return err
	}
	if !same && kind(s) == unix.S_IFREG {
		return c.write(ctx, src, dst, name, rel, s)
	}
	c.advance(s.Blocks * 512)
	if !same {
		if err := c.replace(src, dst, name, rel, s); err != nil {
			return err
		}
	}
	if d, err = statAt(dst.fd, name); err != nil {
		return targetErr("read", rel, err)
	}
	c.placed(s, rel, inodeOf(d))
	return nil
}

// placed remembers which copy a source file has.
func (c *Copier) placed(s *unix.Stat_t, rel string, ino inode) {
	c.copies[ino] = inodeOf(s)
	if s.Nlink > 1 {
		c.links[inodeOf(s)] = link{rel: rel, ino: ino}
	}
}

// unchanged decides whether the copy in the target can stay. Its content was
// read back from the disk in every case: a file gets its name only after
// that, and with a fence the pass that did so has completed. Without one the
// content is compared here.
func (c *Copier) unchanged(ctx context.Context, src, dst *folder, name string, s, d *unix.Stat_t) (bool, error) {
	if d == nil || !c.sameMeta(s, d) || c.afterFence(s) {
		return false, nil
	}
	if owner, ok := c.copies[inodeOf(d)]; ok && owner != inodeOf(s) {
		return false, nil // shares its copy with another file by now
	}
	if kind(s) == unix.S_IFLNK {
		a, err := readlink(src.fd, name)
		if err != nil {
			return false, err
		}
		b, err := readlink(dst.fd, name)
		return err == nil && a == b, nil
	}
	if !c.Fence.IsZero() || kind(s) != unix.S_IFREG {
		return kind(s) == unix.S_IFREG, nil
	}
	sfd, err := openFile(src.fd, name)
	if err != nil {
		return false, err
	}
	defer func() { _ = unix.Close(sfd) }()
	dfd, err := openFile(dst.fd, name)
	if err != nil {
		return false, nil //nolint:nilerr // unreadable: copy it again
	}
	defer func() { _ = unix.Close(dfd) }()
	if same, err := sameAttrs(sfd, dfd); err != nil || !same {
		return false, err
	}
	return c.sameContent(ctx, sfd, dfd, s.Size)
}

func sameAttrs(sfd, dfd int) (bool, error) {
	a, _, err := readAttrs(sfd)
	if err != nil {
		return false, err
	}
	b, _, err := readAttrs(dfd)
	return err == nil && maps.Equal(a, b), err
}

func readlink(dir int, name string) (string, error) {
	b := make([]byte, unix.PathMax+1)
	n, err := unix.Readlinkat(dir, name, b)
	if err != nil {
		return "", err
	}
	return string(b[:n]), nil
}

// link gives an already copied file another name.
func (c *Copier) link(dst *folder, name, rel string, l link) error {
	if c.skipped[l.rel] {
		return nil // the next pass copies it
	}
	dir, err := c.parent(l.rel)
	if err != nil {
		return targetErr("open folder", l.rel, err)
	}
	defer dir.close()
	tmp := tempName()
	if err := unix.Linkat(dir.fd, path.Base(l.rel), dst.fd, tmp, 0); err != nil {
		return targetErr("link", rel, err)
	}
	if err := unix.Renameat(dst.fd, tmp, dst.fd, name); err != nil {
		_ = unix.Unlinkat(dst.fd, tmp, 0)
		return targetErr("rename", rel, err)
	}
	return nil
}

// parent opens the folder of rel in the target, one name at a time.
func (c *Copier) parent(rel string) (*folder, error) {
	cur, err := openFolder(c.target, ".", ".")
	if err != nil {
		return nil, err
	}
	if path.Dir(rel) == "." {
		return cur, nil
	}
	for _, n := range strings.Split(path.Dir(rel), "/") {
		next, err := openFolder(cur.fd, n, rel)
		cur.close()
		if err != nil {
			return nil, err
		}
		cur = next
	}
	return cur, nil
}

// replace makes a link or pipe under a temporary name and moves it into
// place when it is complete. Files go through write.
func (c *Copier) replace(src, dst *folder, name, rel string, s *unix.Stat_t) (err error) {
	tmp := tempName()
	defer func() {
		if err != nil {
			_ = unix.Unlinkat(dst.fd, tmp, 0)
		}
	}()
	switch kind(s) {
	case unix.S_IFLNK:
		to, err := readlink(src.fd, name)
		if err != nil {
			return err
		}
		if err := unix.Symlinkat(to, dst.fd, tmp); err != nil {
			return targetErr("create link", rel, err)
		}
		if err := unix.Fchownat(dst.fd, tmp, int(s.Uid), int(s.Gid), unix.AT_SYMLINK_NOFOLLOW); err != nil {
			return owners(rel, err)
		}
		if err := unix.UtimesNanoAt(dst.fd, tmp, []unix.Timespec{s.Atim, s.Mtim}, unix.AT_SYMLINK_NOFOLLOW); err != nil {
			return targetErr("set the times of", rel, err)
		}
	case unix.S_IFIFO:
		if err := unix.Mknodat(dst.fd, tmp, unix.S_IFIFO|0o600, 0); err != nil {
			return targetErr("create pipe", rel, err)
		}
		if err := unix.Fchownat(dst.fd, tmp, int(s.Uid), int(s.Gid), unix.AT_SYMLINK_NOFOLLOW); err != nil {
			return owners(rel, err)
		}
		if err := c.asGroup(s, func() error { return unix.Fchmodat(dst.fd, tmp, s.Mode&0o7777, 0) }); err != nil {
			return targetErr("set the mode of", rel, err)
		}
		if err := unix.UtimesNanoAt(dst.fd, tmp, []unix.Timespec{s.Atim, s.Mtim}, unix.AT_SYMLINK_NOFOLLOW); err != nil {
			return targetErr("set the times of", rel, err)
		}
	default:
		return refuse(state.CopyUnsupportedFiles, fmt.Sprintf("%q", rel))
	}
	if err := unix.Renameat(dst.fd, tmp, dst.fd, name); err != nil {
		return targetErr("rename", rel, err)
	}
	return nil
}

// file copies the content and everything else of name to tmp. it gets what
// was read, for the comparison with the disk.
func (c *Copier) file(ctx context.Context, src, dst *folder, it *written) (err error) {
	in, err := openFile(src.fd, it.name)
	if err != nil {
		return err
	}
	defer func() { _ = unix.Close(in) }()
	// The open file decides, not the name: it may have been replaced since.
	var st unix.Stat_t
	if err := unix.Fstat(in, &st); err != nil {
		return err
	}
	if kind(&st) != unix.S_IFREG {
		return unix.ENOENT
	}
	tmp := tempName()
	out, err := unix.Openat(dst.fd, tmp, unix.O_CREAT|unix.O_EXCL|unix.O_WRONLY|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0o600)
	if err != nil {
		return targetErr("create", it.rel, err)
	}
	defer func() {
		_ = unix.Close(out)
		if err != nil {
			_ = unix.Unlinkat(dst.fd, tmp, 0)
		}
	}()
	if err := c.data(ctx, in, out, it, st.Size); err != nil {
		return err
	}
	if err := unix.Ftruncate(out, st.Size); err != nil {
		return targetErr("write", it.rel, err)
	}
	if err := c.restore(in, out, &st, it.rel); err != nil {
		return err
	}
	var d unix.Stat_t
	if err := unix.Fstat(out, &d); err != nil {
		return targetErr("read", it.rel, err)
	}
	it.tmp, it.ino, it.size, it.sum = tmp, inodeOf(&d), st.Size, c.content.Sum(st.Size)
	return nil
}

// flushEvery bounds what the copy leaves in memory for the kernel to write.
// It counts against the helper's memory limit, and a disk slower than the
// source would get the helper killed.
const flushEvery = 32 << 20

// regions calls f for the parts of a file that hold something.
func regions(fd int, size int64, f func(start, end int64) error) error {
	for off := int64(0); off < size; {
		start, err := unix.Seek(fd, off, unix.SEEK_DATA)
		if errors.Is(err, unix.ENXIO) {
			return nil
		}
		end := size
		if err != nil {
			start = off // no hole support: everything
		} else if e, err := unix.Seek(fd, start, unix.SEEK_HOLE); err == nil {
			end = min(e, size)
		}
		if start >= size {
			return nil
		}
		if err := f(start, end); err != nil {
			return err
		}
		off = end
	}
	return nil
}

// data copies the parts of the file that hold something and leaves holes.
func (c *Copier) data(ctx context.Context, in, out int, it *written, size int64) error {
	c.content.Reset()
	var unflushed int64
	return regions(in, size, func(off, end int64) error {
		for off < end {
			if err := ctx.Err(); err != nil {
				return err
			}
			n, err := unix.Pread(in, c.buf[:min(int64(len(c.buf)), end-off)], off)
			if errors.Is(err, unix.EINTR) {
				continue
			}
			if err != nil {
				return fmt.Errorf("read %q: %w", it.rel, err)
			}
			if n == 0 {
				return nil // shorter by now
			}
			c.content.Add(off, c.buf[:n])
			for w := 0; w < n; {
				m, err := unix.Pwrite(out, c.buf[w:n], off+int64(w))
				if errors.Is(err, unix.EINTR) {
					continue
				}
				if err != nil {
					return targetErr("write", it.rel, err)
				}
				if m == 0 {
					return fmt.Errorf("write %q: %w", it.rel, io.ErrShortWrite)
				}
				w += m
			}
			off += int64(n)
			it.bytes += int64(n)
			// Nothing but fdatasync here. Together, sync_file_range and
			// dropping the cache of a file that is still written lost the end
			// of large files on btrfs, without an error.
			if unflushed += int64(n); unflushed >= flushEvery {
				if err := unix.Fdatasync(out); err != nil {
					return targetErr("write", it.rel, err)
				}
				unflushed = 0
			}
			if err := c.written(int64(n)); err != nil {
				return err
			}
			c.credit(&it.writing, int64(n))
		}
		return nil
	})
}

func owners(rel string, err error) error {
	if errors.Is(err, unix.EPERM) || errors.Is(err, unix.EINVAL) {
		return refuse(state.CopyUnsupportedFiles, fmt.Sprintf("%q (the target can't store its owner)", rel))
	}
	return targetErr("set the owner of", rel, err)
}

// restore gives an open copy its owner, attributes, mode and times, in this
// order: a new owner clears the setuid bits, an ACL changes the mode, and
// everything changes the times.
func (c *Copier) restore(in, out int, st *unix.Stat_t, rel string) error {
	var d unix.Stat_t
	if err := unix.Fstat(out, &d); err != nil {
		return targetErr("read", rel, err)
	}
	if d.Uid != st.Uid || d.Gid != st.Gid {
		if err := unix.Fchown(out, int(st.Uid), int(st.Gid)); err != nil {
			return owners(rel, err)
		}
	}
	want, hasCap, err := readAttrs(in)
	if err != nil {
		return fmt.Errorf("read the attributes of %q: %w", rel, err)
	}
	if hasCap {
		return refuse(state.CopyUnsupportedFiles, fmt.Sprintf("%q (file capability)", rel))
	}
	if err := setAttrs(out, want); errors.Is(err, errNoAttrs) {
		return refuse(state.CopyUnsupportedFiles, fmt.Sprintf("%q (%s)", rel, err.Error()))
	} else if err != nil {
		return targetErr("set the attributes of", rel, err)
	}
	if err := c.asGroup(st, func() error { return unix.Fchmod(out, st.Mode&0o7777) }); err != nil {
		return targetErr("set the mode of", rel, err)
	}
	if err := setTimes(out, st.Atim, st.Mtim); err != nil {
		return targetErr("set the times of", rel, err)
	}
	return nil
}

// asGroup runs f as a member of the file's group: the kernel drops the
// setgid bit when anyone else sets it without CAP_FSETID.
func (c *Copier) asGroup(st *unix.Stat_t, f func() error) error {
	if st.Mode&unix.S_ISGID == 0 {
		return f()
	}
	old, err := unix.SetfsgidRetGid(int(st.Gid))
	if err != nil {
		return err
	}
	defer func() { _, _ = unix.SetfsgidRetGid(old) }()
	return f()
}

// ---- verifying ----

// verify compares every entry of both sides. toDst and toSrc make sure that
// names which share a file on one side share it on the other.
func (c *Copier) verify(ctx context.Context, src, dst *folder, toDst, toSrc map[inode]inode) error {
	differs := func(rel, what string) error {
		return fmt.Errorf("the copy of %q differs from its source (%s)", rel, what)
	}
	var s, d unix.Stat_t
	if err := errors.Join(unix.Fstat(src.fd, &s), unix.Fstat(dst.fd, &d)); err != nil {
		return err
	}
	if !c.sameMeta(&s, &d) {
		return differs(src.rel, "folder")
	}
	if same, err := sameAttrs(src.fd, dst.fd); err != nil || !same {
		return errors.Join(differs(src.rel, "attributes"), err)
	}
	list, err := src.names()
	if err != nil {
		return err
	}
	have, err := dst.names()
	if err != nil {
		return err
	}
	expected := 0
	for _, n := range list {
		if err := ctx.Err(); err != nil {
			return err
		}
		rel := path.Join(src.rel, n)
		s, err := statAt(src.fd, n)
		if gone(err) {
			return refuse(state.CopySourceChanged, fmt.Sprintf("%q", rel))
		}
		if err != nil {
			return err
		}
		if kind(s) == unix.S_IFSOCK {
			continue
		}
		expected++
		d, err := statAt(dst.fd, n)
		if err != nil {
			return errors.Join(differs(rel, "missing"), err)
		}
		if kind(s) == unix.S_IFDIR && kind(d) == unix.S_IFDIR {
			if err := c.verifySub(ctx, src, dst, n, rel, toDst, toSrc); err != nil {
				return err
			}
			continue
		}
		if !c.sameMeta(s, d) {
			return differs(rel, "type, size, owner, mode or time")
		}
		if s.Nlink > 1 || d.Nlink > 1 {
			a, okA := toDst[inodeOf(s)]
			b, okB := toSrc[inodeOf(d)]
			if okA != okB || okA && (a != inodeOf(d) || b != inodeOf(s)) {
				return differs(rel, "hard links")
			}
			toDst[inodeOf(s)], toSrc[inodeOf(d)] = inodeOf(d), inodeOf(s)
		}
		if err := verifyContentless(src.fd, dst.fd, n, s); err != nil {
			return errors.Join(differs(rel, "link or attributes"), err)
		}
	}
	if expected != len(have) {
		return differs(src.rel, "other files")
	}
	return nil
}

func (c *Copier) verifySub(ctx context.Context, src, dst *folder, name, rel string, toDst, toSrc map[inode]inode) error {
	a, err := openFolder(src.fd, name, rel)
	if err != nil {
		return err
	}
	defer a.close()
	b, err := openFolder(dst.fd, name, rel)
	if err != nil {
		return err
	}
	defer b.close()
	return c.verify(ctx, a, b, toDst, toSrc)
}

// verifyContentless compares link targets and attributes.
func verifyContentless(src, dst int, name string, s *unix.Stat_t) error {
	switch kind(s) {
	case unix.S_IFLNK:
		a, errA := readlink(src, name)
		b, errB := readlink(dst, name)
		if errA != nil || errB != nil || a != b {
			return errors.Join(errA, errB, errors.New("link target"))
		}
	case unix.S_IFREG:
		a, err := openFile(src, name)
		if err != nil {
			return err
		}
		defer func() { _ = unix.Close(a) }()
		b, err := openFile(dst, name)
		if err != nil {
			return err
		}
		defer func() { _ = unix.Close(b) }()
		if same, err := sameAttrs(a, b); err != nil || !same {
			return errors.Join(err, errors.New("attributes"))
		}
	}
	return nil
}
