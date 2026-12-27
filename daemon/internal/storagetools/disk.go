//go:build linux

package storagetools

import (
	"bytes"
	"cmp"
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strings"
	"unsafe"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	mkfs      = "/sbin/mkfs.ext4"
	mib       = 1 << 20
	diskLabel = "launchroom"
	// btrfsDevUUID is dev_item.uuid in a btrfs superblock.
	btrfsDevUUID = 0x10b
)

// openDisk opens the device and makes sure it is the disk the request
// describes. The kernel refuses an exclusive open of a disk that is mounted,
// swap or held by RAID, LVM or encryption.
func openDisk(path string, flags int, want state.StorageDevice) (*os.File, error) {
	f, err := os.OpenFile(path, flags|unix.O_EXCL|unix.O_CLOEXEC, 0) //nolint:gosec // the one mapped device
	if err != nil {
		return nil, err
	}
	if err := sameDisk(f, want); err != nil {
		_ = f.Close()
		return nil, err
	}
	return f, nil
}

var errOtherDisk = errors.New("another disk than the one described")

func sameDisk(f *os.File, want state.StorageDevice) error {
	var st unix.Stat_t
	if err := unix.Fstat(int(f.Fd()), &st); err != nil {
		return err
	}
	dev := fmt.Sprintf("%d:%d", unix.Major(st.Rdev), unix.Minor(st.Rdev))
	if st.Mode&unix.S_IFMT != unix.S_IFBLK || dev != string(want.Device) {
		return errOtherDisk
	}
	size, err := deviceSize(f)
	if err != nil {
		return err
	}
	d, err := hostmounts.Device(hostmounts.SysRoot, want.Device)
	if err != nil {
		return err
	}
	if size != want.SizeBytes || !d.Matches(want) {
		return errOtherDisk
	}
	return nil
}

func deviceSize(f *os.File) (int64, error) {
	var size uint64
	if _, _, errno := unix.Syscall(unix.SYS_IOCTL, f.Fd(), unix.BLKGETSIZE64, uintptr(unsafe.Pointer(&size))); errno != 0 { //nolint:gosec // documented ioctl
		return 0, errno
	}
	return clampInt(size), nil
}

// FormatDisk writes an ext4 with the given UUID on a blank disk. Blank means
// no signature it knows and nothing but zeros in the first and last MiB:
// encrypted or raw data has no signature. mkfs.ext4 itself never asks when it
// runs without a terminal, so these checks are the only protection.
func FormatDisk(ctx context.Context, path string, cmd storagevol.Command) (*storagevol.Format, error) {
	refuse := func(r state.StorageSetupRefusal, msg string) (*storagevol.Format, error) {
		return &storagevol.Format{Refusal: r, Message: msg}, nil
	}
	f, err := openDisk(path, os.O_RDWR, cmd.Disk)
	switch {
	case errors.Is(err, unix.EBUSY):
		return refuse(state.SetupInUse, "the kernel reports the disk as in use")
	case errors.Is(err, unix.EROFS) || errors.Is(err, unix.EACCES):
		return refuse(state.SetupReadOnly, "the disk can't be written")
	case errors.Is(err, errOtherDisk) || errors.Is(err, hostmounts.ErrNoDevice):
		return refuse(state.SetupChanged, err.Error())
	case errors.Is(err, unix.ENXIO) || errors.Is(err, unix.ENOENT):
		return refuse(state.SetupMissing, err.Error())
	case err != nil:
		return nil, err
	}
	defer func() { _ = f.Close() }()
	id, err := identify(f, cmd.Disk.SizeBytes)
	if err != nil {
		return nil, err
	}
	if id.Filesystem == state.FilesystemExt4 && id.UUID == cmd.UUID && cleanExt4(f) {
		return &storagevol.Format{Already: true}, nil
	}
	what, err := blank(f, cmd.Disk.SizeBytes)
	if err != nil {
		return nil, err
	}
	if what != "" {
		return refuse(state.SetupNotBlank, what)
	}
	if cmd.Disk.SizeBytes < 16*mib {
		return refuse(state.SetupFilesystem, "the disk is too small for a filesystem")
	}
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	// mkfs opens the disk exclusively itself, so this handle has to go first.
	if err := f.Close(); err != nil {
		return nil, err
	}
	c := exec.CommandContext(context.WithoutCancel(ctx), mkfs, "-q", "-U", string(cmd.UUID), "-L", diskLabel, "-m", "1", path) //nolint:gosec,forbidigo // the image's own mkfs, argv of checked values, no shell
	c.Env = []string{}
	if out, err := c.CombinedOutput(); err != nil {
		return nil, fmt.Errorf("mkfs.ext4: %w: %s", err, state.Shorten(strings.TrimSpace(string(out)), 400))
	}
	f, err = openDisk(path, os.O_RDWR, cmd.Disk)
	if err != nil {
		return nil, fmt.Errorf("after formatting: %w", err)
	}
	defer func() { _ = f.Close() }()
	if err := f.Sync(); err != nil {
		return nil, fmt.Errorf("flush the disk: %w", err)
	}
	if id, err := identify(f, cmd.Disk.SizeBytes); err != nil || id.UUID != cmd.UUID {
		return nil, errors.Join(errors.New("the new filesystem can't be read back"), err)
	}
	return &storagevol.Format{}, nil
}

// blank names what is on the disk, or returns "". Looking at a disk and
// formatting it both decide with this check.
func blank(r io.ReaderAt, size int64) (string, error) {
	s, err := signature(r, size)
	if err != nil {
		return "", err
	}
	if s != nil {
		return "the disk has " + s.what, nil
	}
	for _, off := range []int64{0, max(0, size-mib)} {
		buf, err := readAt(r, size, off, int(min(mib, size)))
		if err != nil {
			return "", err
		}
		if len(bytes.Trim(buf, "\x00")) > 0 {
			return "the disk isn't empty", nil
		}
	}
	return "", nil
}

// readAt reads n bytes; an offset below 0 counts from the end. nil: that
// place is outside the disk. A place inside it that can't be read is an
// error, never "nothing there".
func readAt(r io.ReaderAt, size, off int64, n int) ([]byte, error) {
	if off < 0 {
		off += size
	}
	if off < 0 || off+int64(n) > size {
		return nil, nil
	}
	b := make([]byte, n)
	if got, err := r.ReadAt(b, off); got < n {
		return nil, fmt.Errorf("read the disk at %d: %w", off, cmp.Or(err, io.ErrUnexpectedEOF))
	}
	return b, nil
}

// signed is something launchroom recognizes and never uses. member: the disk
// is part of something else (partitions, RAID, LVM, swap).
type signed struct {
	off    int64 // below 0: from the end
	sig    string
	what   string
	fs     state.FilesystemType
	member bool
}

// signatures in order: the boot sector's mark comes last, because
// filesystems and partition tables carry it too.
var signatures = []signed{
	{512, "EFI PART", "a partition table", "", true},
	{4096, "EFI PART", "a partition table", "", true},
	{-512, "EFI PART", "a partition table", "", true},
	{-4096, "EFI PART", "a partition table", "", true},
	{1080, "\x53\xef", "an ext filesystem", "ext2", false},
	{0, "XFSB", "an XFS filesystem", "xfs", false},
	{0x10040, "_BHRfS_M", "a btrfs filesystem", "btrfs", false},
	{0x4000000 + 0x40, "_BHRfS_M", "a btrfs filesystem", "", false},
	{0, "LUKS\xba\xbe", "an encrypted disk", "crypto_luks", false},
	{0, "SKUL\xba\xbe", "an encrypted disk", "crypto_luks", false},
	{0x4000, "SKUL\xba\xbe", "an encrypted disk", "crypto_luks", false},
	{0, "hsqs", "a squashfs", "squashfs", false},
	{3, "NTFS    ", "an NTFS filesystem", "ntfs", false},
	{3, "EXFAT   ", "an exFAT filesystem", "exfat", false},
	{82, "FAT32   ", "a FAT filesystem", "vfat", false},
	{54, "FAT16   ", "a FAT filesystem", "vfat", false},
	{54, "FAT12   ", "a FAT filesystem", "vfat", false},
	{0x8001, "CD001", "a disc image", "iso9660", false},
	{4086, "SWAPSPACE2", "swap space", "swap", true},
	{0x10034, "ReIsEr", "a ReiserFS filesystem", "reiserfs", false},
	{0x8000, "JFS1", "a JFS filesystem", "jfs", false},
	{1024, "\x10\x20\xf5\xf2", "an F2FS filesystem", "f2fs", false},
	{0x1018, "\xc6\x85\x73\xf6\x4e\x1a\x45\xca\x82\x65\xf5\x7f\x48\xba\x6d\x81", "a bcachefs or bcache disk", "", true},
	{0, "\xfc\x4e\x2b\xa9", "part of a RAID", "linux_raid_member", true},
	{4096, "\xfc\x4e\x2b\xa9", "part of a RAID", "linux_raid_member", true},
	{-8192, "\xfc\x4e\x2b\xa9", "part of a RAID", "linux_raid_member", true},
	{0, "bluestore block device", "a Ceph disk", "", true},
	// LVM's label is in one of the first four sectors.
	{0, "LABELONE", "an LVM disk", "lvm2_member", true},
	{512, "LABELONE", "an LVM disk", "lvm2_member", true},
	{1024, "LABELONE", "an LVM disk", "lvm2_member", true},
	{1536, "LABELONE", "an LVM disk", "lvm2_member", true},
}

var (
	zfsDisk    = signed{what: "a ZFS disk", fs: "zfs_member", member: true}
	bootSector = signed{off: 510, sig: "\x55\xaa", what: "a partition table or boot sector", member: true}
)

// signature finds the first known thing on the disk (nil: none).
func signature(r io.ReaderAt, size int64) (*signed, error) {
	for _, s := range signatures {
		b, err := readAt(r, size, s.off, len(s.sig))
		if err != nil {
			return nil, err
		}
		if string(b) == s.sig {
			return &s, nil
		}
	}
	// ZFS keeps labels in the first and last 512 KiB, an uberblock per KiB.
	for _, base := range []int64{0, 256 << 10, -512 << 10, -256 << 10} {
		b, err := readAt(r, size, base+128<<10, 128<<10)
		if err != nil {
			return nil, err
		}
		for ; len(b) >= 8; b = b[1<<10:] {
			if binary.LittleEndian.Uint64(b) == 0x00bab10c || binary.BigEndian.Uint64(b) == 0x00bab10c {
				return &zfsDisk, nil
			}
		}
	}
	b, err := readAt(r, size, bootSector.off, len(bootSector.sig))
	if err != nil || string(b) != bootSector.sig {
		return nil, err
	}
	return &bootSector, nil
}

// IdentifyDisk reads what an unmounted disk or partition holds: the
// filesystem's type, UUID and label, and launchroom's marker where it can be
// read without mounting (ext4). Never anything else.
func IdentifyDisk(path string, want state.StorageDevice) (*storagevol.Identity, error) {
	f, err := openDisk(path, os.O_RDONLY, want)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	id, err := identify(f, want.SizeBytes)
	if err != nil {
		return nil, err
	}
	if id.Filesystem == state.FilesystemExt4 {
		if raw, err := ext4Marker(f); err == nil {
			id.Marker, _ = storagevol.ParseMarker(raw)
		}
	}
	return &id, nil
}

// identify reads the superblocks launchroom can use. Of everything else it
// says only that the disk isn't blank, with the type if it has a known one.
func identify(r io.ReaderAt, size int64) (storagevol.Identity, error) {
	var fail error
	sb := func(off int64, n int) []byte {
		b, err := readAt(r, size, off, n)
		if err != nil {
			fail = cmp.Or(fail, err)
		}
		if b == nil {
			return make([]byte, n)
		}
		return b
	}
	ext, xfs, btrfs := sb(1024, 1024), sb(0, 512), sb(0x10000, 4096)
	if fail != nil {
		return storagevol.Identity{}, fail
	}
	switch {
	case string(ext[0x38:0x3a]) == "\x53\xef":
		id := storagevol.Identity{Filesystem: "ext2", UUID: formatUUID(ext[0x68:0x78]), Label: label(ext[0x78:0x88])}
		compat, incompat := binary.LittleEndian.Uint32(ext[0x5c:]), binary.LittleEndian.Uint32(ext[0x60:])
		if compat&0x4 != 0 {
			id.Filesystem = "ext3"
		}
		if incompat&0x40 != 0 { // extents
			id.Filesystem = state.FilesystemExt4
		}
		return id, nil
	case string(xfs[:4]) == "XFSB":
		return storagevol.Identity{Filesystem: "xfs", UUID: formatUUID(xfs[32:48]), Label: label(xfs[108:120])}, nil
	case string(btrfs[0x40:0x48]) == "_BHRfS_M":
		return storagevol.Identity{Filesystem: "btrfs", UUID: formatUUID(btrfs[0x20:0x30]), Label: label(btrfs[0x12b : 0x12b+0x100]), Member: string(formatUUID(btrfs[btrfsDevUUID : btrfsDevUUID+16]))}, nil
	}
	s, err := signature(r, size)
	if err != nil {
		return storagevol.Identity{}, err
	}
	if s != nil {
		id := storagevol.Identity{Filesystem: s.fs, Blocked: state.BlockFilesystem}
		if s.member {
			id.Blocked = state.BlockInUse
		}
		return id, nil
	}
	what, err := blank(r, size)
	if err != nil || what == "" {
		return storagevol.Identity{}, err
	}
	return storagevol.Identity{Blocked: state.BlockFilesystem}, nil
}

// label is a filesystem's label made safe to show.
func label(b []byte) string {
	s, _, _ := strings.Cut(string(b), "\x00")
	s = strings.Map(func(r rune) rune {
		if r < 0x20 || r == 0x7f || r == '\uFFFD' {
			return -1
		}
		return r
	}, strings.ToValidUTF8(s, ""))
	return strings.TrimSpace(state.Shorten(s, 100))
}

// cleanExt4: unmounted properly and without recorded errors.
func cleanExt4(r io.ReaderAt) bool {
	b := make([]byte, 1024)
	if _, err := r.ReadAt(b, 1024); err != nil {
		return false
	}
	return binary.LittleEndian.Uint16(b[0x3a:]) == 1 && binary.LittleEndian.Uint32(b[0x60:])&0x4 == 0 // no journal to replay
}

// markerPath is the only file ever read from an unmounted disk.
var markerPath = []string{names.StorageFolder, storagevol.MarkerFile}
