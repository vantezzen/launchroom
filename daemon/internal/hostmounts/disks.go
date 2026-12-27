package hostmounts

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// SysRoot is where sysfs is mounted.
const SysRoot = "/sys"

const sectorBytes = 512

// Disk is a block device from /sys: a whole disk or one of its partitions.
type Disk struct {
	// Name is the kernel's name ("sdb", "nvme1n1p2"), Parent the disk of a partition.
	Name, Parent string
	Device       state.DeviceNumber
	SizeBytes    int64
	ReadOnly     bool
	// Model and Serial are the whole disk's, trimmed ("" when it has none).
	Model, Serial string
	Partitions    []Disk
	// Holders are the devices built on this one (RAID, LVM, encryption).
	Holders []string
	// Btrfs is the mounted btrfs this device is part of (nil: none).
	Btrfs *Btrfs
	// Temporary: a cloud's disk that is empty after a stop (nil: can't be told).
	Temporary *bool
}

// Btrfs is a mounted btrfs. The mount table can't connect it to its disks:
// it has a device number of its own, a new one with every mount, and names
// one disk at most, by whatever path it was mounted with.
type Btrfs struct {
	UUID state.FilesystemUUID
	// Devices are the kernel's names of its disks, sorted.
	Devices []string
}

// mountedBtrfs reads sysRoot/fs/btrfs, by device name.
func mountedBtrfs(sysRoot string) (map[string]*Btrfs, error) {
	dir := filepath.Join(sysRoot, "fs", "btrfs")
	entries, err := os.ReadDir(dir)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	out := map[string]*Btrfs{}
	for _, e := range entries {
		fs := &Btrfs{UUID: state.FilesystemUUID(e.Name())}
		if fs.UUID.Validate() != nil {
			continue // "features"
		}
		devices, err := os.ReadDir(filepath.Join(dir, e.Name(), "devices"))
		if errors.Is(err, os.ErrNotExist) {
			continue // unmounted meanwhile
		}
		if err != nil {
			return nil, err
		}
		for _, d := range devices {
			fs.Devices = append(fs.Devices, d.Name())
			out[d.Name()] = fs
		}
	}
	return out, nil
}

// MountedAs reports whether m is a mount of the filesystem on d.
func (d Disk) MountedAs(m Mount) bool {
	if m.Device == d.Device || m.Source == "/dev/"+d.Name {
		return true
	}
	if d.Btrfs == nil || m.Filesystem != "btrfs" {
		return false
	}
	name, ok := strings.CutPrefix(m.Source, "/dev/")
	return ok && slices.Contains(d.Btrfs.Devices, name) || m.Source == "/dev/disk/by-uuid/"+string(d.Btrfs.UUID)
}

// SystemUse says where the server itself uses the filesystem on d ("" for none).
func (d Disk) SystemUse(t Table, dataRoot string) string {
	if use := t.SystemUse(d.Device, dataRoot); use != "" || d.Btrfs == nil {
		return use
	}
	for _, m := range t {
		if m.Filesystem != "btrfs" {
			continue
		}
		// A source that names no disk by its kernel name or UUID ("/dev/root",
		// a label) could be this one.
		name, dev := strings.CutPrefix(m.Source, "/dev/")
		known := dev && name != "root" && !strings.Contains(name, "/") || strings.HasPrefix(name, "disk/by-uuid/")
		if known && !d.MountedAs(m) {
			continue
		}
		if use := t.SystemUse(m.Device, dataRoot); use != "" {
			return use
		}
	}
	return ""
}

// Virtual reports disks nobody attached: loop, ram, compressed swap, optical
// drives, and devices built on others (their parts show the use).
func (d Disk) Virtual() bool {
	for _, p := range []string{"loop", "ram", "zram", "sr", "fd", "dm-", "md", "nbd", "drbd"} {
		if strings.HasPrefix(d.Name, p) {
			return true
		}
	}
	return false
}

var reDiskName = regexp.MustCompile(`^[a-z][a-zA-Z0-9_-]{0,31}$`)

// Disks lists the whole disks in sysRoot/block, by name.
func Disks(sysRoot string) ([]Disk, error) {
	entries, err := os.ReadDir(filepath.Join(sysRoot, "block"))
	if err != nil {
		return nil, err
	}
	btrfs, err := mountedBtrfs(sysRoot)
	if err != nil {
		return nil, err
	}
	var out []Disk
	for _, e := range entries {
		if d, err := readDisk(filepath.Join(sysRoot, "block", e.Name()), e.Name()); err == nil {
			d.Btrfs = btrfs[d.Name]
			for i := range d.Partitions {
				d.Partitions[i].Btrfs = btrfs[d.Partitions[i].Name]
			}
			out = append(out, d)
		}
	}
	return out, nil
}

// ErrNoDevice means no block device has this number.
var ErrNoDevice = errors.New("no such disk")

// Device finds a whole disk or a partition by number.
func Device(sysRoot string, dev state.DeviceNumber) (Disk, error) {
	if err := dev.Validate(); err != nil {
		return Disk{}, err
	}
	disks, err := Disks(sysRoot)
	if err != nil {
		return Disk{}, err
	}
	for _, d := range disks {
		if d.Device == dev {
			return d, nil
		}
		for _, p := range d.Partitions {
			if p.Device == dev {
				return p, nil
			}
		}
	}
	return Disk{}, fmt.Errorf("%w: %s", ErrNoDevice, dev)
}

func readDisk(dir, name string) (Disk, error) {
	d, err := readDevice(dir, name)
	if err != nil {
		return Disk{}, err
	}
	d.Model = clean(first(dir, "device/model"))
	d.Serial = clean(first(dir, "device/serial", "serial", "device/wwid"))
	d.Temporary = temporary(dir, d.Model)
	entries, err := os.ReadDir(dir)
	if err != nil {
		return Disk{}, err
	}
	for _, e := range entries {
		sub := filepath.Join(dir, e.Name())
		if _, err := os.Stat(filepath.Join(sub, "partition")); err != nil {
			continue
		}
		p, err := readDevice(sub, e.Name())
		if err != nil {
			return Disk{}, err // an unreadable partition must not make the disk look unpartitioned
		}
		p.Parent, p.Model, p.Serial, p.Temporary = name, d.Model, d.Serial, d.Temporary
		p.ReadOnly = p.ReadOnly || d.ReadOnly
		d.Partitions = append(d.Partitions, p)
	}
	return d, nil
}

func readDevice(dir, name string) (Disk, error) {
	if !reDiskName.MatchString(name) {
		return Disk{}, fmt.Errorf("unexpected device name %q", state.Shorten(name, 32))
	}
	dev := state.DeviceNumber(first(dir, "dev"))
	size, err := strconv.ParseInt(first(dir, "size"), 10, 64)
	if err := errors.Join(dev.Validate(), err); err != nil {
		return Disk{}, err
	}
	d := Disk{Name: name, Device: dev, SizeBytes: size * sectorBytes, ReadOnly: first(dir, "ro") != "0"}
	holders, err := os.ReadDir(filepath.Join(dir, "holders"))
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return Disk{}, err
	}
	for _, h := range holders {
		d.Holders = append(d.Holders, h.Name())
	}
	return d, nil
}

func first(dir string, files ...string) string {
	for _, f := range files {
		if b, err := os.ReadFile(filepath.Join(dir, f)); err == nil { //nolint:gosec // sysfs
			if s := strings.TrimSpace(string(b)); s != "" {
				return s
			}
		}
	}
	return ""
}

// clean makes a disk's own text safe to show and to pass as an argument.
func clean(s string) string {
	s = strings.Map(func(r rune) rune {
		if r < 0x20 || r > 0x7e {
			return -1
		}
		return r
	}, s)
	return strings.TrimSpace(state.Shorten(strings.TrimSpace(s), 128))
}

// Known clouds' temporary disks (docs/notes 2026-12 S0 f): a list of cases,
// so everything else stays unknown.
var temporaryModels = []string{"Amazon EC2 NVMe Instance Storage", "Microsoft NVMe Direct Disk"}

func temporary(dir, model string) *bool {
	yes, no := true, false
	for _, m := range temporaryModels {
		if strings.HasPrefix(model, m) {
			return &yes
		}
	}
	if strings.HasPrefix(model, "Amazon Elastic Block Store") {
		return &no
	}
	// Hyper-V: the resource disk hangs off the first emulated controller.
	if real, err := filepath.EvalSymlinks(filepath.Join(dir, "device")); err == nil {
		for range 8 {
			if strings.HasPrefix(first(real, "device_id"), "{00000000-0001-") {
				return &yes
			}
			real = filepath.Dir(real)
		}
	}
	return nil
}

// Swaps are the devices and files of a /proc/swaps file.
func Swaps(file string) ([]string, error) {
	b, err := os.ReadFile(file) //nolint:gosec // /proc/swaps
	if err != nil {
		return nil, err
	}
	var out []string
	for i, line := range strings.Split(string(b), "\n") {
		if f := strings.Fields(line); i > 0 && len(f) > 0 {
			out = append(out, unescape(f[0]))
		}
	}
	return out, nil
}

// Busy says why a disk or partition is in use ("" when it isn't): mounted,
// partitioned, held by RAID, LVM or encryption, or swap.
func (d Disk) Busy(t Table, swaps []string) string {
	switch {
	case len(d.Partitions) > 0:
		return "it has partitions"
	case len(d.Holders) > 0:
		return "it is part of " + d.Holders[0]
	case slices.Contains(swaps, "/dev/"+d.Name):
		return "it is swap"
	case d.Btrfs != nil || slices.ContainsFunc(t, d.MountedAs):
		return "it is mounted"
	}
	return ""
}

// Host is what decides about disks: the table, the devices, swap and the
// place of Docker's data.
type Host struct {
	// SysRoot and SwapFile default to /sys and /proc/swaps.
	SysRoot, SwapFile string
	Table             Table
	DataRoot          string
}

// Idle finds the disk or partition dev and refuses it unless nothing on the
// server uses it and it isn't on a disk the server itself runs from.
func (h Host) Idle(dev state.DeviceNumber) (Disk, error) {
	sysRoot, swapFile := h.SysRoot, h.SwapFile
	if sysRoot == "" {
		sysRoot = SysRoot
	}
	if swapFile == "" {
		swapFile = "/proc/swaps"
	}
	swaps, err := Swaps(swapFile)
	if err != nil {
		return Disk{}, fmt.Errorf("swap devices: %w", err)
	}
	d, err := Device(sysRoot, dev)
	if err != nil {
		return Disk{}, err
	}
	if use := d.Busy(h.Table, swaps); use != "" {
		return Disk{}, fmt.Errorf("%w: %s", ErrBusy, use)
	}
	if d.Parent == "" {
		return d, nil
	}
	disks, err := Disks(sysRoot)
	if err != nil {
		return Disk{}, err
	}
	for _, whole := range disks {
		if whole.Name != d.Parent {
			continue
		}
		for _, p := range whole.Partitions {
			system := p.SystemUse(h.Table, h.DataRoot) != ""
			if system || len(p.Holders) > 0 || slices.Contains(swaps, "/dev/"+p.Name) {
				return Disk{}, fmt.Errorf("%w: %s is on the disk the server runs from", ErrBusy, d.Name)
			}
		}
		return d, nil
	}
	return Disk{}, fmt.Errorf("%w: %s", ErrNoDevice, d.Parent)
}

// ErrBusy means the disk is mounted, partitioned, swap or part of something else.
var ErrBusy = errors.New("the disk is in use")

// Matches reports whether d is still the disk a request describes.
func (d Disk) Matches(want state.StorageDevice) bool {
	return d.Device == want.Device && d.SizeBytes == want.SizeBytes && d.Serial == want.Serial
}
