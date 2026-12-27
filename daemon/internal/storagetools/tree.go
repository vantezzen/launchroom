//go:build linux

package storagetools

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"slices"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/servertest"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	openDirFlags = unix.O_RDONLY | unix.O_DIRECTORY | unix.O_CLOEXEC | unix.O_NOFOLLOW
	aclAccess    = "system.posix_acl_access"
	aclDefault   = "system.posix_acl_default"
	capability   = "security.capability"
)

// inode identifies a file on this server.
type inode struct{ dev, ino uint64 }

func inodeOf(st *unix.Stat_t) inode { return inode{dev: uint64(st.Dev), ino: st.Ino} } //nolint:unconvert // Dev differs by architecture

func kind(st *unix.Stat_t) uint32 { return st.Mode & unix.S_IFMT }

func statAt(dir int, name string) (*unix.Stat_t, error) {
	var st unix.Stat_t
	if err := unix.Fstatat(dir, name, &st, unix.AT_SYMLINK_NOFOLLOW); err != nil {
		return nil, err
	}
	return &st, nil
}

// folder is an open folder; names never contain a slash, so nothing below it
// can lead out.
type folder struct {
	fd  int
	f   *os.File
	rel string
}

func openFolder(at int, name, rel string) (*folder, error) {
	fd, err := unix.Openat(at, name, openDirFlags, 0)
	if err != nil {
		return nil, &os.PathError{Op: "open folder", Path: rel, Err: err}
	}
	return &folder{fd: fd, f: os.NewFile(uintptr(fd), name), rel: rel}, nil
}

func openRoot(p string) (*folder, error) { return openFolder(unix.AT_FDCWD, p, ".") }

func (d *folder) close() { _ = d.f.Close() }

func (d *folder) names() ([]string, error) {
	if _, err := d.f.Seek(0, io.SeekStart); err != nil {
		return nil, err
	}
	list, err := d.f.Readdirnames(-1)
	if err != nil {
		return nil, fmt.Errorf("list %q: %w", d.rel, err)
	}
	slices.Sort(list)
	return list, nil
}

// removeAt deletes name below dir, with everything in it, without following
// links.
func removeAt(ctx context.Context, dir int, name, rel string) error {
	if err := ctx.Err(); err != nil {
		return err
	}
	err := unix.Unlinkat(dir, name, 0)
	if err == nil || errors.Is(err, unix.ENOENT) {
		return nil
	}
	if !errors.Is(err, unix.EISDIR) && !errors.Is(err, unix.EPERM) {
		return fmt.Errorf("delete %q: %w", rel, err)
	}
	d, derr := openFolder(dir, name, rel)
	if derr != nil {
		return fmt.Errorf("delete %q: %w", rel, err)
	}
	defer d.close()
	if err := removeContents(ctx, d); err != nil {
		return err
	}
	if err := unix.Unlinkat(dir, name, unix.AT_REMOVEDIR); err != nil && !errors.Is(err, unix.ENOENT) {
		return fmt.Errorf("delete %q: %w", rel, err)
	}
	return nil
}

// removeContents works in batches: a folder may hold millions of files.
func removeContents(ctx context.Context, d *folder) error {
	for {
		if _, err := d.f.Seek(0, io.SeekStart); err != nil {
			return err
		}
		list, err := d.f.Readdirnames(4096)
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return fmt.Errorf("list %q: %w", d.rel, err)
		}
		for _, n := range list {
			if err := removeAt(ctx, d.fd, n, path.Join(d.rel, n)); err != nil {
				return err
			}
		}
	}
}

// Empty deletes everything in a volume folder and makes the folder what a
// new one is: root's, 0755, without attributes.
func Empty(ctx context.Context, root string) error {
	d, err := openRoot(root)
	if err != nil {
		return err
	}
	defer d.close()
	if err := removeContents(ctx, d); err != nil {
		return err
	}
	if err := setAttrs(d.fd, nil); err != nil {
		return err
	}
	if err := unix.Fchown(d.fd, 0, 0); err != nil {
		return fmt.Errorf("reset the folder: %w", err)
	}
	if err := unix.Fchmod(d.fd, 0o755); err != nil {
		return fmt.Errorf("reset the folder: %w", err)
	}
	if err := unix.Syncfs(d.fd); err != nil {
		return fmt.Errorf("flush: %w", err)
	}
	return nil
}

// Measure adds up what a folder holds: allocated bytes, so holes don't
// count, and every inode once. Files that vanish meanwhile are fine.
func Measure(ctx context.Context, root string) (*storagevol.Size, error) {
	d, err := openRoot(root)
	if err != nil {
		return nil, err
	}
	defer d.close()
	s, seen := &storagevol.Size{}, map[inode]bool{}
	if err := measure(ctx, d, s, seen); err != nil {
		return nil, err
	}
	return s, nil
}

func measure(ctx context.Context, d *folder, s *storagevol.Size, seen map[inode]bool) error {
	changed := func(st *unix.Stat_t) {
		if at := int64(st.Mtim.Sec); at > s.Changed && at <= time.Now().Unix()+60 { //nolint:unconvert // Sec differs by architecture
			s.Changed = at
		}
	}
	var own unix.Stat_t
	if err := unix.Fstat(d.fd, &own); err != nil {
		return err
	}
	changed(&own)
	list, err := d.names()
	if err != nil {
		return err
	}
	for _, n := range list {
		if err := ctx.Err(); err != nil {
			return err
		}
		st, err := statAt(d.fd, n)
		if errors.Is(err, unix.ENOENT) {
			continue
		}
		if err != nil {
			return fmt.Errorf("read %q: %w", path.Join(d.rel, n), err)
		}
		if kind(st) != unix.S_IFDIR {
			changed(st)
			if st.Nlink > 1 {
				if seen[inodeOf(st)] {
					continue
				}
				seen[inodeOf(st)] = true
			}
			s.Files++
			s.Bytes += st.Blocks * 512
			continue
		}
		s.Bytes += st.Blocks * 512
		sub, err := openFolder(d.fd, n, path.Join(d.rel, n))
		if errors.Is(err, unix.ENOENT) || errors.Is(err, unix.ENOTDIR) {
			continue
		}
		if err != nil {
			return err
		}
		err = measure(ctx, sub, s, seen)
		sub.close()
		if err != nil {
			return err
		}
	}
	return nil
}

// ---- attributes ----

// attrs are the extended attributes a copy keeps: the user's own and POSIX
// ACLs. Labels of security modules belong to the place, not to the data.
type attrs map[string]string

var errNoAttrs = errors.New("the target can't store these attributes")

func keepsAttr(name string) bool {
	return strings.HasPrefix(name, "user.") || name == aclAccess || name == aclDefault
}

func attrNames(fd int) ([]string, error) {
	for {
		n, err := unix.Flistxattr(fd, nil)
		if errors.Is(err, unix.ENOTSUP) || n == 0 && err == nil {
			return nil, nil
		}
		if err != nil {
			return nil, err
		}
		b := make([]byte, n+256)
		n, err = unix.Flistxattr(fd, b)
		if errors.Is(err, unix.ERANGE) {
			continue
		}
		if err != nil {
			return nil, err
		}
		return strings.Split(strings.TrimRight(string(b[:n]), "\x00"), "\x00"), nil
	}
}

// readAttrs returns the kept attributes and whether there is a file
// capability, which only a stronger helper could restore.
func readAttrs(fd int) (out attrs, hasCapability bool, err error) {
	list, err := attrNames(fd)
	if err != nil {
		return nil, false, err
	}
	for _, n := range list {
		if n == capability {
			hasCapability = true
		}
		if !keepsAttr(n) {
			continue
		}
		b := make([]byte, 64<<10)
		size, err := unix.Fgetxattr(fd, n, b)
		if errors.Is(err, unix.ENODATA) {
			continue
		}
		if err != nil {
			return nil, false, err
		}
		if out == nil {
			out = attrs{}
		}
		out[n] = string(b[:size])
	}
	return out, hasCapability, nil
}

// setAttrs makes the kept attributes of fd exactly want.
func setAttrs(fd int, want attrs) error {
	have, _, err := readAttrs(fd)
	if err != nil {
		return err
	}
	for n := range have {
		if _, ok := want[n]; !ok {
			if err := unix.Fremovexattr(fd, n); err != nil && !errors.Is(err, unix.ENODATA) {
				return fmt.Errorf("remove attribute %s: %w", n, err)
			}
		}
	}
	for n, v := range want {
		if old, ok := have[n]; ok && old == v {
			continue
		}
		err := unix.Fsetxattr(fd, n, []byte(v), 0)
		if errors.Is(err, unix.ENOTSUP) || errors.Is(err, unix.EPERM) || errors.Is(err, unix.E2BIG) || errors.Is(err, unix.ENOSPC) {
			return fmt.Errorf("%w: %s", errNoAttrs, n)
		}
		if err != nil {
			return fmt.Errorf("set attribute %s: %w", n, err)
		}
	}
	return nil
}

// ---- speed ----

// Speed measures the storage in an empty folder of its own. What an earlier
// test left behind when it was killed goes first.
func Speed(ctx context.Context, root string) (*storagevol.Speed, error) {
	d, err := openRoot(root)
	if err != nil {
		return nil, err
	}
	defer d.close()
	list, err := d.names()
	if err != nil {
		return nil, err
	}
	for _, n := range list {
		if strings.HasPrefix(n, "server-test-") {
			if err := removeAt(ctx, d.fd, n, n); err != nil {
				return nil, err
			}
		}
	}
	free := func(string) (int64, bool) {
		_, free, err := space(d.fd)
		return free, err == nil
	}
	disk, skipped := servertest.Disk(ctx, root, free, servertest.DefaultPhases)
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	return &storagevol.Speed{Disk: disk, Skipped: skipped}, nil
}

// space is the size and the free bytes of fd's filesystem.
func space(fd int) (total, free int64, err error) {
	var fs unix.Statfs_t
	if err := unix.Fstatfs(fd, &fs); err != nil {
		return 0, 0, fmt.Errorf("free space: %w", err)
	}
	return clampInt(fs.Blocks) * int64(fs.Bsize), clampInt(fs.Bavail) * int64(fs.Bsize), nil //nolint:unconvert // Bsize differs by architecture
}

func (o *output) progress(p state.CopyProgress) { o.line(storagevol.Line{Progress: &p}) }
