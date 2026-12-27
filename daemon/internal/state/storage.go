package state

import (
	"fmt"
	"path"
	"regexp"
	"slices"
	"strings"
	"time"
)

// ---- Storage: disks and network shares service data can live on (D170) ----
//
// The contract with every step is docs/notes/2026-12-storage/contract.md.
// A volume on a storage is a Docker volume with the storage's driver options
// that containers mount with the subpath "launchroom/<volume name>".

// FeatureStorage announces NodeState.storages, volumes[].storage,
// deleteVolumes[].storage/copy, the storage_setup and volume_copy tasks and
// the storage field of server_test and verify_restore (D170). Announced only
// while Docker is 26 or newer and dockerd-guard reads the host's mount table;
// Report.storage.unavailable says why it is missing.
const FeatureStorage DaemonFeature = "storage"

// Limits of storages.
const (
	// MaxStorages bounds NodeState.storages and Report.storage.storages.
	MaxStorages = 32
	// MaxFoundStorages bounds Report.storage.found.
	MaxFoundStorages = 64
	// MaxStorageFolders bounds the folders of one storage (report and marker).
	MaxStorageFolders = 1024
	// MaxGoneServers bounds NodeState.goneServers.
	MaxGoneServers = 256
	// MaxClaimEpoch bounds volumes[].claim.epoch.
	MaxClaimEpoch = 1 << 31
	// StorageServerFileVersion is the format of launchroom/.server-….
	StorageServerFileVersion = 1
	// StorageMarkerVersion is the format of launchroom/.storage.
	StorageMarkerVersion = 1

	maxMountPath     = 255
	maxDiskText      = 128
	maxStorageSource = 512
)

var (
	reStorageID      = idRegexp("sto")
	reInstallationID = idRegexp("ins")
	reFilesystemUUID = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	reFilesystemType = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,31}$`)
	reDeviceNumber   = regexp.MustCompile(`^[0-9]{1,4}:[0-9]{1,7}$`)
)

// StorageID is a storage's public id ("sto_…").
type StorageID string

// ProtocolSchema implements SchemaDescriber.
func (StorageID) ProtocolSchema() ScalarSchema { return strSchema(reStorageID, 0) }

// Validate checks the grammar.
func (v StorageID) Validate() error { return checkPattern("storage id", string(v), reStorageID, 0) }

// InstallationID is the id of a launchroom installation ("ins_…").
type InstallationID string

// ProtocolSchema implements SchemaDescriber.
func (InstallationID) ProtocolSchema() ScalarSchema { return strSchema(reInstallationID, 0) }

// Validate checks the grammar.
func (v InstallationID) Validate() error {
	return checkPattern("installation id", string(v), reInstallationID, 0)
}

// FilesystemUUID is a filesystem's UUID as in /dev/disk/by-uuid (lowercase).
type FilesystemUUID string

// ProtocolSchema implements SchemaDescriber.
func (FilesystemUUID) ProtocolSchema() ScalarSchema { return strSchema(reFilesystemUUID, 0) }

// Validate checks the grammar.
func (v FilesystemUUID) Validate() error {
	return checkPattern("filesystem uuid", string(v), reFilesystemUUID, 0)
}

// FilesystemType is a filesystem type as in the mount table ("ext4", "nfs4", "fuse.sshfs").
type FilesystemType string

// ProtocolSchema implements SchemaDescriber.
func (FilesystemType) ProtocolSchema() ScalarSchema { return strSchema(reFilesystemType, 0) }

// Validate checks the grammar.
func (v FilesystemType) Validate() error {
	return checkPattern("filesystem type", string(v), reFilesystemType, 0)
}

// FilesystemExt4 is what launchroom formats blank disks with.
const FilesystemExt4 FilesystemType = "ext4"

// diskFilesystems are the types Docker mounts for a storage of kind disk.
var diskFilesystems = []FilesystemType{FilesystemExt4, "xfs", "btrfs"}

// DeviceNumber is a block device's "major:minor".
type DeviceNumber string

// ProtocolSchema implements SchemaDescriber.
func (DeviceNumber) ProtocolSchema() ScalarSchema { return strSchema(reDeviceNumber, 0) }

// Validate checks the grammar.
func (v DeviceNumber) Validate() error {
	return checkPattern("device number", string(v), reDeviceNumber, 0)
}

// forbiddenStorageMounts may not hold a storage, nor may anything below them
// (docs/09 §6). dockerd-guard also refuses Docker's data root and every
// filesystem that is mounted at / or one of these as well.
var forbiddenStorageMounts = []string{"/boot", "/dev", "/etc", "/home", "/proc", "/root", "/run", "/sys", "/usr", "/var"}

// HostMountPath is a mount point on the server a storage may use: absolute,
// clean, without spaces and outside the system's own folders.
type HostMountPath string

// ProtocolSchema implements SchemaDescriber.
func (HostMountPath) ProtocolSchema() ScalarSchema { return strSchema(reContainerPath, maxMountPath) }

// Validate checks the grammar and the forbidden locations.
func (v HostMountPath) Validate() error {
	s := string(v)
	if err := checkPattern("mount point", s, reContainerPath, maxMountPath); err != nil {
		return err
	}
	// The local driver takes its options comma-separated.
	if path.Clean(s) != s || hasDotSegment(s) || strings.Contains(s, ",") {
		return fmt.Errorf("mount point %q must be clean (no . or .. segments, no commas)", s)
	}
	if f := SystemFolder(s); f != "" {
		return fmt.Errorf("mount point %q is not allowed (inside %s)", s, f)
	}
	return nil
}

// SystemFolder returns the system folder p is or lies in ("" for none, also
// for "/" itself).
func SystemFolder(p string) string {
	for _, f := range forbiddenStorageMounts {
		if p == f || strings.HasPrefix(p, f+"/") {
			return f
		}
	}
	return ""
}

// DiskFilesystem reports whether Docker mounts t for a storage of kind disk.
func DiskFilesystem(t FilesystemType) bool { return slices.Contains(diskFilesystems, t) }

// StorageKind is how Docker reaches a storage.
type StorageKind string

// Storage kinds.
const (
	// StorageDisk is a local filesystem Docker mounts by its UUID.
	StorageDisk StorageKind = "disk"
	// StorageMount is a filesystem the server itself mounted (mountPoint):
	// a network share, or a disk whose UUID can't be read.
	StorageMount StorageKind = "mount"
	// StorageNFS is a network share Docker mounts for launchroom (feature
	// "networkStorage").
	StorageNFS StorageKind = "nfs"
)

var storageKinds = []string{string(StorageDisk), string(StorageMount), string(StorageNFS)}

// ProtocolSchema implements SchemaDescriber.
func (StorageKind) ProtocolSchema() ScalarSchema { return enumSchema(storageKinds) }

// Validate checks the value.
func (v StorageKind) Validate() error { return checkEnum("storage kind", string(v), storageKinds) }

// StorageSpec is one storage of this server (NodeState.storages). It names
// what to mount; the driver options are launchroomd's own.
type StorageSpec struct {
	ID StorageID `json:"id"`
	// Installation is this launchroom's id: the marker on the storage has to
	// carry it and ID before a service uses the storage.
	Installation InstallationID `json:"installation"`
	Kind         StorageKind    `json:"kind"`
	// Filesystem is the type the storage has to have: ext4, xfs or btrfs for
	// kind disk, nfs4 for kind nfs.
	Filesystem FilesystemType `json:"filesystem"`
	// UUID is required for kind disk and only valid there.
	UUID FilesystemUUID `json:"uuid,omitzero"`
	// MountPoint is required for kind mount and only valid there.
	MountPoint HostMountPath `json:"mountPoint,omitzero"`
	// Host, Port, ExportPath and NFSVersion are required for kind nfs and,
	// like AllowPublic, only valid there. All fields are plain values: a
	// StorageSpec is compared as a whole.
	Host NFSHost `json:"host,omitzero" lr:"feature=networkStorage"`
	Port int     `json:"port,omitzero" jsonschema:"minimum=1,maximum=65535" lr:"feature=networkStorage"`
	// AllowPublic: a person confirmed that the address is a public one.
	AllowPublic bool          `json:"allowPublic,omitzero" lr:"feature=networkStorage"`
	ExportPath  NFSExportPath `json:"exportPath,omitzero" lr:"feature=networkStorage"`
	NFSVersion  NFSVersion    `json:"nfsVersion,omitzero" lr:"feature=networkStorage"`
}

// Remote reports whether a call to Docker about a container on the storage
// can hang because something outside this server doesn't answer.
func (s *StorageSpec) Remote() bool { return s.Kind != StorageDisk }

func (s *StorageSpec) validate(e *errs, p string) {
	e.check(p+".id", s.ID)
	e.check(p+".installation", s.Installation)
	e.check(p+".kind", s.Kind)
	e.check(p+".filesystem", s.Filesystem)
	switch s.Kind {
	case StorageDisk:
		e.check(p+".uuid", s.UUID)
		if s.MountPoint != "" {
			e.addf(p+".mountPoint", "is only valid for kind mount")
		}
		if !slices.Contains(diskFilesystems, s.Filesystem) {
			e.addf(p+".filesystem", "must be ext4, xfs or btrfs for kind disk")
		}
	case StorageMount:
		e.check(p+".mountPoint", s.MountPoint)
		if s.UUID != "" {
			e.addf(p+".uuid", "is only valid for kind disk")
		}
	case StorageNFS:
		if s.UUID != "" {
			e.addf(p+".uuid", "is only valid for kind disk")
		}
		if s.MountPoint != "" {
			e.addf(p+".mountPoint", "is only valid for kind mount")
		}
		s.validateNFS(e, p)
		return
	}
	s.validateNoNFS(e, p)
}

// validateStorages checks NodeState.storages and returns the declared ids.
func validateStorages(e *errs, list []StorageSpec) map[StorageID]bool {
	checkCount(e, "storages", len(list), 0, MaxStorages)
	declared := make(map[StorageID]bool, len(list))
	ids := make([]StorageID, 0, len(list))
	var uuids []FilesystemUUID
	var mounts []HostMountPath
	type share struct {
		host NFSHost
		port int
		path NFSExportPath
	}
	var shares []share
	for i := range list {
		s := &list[i]
		s.validate(e, idx("storages", i))
		declared[s.ID] = true
		ids = append(ids, s.ID)
		if s.UUID != "" {
			uuids = append(uuids, s.UUID)
		}
		if s.MountPoint != "" {
			mounts = append(mounts, s.MountPoint)
		}
		if s.Kind == StorageNFS {
			shares = append(shares, share{s.Host, s.Port, s.ExportPath})
		}
	}
	unique(e, "storages.id", ids)
	unique(e, "storages.uuid", uuids)
	unique(e, "storages.mountPoint", mounts)
	unique(e, "storages.host", shares)
	return declared
}

// StorageMarker is the content of launchroom/.storage: it identifies a
// storage and is not a lock.
type StorageMarker struct {
	Version      int            `json:"version" jsonschema:"minimum=1"`
	Storage      StorageID      `json:"storage"`
	Installation InstallationID `json:"installation"`
	// Server is the one server a storage of kind disk belongs to: another one
	// that finds itself with the disk starts nothing on it. Omitted on
	// storages several servers reach and in markers from before it existed.
	Server ServerID `json:"server,omitzero" lr:"feature=storageClaims"`
	// Volumes are the volumes with a folder on the storage.
	Volumes []StorageMarkerVolume `json:"volumes,omitzero" jsonschema:"nullable,maxItems=1024"`
}

// StorageMarkerVolume is one volume's folder on a storage (launchroom/<name>).
type StorageMarkerVolume struct {
	Volume VolumeID `json:"volume"`
	Name   HostName `json:"name"`
}

func (m *StorageMarker) validate(e *errs, p string) {
	if m.Version < 1 {
		e.addf(p+".version", "must be >= 1")
	}
	e.check(p+".storage", m.Storage)
	e.check(p+".installation", m.Installation)
	if m.Server != "" {
		e.check(p+".server", m.Server)
	}
	checkCount(e, p+".volumes", len(m.Volumes), 0, MaxStorageFolders)
	names := make([]HostName, 0, len(m.Volumes))
	for i, v := range m.Volumes {
		vp := idx(p+".volumes", i)
		e.check(vp+".volume", v.Volume)
		e.check(vp+".name", v.Name)
		names = append(names, v.Name)
	}
	unique(e, p+".volumes.name", names)
}

// Validate checks a marker read from a storage.
func (m *StorageMarker) Validate() error {
	var e errs
	m.validate(&e, "marker")
	return e.err()
}

// ---- storage_setup ----

// StorageSetupAction is what a storage_setup task does.
type StorageSetupAction string

// Setup actions. Each ends with the launchroom folder and the marker.
const (
	// StorageCreate sets up a filesystem without a launchroom folder.
	StorageCreate StorageSetupAction = "create"
	// StorageAdopt takes over a storage that has a marker: the marker has to
	// be the expected one and is rewritten with the spec's ids.
	StorageAdopt StorageSetupAction = "adopt"
	// StorageFormat writes a new filesystem on a blank whole disk first.
	StorageFormat StorageSetupAction = "format"
	// StorageTakeOver makes a disk of this launchroom that another server had
	// this server's: same storage, same volumes, only the marker's server
	// changes (feature "storageClaims").
	StorageTakeOver StorageSetupAction = "take_over"
	// StorageFork makes a copy of a disk (a provider's snapshot) a storage of
	// its own: a new id and an empty volume list. Its folders stay as files
	// nobody uses (feature "storageClaims").
	StorageFork StorageSetupAction = "fork"
)

var storageSetupActions = []string{string(StorageCreate), string(StorageAdopt), string(StorageFormat), string(StorageTakeOver), string(StorageFork)}

// expects: the action needs to know the marker that is on the storage.
func (v StorageSetupAction) expects() bool {
	return v == StorageAdopt || v == StorageTakeOver || v == StorageFork
}

// ProtocolSchema implements SchemaDescriber.
func (StorageSetupAction) ProtocolSchema() ScalarSchema { return enumSchema(storageSetupActions) }

// Validate checks the value.
func (v StorageSetupAction) Validate() error {
	return checkEnum("storage setup action", string(v), storageSetupActions)
}

// StorageDevice identifies the whole disk to format. All three have to match
// what the server sees right before writing.
type StorageDevice struct {
	Device    DeviceNumber `json:"device"`
	SizeBytes int64        `json:"sizeBytes" jsonschema:"minimum=1"`
	// Serial is empty when the disk reports none.
	Serial string `json:"serial,omitzero" jsonschema:"maxLength=128"`
}

// StorageMarkerRef names the marker a setup expects to find.
type StorageMarkerRef struct {
	Storage      StorageID      `json:"storage"`
	Installation InstallationID `json:"installation"`
	// Server is the server a take-over takes the disk from. A marker or claim
	// of any other server that isn't gone refuses it.
	Server ServerID `json:"server,omitzero" lr:"feature=storageClaims"`
}

// StorageSetupSpec sets up one storage (daemon feature "storage"). The
// storage doesn't have to be in the NodeState yet.
type StorageSetupSpec struct {
	Storage StorageSpec        `json:"storage"`
	Action  StorageSetupAction `json:"action"`
	// Disk is required for format. The new filesystem gets storage.uuid, so
	// a repeated task recognizes a disk it already formatted.
	Disk *StorageDevice `json:"disk,omitzero" jsonschema:"nullable"`
	// Expect is required for adopt, take_over and fork.
	Expect *StorageMarkerRef `json:"expect,omitzero" jsonschema:"nullable"`
}

// TaskType implements TaskSpec.
func (*StorageSetupSpec) TaskType() TaskType { return TaskStorageSetup }

// Validate implements TaskSpec.
func (s *StorageSetupSpec) Validate() error {
	var e errs
	s.Storage.validate(&e, "storage")
	e.check("action", s.Action)
	if (s.Action == StorageFormat) != (s.Disk != nil) {
		e.addf("disk", "is required for format and only valid there")
	}
	if s.Action.expects() != (s.Expect != nil) {
		e.addf("expect", "is required for adopt, take_over and fork and only valid there")
	}
	if (s.Action == StorageTakeOver || s.Action == StorageFork) && s.Storage.Kind != StorageDisk {
		e.addf("storage", "take_over and fork need kind disk")
	}
	if s.Action == StorageFormat && (s.Storage.Kind != StorageDisk || s.Storage.Filesystem != FilesystemExt4) {
		e.addf("storage", "format needs kind disk and filesystem ext4")
	}
	if d := s.Disk; d != nil {
		e.check("disk.device", d.Device)
		if d.SizeBytes < 1 {
			e.addf("disk.sizeBytes", "must be >= 1")
		}
		checkOptionalLine(&e, "disk.serial", d.Serial, maxDiskText)
	}
	if x := s.Expect; x != nil {
		e.check("expect.storage", x.Storage)
		e.check("expect.installation", x.Installation)
		if x.Server != "" {
			e.check("expect.server", x.Server)
			if s.Action != StorageTakeOver {
				e.addf("expect.server", "is only valid for take_over")
			}
		}
		if s.Action == StorageTakeOver && x.Storage != s.Storage.ID {
			e.addf("expect.storage", "must be storage.id for take_over")
		}
		if s.Action == StorageFork && x.Storage == s.Storage.ID {
			e.addf("expect.storage", "must differ from storage.id for fork")
		}
		if (s.Action == StorageTakeOver || s.Action == StorageFork) && x.Installation != s.Storage.Installation {
			e.addf("expect.installation", "must be storage.installation")
		}
	}
	return e.err()
}

// StorageSetupRefusal is why a storage wasn't set up. Nothing was written,
// except with "interrupted".
type StorageSetupRefusal string

// Setup refusals.
const (
	// SetupMissing: the disk or mount point isn't there.
	SetupMissing StorageSetupRefusal = "missing"
	// SetupChanged: another disk than the one the user picked.
	SetupChanged StorageSetupRefusal = "changed"
	// SetupNotBlank: the disk holds data, or something that could be data.
	SetupNotBlank StorageSetupRefusal = "not_blank"
	// SetupInUse: mounted, partitioned, swap, or part of RAID, LVM or similar.
	SetupInUse StorageSetupRefusal = "in_use"
	// SetupReadOnly: the disk or filesystem can't be written.
	SetupReadOnly StorageSetupRefusal = "read_only"
	// SetupTemporary: a cloud's temporary disk, empty after a stop.
	SetupTemporary StorageSetupRefusal = "temporary"
	// SetupSystem: the filesystem also holds a system folder.
	SetupSystem StorageSetupRefusal = "system"
	// SetupFilesystem: not a filesystem launchroom uses, or not the expected one.
	SetupFilesystem StorageSetupRefusal = "filesystem"
	// SetupMarkerExists: create found a marker; adopt it instead.
	SetupMarkerExists StorageSetupRefusal = "marker_exists"
	// SetupMarkerMismatch: adopt found no marker or another one.
	SetupMarkerMismatch StorageSetupRefusal = "marker_mismatch"
	// SetupFolderExists: a launchroom folder with files but without a marker.
	SetupFolderExists StorageSetupRefusal = "folder_exists"
	// SetupInterrupted: an earlier format of this disk didn't finish.
	SetupInterrupted StorageSetupRefusal = "interrupted"
	// SetupUnreachable: no NFS server answered at the address and port, for
	// whatever reason. The reason isn't told, so that nobody can look around
	// in the server's network with it.
	SetupUnreachable StorageSetupRefusal = "unreachable"
	// SetupDenied: the NFS server refuses this server or doesn't share the folder.
	SetupDenied StorageSetupRefusal = "denied"
	// SetupVersion: the NFS server doesn't offer the version.
	SetupVersion StorageSetupRefusal = "version"
	// SetupAddress: an address launchroom doesn't use (this server, metadata,
	// its private network, …).
	SetupAddress StorageSetupRefusal = "address"
	// SetupPublic: a public address that wasn't confirmed (allowPublic).
	SetupPublic StorageSetupRefusal = "public"
	// SetupNotWritable: the folder can be read but not written.
	SetupNotWritable StorageSetupRefusal = "not_writable"
	// SetupOwner: files can't be given to other users.
	SetupOwner StorageSetupRefusal = "owner"
	// SetupSync: a write wasn't confirmed, or read back differently.
	SetupSync StorageSetupRefusal = "sync"
	// SetupOtherInstallation: take_over and fork found another launchroom's marker.
	SetupOtherInstallation StorageSetupRefusal = "other_installation"
	// SetupMarkerVersion: a newer launchroom wrote the marker.
	SetupMarkerVersion StorageSetupRefusal = "marker_version"
	// SetupDuplicate: this server has two disks that are copies of each other.
	SetupDuplicate StorageSetupRefusal = "duplicate"
	// SetupOtherServer: the marker names a server that isn't gone.
	SetupOtherServer StorageSetupRefusal = "other_server"
	// SetupClaimed: a file on the storage says that a server that isn't gone
	// uses volumes on it, or can't be read.
	SetupClaimed StorageSetupRefusal = "claimed"
)

var storageSetupRefusals = []string{
	string(SetupMissing), string(SetupChanged), string(SetupNotBlank), string(SetupInUse), string(SetupReadOnly), string(SetupTemporary),
	string(SetupSystem), string(SetupFilesystem), string(SetupMarkerExists), string(SetupMarkerMismatch), string(SetupFolderExists),
	string(SetupInterrupted), string(SetupUnreachable), string(SetupDenied), string(SetupVersion), string(SetupAddress), string(SetupPublic),
	string(SetupNotWritable), string(SetupOwner), string(SetupSync),
	string(SetupOtherInstallation), string(SetupMarkerVersion), string(SetupDuplicate), string(SetupOtherServer), string(SetupClaimed),
}

// ProtocolSchema implements SchemaDescriber.
func (StorageSetupRefusal) ProtocolSchema() ScalarSchema { return enumSchema(storageSetupRefusals) }

// Validate checks the value.
func (v StorageSetupRefusal) Validate() error {
	return checkEnum("storage setup refusal", string(v), storageSetupRefusals)
}

// StorageSetupResult is TaskCompletion.storageSetup, also set for refusals.
type StorageSetupResult struct {
	Action StorageSetupAction `json:"action"`
	// TotalMB and FreeMB are the storage's own numbers; omitted when refused.
	TotalMB *int64 `json:"totalMb,omitzero" jsonschema:"nullable,minimum=0"`
	FreeMB  *int64 `json:"freeMb,omitzero" jsonschema:"nullable,minimum=0"`
	// Marker is the marker now on the storage, or with marker_exists,
	// marker_mismatch, other_installation and other_server the one that was found.
	Marker     *StorageMarker      `json:"marker,omitzero" jsonschema:"nullable"`
	DurationMs int64               `json:"durationMs" jsonschema:"minimum=0"`
	Refusal    StorageSetupRefusal `json:"refusal,omitzero"`
	// Address is the address a network storage was found at, also with the
	// refusal "public".
	Address StorageAddress `json:"address,omitzero" lr:"feature=networkStorage"`
	// Checks is set for a new setup of kinds nfs and mount.
	Checks *StorageChecks `json:"checks,omitzero" jsonschema:"nullable" lr:"feature=networkStorage"`
}

func (r *StorageSetupResult) validate(e *errs) {
	p := "storageSetup"
	if r.Address != "" {
		e.check(p+".address", r.Address)
	}
	if r.Checks != nil {
		r.Checks.validate(e, p+".checks")
	}
	e.check(p+".action", r.Action)
	checkNonNegative(e, p, map[string]*int64{"totalMb": r.TotalMB, "freeMb": r.FreeMB, "durationMs": &r.DurationMs})
	if r.Marker != nil {
		r.Marker.validate(e, p+".marker")
	}
	if r.Refusal != "" {
		e.check(p+".refusal", r.Refusal)
	}
}

// ---- volume_copy ----

// VolumeLocation is one place a volume's data is at: a Docker volume of its
// own, or a folder on a storage.
type VolumeLocation struct {
	Name HostName `json:"name"`
	// Storage is omitted for Docker's own disk.
	Storage StorageID `json:"storage,omitzero"`
}

// VolumeCopyPass is one pass of moving a volume.
type VolumeCopyPass string

// Copy passes.
const (
	// CopyLive copies while the service runs. The copy isn't usable yet.
	CopyLive VolumeCopyPass = "live"
	// CopyFinal copies what changed after the service stopped and compares
	// both sides. Only a verified final pass may be switched to.
	CopyFinal VolumeCopyPass = "final"
)

var volumeCopyPasses = []string{string(CopyLive), string(CopyFinal)}

// ProtocolSchema implements SchemaDescriber.
func (VolumeCopyPass) ProtocolSchema() ScalarSchema { return enumSchema(volumeCopyPasses) }

// Validate checks the value.
func (v VolumeCopyPass) Validate() error { return checkEnum("copy pass", string(v), volumeCopyPasses) }

// VolumeCopySpec copies a volume to another storage of the same server
// (daemon feature "storage"). launchroomd refuses it unless the NodeState
// declares the volume at source and nothing at target, so a late task can't
// write into data a service uses.
type VolumeCopySpec struct {
	Volume      VolumeID       `json:"volume"`
	Service     ServiceID      `json:"service"`
	Environment EnvironmentID  `json:"environment"`
	Source      VolumeLocation `json:"source"`
	Target      VolumeLocation `json:"target"`
	Pass        VolumeCopyPass `json:"pass"`
}

// TaskType implements TaskSpec.
func (*VolumeCopySpec) TaskType() TaskType { return TaskVolumeCopy }

// Validate implements TaskSpec.
func (s *VolumeCopySpec) Validate() error {
	var e errs
	e.check("volume", s.Volume)
	e.check("service", s.Service)
	e.check("environment", s.Environment)
	for p, l := range map[string]VolumeLocation{"source": s.Source, "target": s.Target} {
		e.check(p+".name", l.Name)
		if l.Storage != "" {
			e.check(p+".storage", l.Storage)
		}
	}
	if s.Source.Name == s.Target.Name {
		e.addf("target.name", "must differ from source.name")
	}
	if s.Source.Storage == s.Target.Storage {
		e.addf("target.storage", "must differ from source.storage")
	}
	e.check("pass", s.Pass)
	return e.err()
}

// VolumeCopyRefusal is why a copy didn't run or was stopped. The source is
// unchanged in every case.
type VolumeCopyRefusal string

// Copy refusals.
const (
	// CopyNoSpace: the data doesn't fit (neededBytes, freeBytes).
	CopyNoSpace VolumeCopyRefusal = "no_space"
	// CopySpaceRanOut: free space fell below the reserve while copying.
	CopySpaceRanOut VolumeCopyRefusal = "space_ran_out"
	// CopyStorageMissing: a storage isn't there or isn't the expected one.
	CopyStorageMissing VolumeCopyRefusal = "storage_missing"
	// CopySourceNotDeclared: the NodeState has the volume somewhere else.
	CopySourceNotDeclared VolumeCopyRefusal = "source_not_declared"
	// CopyTargetDeclared: the NodeState already uses the target.
	CopyTargetDeclared VolumeCopyRefusal = "target_declared"
	// CopySourceInUse: final pass while a container still has the volume.
	CopySourceInUse VolumeCopyRefusal = "source_in_use"
	// CopySourceChanged: the source changed during the final pass.
	CopySourceChanged VolumeCopyRefusal = "source_changed"
	// CopyUnsupportedFiles: files that can't be copied faithfully (devices,
	// file capabilities, attributes the target can't store).
	CopyUnsupportedFiles VolumeCopyRefusal = "unsupported_files"
	// CopyTargetDiffers: a file read back from the target wasn't what was
	// written, twice.
	CopyTargetDiffers VolumeCopyRefusal = "target_differs"
)

var volumeCopyRefusals = []string{
	string(CopyNoSpace), string(CopySpaceRanOut), string(CopyStorageMissing), string(CopySourceNotDeclared), string(CopyTargetDeclared),
	string(CopySourceInUse), string(CopySourceChanged), string(CopyUnsupportedFiles), string(CopyTargetDiffers),
}

// ProtocolSchema implements SchemaDescriber.
func (VolumeCopyRefusal) ProtocolSchema() ScalarSchema { return enumSchema(volumeCopyRefusals) }

// Validate checks the value.
func (v VolumeCopyRefusal) Validate() error {
	return checkEnum("volume copy refusal", string(v), volumeCopyRefusals)
}

// VolumeCopyResult is TaskCompletion.volumeCopy, also set for refusals.
type VolumeCopyResult struct {
	Pass VolumeCopyPass `json:"pass"`
	// SourceBytes and Files are what the source holds; CopiedBytes is what
	// this pass wrote.
	SourceBytes int64 `json:"sourceBytes" jsonschema:"minimum=0"`
	Files       int64 `json:"files" jsonschema:"minimum=0"`
	CopiedBytes int64 `json:"copiedBytes" jsonschema:"minimum=0"`
	// Verified: a final pass compared every entry of both sides after the
	// target was flushed.
	Verified    bool              `json:"verified"`
	DurationMs  int64             `json:"durationMs" jsonschema:"minimum=0"`
	Refusal     VolumeCopyRefusal `json:"refusal,omitzero"`
	NeededBytes *int64            `json:"neededBytes,omitzero" jsonschema:"nullable,minimum=0"`
	FreeBytes   *int64            `json:"freeBytes,omitzero" jsonschema:"nullable,minimum=0"`
}

func (r *VolumeCopyResult) validate(e *errs) {
	p := "volumeCopy"
	e.check(p+".pass", r.Pass)
	checkNonNegative(e, p, map[string]*int64{
		"sourceBytes": &r.SourceBytes, "files": &r.Files, "copiedBytes": &r.CopiedBytes, "durationMs": &r.DurationMs,
		"neededBytes": r.NeededBytes, "freeBytes": r.FreeBytes,
	})
	if r.Refusal != "" {
		e.check(p+".refusal", r.Refusal)
	}
	if r.Verified && (r.Pass != CopyFinal || r.Refusal != "") {
		e.addf(p+".verified", "is only valid for a final pass that wasn't refused")
	}
}

// CopyProgress is how far a running volume_copy is (TaskHeartbeat.copy).
type CopyProgress struct {
	DoneBytes  int64 `json:"doneBytes" jsonschema:"minimum=0"`
	TotalBytes int64 `json:"totalBytes" jsonschema:"minimum=0"`
}

func (c *CopyProgress) validate(e *errs, p string) {
	checkNonNegative(e, p, map[string]*int64{"doneBytes": &c.DoneBytes, "totalBytes": &c.TotalBytes})
}

// ---- Report.storage ----

// StorageUnavailable is why this server has no Storage.
type StorageUnavailable string

// Reasons.
const (
	// StorageDockerVersion: Docker is older than 26.
	StorageDockerVersion StorageUnavailable = "docker_version"
	// StorageNoMountTable: dockerd-guard can't read the host's mount table
	// (the compose file is from before D170).
	StorageNoMountTable StorageUnavailable = "mount_table"
	// StorageUnsupportedHost: rootless Docker, or not a Linux host.
	StorageUnsupportedHost StorageUnavailable = "unsupported_host"
)

var storageUnavailables = []string{string(StorageDockerVersion), string(StorageNoMountTable), string(StorageUnsupportedHost)}

// ProtocolSchema implements SchemaDescriber.
func (StorageUnavailable) ProtocolSchema() ScalarSchema { return enumSchema(storageUnavailables) }

// Validate checks the value.
func (v StorageUnavailable) Validate() error {
	return checkEnum("storage unavailable reason", string(v), storageUnavailables)
}

// StorageState is what launchroomd sees of a declared storage.
type StorageState string

// Storage states. Services only start on "ready".
const (
	StorageReady StorageState = "ready"
	// StorageMissing: the disk or mount isn't there.
	StorageMissing StorageState = "missing"
	// StorageMismatch: something else is there (filesystem or marker).
	StorageMismatch StorageState = "mismatch"
	// StorageReadOnly: it can't be written, as after disk errors.
	StorageReadOnly StorageState = "read_only"
	// StorageError: it is there but couldn't be checked (message).
	StorageError StorageState = "error"
)

var storageStates = []string{string(StorageReady), string(StorageMissing), string(StorageMismatch), string(StorageReadOnly), string(StorageError)}

// ProtocolSchema implements SchemaDescriber.
func (StorageState) ProtocolSchema() ScalarSchema { return enumSchema(storageStates) }

// Validate checks the value.
func (v StorageState) Validate() error { return checkEnum("storage state", string(v), storageStates) }

// StorageSharing is whether other servers can reach the same filesystem, by
// its type.
type StorageSharing string

// Sharing.
const (
	SharingOneServer StorageSharing = "one_server"
	SharingShared    StorageSharing = "shared"
	SharingUnknown   StorageSharing = "unknown"
)

var storageSharings = []string{string(SharingOneServer), string(SharingShared), string(SharingUnknown)}

// ProtocolSchema implements SchemaDescriber.
func (StorageSharing) ProtocolSchema() ScalarSchema { return enumSchema(storageSharings) }

// Validate checks the value.
func (v StorageSharing) Validate() error {
	return checkEnum("storage sharing", string(v), storageSharings)
}

// StorageBlock is why a found disk or mount can't become a storage.
type StorageBlock string

// Block reasons.
const (
	BlockSystem     StorageBlock = "system"     // it holds a system folder or Docker's data
	BlockInUse      StorageBlock = "in_use"     // partitions, RAID, LVM or swap
	BlockFilesystem StorageBlock = "filesystem" // launchroom doesn't use this filesystem
	BlockMountPath  StorageBlock = "mount_path" // mounted at a path launchroom doesn't use
	BlockReadOnly   StorageBlock = "read_only"
	BlockTemporary  StorageBlock = "temporary" // a cloud's temporary disk
	BlockUnreadable StorageBlock = "unreadable"
	BlockDuplicate  StorageBlock = "duplicate" // another disk of this server is a copy of it
)

var storageBlocks = []string{
	string(BlockSystem), string(BlockInUse), string(BlockFilesystem), string(BlockMountPath), string(BlockReadOnly), string(BlockTemporary),
	string(BlockUnreadable), string(BlockDuplicate),
}

// ProtocolSchema implements SchemaDescriber.
func (StorageBlock) ProtocolSchema() ScalarSchema { return enumSchema(storageBlocks) }

// Validate checks the value.
func (v StorageBlock) Validate() error { return checkEnum("storage block", string(v), storageBlocks) }

// StorageReport is Report.storage, a full snapshot: sent when something
// changed and with every full report.
type StorageReport struct {
	MeasuredAt time.Time `json:"measuredAt"`
	// Unavailable is set when this server has no Storage; the lists are then empty.
	Unavailable StorageUnavailable `json:"unavailable,omitzero"`
	// Storages are the storages of the current NodeState.
	Storages []StorageStatus `json:"storages,omitzero" jsonschema:"nullable,maxItems=32"`
	// Found are the other disks and mounts of the server.
	Found []FoundStorage `json:"found,omitzero" jsonschema:"nullable,maxItems=64"`
}

// StorageStatus is one declared storage.
type StorageStatus struct {
	ID    StorageID    `json:"id"`
	State StorageState `json:"state"`
	Since time.Time    `json:"since"`
	// Message explains mismatch and error.
	Message string `json:"message,omitzero" jsonschema:"maxLength=1024"`
	// TotalMB and FreeMB are the last measured numbers, also while missing.
	TotalMB *int64       `json:"totalMb,omitzero" jsonschema:"nullable,minimum=0"`
	FreeMB  *int64       `json:"freeMb,omitzero" jsonschema:"nullable,minimum=0"`
	Device  DeviceNumber `json:"device,omitzero"`
	// InUse: a container has the storage mounted. "Safe to detach" needs
	// false, whatever the server's mount table says.
	InUse bool `json:"inUse"`
	// Marker is the marker found, set for mismatch.
	Marker *StorageMarker `json:"marker,omitzero" jsonschema:"nullable"`
	// Folders are the volume folders with their sizes; FoldersMeasuredAt is
	// when the sizes were measured.
	Folders           []StorageFolder `json:"folders,omitzero" jsonschema:"nullable,maxItems=1024"`
	FoldersMeasuredAt *time.Time      `json:"foldersMeasuredAt,omitzero" jsonschema:"nullable"`
	// Claims are every server's claims on the storage as last read, this
	// server's own included. Omitted while the storage can't be read.
	Claims []StorageClaim `json:"claims,omitzero" jsonschema:"nullable,maxItems=1024"`
	// Address is the address in use of a network storage (kind nfs), and
	// AddressSince since when. Problem is what is wrong with its name.
	Address      StorageAddress `json:"address,omitzero" lr:"feature=networkStorage"`
	AddressSince *time.Time     `json:"addressSince,omitzero" jsonschema:"nullable" lr:"feature=networkStorage"`
	Problem      StorageProblem `json:"problem,omitzero" lr:"feature=networkStorage"`
	// Moved: the storage answers at another address, but this server still
	// waits for the old one and can't mount it. Address is the old one then.
	Moved *StorageMove `json:"moved,omitzero" jsonschema:"nullable" lr:"feature=networkStorage"`
}

// StorageMove is a network storage that moved to another address.
type StorageMove struct {
	From StorageAddress `json:"from"`
	To   StorageAddress `json:"to"`
}

// StorageClaim is one server's claim on a volume of a storage.
type StorageClaim struct {
	Name   HostName  `json:"name"`
	Server ServerID  `json:"server"`
	Mode   ClaimMode `json:"mode"`
	Epoch  int64     `json:"epoch" jsonschema:"minimum=1,maximum=2147483648"`
}

// StorageFolder is launchroom/<name> on a storage.
type StorageFolder struct {
	Name HostName `json:"name"`
	// Volume is omitted when neither the marker nor a Docker volume names it.
	Volume VolumeID `json:"volume,omitzero"`
	// SizeMB is omitted until it was measured.
	SizeMB *int64 `json:"sizeMb,omitzero" jsonschema:"nullable,minimum=0"`
	// LastChangedAt is the newest modification time in the folder, found
	// while it was measured. A copy keeps the times of its source.
	LastChangedAt *time.Time `json:"lastChangedAt,omitzero" jsonschema:"nullable"`
}

// FoundStorage is a disk or mount that isn't a storage of this server.
type FoundStorage struct {
	Kind StorageKind `json:"kind"`
	// Name is the kernel's name of the disk ("sdb", "nvme1n1").
	Name   Label        `json:"name,omitzero"`
	Device DeviceNumber `json:"device,omitzero"`
	Model  string       `json:"model,omitzero" jsonschema:"maxLength=128"`
	Serial string       `json:"serial,omitzero" jsonschema:"maxLength=128"`
	// SizeBytes is the disk's size or the filesystem's total.
	SizeBytes int64  `json:"sizeBytes" jsonschema:"minimum=0"`
	FreeMB    *int64 `json:"freeMb,omitzero" jsonschema:"nullable,minimum=0"`
	// UUID, Filesystem and Label are omitted when the disk has none or they
	// can't be read. A disk without a filesystem has nothing launchroom
	// recognizes on it; formatting still refuses it unless it is blank.
	UUID       FilesystemUUID `json:"uuid,omitzero"`
	Filesystem FilesystemType `json:"filesystem,omitzero"`
	Label      string         `json:"label,omitzero" jsonschema:"maxLength=128"`
	MountPoint HostMountPath  `json:"mountPoint,omitzero"`
	// Source is a network share's address ("192.168.1.20:/vol1"), never its
	// mount options.
	Source  string         `json:"source,omitzero" jsonschema:"maxLength=512"`
	Sharing StorageSharing `json:"sharing"`
	Marker  *StorageMarker `json:"marker,omitzero" jsonschema:"nullable"`
	// Temporary is omitted when it can't be told; the interface then asks.
	Temporary *bool        `json:"temporary,omitzero" jsonschema:"nullable"`
	Blocked   StorageBlock `json:"blocked,omitzero"`
}

func (r *StorageReport) validate(e *errs, p string) {
	if r.MeasuredAt.IsZero() {
		e.addf(p+".measuredAt", "is required")
	}
	if r.Unavailable != "" {
		e.check(p+".unavailable", r.Unavailable)
	}
	checkCount(e, p+".storages", len(r.Storages), 0, MaxStorages)
	ids := make([]StorageID, 0, len(r.Storages))
	for i := range r.Storages {
		r.Storages[i].validate(e, idx(p+".storages", i))
		ids = append(ids, r.Storages[i].ID)
	}
	unique(e, p+".storages.id", ids)
	checkCount(e, p+".found", len(r.Found), 0, MaxFoundStorages)
	for i := range r.Found {
		r.Found[i].validate(e, idx(p+".found", i))
	}
}

func (s *StorageStatus) validate(e *errs, p string) {
	e.check(p+".id", s.ID)
	e.check(p+".state", s.State)
	if s.Since.IsZero() {
		e.addf(p+".since", "is required")
	}
	checkText(e, p+".message", s.Message, 1024)
	checkNonNegative(e, p, map[string]*int64{"totalMb": s.TotalMB, "freeMb": s.FreeMB})
	if s.Device != "" {
		e.check(p+".device", s.Device)
	}
	if s.Marker != nil {
		s.Marker.validate(e, p+".marker")
	}
	checkCount(e, p+".folders", len(s.Folders), 0, MaxStorageFolders)
	names := make([]HostName, 0, len(s.Folders))
	for i, f := range s.Folders {
		fp := idx(p+".folders", i)
		e.check(fp+".name", f.Name)
		if f.Volume != "" {
			e.check(fp+".volume", f.Volume)
		}
		checkNonNegative(e, fp, map[string]*int64{"sizeMb": f.SizeMB})
		names = append(names, f.Name)
	}
	unique(e, p+".folders.name", names)
	checkCount(e, p+".claims", len(s.Claims), 0, MaxStorageFolders)
	for i, c := range s.Claims {
		cp := idx(p+".claims", i)
		e.check(cp+".name", c.Name)
		e.check(cp+".server", c.Server)
		e.check(cp+".mode", c.Mode)
		checkEpoch(e, cp+".epoch", c.Epoch)
	}
	if s.Address != "" {
		e.check(p+".address", s.Address)
	}
	if s.Problem != "" {
		e.check(p+".problem", s.Problem)
	}
	if s.Moved != nil {
		e.check(p+".moved.from", s.Moved.From)
		e.check(p+".moved.to", s.Moved.To)
	}
}

func (f *FoundStorage) validate(e *errs, p string) {
	e.check(p+".kind", f.Kind)
	if f.Name != "" {
		e.check(p+".name", f.Name)
	}
	if f.Device != "" {
		e.check(p+".device", f.Device)
	}
	checkOptionalLine(e, p+".model", f.Model, maxDiskText)
	checkOptionalLine(e, p+".serial", f.Serial, maxDiskText)
	checkOptionalLine(e, p+".label", f.Label, maxDiskText)
	checkOptionalLine(e, p+".source", f.Source, maxStorageSource)
	checkNonNegative(e, p, map[string]*int64{"sizeBytes": &f.SizeBytes, "freeMb": f.FreeMB})
	if f.UUID != "" {
		e.check(p+".uuid", f.UUID)
	}
	if f.Filesystem != "" {
		e.check(p+".filesystem", f.Filesystem)
	}
	if f.MountPoint != "" {
		e.check(p+".mountPoint", f.MountPoint)
	}
	e.check(p+".sharing", f.Sharing)
	if f.Marker != nil {
		f.Marker.validate(e, p+".marker")
	}
	if f.Blocked != "" {
		e.check(p+".blocked", f.Blocked)
	}
}

// checkOptionalLine is checkLine for a value that may be empty.
func checkOptionalLine(e *errs, p, s string, maxLen int) {
	if s != "" {
		checkLine(e, p, s, maxLen)
	}
}
