//go:build linux

package storagetools

import (
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"maps"
	"os"
	"slices"
	"time"
	"unsafe"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// ProbeStorage describes the storage mounted at root. The device number is
// the mount table's, not stat's: on btrfs the two differ.
func ProbeStorage(root string) (*storagevol.Probe, error) {
	t, err := hostmounts.Read("/proc/self/mountinfo")
	if err != nil {
		return nil, err
	}
	m, ok := t.Top(root)
	if !ok {
		return nil, errors.New("no storage is mounted")
	}
	return probeAt(root, m)
}

func probeAt(root string, m hostmounts.Mount) (*storagevol.Probe, error) {
	fd, err := unix.Open(root, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0)
	if err != nil {
		return nil, fmt.Errorf("open the storage: %w", err)
	}
	defer func() { _ = unix.Close(fd) }()
	var fs unix.Statfs_t
	if err := unix.Fstatfs(fd, &fs); err != nil {
		return nil, fmt.Errorf("free space: %w", err)
	}
	size := int64(fs.Bsize)
	p := &storagevol.Probe{
		Device: m.Device, Filesystem: m.Filesystem, UUID: filesystemUUID(fd, m.Filesystem),
		TotalBytes: clampInt(fs.Blocks) * size, FreeBytes: clampInt(fs.Bavail) * size,
		// Every mount of the probe is read-only, so only the filesystem's
		// own flag says anything.
		ReadOnly: superReadOnly(root),
	}
	dir, err := unix.Openat(fd, names.StorageFolder, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0)
	if errors.Is(err, unix.ENOENT) {
		return p, nil
	}
	if err != nil {
		return nil, fmt.Errorf("the %s folder can't be opened as a folder: %w", names.StorageFolder, err)
	}
	f := os.NewFile(uintptr(dir), names.StorageFolder)
	defer func() { _ = f.Close() }()
	p.Folder = true
	if p.Marker, err = readMarker(dir, storagevol.MarkerFile); err != nil {
		return nil, err
	}
	if p.MarkerPrevious, err = readMarker(dir, storagevol.MarkerPreviousFile); err != nil {
		return nil, err
	}
	if p.Servers, err = serverFiles(dir, serverFilesWait); err != nil {
		return nil, err
	}
	for {
		list, err := f.Readdirnames(256)
		for _, n := range list {
			switch {
			case names.ReStorageServerFile.MatchString(n):
			case n == storagevol.MarkerFile || n == storagevol.MarkerPreviousFile:
			case names.ReServiceVolume.MatchString(n) && len(p.Folders) < 2*state.MaxStorageFolders:
				empty, isDir := emptyFolder(dir, n)
				if !isDir {
					p.Others++
					continue
				}
				p.Folders = append(p.Folders, storagevol.Folder{Name: n, Empty: empty})
			default:
				p.Others++
			}
		}
		if errors.Is(err, io.EOF) {
			return p, nil
		}
		if err != nil {
			return nil, err
		}
	}
}

func clampInt(v uint64) int64 {
	if v > 1<<50 {
		return 1 << 50
	}
	return int64(v)
}

// superReadOnly reads the filesystem's own read-only flag: the super options
// of the mount table, because every mount of the probe is read-only.
func superReadOnly(root string) bool {
	ro, err := hostmounts.SuperReadOnly("/proc/self/mountinfo", root)
	return err == nil && ro
}

// emptyFolder reports whether dir/name is a folder, and whether it is empty.
// A folder that can't be read counts as not empty.
func emptyFolder(dir int, name string) (empty, isDir bool) {
	fd, err := unix.Openat(dir, name, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0)
	if errors.Is(err, unix.ENOTDIR) || errors.Is(err, unix.ELOOP) || errors.Is(err, unix.ENOENT) {
		return false, false
	}
	if err != nil {
		return false, true
	}
	f := os.NewFile(uintptr(fd), name)
	defer func() { _ = f.Close() }()
	_, err = f.Readdirnames(1)
	return errors.Is(err, io.EOF), true
}

// serverFilesWait is the pause between two looks at the servers' files.
const serverFilesWait = 200 * time.Millisecond

// serverFiles reads the servers' files. A server replaces its file by
// deleting it and writing a new one, so for a moment it is missing or cut
// off: every file is looked at twice at least, and one that was there before
// or can't be used gets two seconds to come back. A claim that is missed here
// would let two servers write to the same data.
func serverFiles(dir int, wait time.Duration) ([]storagevol.ServerFile, error) {
	seen := map[string]storagevol.ServerFile{}
	for look := range 10 {
		if look > 0 {
			time.Sleep(wait)
		}
		found, err := serverFileNames(dir)
		if err != nil {
			return nil, err
		}
		if look > 0 && len(found) == 0 && len(seen) == 0 {
			return nil, nil // the only file may be missing on the first look, too
		}
		for n := range seen {
			seen[n] = storagevol.ServerFile{Name: n}
		}
		sum := 0
		for i, n := range found {
			if i >= storagevol.MaxServerFiles || sum > storagevol.MaxServerFilesSum {
				seen[n] = storagevol.ServerFile{Name: n}
				break // too many to be sure about any claim
			}
			raw, err := readFile(dir, n, storagevol.MaxServerFileBytes)
			if err != nil {
				raw = nil
			}
			sum += len(raw)
			seen[n] = storagevol.ReadServerFile(n, raw)
		}
		if look > 0 && !slices.ContainsFunc(slices.Collect(maps.Values(seen)), func(f storagevol.ServerFile) bool { return f.File == nil }) {
			break
		}
	}
	out := make([]storagevol.ServerFile, 0, len(seen))
	for _, n := range slices.Sorted(maps.Keys(seen)) {
		out = append(out, seen[n])
	}
	return out, nil
}

func serverFileNames(dir int) ([]string, error) {
	fd, err := unix.Openat(dir, ".", unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC, 0)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), names.StorageFolder)
	defer func() { _ = f.Close() }()
	var out []string
	for {
		list, err := f.Readdirnames(256)
		for _, n := range list {
			if names.ReStorageServerFile.MatchString(n) && len(out) <= storagevol.MaxServerFiles {
				out = append(out, n)
			}
		}
		if errors.Is(err, io.EOF) {
			slices.Sort(out)
			return out, nil
		}
		if err != nil {
			return nil, err
		}
	}
}

func readMarker(dir int, name string) (string, error) {
	b, err := readFile(dir, name, storagevol.MaxMarkerBytes)
	if errors.Is(err, unix.ENOENT) {
		return "", nil
	}
	if err != nil {
		return "", fmt.Errorf("marker: %w", err)
	}
	if len(b) == 0 {
		return " ", nil // exists, but holds nothing: not the same as missing
	}
	return string(b), nil
}

// readFile reads a small file of the launchroom folder, never through a link.
func readFile(dir int, name string, limit int64) ([]byte, error) {
	fd, err := unix.Openat(dir, name, unix.O_RDONLY|unix.O_CLOEXEC|unix.O_NOFOLLOW|unix.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), name)
	defer func() { _ = f.Close() }()
	st, err := f.Stat()
	if err != nil {
		return nil, err
	}
	if !st.Mode().IsRegular() {
		return nil, errors.New("not a file")
	}
	b, err := io.ReadAll(io.LimitReader(f, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(b)) > limit {
		return nil, errors.New("larger than allowed")
	}
	return b, nil
}

// UUID requests of the kernel, in the order they appeared: the general one
// (6.9), then the filesystems' own.
const (
	fsIocGetFSUUID   = 0x80111500
	ext4IocGetFSUUID = 0x8008662c
	xfsIocGeometryV1 = 0x80705864
	btrfsIocFSInfo   = 0x8400941f
)

// filesystemUUID reads the UUID without the device ("" when the kernel
// doesn't tell; the storage is then only offered by its mount point).
func filesystemUUID(fd int, t state.FilesystemType) state.FilesystemUUID {
	var buf [1024]byte
	if ioctl(fd, fsIocGetFSUUID, &buf) == nil && buf[0] == 16 {
		return formatUUID(buf[1:17])
	}
	buf = [1024]byte{}
	switch t {
	case state.FilesystemExt4:
		binary.NativeEndian.PutUint32(buf[:], 16)
		if ioctl(fd, ext4IocGetFSUUID, &buf) == nil {
			return formatUUID(buf[8:24])
		}
	case "xfs":
		if ioctl(fd, xfsIocGeometryV1, &buf) == nil {
			return formatUUID(buf[64:80])
		}
	case "btrfs":
		if ioctl(fd, btrfsIocFSInfo, &buf) == nil {
			return formatUUID(buf[16:32])
		}
	}
	return ""
}

func ioctl(fd int, req uint, buf *[1024]byte) error {
	_, _, errno := unix.Syscall(unix.SYS_IOCTL, uintptr(fd), uintptr(req), uintptr(unsafe.Pointer(buf))) //nolint:gosec // fixed requests into a buffer larger than any of them
	if errno != 0 {
		return errno
	}
	return nil
}

func formatUUID(b []byte) state.FilesystemUUID {
	id := state.FilesystemUUID(fmt.Sprintf("%x-%x-%x-%x-%x", b[0:4], b[4:6], b[6:8], b[8:10], b[10:16]))
	if id == "00000000-0000-0000-0000-000000000000" || id.Validate() != nil {
		return ""
	}
	return id
}
