package guard

import (
	"archive/tar"
	"bytes"
	"encoding/binary"
	"encoding/json"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	diskID   state.StorageID = "sto_01J9Z8X7W6V5T4S3R2Q1P0N9M8"
	nasID    state.StorageID = "sto_01J9Z8X7W6V5T4S3R2Q1P0N9M9"
	diskUUID                 = "0a1b2c3d-0000-4000-8000-0123456789ab"
	diskVol                  = "lr-v_0123456789abcdef"
	nasVol                   = "lr-v_00000000000000aa"
	oldVol                   = "lr-v_00000000000000bb"
	volID                    = "vol_01J9Z8X7W6V5T4S3R2Q1P0N9M8"
	hostTab                  = `1 0 8:1 / / rw - ext4 /dev/sda1 rw
40 1 0:55 / /mnt/nas rw - nfs4 192.168.1.20:/vol1 rw
41 1 8:1 /x /mnt/bind rw - ext4 /dev/sda1 rw
`
)

func diskOptions() map[string]string {
	return storagevol.Shape{Kind: state.StorageDisk, Filesystem: "ext4", UUID: diskUUID}.Options()
}

func nasOptions() map[string]string {
	return storagevol.Shape{Kind: state.StorageMount, MountPoint: "/mnt/nas"}.Options()
}

type storageHarness struct {
	*harness
	table string
	now   time.Time
}

func (h *storageHarness) setTable(s string) {
	h.t.Helper()
	if err := os.WriteFile(h.table, []byte(s), 0o600); err != nil {
		h.t.Fatal(err)
	}
}

func (f *fakeDocker) addStorageVolume(name string, id state.StorageID, opts map[string]string) {
	l := managed()
	l[names.LabelStorage], l[names.LabelVolume] = string(id), volID
	f.addVolume(name, l)
	f.volumes[name]["Options"] = opts
}

func newStorageHarness(t testing.TB) *storageHarness {
	t.Helper()
	dir := t.TempDir()
	sh := &storageHarness{table: filepath.Join(dir, "mountinfo"), now: time.Now()}
	for p, v := range map[string]string{
		"sys/block/sdb/dev": "8:16", "sys/block/sdb/size": "2048", "sys/block/sdb/ro": "0", "sys/block/sdb/serial": "S1",
		"sys/block/sdc/dev": "8:32", "sys/block/sdc/size": "2048", "sys/block/sdc/ro": "1",
		"sys/block/sdd/dev": "8:48", "sys/block/sdd/size": "4096", "sys/block/sdd/ro": "0",
		"sys/block/sdd/sdd1/dev": "8:49", "sys/block/sdd/sdd1/size": "2048", "sys/block/sdd/sdd1/ro": "0", "sys/block/sdd/sdd1/partition": "1",
		"sys/block/nvme1n1/dev": "259:0", "sys/block/nvme1n1/size": "2048", "sys/block/nvme1n1/ro": "0", "sys/block/nvme1n1/device/model": "Microsoft NVMe Direct Disk v2",
		"sys/block/sda/dev": "8:0", "sys/block/sda/size": "4096", "sys/block/sda/ro": "0",
		"sys/block/sda/sda1/dev": "8:1", "sys/block/sda/sda1/size": "2048", "sys/block/sda/sda1/ro": "0", "sys/block/sda/sda1/partition": "1",
		"swaps": "Filename",
	} {
		f := filepath.Join(dir, p)
		if err := os.MkdirAll(filepath.Dir(f), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(f, []byte(v+"\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	sh.harness = newHarness(t, func(o *Options) {
		o.Storage = StorageOptions{MountTable: sh.table, SysRoot: filepath.Join(dir, "sys"), SwapFile: filepath.Join(dir, "swaps"), DataRoot: "/var/lib/docker"}
		o.Policy.SystemImageDigests[names.SystemStorage] = []string{testDigest}
		o.Now = func() time.Time { return sh.now }
	})
	sh.setTable(hostTab)
	sh.fake.addStorageVolume(names.StorageVolume(diskID), diskID, diskOptions())
	sh.fake.addStorageVolume(diskVol, diskID, diskOptions())
	sh.fake.addStorageVolume(names.StorageVolume(nasID), nasID, nasOptions())
	sh.fake.addStorageVolume(nasVol, nasID, nasOptions())
	l := managed()
	l[names.LabelVolume] = volID
	sh.fake.addVolume(oldVol, l)
	sh.fake.lists["/containers/json"] = []any{}
	sh.fake.probes = map[string]storagevol.Probe{
		names.StorageVolume(diskID): {Device: "8:16", Filesystem: "ext4"},
		names.StorageVolume(nasID):  {Device: "0:55", Filesystem: "nfs4"},
	}
	return sh
}

// probeLogs is a probe's output as Docker streams it.
func probeLogs(p storagevol.Probe) []byte {
	raw, _ := json.Marshal(storagevol.Line{Probe: &p})
	raw = append(raw, '\n')
	head := make([]byte, 8)
	head[0] = 1
	binary.BigEndian.PutUint32(head[4:], uint32(len(raw))) //nolint:gosec // a short line
	return append(head, raw...)
}

func onStorage(name string, restart container.RestartPolicyMode) container.CreateRequest {
	r := workload()
	r.HostConfig.Mounts = []mount.Mount{storagevol.Place{Name: name, Storage: "x"}.Mount("/data", false)}
	r.HostConfig.RestartPolicy.Name = restart
	return r
}

func TestStorageVolumeCreate(t *testing.T) {
	h := newStorageHarness(t)
	req := func(name string, id state.StorageID, opts map[string]string) map[string]any {
		l := managed()
		if id != "" {
			l[names.LabelStorage] = string(id)
		}
		return map[string]any{"Name": name, "Driver": "local", "Labels": l, "DriverOpts": opts}
	}
	const p = "/v1.52/volumes/create"
	ok(t, h.do(http.MethodPost, p, req(diskVol, diskID, diskOptions())))
	ok(t, h.do(http.MethodPost, p, req(names.StorageVolume(diskID), diskID, diskOptions())))
	ok(t, h.do(http.MethodPost, p, req(nasVol, nasID, nasOptions())))
	etc := map[string]string{"type": "none", "o": "bind", "device": "/etc"}
	bind := map[string]string{"type": "none", "o": "bind", "device": "/mnt/bind"}
	gone := map[string]string{"type": "none", "o": "bind", "device": "/mnt/gone"}
	for what, c := range map[string]struct {
		body map[string]any
		want string
	}{
		"no storage label":       {req(diskVol, "", diskOptions()), "storage's id"},
		"bad storage label":      {req(diskVol, "sto_x", diskOptions()), "storage's id"},
		"other name":             {req("lr-v_data", diskID, diskOptions()), "generated storage volume name"},
		"another storage's name": {req(names.StorageVolume(nasID), diskID, diskOptions()), "generated storage volume name"},
		"system name":            {req("lr-system-caddy-data", diskID, diskOptions()), "generated storage volume name"},
		"system folder":          {req(diskVol, diskID, etc), "not allowed"},
		"folder of the root":     {req(diskVol, diskID, bind), "folder of another mount"},
		"nothing mounted":        {req(diskVol, diskID, gone), "nothing is mounted"},
		"existing without":       {req(oldVol, diskID, diskOptions()), "already exists with other options"},
		"existing on another":    {req(nasVol, diskID, diskOptions()), "already exists with other options"},
		"label without options":  {req(diskVol, diskID, nil), "needs its driver options"},
		"whole without options":  {req(names.StorageVolume(diskID), "", nil), "needs its driver options"},
	} {
		t.Run(what, func(t *testing.T) { refused(t, h.do(http.MethodPost, p, c.body), c.want) })
	}
	h.setTable("garbage")
	refused(t, h.do(http.MethodPost, p, req(diskVol, diskID, diskOptions())), "mount table")
	if h.srv.o.Storage.MountTable = ""; true {
		refused(t, h.do(http.MethodPost, p, req(diskVol, diskID, diskOptions())), "mount table")
	}
	h.srv.o.Rootless = &RootlessOptions{}
	refused(t, h.do(http.MethodPost, p, req(diskVol, diskID, diskOptions())), "root on Linux")
}

func TestStorageMounts(t *testing.T) {
	h := newStorageHarness(t)
	ok(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "unless-stopped")))
	ok(t, h.do(http.MethodPost, createPath, onStorage(nasVol, "no")))
	mut := func(f func(*mount.Mount)) container.CreateRequest {
		r := onStorage(diskVol, "no")
		f(&r.HostConfig.Mounts[0])
		return r
	}
	for what, c := range map[string]struct {
		req  container.CreateRequest
		want string
	}{
		"no subpath":              {mut(func(m *mount.Mount) { m.VolumeOptions = nil }), "only be mounted with the subpath"},
		"another folder":          {mut(func(m *mount.Mount) { m.VolumeOptions.Subpath = "launchroom/" + nasVol }), "own folder"},
		"the marker":              {mut(func(m *mount.Mount) { m.VolumeOptions.Subpath = "launchroom" }), "own folder"},
		"dots":                    {mut(func(m *mount.Mount) { m.VolumeOptions.Subpath = "launchroom/" + diskVol + "/.." }), "own folder"},
		"subpath on own disk":     {onStorage(oldVol, "no"), "only volumes on a storage"},
		"subpath, no volume":      {onStorage("lr-v_00000000000000ff", "no"), "doesn't exist"},
		"whole storage":           {onStorage(names.StorageVolume(diskID), "no"), "own folder"},
		"Docker restarts a share": {onStorage(nasVol, "unless-stopped"), "restart policy no"},
	} {
		t.Run(what, func(t *testing.T) { refused(t, h.do(http.MethodPost, createPath, c.req), c.want) })
	}
	whole := workload()
	whole.HostConfig.Mounts[0].Source = names.StorageVolume(diskID)
	refused(t, h.do(http.MethodPost, createPath, whole), "whole storage")
}

// TestStorageProbeDecides: the options alone never decide; what the guard's
// own probe mounted does, again after every change of the server's mounts.
func TestStorageProbeDecides(t *testing.T) {
	disk, nas := names.StorageVolume(diskID), names.StorageVolume(nasID)
	for what, c := range map[string]struct {
		vol   string
		whole string
		probe storagevol.Probe
		want  string
	}{
		"the system disk by uuid":  {diskVol, disk, storagevol.Probe{Device: "8:1", Filesystem: "ext4"}, "the server's own (/)"},
		"another filesystem":       {diskVol, disk, storagevol.Probe{Device: "8:16", Filesystem: "xfs"}, "it is xfs"},
		"share gone, folder under": {nasVol, nas, storagevol.Probe{Device: "8:1", Filesystem: "ext4"}, "the server's own (/)"},
		"another share":            {nasVol, nas, storagevol.Probe{Device: "0:77", Filesystem: "nfs4"}, "another filesystem"},
		"no device":                {diskVol, disk, storagevol.Probe{Filesystem: "ext4"}, "device number"},
	} {
		t.Run(what, func(t *testing.T) {
			h := newStorageHarness(t)
			h.fake.probes[c.whole] = c.probe
			refused(t, h.do(http.MethodPost, createPath, onStorage(c.vol, "no")), c.want)
		})
	}
	h := newStorageHarness(t)
	started := func() int { return h.fake.countPath("/start") }
	ok(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")))
	ok(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")))
	if started() != 1 {
		t.Fatalf("%d probes, want one for both", started())
	}
	h.now = h.now.Add(probePassTTL)
	ok(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")))
	h.setTable(hostTab + "50 1 8:64 / /mnt/x rw - ext4 /dev/sde rw\n")
	ok(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")))
	if started() != 3 || h.fake.countMethod(http.MethodDelete) != 3 {
		t.Fatalf("%d probes, %d removed, want 3", started(), h.fake.countMethod(http.MethodDelete))
	}
	// The disk is now the server's /home as well.
	h.setTable(hostTab + "50 1 8:16 / /home rw - ext4 /dev/sdb rw\n")
	refused(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")), "/home")
	h.setTable(hostTab)
	h.now = h.now.Add(probePassTTL)
	delete(h.fake.volumes, disk)
	refused(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")), "no such volume")
	h.fake.addStorageVolume(disk, diskID, nasOptions())
	refused(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")), "isn't on the storage")
	h.srv.pol.SystemImageDigests[names.SystemStorage] = nil
	h.fake.addStorageVolume(disk, diskID, diskOptions())
	refused(t, h.do(http.MethodPost, createPath, onStorage(diskVol, "no")), "no storage tools image")
}

// TestStorageStart: every rule holds at start too.
func TestStorageStart(t *testing.T) {
	h := newStorageHarness(t)
	id := strings.Repeat("c", 64)
	add := func(req container.CreateRequest) {
		h.fake.addContainer(id, "lr-wl", managed())
		h.fake.containers[id]["Config"], h.fake.containers[id]["HostConfig"] = req.Config, req.HostConfig
	}
	start := "/v1.52/containers/" + id + "/start"
	add(onStorage(nasVol, "no"))
	ok(t, h.do(http.MethodPost, start, nil))
	h.setTable("1 0 8:1 / / rw - ext4 /dev/sda1 rw\n")
	refused(t, h.do(http.MethodPost, start, nil), "nothing is mounted")
	h.setTable(hostTab)
	add(onStorage(nasVol, "always"))
	refused(t, h.do(http.MethodPost, start, nil), "restart policy no")
	add(workload())
	ok(t, h.do(http.MethodPost, start, nil))
	h.fake.addStorageVolume("lr-v_data", diskID, diskOptions())
	refused(t, h.do(http.MethodPost, start, nil), "whole storage")
}

func TestStorageHelpers(t *testing.T) {
	img := state.ImageRef(names.StorageToolsImage + "@" + testDigest)
	disk := state.StorageDevice{Device: "8:16", SizeBytes: 1 << 20, Serial: "S1"}
	src, dst := &storagevol.Place{Name: oldVol}, &storagevol.Place{Name: diskVol, Storage: diskID}
	helper := func(f func(*storagevol.Helper)) (string, container.CreateRequest) {
		h := storagevol.Helper{Image: img, Server: testServer}
		f(&h)
		cfg, hc, err := h.Container()
		if err != nil {
			t.Fatal(err)
		}
		return h.NewName(), container.CreateRequest{Config: cfg, HostConfig: hc}
	}
	format := func(d state.StorageDevice, host string) (string, container.CreateRequest) {
		return helper(func(h *storagevol.Helper) {
			h.HostDevice, h.Command = host, storagevol.Command{Verb: storagevol.VerbFormat, Disk: d, UUID: diskUUID}
		})
	}
	identify := func(d state.StorageDevice, host string) (string, container.CreateRequest) {
		return helper(func(h *storagevol.Helper) {
			h.HostDevice, h.Command = host, storagevol.Command{Verb: storagevol.VerbIdentify, Disk: d}
		})
	}
	data := func(v storagevol.Verb, s, d *storagevol.Place) (string, container.CreateRequest) {
		return helper(func(h *storagevol.Helper) {
			h.Source, h.Target, h.Command = s, d, storagevol.Command{Verb: v}
			if v == storagevol.VerbCopy {
				h.Command.Pass = state.CopyLive
			}
		})
	}
	whole := func(v storagevol.Verb) (string, container.CreateRequest) {
		return helper(func(h *storagevol.Helper) { h.Storage, h.Command = diskID, storagevol.Command{Verb: v} })
	}
	check := func(h *storageHarness, name string, req container.CreateRequest, want string) {
		t.Helper()
		w := h.do(http.MethodPost, "/v1.52/containers/create?name="+name, req)
		if want == "" {
			ok(t, w)
			return
		}
		refused(t, w, want)
	}
	h := newStorageHarness(t)
	for what, c := range map[string]struct {
		build func() (string, container.CreateRequest)
		want  string
	}{
		"probe":         {func() (string, container.CreateRequest) { return whole(storagevol.VerbProbe) }, ""},
		"setup":         {func() (string, container.CreateRequest) { return whole(storagevol.VerbNone) }, ""},
		"format":        {func() (string, container.CreateRequest) { return format(disk, "/dev/sdb") }, ""},
		"identify disk": {func() (string, container.CreateRequest) { return identify(disk, "/dev/sdb") }, ""},
		"identify read-only": {func() (string, container.CreateRequest) {
			return identify(state.StorageDevice{Device: "8:32", SizeBytes: 1 << 20}, "/dev/sdc")
		}, ""},
		"identify partition": {func() (string, container.CreateRequest) {
			return identify(state.StorageDevice{Device: "8:49", SizeBytes: 1 << 20}, "/dev/sdd1")
		}, ""},
		"copy":             {func() (string, container.CreateRequest) { return data(storagevol.VerbCopy, src, dst) }, ""},
		"measure":          {func() (string, container.CreateRequest) { return data(storagevol.VerbMeasure, dst, nil) }, ""},
		"empty":            {func() (string, container.CreateRequest) { return data(storagevol.VerbEmpty, nil, dst) }, ""},
		"read attributes":  {func() (string, container.CreateRequest) { return data(storagevol.VerbReadAttributes, dst, nil) }, ""},
		"write attributes": {func() (string, container.CreateRequest) { return data(storagevol.VerbWriteAttributes, nil, dst) }, ""},
		"verify":           {func() (string, container.CreateRequest) { return data(storagevol.VerbVerify, dst, nil) }, ""},
		"speed":            {func() (string, container.CreateRequest) { return data(storagevol.VerbSpeed, nil, dst) }, ""},

		"device path of another disk": {func() (string, container.CreateRequest) { return format(disk, "/dev/sda") }, "not launchroomd's"},
		"another size": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "8:16", SizeBytes: 5, Serial: "S1"}, "/dev/sdb")
		}, "isn't the one"},
		"another serial": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "8:16", SizeBytes: 1 << 20}, "/dev/sdb")
		}, "isn't the one"},
		"no such disk": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "9:9", SizeBytes: 1 << 20}, "/dev/sdb")
		}, "no such disk"},
		"format read-only": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "8:32", SizeBytes: 1 << 20}, "/dev/sdc")
		}, "read-only"},
		"format partitioned": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "8:48", SizeBytes: 2 << 20}, "/dev/sdd")
		}, "partitions"},
		"format partition": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "8:49", SizeBytes: 1 << 20}, "/dev/sdd1")
		}, "whole disks"},
		"format temporary": {func() (string, container.CreateRequest) {
			return format(state.StorageDevice{Device: "259:0", SizeBytes: 1 << 20}, "/dev/nvme1n1")
		}, "temporary"},
		"identify the system disk": {func() (string, container.CreateRequest) {
			return identify(state.StorageDevice{Device: "8:0", SizeBytes: 2 << 20}, "/dev/sda")
		}, "in use"},
		"identify the root partition": {func() (string, container.CreateRequest) {
			return identify(state.StorageDevice{Device: "8:1", SizeBytes: 1 << 20}, "/dev/sda1")
		}, "in use"},
		"copy between volumes": {func() (string, container.CreateRequest) {
			l := managed()
			l[names.LabelVolume] = "vol_01J9Z8X7W6V5T4S3R2Q1P0N9M9"
			h.fake.addVolume("lr-v_00000000000000cc", l)
			return data(storagevol.VerbCopy, &storagevol.Place{Name: "lr-v_00000000000000cc"}, dst)
		}, "same volume"},
		"empty a whole storage": {func() (string, container.CreateRequest) {
			return data(storagevol.VerbEmpty, nil, &storagevol.Place{Name: names.StorageVolume(diskID)})
		}, "not a launchroom workload volume"},
		"measure a system volume": {func() (string, container.CreateRequest) {
			return data(storagevol.VerbMeasure, &storagevol.Place{Name: "lr-system-caddy-data"}, nil)
		}, "not a launchroom workload volume"},
		"data on own disk with subpath": {func() (string, container.CreateRequest) {
			return data(storagevol.VerbEmpty, nil, &storagevol.Place{Name: oldVol, Storage: diskID})
		}, "only volumes on a storage"},
		"data on a storage without subpath": {func() (string, container.CreateRequest) {
			return data(storagevol.VerbEmpty, nil, &storagevol.Place{Name: diskVol})
		}, "with the subpath"},
	} {
		t.Run(what, func(t *testing.T) {
			name, req := c.build()
			check(h, name, req, c.want)
		})
	}
	// Any change to an accepted helper is refused.
	for what, mut := range map[string]func(*container.CreateRequest){
		"image":       func(r *container.CreateRequest) { r.Image = "ghcr.io/x/y@" + policy.FilesImageDigest },
		"entrypoint":  func(r *container.CreateRequest) { r.Entrypoint = []string{"/sbin/mke2fs"} },
		"command":     func(r *container.CreateRequest) { r.Cmd = []string{"empty"} },
		"env":         func(r *container.CreateRequest) { r.Env = []string{"A=b"} },
		"user":        func(r *container.CreateRequest) { r.User = "1000" },
		"label":       func(r *container.CreateRequest) { r.Labels["x"] = "y" },
		"capability":  func(r *container.CreateRequest) { r.HostConfig.CapAdd = []string{"SYS_ADMIN"} },
		"no cap drop": func(r *container.CreateRequest) { r.HostConfig.CapDrop = nil },
		"network":     func(r *container.CreateRequest) { r.HostConfig.NetworkMode = "lr-e_abc" },
		"restart":     func(r *container.CreateRequest) { r.HostConfig.RestartPolicy.Name = "always" },
		"writable":    func(r *container.CreateRequest) { r.HostConfig.ReadonlyRootfs = false },
		"privileges":  func(r *container.CreateRequest) { r.HostConfig.SecurityOpt = nil },
		"mount rw":    func(r *container.CreateRequest) { r.HostConfig.Mounts[0].ReadOnly = false },
		"second mount": func(r *container.CreateRequest) {
			r.HostConfig.Mounts = append(r.HostConfig.Mounts, r.HostConfig.Mounts[0])
		},
		"device": func(r *container.CreateRequest) {
			r.HostConfig.Devices = []container.DeviceMapping{{PathOnHost: "/dev/sda", PathInContainer: "/dev/target", CgroupPermissions: "r"}}
		},
	} {
		t.Run("probe with other "+what, func(t *testing.T) {
			name, req := whole(storagevol.VerbProbe)
			mut(&req)
			if w := h.do(http.MethodPost, "/v1.52/containers/create?name="+name, req); w.Code != http.StatusForbidden {
				t.Fatalf("HTTP %d %s", w.Code, w.Body)
			}
		})
	}
	for what, mut := range map[string]func(*container.DeviceMapping){
		"mknod": func(d *container.DeviceMapping) { d.CgroupPermissions = "rwm" }, "write": func(d *container.DeviceMapping) { d.CgroupPermissions = "rw" },
		"path": func(d *container.DeviceMapping) { d.PathOnHost = "/dev/mem" }, "inside": func(d *container.DeviceMapping) { d.PathInContainer = "/dev/sda" },
	} {
		name, req := identify(disk, "/dev/sdb")
		mut(&req.HostConfig.Devices[0])
		t.Run("identify with "+what, func(t *testing.T) { check(h, name, req, "not launchroomd's") })
	}
	for what, mut := range map[string]func(*container.HostConfig){
		"another path":   func(hc *container.HostConfig) { hc.Mounts[0].Source = "/dev/sda" },
		"all devices":    func(hc *container.HostConfig) { hc.Mounts[0].Source = "/dev" },
		"another target": func(hc *container.HostConfig) { hc.Mounts[0].Target = "/dev/sda" },
		"propagation": func(hc *container.HostConfig) {
			hc.Mounts[0].BindOptions = &mount.BindOptions{Propagation: mount.PropagationRShared}
		},
		"a second mount": func(hc *container.HostConfig) {
			hc.Mounts = append(hc.Mounts, mount.Mount{Type: mount.TypeBind, Source: "/etc", Target: "/etc"})
		},
		"every disk":    func(hc *container.HostConfig) { hc.DeviceCgroupRules = []string{"b *:* rw"} },
		"a second rule": func(hc *container.HostConfig) { hc.DeviceCgroupRules = append(hc.DeviceCgroupRules, "b 8:0 rw") },
		"mknod":         func(hc *container.HostConfig) { hc.DeviceCgroupRules = []string{"b 8:16 rwm"} },
		"a device": func(hc *container.HostConfig) {
			hc.Devices = []container.DeviceMapping{{PathOnHost: "/dev/sda", PathInContainer: "/dev/x", CgroupPermissions: "rw"}}
		},
	} {
		name, req := format(disk, "/dev/sdb")
		mut(req.HostConfig)
		t.Run("format with "+what, func(t *testing.T) { check(h, name, req, "not launchroomd's") })
	}
	name, req := whole(storagevol.VerbProbe)
	req.HostConfig.DeviceCgroupRules = []string{"b 8:16 rw"}
	check(h, name, req, "not launchroomd's")
	// The shape of 0.2.0: a launchroomd that isn't updated yet.
	name, req = format(disk, "/dev/sdb")
	req.HostConfig.Mounts, req.HostConfig.DeviceCgroupRules = nil, nil
	req.HostConfig.Devices = []container.DeviceMapping{{PathOnHost: "/dev/sdb", PathInContainer: storagevol.Device, CgroupPermissions: "rw"}}
	check(h, name, req, "not launchroomd's")
	_, req = whole(storagevol.VerbProbe)
	check(h, "lr-stp-x", req, "not generated")
	check(h, "lr-std-0123456789ab", req, "not generated")

	name, req = data(storagevol.VerbReadAttributes, dst, nil)
	req.HostConfig.Mounts[0].ReadOnly = false
	check(h, name, req, "not launchroomd's")
	name, req = data(storagevol.VerbMeasure, dst, nil)
	req.OpenStdin = true
	check(h, name, req, "not launchroomd's")

	// A container with the target refuses every write to it.
	h.fake.lists["/containers/json"] = []any{map[string]any{"Id": strings.Repeat("d", 64)}}
	name, req = data(storagevol.VerbEmpty, nil, dst)
	check(h, name, req, "is used by container")
	name, req = data(storagevol.VerbWriteAttributes, nil, dst)
	check(h, name, req, "is used by container")
	name, req = data(storagevol.VerbMeasure, dst, nil)
	check(h, name, req, "")
}

func TestStorageHelperLifecycle(t *testing.T) {
	h := newStorageHarness(t)
	add := func(id string, hp storagevol.Helper) string {
		cfg, hc, err := hp.Container()
		if err != nil {
			t.Fatal(err)
		}
		id = strings.Repeat(id, 64)
		h.fake.addContainer(id, hp.NewName(), cfg.Labels)
		cfg.Env, cfg.Labels = []string{"PATH=/bin"}, map[string]string{"org.opencontainers.image.title": "x"}
		for k, v := range managed() {
			cfg.Labels[k] = v
		}
		cfg.Labels[names.LabelHelper] = hp.Kind()
		if hp.Storage != "" {
			cfg.Labels[names.LabelStorage] = string(hp.Storage)
		}
		h.fake.containers[id]["Config"], h.fake.containers[id]["HostConfig"] = cfg, hc
		return "/v1.52/containers/" + id
	}
	img := state.ImageRef(names.StorageToolsImage + "@" + testDigest)
	// Only the helpers that pass a list of attributes can be attached to.
	attach := "/attach?stream=1&stdin=1&stdout=1"
	measure := add("3", storagevol.Helper{Image: img, Server: testServer, Source: &storagevol.Place{Name: oldVol}, Command: storagevol.Command{Verb: storagevol.VerbMeasure}})
	refused(t, h.do(http.MethodPost, measure+attach, nil), "may not attach")
	list := add("4", storagevol.Helper{Image: img, Server: testServer, Source: &storagevol.Place{Name: oldVol}, Command: storagevol.Command{Verb: storagevol.VerbReadAttributes}})
	refused(t, h.do(http.MethodPost, list+attach, nil), "upgraded connection")
	refused(t, h.do(http.MethodPost, list+attach+"&logs=1", nil), "")
	h.fake.addContainer(strings.Repeat("5", 64), "lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8", managed())
	refused(t, h.do(http.MethodPost, "/v1.52/containers/"+strings.Repeat("5", 64)+attach, nil), "may not attach")
	setup := add("1", storagevol.Helper{Image: img, Server: testServer, Storage: diskID})
	format := add("2", storagevol.Helper{Image: img, Server: testServer, HostDevice: "/dev/sdb",
		Command: storagevol.Command{Verb: storagevol.VerbFormat, UUID: diskUUID, Disk: state.StorageDevice{Device: "8:16", SizeBytes: 1 << 20, Serial: "S1"}}})
	refused(t, h.do(http.MethodPost, setup+"/start", nil), "never started")
	refused(t, h.do(http.MethodGet, setup+"/archive?path=/storage", nil), "no archive access")
	refused(t, h.do(http.MethodPost, setup+"/exec", container.ExecCreateRequest{Cmd: []string{"x"}}), "")
	refused(t, h.do(http.MethodPut, format+"/archive?path=/", []byte("x")), "no archive access")
	ok(t, h.do(http.MethodPost, format+"/start", nil))
	// Between create and start the disk got mounted.
	h.setTable(hostTab + "50 1 8:16 / /mnt/new rw - ext4 /dev/sdb rw\n")
	refused(t, h.do(http.MethodPost, format+"/start", nil), "mounted")
	h.setTable(hostTab)

	type entry struct {
		name string
		typ  byte
		body string
	}
	upload := func(es ...entry) []byte {
		var b bytes.Buffer
		tw := tar.NewWriter(&b)
		for _, e := range es {
			_ = tw.WriteHeader(&tar.Header{Name: e.name, Typeflag: e.typ, Size: int64(len(e.body)), Mode: 0o4777, Uid: 1000, Gid: 5, Linkname: map[bool]string{true: "/etc"}[e.typ == tar.TypeSymlink]})
			_, _ = tw.Write([]byte(e.body))
		}
		_ = tw.Close()
		return b.Bytes()
	}
	put := setup + "/archive?path=/storage"
	ok(t, h.do(http.MethodPut, put, upload(entry{"launchroom/", tar.TypeDir, ""}, entry{"launchroom/.storage", tar.TypeReg, "{}"},
		entry{"launchroom/.storage.previous", tar.TypeReg, "{}"}, entry{"launchroom/" + names.StorageServerFile(testServer), tar.TypeReg, "{}"}, entry{"launchroom/" + diskVol + "/", tar.TypeDir, ""})))
	_, body := h.fake.last()
	tr := tar.NewReader(bytes.NewReader(body))
	for {
		e, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		if e.Uid != 0 || e.Gid != 0 || e.Typeflag == tar.TypeDir && e.Mode != 0o755 || e.Typeflag == tar.TypeReg && e.Mode != 0o644 {
			t.Errorf("not re-encoded: %+v", e)
		}
	}
	for what, e := range map[string]entry{
		"root":            {"./", tar.TypeDir, ""},
		"other file":      {"launchroom/x", tar.TypeReg, "x"},
		"outside":         {"launchroom/../etc/", tar.TypeDir, ""},
		"file in volume":  {"launchroom/" + diskVol + "/f", tar.TypeReg, "x"},
		"volume as file":  {"launchroom/" + diskVol, tar.TypeReg, "x"},
		"marker link":     {"launchroom/.storage", tar.TypeSymlink, ""},
		"folder link":     {"launchroom", tar.TypeSymlink, ""},
		"marker folder":   {"launchroom/.storage", tar.TypeDir, ""},
		"short name":      {"launchroom/lr-v_1/", tar.TypeDir, ""},
		"other server":    {"launchroom/" + names.StorageServerFile("srv_01J9Z8X7W6V5T4S3R2Q1P0N9ZZ"), tar.TypeReg, "{}"},
		"server link":     {"launchroom/" + names.StorageServerFile(testServer), tar.TypeSymlink, ""},
		"server folder":   {"launchroom/" + names.StorageServerFile(testServer) + "/", tar.TypeDir, ""},
		"absolute":        {"/launchroom/", tar.TypeDir, ""},
		"whole's name":    {"launchroom/" + names.StorageVolume(diskID) + "/", tar.TypeDir, ""},
		"double slash":    {"launchroom//", tar.TypeDir, ""},
		"larger than max": {"launchroom/.storage", tar.TypeReg, strings.Repeat("x", maxSetupUpload)},
	} {
		t.Run(what, func(t *testing.T) { refused(t, h.do(http.MethodPut, put, upload(e)), "setup upload") })
	}
	refused(t, h.do(http.MethodPut, setup+"/archive?path=/", upload()), "extract at /storage only")
	h.now = h.now.Add(probePassTTL)
	h.fake.probes[names.StorageVolume(diskID)] = storagevol.Probe{Device: "8:1", Filesystem: "ext4"}
	refused(t, h.do(http.MethodPut, put, upload(entry{"launchroom/", tar.TypeDir, ""})), "server's own")
}

func TestStatusMountTable(t *testing.T) {
	h := newStorageHarness(t)
	get := func() (st Status) {
		w := h.do(http.MethodGet, StatusPath, nil)
		_ = json.Unmarshal(w.Body.Bytes(), &st)
		return st
	}
	if !get().MountTable {
		t.Error("readable table not reported")
	}
	_ = os.Remove(h.table)
	if get().MountTable {
		t.Error("a missing table is reported as readable")
	}
}
