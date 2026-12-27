package storage

import (
	"archive/tar"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"net/netip"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	server  = "srv_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z"
	install = "ins_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z"
	sto1    = "sto_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A"
	sto2    = "sto_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B"
	uuid1   = "11111111-2222-3333-4444-555555555555"
	vol1    = "vol_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A"
	name1   = "lr-v_0123456789abcdef"
	name2   = "lr-v_fedcba9876543210"
	svc1    = "svc_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A"
	env1    = "env_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A"
)

// disk is a filesystem in memory: folders with files, and the marker files.
type disk struct {
	mu       sync.Mutex // two servers may have it
	dev      state.DeviceNumber
	fs       state.FilesystemType
	uuid     state.FilesystemUUID
	readOnly bool
	has      bool // the launchroom folder
	files    map[string]string
	folders  map[string]map[string]string
}

func newDisk(dev string, fs state.FilesystemType, uuid state.FilesystemUUID) *disk {
	return &disk{dev: state.DeviceNumber(dev), fs: fs, uuid: uuid, files: map[string]string{}, folders: map[string]map[string]string{}}
}

// world is a server: Docker, disks, mounts and the helpers.
type world struct {
	t  *testing.T
	d  *dockerfake.Fake
	ns *state.NodeState

	mu     sync.Mutex
	disks  map[string]*disk // by the device option of a volume
	own    map[string]map[string]string
	table  string
	sys    []hostmounts.Disk
	runs   []storagevol.Helper
	hook   func(context.Context, storagevol.Helper) (storagevol.Line, error, bool)
	upload func() error
	after  func() error // the answer to an upload that arrived
	now    time.Time
	wall   fence
	m      *Manager
	ready  int

	// Network storage: what names lead to, which addresses have an NFS server
	// (disks holds them as "<address><device>"), and what was asked.
	dns     map[string][]netip.Addr
	dnsErr  error
	down    map[netip.Addr]error
	around  Around
	rules   []netip.AddrPort // what the firewall blocked when last applied
	fwErr   error
	asked   []netip.Addr
	refused *storagevol.Check
}

const rootMount = "1 0 8:1 / / rw - ext4 /dev/sda1 rw\n"

func newWorld(t *testing.T) *world {
	t.Helper()
	w := &world{
		t: t, d: dockerfake.New(server), disks: map[string]*disk{}, own: map[string]map[string]string{}, table: rootMount,
		now: time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC), ns: &state.NodeState{ServerID: server},
		wall: fence{Boot: "boot-1"}, dns: map[string][]netip.Addr{}, down: map[netip.Addr]error{},
	}
	w.m = New(Options{
		Docker: w.d, Tools: w, Host: w, Server: server, DataRoot: func() string { return "/var/lib/docker" }, Dir: t.TempDir(),
		NodeState: func() *state.NodeState { w.mu.Lock(); defer w.mu.Unlock(); return w.ns },
		Now:       func() time.Time { w.mu.Lock(); defer w.mu.Unlock(); return w.now },
		OnReady:   func() { w.mu.Lock(); defer w.mu.Unlock(); w.ready++ }, Clock: w,
		Around: func() (Around, error) { w.mu.Lock(); defer w.mu.Unlock(); return w.around, nil },
		Resolve: func(_ context.Context, host string) ([]netip.Addr, error) {
			w.mu.Lock()
			defer w.mu.Unlock()
			return slices.Clone(w.dns[host]), w.dnsErr
		},
		NFSNull: func(_ context.Context, at netip.AddrPort) error {
			w.mu.Lock()
			defer w.mu.Unlock()
			w.asked = append(w.asked, at.Addr())
			if err := w.down[at.Addr()]; err != nil {
				return err
			}
			for k := range w.disks {
				if strings.HasPrefix(k, at.Addr().String()+":/") {
					return nil
				}
			}
			return errNoNFS
		},
		Firewall: func(ctx context.Context) error {
			if w.fwErr != nil {
				return w.fwErr
			}
			got, err := w.m.Blocked(ctx)
			w.mu.Lock()
			defer w.mu.Unlock()
			w.rules = got
			return err
		},
	})
	return w
}

func (w *world) Now() (time.Time, string, time.Duration, error) {
	w.mu.Lock()
	defer w.mu.Unlock()
	return w.now, w.wall.Boot, w.wall.Offset, nil
}

func (w *world) Table() (hostmounts.Table, error) {
	w.mu.Lock()
	defer w.mu.Unlock()
	return hostmounts.Parse(strings.NewReader(w.table))
}
func (w *world) Disks() ([]hostmounts.Disk, error) { return w.sys, nil }
func (w *world) Swaps() ([]string, error)          { return nil, nil }
func (w *world) Idle(dev state.DeviceNumber) (hostmounts.Disk, error) {
	t, err := w.Table()
	if err != nil {
		return hostmounts.Disk{}, err
	}
	for _, d := range w.sys {
		if d.Device == dev {
			if use := d.Busy(t, nil); use != "" {
				return d, fmt.Errorf("%w: %s", hostmounts.ErrBusy, use)
			}
			return d, nil
		}
	}
	return hostmounts.Disk{}, hostmounts.ErrNoDevice
}

func (w *world) Sweep(context.Context)       {}
func (w *world) SweepProbes(context.Context) {}

func (w *world) Attached(_ context.Context, h storagevol.Helper, in io.Reader, _ func(storagevol.Line) error) (storagevol.Line, error) {
	w.mu.Lock()
	defer w.mu.Unlock()
	w.runs = append(w.runs, h)
	if in != nil {
		_, _ = io.Copy(io.Discard, in)
	}
	return storagevol.Line{Attributes: &storagevol.AttributesDone{Files: 1}}, nil
}

// diskOf finds the filesystem a volume is on.
func (w *world) diskOf(ctx context.Context, volume string) (*disk, error) {
	vols, _ := w.d.ListVolumes(ctx)
	for _, v := range vols {
		if v.Name == volume {
			key := v.Options["device"]
			if s, err := storagevol.ParseOptions(v.Options); err == nil && s.Kind == state.StorageNFS {
				key = s.Address.String() + key
				if !slices.Contains(w.rules, netip.AddrPortFrom(s.Address, uint16(s.Port))) { //nolint:gosec // a port
					w.t.Errorf("%s was mounted before the firewall covered it", s.Address)
				}
			}
			if d := w.disks[key]; d != nil {
				return d, nil
			}
			return nil, fmt.Errorf("error while mounting volume: failed to mount %s: no such file or directory", v.Options["device"])
		}
	}
	return nil, fmt.Errorf("volume %s does not exist", volume)
}

func (w *world) files(ctx context.Context, p *storagevol.Place) (map[string]string, error) {
	if p.Storage == "" {
		if w.own[p.Name] == nil {
			w.own[p.Name] = map[string]string{}
		}
		return w.own[p.Name], nil
	}
	// The guard refuses a helper on a volume with other options than its storage.
	if v, ok, _ := w.m.volume(ctx, p.Name); ok && w.m.Outdated(v) {
		return nil, fmt.Errorf("volume %s isn't on the storage its label names", p.Name)
	}
	d, err := w.diskOf(ctx, p.Name)
	if err != nil {
		return nil, err
	}
	f, ok := d.folders[p.Name]
	if !ok {
		return nil, errors.New("cannot access path launchroom/" + p.Name)
	}
	return f, nil
}

func (w *world) Run(ctx context.Context, h storagevol.Helper, _ func(state.CopyProgress)) (storagevol.Line, error) {
	w.mu.Lock()
	hook := w.hook
	w.mu.Unlock()
	if hook != nil {
		if l, err, done := hook(ctx, h); done {
			return l, err
		}
	}
	w.mu.Lock()
	defer w.mu.Unlock()
	w.runs = append(w.runs, h)
	if h.HostDevice == "" {
		h.HostDevice = "/dev/x"
	}
	if _, _, err := h.Container(); err != nil {
		return storagevol.Line{}, err
	}
	switch h.Command.Verb {
	case storagevol.VerbProbe:
		d, err := w.diskOf(ctx, names.StorageVolume(h.Storage))
		if err != nil {
			return storagevol.Line{}, err
		}
		d.mu.Lock()
		defer d.mu.Unlock()
		p := &storagevol.Probe{
			Device: d.dev, Filesystem: d.fs, UUID: d.uuid, ReadOnly: d.readOnly, TotalBytes: 100 << 30, FreeBytes: 50 << 30, Folder: d.has,
			Marker: d.files[storagevol.MarkerFile], MarkerPrevious: d.files[storagevol.MarkerPreviousFile],
		}
		for _, n := range slices.Sorted(maps.Keys(d.files)) {
			if names.ReStorageServerFile.MatchString(n) {
				p.Servers = append(p.Servers, storagevol.ReadServerFile(n, []byte(d.files[n])))
			}
		}
		for _, n := range slices.Sorted(maps.Keys(d.folders)) {
			p.Folders = append(p.Folders, storagevol.Folder{Name: n, Empty: len(d.folders[n]) == 0})
		}
		return storagevol.Line{Probe: p}, nil
	case storagevol.VerbEmpty:
		f, err := w.files(ctx, h.Target)
		if err != nil {
			return storagevol.Line{}, err
		}
		clear(f)
		return storagevol.Line{Size: &storagevol.Size{}}, nil
	case storagevol.VerbMeasure:
		f, err := w.files(ctx, h.Source)
		if err != nil {
			return storagevol.Line{}, err
		}
		return storagevol.Line{Size: &storagevol.Size{Bytes: int64(len(f)) << 20}}, nil
	case storagevol.VerbCopy:
		src, err := w.files(ctx, h.Source)
		if err != nil {
			return storagevol.Line{}, err
		}
		dst, err := w.files(ctx, h.Target)
		if err != nil {
			return storagevol.Line{}, err
		}
		clear(dst)
		maps.Copy(dst, src)
		return storagevol.Line{Copy: &storagevol.Copy{Files: int64(len(src)), Verified: h.Command.Pass == state.CopyFinal}}, nil
	case storagevol.VerbCheck:
		if _, err := w.files(ctx, h.Target); err != nil {
			return storagevol.Line{}, err
		}
		if w.refused != nil {
			return storagevol.Line{Check: w.refused}, nil
		}
		return storagevol.Line{Check: &storagevol.Check{Lock: true, Xattr: true}}, nil
	case storagevol.VerbSpeed:
		return storagevol.Line{Speed: &storagevol.Speed{Disk: &state.ServerTestDisk{}}}, nil
	}
	return storagevol.Line{}, fmt.Errorf("unexpected helper %s", h.Command.Verb)
}

func (w *world) Upload(ctx context.Context, h storagevol.Helper, b []byte) error {
	w.mu.Lock()
	defer w.mu.Unlock()
	if w.upload != nil {
		if err := w.upload(); err != nil {
			return err
		}
	}
	d, err := w.diskOf(ctx, names.StorageVolume(h.Storage))
	if err != nil {
		return err
	}
	d.mu.Lock()
	defer d.mu.Unlock()
	r := tar.NewReader(bytes.NewReader(b))
	for {
		hd, err := r.Next()
		if errors.Is(err, io.EOF) {
			if w.after != nil {
				return w.after()
			}
			return nil
		}
		if err != nil {
			return err
		}
		n := strings.TrimSuffix(strings.TrimPrefix(hd.Name, folderRoot), "/")
		switch {
		case n == "":
			d.has = true
		case hd.Typeflag == tar.TypeDir:
			if d.folders[n] == nil {
				d.folders[n] = map[string]string{}
			}
		default:
			c, _ := io.ReadAll(r)
			d.files[n] = string(c)
		}
	}
}

func diskSpec(id string) state.StorageSpec {
	return state.StorageSpec{ID: state.StorageID(id), Installation: install, Kind: state.StorageDisk, Filesystem: "ext4", UUID: uuid1}
}

func device(s state.StorageSpec) string { return storagevol.ShapeOf(&s).Options()["device"] }

// declare sets the desired state.
func (w *world) declare(storages []state.StorageSpec, vols ...state.VolumeSpec) {
	w.mu.Lock()
	defer w.mu.Unlock()
	w.ns = &state.NodeState{ServerID: server, Storages: storages, Volumes: vols}
}

func (w *world) advance(d time.Duration) {
	w.mu.Lock()
	defer w.mu.Unlock()
	w.now = w.now.Add(d)
}

// attach puts a storage's disk in, set up unless marker is false.
func (w *world) attach(s state.StorageSpec, marker bool) *disk {
	d := newDisk("8:16", s.Filesystem, s.UUID)
	w.mu.Lock()
	w.disks[device(s)] = d
	w.mu.Unlock()
	if marker {
		d.has = true
		b, _ := json.Marshal(state.StorageMarker{Version: 1, Storage: s.ID, Installation: s.Installation})
		d.files[storagevol.MarkerFile] = string(b)
	}
	return d
}

func (w *world) dir() string { return filepath.Clean(w.m.o.Dir) }

func labelsOf(storage string) map[string]string {
	return Labels(server, state.StorageID(storage), vol1, svc1, env1)
}

func workload(volume string) *docker.ContainerCreate {
	l := docker.ManagedLabels(server)
	return &docker.ContainerCreate{
		Name: "lr-w_x", Config: &container.Config{Image: "img", Labels: l},
		HostConfig: &container.HostConfig{Mounts: []mount.Mount{{Type: mount.TypeVolume, Source: volume, Target: "/data"}}},
	}
}
