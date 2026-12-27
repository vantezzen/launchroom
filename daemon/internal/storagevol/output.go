package storagevol

import (
	"bytes"
	"encoding/json"
	"errors"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// MaxMarkerBytes bounds the marker (1024 volumes are about 80 KB).
const MaxMarkerBytes = 256 << 10

// Limits of the servers' own files: how many a probe reads, how large one
// may be (1024 volumes and claims are about 250 KB) and all of them together,
// so that a probe's answer stays below what dockerd-guard reads.
const (
	MaxServerFiles     = 64
	MaxServerFileBytes = 448 << 10
	MaxServerFilesSum  = 2 << 20
)

// Marker files in the launchroom folder: the current one and the one
// written before it (an upload isn't atomic).
const (
	MarkerFile         = ".storage"
	MarkerPreviousFile = ".storage.previous"
)

// Line is one line a helper prints on stdout: progress while it works, then
// one result. Exactly one field is set.
type Line struct {
	Progress *state.CopyProgress `json:"progress,omitempty"`
	Probe    *Probe              `json:"probe,omitempty"`
	Format   *Format             `json:"format,omitempty"`
	Identity *Identity           `json:"identity,omitempty"`
	Copy     *Copy               `json:"copy,omitempty"`
	Size     *Size               `json:"size,omitempty"`
	Speed    *Speed              `json:"speed,omitempty"`
	// File is one of many lines while attributes are read, Attributes the result.
	File       *FileAttributes `json:"file,omitempty"`
	Attributes *AttributesDone `json:"attributes,omitempty"`
	Verified   *Verified       `json:"verified,omitempty"`
	Check      *Check          `json:"check,omitempty"`
	Error      string          `json:"error,omitempty"`
}

// Probe is what the probe sees of a mounted storage.
type Probe struct {
	// Device and Filesystem are the mount's in the probe's own mount table.
	Device     state.DeviceNumber   `json:"device"`
	Filesystem state.FilesystemType `json:"filesystem"`
	ReadOnly   bool                 `json:"readOnly"`
	UUID       state.FilesystemUUID `json:"uuid,omitempty"`
	TotalBytes int64                `json:"totalBytes"`
	FreeBytes  int64                `json:"freeBytes"`
	// Folder: the launchroom folder exists (as a folder, never through a link).
	Folder bool `json:"folder"`
	// Marker and MarkerPrevious are the raw files ("" when missing).
	Marker         string `json:"marker,omitempty"`
	MarkerPrevious string `json:"markerPrevious,omitempty"`
	// Servers are the files the servers of the storage keep for themselves.
	Servers []ServerFile `json:"servers,omitempty"`
	// Folders are the volume folders; Others counts everything else in the
	// launchroom folder except the marker files and the servers' files.
	Folders []Folder `json:"folders,omitempty"`
	Others  int      `json:"others,omitempty"`
}

// ServerFile is one server's file. File is nil when it can't be used.
type ServerFile struct {
	Name string                   `json:"name"`
	File *state.StorageServerFile `json:"file,omitempty"`
}

// ReadServerFile parses a server's file. Its name has to belong to the server
// inside, so that nobody's file passes for another server's.
func ReadServerFile(name string, raw []byte) ServerFile {
	var f state.StorageServerFile
	d := json.NewDecoder(bytes.NewReader(raw))
	d.DisallowUnknownFields() // a claim that is only half understood decides nothing
	if len(raw) > MaxServerFileBytes || !json.Valid(raw) || d.Decode(&f) != nil || f.Validate() != nil || names.StorageServerFile(f.Server) != name {
		return ServerFile{Name: name}
	}
	return ServerFile{Name: name, File: &f}
}

// Folder is one volume folder.
type Folder struct {
	Name  string `json:"name"`
	Empty bool   `json:"empty,omitempty"`
}

// Format is the outcome of a format.
type Format struct {
	Refusal state.StorageSetupRefusal `json:"refusal,omitempty"`
	Message string                    `json:"message,omitempty"`
	// Already: the disk carried this filesystem before.
	Already bool `json:"already,omitempty"`
}

// Identity is what the identify helper reads from an unmounted disk: never
// file names or contents, only these (contract §14).
type Identity struct {
	Filesystem state.FilesystemType `json:"filesystem,omitempty"`
	UUID       state.FilesystemUUID `json:"uuid,omitempty"`
	Label      string               `json:"label,omitempty"`
	// Member is the device's own id in a btrfs, whose disks share one UUID.
	Member string               `json:"member,omitempty"`
	Marker *state.StorageMarker `json:"marker,omitempty"`
	// Blocked: the disk isn't blank and launchroom doesn't use what is on it
	// (in_use: part of something else, else filesystem). Without it and
	// without Filesystem the disk passed the check a format makes.
	Blocked state.StorageBlock `json:"blocked,omitempty"`
}

// Copy is the outcome of one copy pass.
type Copy struct {
	SourceBytes int64                   `json:"sourceBytes"`
	Files       int64                   `json:"files"`
	CopiedBytes int64                   `json:"copiedBytes"`
	Verified    bool                    `json:"verified,omitempty"`
	Refusal     state.VolumeCopyRefusal `json:"refusal,omitempty"`
	NeededBytes int64                   `json:"neededBytes,omitempty"`
	FreeBytes   int64                   `json:"freeBytes,omitempty"`
	// Details are examples for the task log (unsupported or changed files).
	Details []string `json:"details,omitempty"`
}

// Size is what a folder holds: allocated bytes, hard links once.
type Size struct {
	Bytes int64 `json:"bytes"`
	Files int64 `json:"files"`
	// Changed is the newest modification time of a file or folder (Unix
	// seconds; 0: none that makes sense). Times in the future don't count.
	Changed int64 `json:"changed,omitempty"`
}

// Check is what a share can do. Failed are the steps that didn't work
// (not_writable, sync, owner), with Message for the server's log.
type Check struct {
	Failed  []state.StorageSetupRefusal `json:"failed,omitempty"`
	Message string                      `json:"message,omitempty"`
	Lock    bool                        `json:"lock"`
	Xattr   bool                        `json:"xattr"`
}

// Speed is the disk part of a server test.
type Speed struct {
	Disk    *state.ServerTestDisk `json:"disk,omitempty"`
	Skipped state.ServerTestSkip  `json:"skipped,omitempty"`
}

// ErrNoResult means the helper ended without printing a result.
var ErrNoResult = errors.New("the storage helper printed no result")

// ParseLine reads one line of helper output.
func ParseLine(b []byte) (Line, error) {
	var l Line
	err := json.Unmarshal(b, &l)
	return l, err
}

// LastLine is the result in a helper's whole output.
func LastLine(out []byte) (Line, error) {
	lines := bytes.Split(bytes.TrimSpace(out), []byte("\n"))
	l, err := ParseLine(lines[len(lines)-1])
	if err != nil || l.Progress != nil {
		return Line{}, ErrNoResult
	}
	if l.Error != "" {
		return Line{}, errors.New("storage helper: " + state.Shorten(l.Error, 512))
	}
	return l, nil
}

// ReadMarker takes the marker from a probe: the current file, else the one
// written before it when the current one can't be parsed. ok=false: neither,
// or a newer launchroom wrote it.
func (p *Probe) ReadMarker() (m *state.StorageMarker, ok bool) {
	m, _ = p.readMarker()
	return m, m != nil
}

// NewerMarker reports whether the marker has a version this launchroomd doesn't know. What
// it means is unknown, so it is neither used nor overwritten.
func (p *Probe) NewerMarker() bool {
	_, newer := p.readMarker()
	return newer
}

func (p *Probe) readMarker() (m *state.StorageMarker, newer bool) {
	for _, raw := range []string{p.Marker, p.MarkerPrevious} {
		m, newer := ParseMarker([]byte(raw))
		if m != nil || newer {
			return m, newer
		}
	}
	return nil, false
}

// ParseMarker reads a marker file (nil: it can't be used).
func ParseMarker(raw []byte) (m *state.StorageMarker, newer bool) {
	var head struct {
		Version int `json:"version"`
	}
	if json.Unmarshal(raw, &head) != nil {
		return nil, false
	}
	if head.Version > state.StorageMarkerVersion {
		return nil, true
	}
	var v state.StorageMarker
	if json.Unmarshal(raw, &v) != nil || v.Validate() != nil {
		return nil, false
	}
	return &v, false
}
