// Package hostmounts reads the server's mount table (/proc/1/mountinfo) and
// block devices (/sys/block). launchroomd finds storages with it and
// dockerd-guard decides with it what a storage may be (D170, docs/09 §6.7).
// It only reads and never touches a device.
package hostmounts

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	// HostTable is the server's table as launchroomd sees it (pid: host).
	HostTable = "/proc/1/mountinfo"
	// GuardTable is where deploy/daemon/compose.yml mounts it into the guard.
	GuardTable = "/host/mountinfo"

	maxTable = 8 << 20
)

// Mount is one line of a mount table.
type Mount struct {
	ID, Parent int
	Device     state.DeviceNumber
	// Root is the folder of the filesystem that is mounted ("/" for all of it).
	Root, Point string
	Filesystem  state.FilesystemType
	Source      string
	// ReadOnly: this mount or the filesystem itself.
	ReadOnly bool
}

// Table is a mount table in the kernel's order (later mounts cover earlier ones).
type Table []Mount

// Read parses the table at file.
func Read(file string) (Table, error) {
	f, err := os.Open(file) //nolint:gosec // a fixed path under /proc or /host
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	return Parse(f)
}

// Parse reads a table in the format of proc_pid_mountinfo(5). A line that
// can't be understood fails the whole table: a guess could hide a system mount.
func Parse(r io.Reader) (Table, error) {
	sc := bufio.NewScanner(io.LimitReader(r, maxTable))
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	var t Table
	for sc.Scan() {
		if strings.TrimSpace(sc.Text()) == "" {
			continue
		}
		m, err := parseLine(sc.Text())
		if err != nil {
			return nil, err
		}
		t = append(t, m)
	}
	if err := sc.Err(); err != nil {
		return nil, err
	}
	if _, ok := t.At("/"); !ok {
		return nil, errors.New("mount table: no root mount")
	}
	return t, nil
}

func parseLine(line string) (Mount, error) {
	f := strings.Split(line, " ")
	sep := slices.Index(f, "-")
	if sep < 6 || len(f) < sep+4 {
		return Mount{}, fmt.Errorf("mount table: unexpected line %q", state.Shorten(line, 128))
	}
	id, err1 := strconv.Atoi(f[0])
	parent, err2 := strconv.Atoi(f[1])
	dev := state.DeviceNumber(f[2])
	if err := errors.Join(err1, err2, dev.Validate()); err != nil {
		return Mount{}, fmt.Errorf("mount table: %w", err)
	}
	return Mount{
		ID: id, Parent: parent, Device: dev, Root: unescape(f[3]), Point: unescape(f[4]),
		Filesystem: state.FilesystemType(f[sep+1]), Source: unescape(f[sep+2]),
		ReadOnly: hasOption(f[5], "ro") || hasOption(f[sep+3], "ro"),
	}, nil
}

func hasOption(list, want string) bool { return slices.Contains(strings.Split(list, ","), want) }

// unescape decodes the kernel's octal escapes (space, tab, newline, backslash, #).
func unescape(s string) string {
	if !strings.Contains(s, `\`) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+3 < len(s) {
			if v, err := strconv.ParseUint(s[i+1:i+4], 8, 8); err == nil {
				b.WriteByte(byte(v))
				i += 3
				continue
			}
		}
		b.WriteByte(s[i])
	}
	return b.String()
}

// At is the mount that serves path p, following the tree from the root: a
// mount that a later one covers is never returned.
func (t Table) At(p string) (Mount, bool) {
	cur, ok := t.root()
	if !ok {
		return Mount{}, false
	}
	prefix := ""
	for _, part := range strings.Split(strings.Trim(path.Clean(p), "/"), "/") {
		if part == "" {
			break
		}
		prefix += "/" + part
		cur = t.stacked(cur, prefix)
	}
	return cur, true
}

// Top is the mount at exactly point (ok=false: nothing visible is mounted there).
func (t Table) Top(point string) (Mount, bool) {
	m, ok := t.At(point)
	return m, ok && m.Point == point
}

// root is the mount at / whose parent isn't in the table, with everything
// stacked on it.
func (t Table) root() (Mount, bool) {
	ids := map[int]bool{}
	for _, m := range t {
		ids[m.ID] = true
	}
	for _, m := range t {
		if m.Point == "/" && (!ids[m.Parent] || m.Parent == m.ID) {
			return t.stacked(m, "/"), true
		}
	}
	return Mount{}, false
}

// stacked follows the mounts at point on top of cur.
func (t Table) stacked(cur Mount, point string) Mount {
	for range t {
		next := -1
		for i, m := range t {
			if m.Parent == cur.ID && m.ID != cur.ID && m.Point == point {
				next = i
			}
		}
		if next < 0 {
			break
		}
		cur = t[next]
	}
	return cur
}

var reDockerVolume = regexp.MustCompile(`^volumes/lr-(?:v|st)_[a-f0-9]{16}/_data$`)

// DockersOwn reports whether m is Docker's mount of a storage volume below
// its data folder: launchroom's use of the disk, not the system's.
func DockersOwn(m Mount, dataRoot string) bool {
	rel, ok := strings.CutPrefix(m.Point, strings.TrimSuffix(dataRoot, "/")+"/")
	return ok && (reDockerVolume.MatchString(rel) || strings.HasPrefix(rel, "tmp/safe-mount"))
}

// SystemUse says where the server itself uses the filesystem dev: at /, in
// one of the system's folders, or as the place of Docker's data ("" for none).
func (t Table) SystemUse(dev state.DeviceNumber, dataRoot string) string {
	for _, p := range []string{"/", dataRoot} {
		if m, ok := t.At(p); !ok || m.Device == dev {
			return p
		}
	}
	for _, m := range t {
		if m.Device != dev || DockersOwn(m, dataRoot) {
			continue
		}
		// A bind of one folder elsewhere counts like the filesystem itself.
		if m.Point == "/" || state.SystemFolder(m.Point) != "" || m.Point == dataRoot || strings.HasPrefix(m.Point, dataRoot+"/") {
			return m.Point
		}
	}
	return ""
}

// CheckMountPoint decides whether point may be a storage of kind mount: the
// top mount there, all of its filesystem, a type launchroom uses, nothing of
// the system on it.
func (t Table) CheckMountPoint(point state.HostMountPath, dataRoot string) (Mount, error) {
	if err := point.Validate(); err != nil {
		return Mount{}, err
	}
	p := string(point)
	if dataRoot == "" || p == dataRoot || strings.HasPrefix(p, dataRoot+"/") || strings.HasPrefix(dataRoot, p+"/") {
		return Mount{}, fmt.Errorf("mount point %s holds Docker's data", p)
	}
	m, ok := t.Top(p)
	switch {
	case !ok:
		return Mount{}, fmt.Errorf("%w at %s", ErrNotMounted, p)
	case m.Root != "/":
		return Mount{}, fmt.Errorf("%s is a folder of another mount, not a filesystem of its own", p)
	case !MountFilesystem(m.Filesystem):
		return Mount{}, fmt.Errorf("filesystem %s at %s can't be a storage", state.Shorten(string(m.Filesystem), 32), p)
	}
	if use := t.SystemUse(m.Device, dataRoot); use != "" {
		return Mount{}, fmt.Errorf("the filesystem at %s is also the server's own (%s)", p, use)
	}
	return m, nil
}

// ErrNotMounted means nothing is mounted at the path.
var ErrNotMounted = errors.New("nothing is mounted")

// Filesystems of storages the server itself mounted, by who can reach them.
var (
	localFilesystems  = []state.FilesystemType{"ext4", "ext3", "xfs", "btrfs", "zfs", "f2fs", "bcachefs", "jfs"}
	sharedFilesystems = []state.FilesystemType{
		"nfs", "nfs4", "cifs", "smb3", "ceph", "glusterfs", "lustre", "gfs2", "ocfs2", "fuse.ceph", "fuse.ceph-fuse", "fuse.glusterfs",
		"fuse.sshfs", "fuse.s3fs", "fuse.rclone",
	}
	unknownFilesystems = []state.FilesystemType{"virtiofs", "9p", "fuse.mergerfs"}
)

// MountFilesystem reports whether a mounted filesystem of this type can be a
// storage (an allow-list: tmpfs, overlay and the kernel's own are not).
func MountFilesystem(t state.FilesystemType) bool {
	return slices.Contains(localFilesystems, t) || slices.Contains(sharedFilesystems, t) || slices.Contains(unknownFilesystems, t)
}

// Sharing is whether other servers can reach a filesystem of this type.
func Sharing(t state.FilesystemType) state.StorageSharing {
	switch {
	case slices.Contains(localFilesystems, t):
		return state.SharingOneServer
	case slices.Contains(sharedFilesystems, t):
		return state.SharingShared
	}
	return state.SharingUnknown
}

// Network reports whether t lives on another machine, so its timestamps
// come from another clock.
func Network(t state.FilesystemType) bool { return Sharing(t) != state.SharingOneServer }

// Key identifies the mounts that matter to a storage: unchanged while Docker
// only mounts and unmounts storage volumes or container filesystems.
func (t Table) Key(dataRoot string) string {
	var b strings.Builder
	for _, m := range t {
		switch {
		case m.Filesystem == "nsfs" || m.Filesystem == "overlay" || DockersOwn(m, dataRoot):
			continue
		case strings.HasSuffix(m.Point, "/mounts/shm") && strings.HasPrefix(m.Point, dataRoot+"/"):
			continue
		}
		fmt.Fprintf(&b, "%s %s %s %s %t\n", m.Device, m.Root, m.Point, m.Filesystem, m.ReadOnly)
	}
	return names.Digest(b.String())
}

// SuperReadOnly is the read-only flag of the filesystem mounted at point
// itself, whatever the mount's own options say.
func SuperReadOnly(file, point string) (bool, error) {
	b, err := os.ReadFile(file) //nolint:gosec // a fixed path under /proc
	if err != nil {
		return false, err
	}
	ro, found := false, false
	for _, line := range strings.Split(string(b), "\n") {
		f := strings.Split(line, " ")
		sep := slices.Index(f, "-")
		if sep >= 6 && len(f) >= sep+4 && unescape(f[4]) == point {
			ro, found = hasOption(f[sep+3], "ro"), true
		}
	}
	if !found {
		return false, fmt.Errorf("%w at %s", ErrNotMounted, point)
	}
	return ro, nil
}
