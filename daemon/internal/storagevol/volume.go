// Package storagevol owns the Docker side of a storage (D170): the driver
// options of its volumes, the one subpath a container may mount, the exact
// shape of the storage helpers and what they print. launchroomd builds
// requests with it and dockerd-guard compares requests with it, so both
// sides can't drift apart.
package storagevol

import (
	"errors"
	"fmt"
	"maps"
	"net/netip"
	"strconv"
	"strings"

	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const byUUID = "/dev/disk/by-uuid/"

// Shape is what the driver options of a storage volume say.
type Shape struct {
	Kind       state.StorageKind
	Filesystem state.FilesystemType // kind disk
	UUID       state.FilesystemUUID // kind disk
	MountPoint state.HostMountPath  // kind mount
	// Kind nfs. Address is always a literal: Docker would resolve a name
	// itself at every mount, after launchroom checked it.
	Address    netip.Addr
	Port       int
	ExportPath state.NFSExportPath
	Version    state.NFSVersion
}

// ShapeOf is the shape of a declared storage. For kind nfs it has no address
// yet (ShapeAt).
func ShapeOf(s *state.StorageSpec) Shape { return ShapeAt(s, netip.Addr{}) }

// ShapeAt is the shape of a declared storage whose server is at addr (kind nfs).
func ShapeAt(s *state.StorageSpec, addr netip.Addr) Shape {
	switch s.Kind {
	case state.StorageMount:
		return Shape{Kind: s.Kind, MountPoint: s.MountPoint}
	case state.StorageNFS:
		return Shape{Kind: s.Kind, Address: addr, Port: s.Port, ExportPath: s.ExportPath, Version: s.NFSVersion}
	case state.StorageDisk:
	}
	return Shape{Kind: s.Kind, Filesystem: s.Filesystem, UUID: s.UUID}
}

// SamePlace says that both lead to the same storage, wherever its server is right now.
// The marker on it, not the address, says that it really is the same one.
func (s Shape) SamePlace(other Shape) bool {
	s.Address, other.Address = netip.Addr{}, netip.Addr{}
	return s == other
}

// Options are the driver options of the shape: a disk by its UUID, a bind of
// a mount point, or an NFS share. Nothing else is ever sent or accepted.
func (s Shape) Options() map[string]string {
	switch s.Kind {
	case state.StorageMount:
		return map[string]string{"type": "none", "o": "bind", "device": string(s.MountPoint)}
	case state.StorageNFS:
		return map[string]string{"type": "nfs", "device": ":" + string(s.ExportPath), "o": s.nfsOptions()}
	case state.StorageDisk:
	}
	return map[string]string{"type": string(s.Filesystem), "device": byUUID + string(s.UUID)}
}

// nfsOptions: hard, because a soft mount turns a short outage into write
// errors a database doesn't expect.
func (s Shape) nfsOptions() string {
	proto := "tcp"
	if s.Address.Is6() {
		proto = "tcp6"
	}
	return fmt.Sprintf("addr=%s,port=%d,vers=%s,proto=%s,hard,timeo=600,retrans=2,nosuid,nodev", s.Address, s.Port, s.Version, proto)
}

// ParseOptions is the strict inverse of Options.
func ParseOptions(opts map[string]string) (Shape, error) {
	var s Shape
	var err error
	switch opts["type"] {
	case "none":
		s = Shape{Kind: state.StorageMount, MountPoint: state.HostMountPath(opts["device"])}
		err = s.MountPoint.Validate()
	case "nfs":
		s, err = parseNFS(opts)
	default:
		uuid, ok := strings.CutPrefix(opts["device"], byUUID)
		s = Shape{Kind: state.StorageDisk, Filesystem: state.FilesystemType(opts["type"]), UUID: state.FilesystemUUID(uuid)}
		if !ok || s.UUID.Validate() != nil || !state.DiskFilesystem(s.Filesystem) {
			err = errors.New("a storage disk is ext4, xfs or btrfs at " + byUUID + "<uuid>")
		}
	}
	if err != nil {
		return Shape{}, err
	}
	// The options have exactly one spelling: anything added, missing or
	// reordered differs here.
	if !maps.Equal(s.Options(), opts) {
		return Shape{}, errors.New("driver options are not one of the storage shapes")
	}
	return s, nil
}

func parseNFS(opts map[string]string) (Shape, error) {
	bad := errors.New("an NFS share needs a literal address, a port, a version and a folder")
	folder, ok := strings.CutPrefix(opts["device"], ":")
	parts := strings.SplitN(opts["o"], ",", 4)
	if !ok || len(parts) != 4 {
		return Shape{}, bad
	}
	value := func(i int, key string) string {
		v, _ := strings.CutPrefix(parts[i], key+"=")
		return v
	}
	addr, errA := netip.ParseAddr(value(0, "addr"))
	port, errP := strconv.Atoi(value(1, "port"))
	s := Shape{Kind: state.StorageNFS, Address: addr, Port: port, ExportPath: state.NFSExportPath(folder), Version: state.NFSVersion(value(2, "vers"))}
	if err := errors.Join(errA, errP, s.ExportPath.Validate(), s.Version.Validate()); err != nil || port < 1 || port > 65535 {
		return Shape{}, bad
	}
	if state.RefusedStorageAddress(addr) {
		return Shape{}, fmt.Errorf("address %s is in a range launchroom doesn't use for storage", addr)
	}
	return s, nil
}

// Place is a volume and the storage it is on ("" for Docker's own disk).
type Place struct {
	Name    string
	Storage state.StorageID
}

// PlaceOf is where a declared volume is.
func PlaceOf(v *state.VolumeSpec) Place { return Place{Name: string(v.Name), Storage: v.Storage} }

// Mount mounts a volume: on a storage its own folder, on Docker's disk the
// whole volume without options (which keeps the spec hash of today's containers).
func (p Place) Mount(target string, readOnly bool) mount.Mount {
	m := mount.Mount{Type: mount.TypeVolume, Source: p.Name, Target: target, ReadOnly: readOnly}
	if p.Storage != "" {
		m.VolumeOptions = &mount.VolumeOptions{Subpath: names.StorageSubpath(p.Name)}
	}
	return m
}

// Subpath is the subpath of a mount ("" for none).
func Subpath(m mount.Mount) string {
	if m.VolumeOptions == nil {
		return ""
	}
	return m.VolumeOptions.Subpath
}

// ErrNotOnStorage marks a subpath on a volume without driver options.
var ErrNotOnStorage = errors.New("only volumes on a storage are mounted with a subpath")

// CheckSubpath is the rule every mount of a service volume has to pass.
func CheckSubpath(m mount.Mount, onStorage bool) error {
	sub := Subpath(m)
	switch {
	case !onStorage && sub != "":
		return ErrNotOnStorage
	case onStorage && !names.ReServiceVolume.MatchString(m.Source):
		return fmt.Errorf("volume %s stands for a whole storage and is never mounted into this container", state.Shorten(m.Source, 64))
	case onStorage && sub != names.StorageSubpath(m.Source):
		return fmt.Errorf("volume %s may only be mounted with the subpath %s", m.Source, names.StorageSubpath(m.Source))
	}
	return nil
}

// Reserve is the free space every large write leaves on a disk: 1 % of it,
// between 512 MB and 2 GB.
func Reserve(diskBytes int64) int64 {
	const mb, gb = 1 << 20, 1 << 30
	return min(max(diskBytes/100, 512*mb), 2*gb)
}
