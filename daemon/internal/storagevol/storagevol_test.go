package storagevol_test

import (
	"encoding/json"
	"net/netip"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const uuid = "0a1b2c3d-0000-4000-8000-0123456789ab"

func TestParseOptions(t *testing.T) {
	for _, s := range []storagevol.Shape{
		{Kind: state.StorageDisk, Filesystem: "ext4", UUID: uuid},
		{Kind: state.StorageMount, MountPoint: "/mnt/nas"},
		nfsShape("192.168.1.20"), nfsShape("fd00::20"), nfsShape("203.0.113.9"), nfsShape("100.64.0.9"),
		{Kind: state.StorageNFS, Address: netip.MustParseAddr("10.0.0.2"), Port: 65535, ExportPath: "/", Version: state.NFS41},
	} {
		if got, err := storagevol.ParseOptions(s.Options()); err != nil || got != s {
			t.Errorf("%+v: %+v %v", s, got, err)
		}
	}
	disk := "/dev/disk/by-uuid/" + uuid
	for name, o := range map[string]map[string]string{
		"empty":           {},
		"other type":      {"type": "vfat", "device": disk},
		"device path":     {"type": "ext4", "device": "/dev/sda1"},
		"uuid traversal":  {"type": "ext4", "device": "/dev/disk/by-uuid/../../sda"},
		"upper uuid":      {"type": "ext4", "device": "/dev/disk/by-uuid/0A1B2C3D-0000-4000-8000-0123456789AB"},
		"disk with o":     {"type": "ext4", "device": disk, "o": "ro"},
		"bind of root":    {"type": "none", "o": "bind", "device": "/"},
		"bind of etc":     {"type": "none", "o": "bind", "device": "/etc"},
		"bind more":       {"type": "none", "o": "bind,exec", "device": "/mnt/x"},
		"rbind":           {"type": "none", "o": "rbind", "device": "/mnt/x"},
		"no o":            {"type": "none", "device": "/mnt/x"},
		"dots":            {"type": "none", "o": "bind", "device": "/mnt/../etc"},
		"tmpfs":           {"type": "tmpfs", "device": "tmpfs"},
		"nfs":             {"type": "nfs", "device": ":/x", "o": "addr=1.2.3.4"},
		"unknown option":  {"type": "none", "o": "bind", "device": "/mnt/x", "size": "1"},
		"comma in device": {"type": "none", "o": "bind", "device": "/mnt/x,y"},
	} {
		if s, err := storagevol.ParseOptions(o); err == nil {
			t.Errorf("%s accepted as %+v", name, s)
		}
	}
}

func nfsShape(addr string) storagevol.Shape {
	return storagevol.Shape{Kind: state.StorageNFS, Address: netip.MustParseAddr(addr), Port: 2049, ExportPath: "/volume1/apps", Version: state.NFS42}
}

// Every option changed, added, removed and moved, and every refused range.
func TestParseNFSOptions(t *testing.T) {
	const o = "addr=192.168.1.20,port=2049,vers=4.2,proto=tcp,hard,timeo=600,retrans=2,nosuid,nodev"
	if got := nfsShape("192.168.1.20").Options(); got["o"] != o || got["type"] != "nfs" || got["device"] != ":/volume1/apps" || len(got) != 3 {
		t.Fatalf("options %v", got)
	}
	bad := map[string]string{}
	parts := strings.Split(o, ",")
	for i, p := range parts {
		without := slices.Delete(slices.Clone(parts), i, i+1)
		bad["without "+p] = strings.Join(without, ",")
		bad["twice "+p] = strings.Join(slices.Insert(slices.Clone(parts), i, p), ",")
		bad["last "+p] = strings.Join(append(without, p), ",")
		bad["changed "+p] = strings.Replace(o, p, p+"x", 1)
		for _, more := range []string{"exec", "suid", "dev", "nolock", "sec=sys", "context=x", "clientaddr=1.2.3.4", "mountaddr=10.0.0.9", ""} {
			bad["more before "+p+": "+more] = strings.Join(slices.Insert(slices.Clone(parts), i, more), ",")
		}
	}
	delete(bad, "last nodev") // that is the original order
	bad["more at the end"] = o + ",ro"
	for what, change := range map[string][2]string{
		"soft": {"hard", "soft"}, "a name": {"192.168.1.20", "nas.example.com"}, "no address": {"192.168.1.20", ""}, "leading zero": {"192.168.1.20", "192.168.001.20"},
		"brackets": {"192.168.1.20", "[fd00::20]"}, "zone": {"192.168.1.20", "fd00::20%eth0"}, "IPv6 with tcp": {"192.168.1.20", "fd00::20"},
		"IPv4 with tcp6": {"proto=tcp", "proto=tcp6"}, "udp": {"proto=tcp", "proto=udp"}, "rdma": {"proto=tcp", "proto=rdma"},
		"port 0": {"2049", "0"}, "port 65536": {"2049", "65536"}, "port with zero": {"2049", "02049"}, "negative port": {"2049", "-1"}, "no port": {"2049", ""},
		"version 3": {"4.2", "3"}, "version 4": {"4.2", "4"}, "version 4.0": {"4.2", "4.0"},
	} {
		bad[what] = strings.Replace(o, change[0], change[1], 1)
	}
	bad["long form"] = strings.NewReplacer("192.168.1.20", "fd00:0::20", "proto=tcp", "proto=tcp6").Replace(o)
	bad["upper case"] = strings.NewReplacer("192.168.1.20", "FD00::20", "proto=tcp", "proto=tcp6").Replace(o)
	for what, opts := range bad {
		if s, err := storagevol.ParseOptions(map[string]string{"type": "nfs", "device": ":/volume1/apps", "o": opts}); err == nil {
			t.Errorf("%s accepted as %+v", what, s)
		}
	}
	for _, d := range []string{"", ":", "/volume1/apps", "192.168.1.20:/volume1/apps", ":volume1", ":/a/", ":/a/../b", ":/a,b", ":/a b", "::/a"} {
		if s, err := storagevol.ParseOptions(map[string]string{"type": "nfs", "device": d, "o": o}); err == nil {
			t.Errorf("device %q accepted as %+v", d, s)
		}
	}
	for _, typ := range []string{"nfs4", "nfs3", "cifs", "NFS"} {
		if _, err := storagevol.ParseOptions(map[string]string{"type": typ, "device": ":/volume1/apps", "o": o}); err == nil {
			t.Errorf("type %s accepted", typ)
		}
	}
	if _, err := storagevol.ParseOptions(map[string]string{"type": "nfs", "device": ":/volume1/apps", "o": o, "size": "1"}); err == nil {
		t.Error("a fourth option accepted")
	}
	for _, a := range []string{
		"0.0.0.0", "0.255.255.255", "127.0.0.1", "127.255.255.255", "169.254.0.0", "169.254.169.254", "169.254.255.255", "168.63.129.16",
		"192.0.0.0", "192.0.0.255", "224.0.0.0", "239.255.255.255", "240.0.0.0", "255.255.255.255",
		"::", "::1", "fe80::", "fe80::1", "febf:ffff::1", "fec0::1", "feff::1", "fd00:ec2::254", "ff00::", "ff02::1", "ffff::1",
		"::ffff:10.0.0.1", "64:ff9b::a00:1", "64:ff9b:1::1", "64:ff9b:1:ffff::1", "2002:a00:1::1", "2001::1", "2001:0:ffff::1",
	} {
		if s, err := storagevol.ParseOptions(nfsShape(a).Options()); err == nil {
			t.Errorf("address %s accepted as %+v", a, s)
		}
	}
}

func TestSamePlace(t *testing.T) {
	a := nfsShape("192.168.1.20")
	if !a.SamePlace(nfsShape("fd00::20")) {
		t.Error("another address of the same share counts as another storage")
	}
	for what, change := range map[string]func(*storagevol.Shape){
		"port": func(s *storagevol.Shape) { s.Port = 1 }, "folder": func(s *storagevol.Shape) { s.ExportPath = "/x" }, "version": func(s *storagevol.Shape) { s.Version = state.NFS41 },
	} {
		b := a
		change(&b)
		if a.SamePlace(b) {
			t.Errorf("another %s counts as the same storage", what)
		}
	}
}

func TestCommandRoundTrip(t *testing.T) {
	disk := state.StorageDevice{Device: "8:16", SizeBytes: 5, Serial: "a b=c"}
	for _, c := range []storagevol.Command{
		{}, {Verb: storagevol.VerbProbe}, {Verb: storagevol.VerbFormat, Disk: disk, UUID: uuid}, {Verb: storagevol.VerbIdentify, Disk: disk},
		{Verb: storagevol.VerbCopy, Pass: state.CopyLive}, {Verb: storagevol.VerbCopy, Pass: state.CopyFinal, Fence: time.Unix(1, 5).UTC()},
		{Verb: storagevol.VerbEmpty}, {Verb: storagevol.VerbMeasure}, {Verb: storagevol.VerbSpeed},
		{Verb: storagevol.VerbReadAttributes}, {Verb: storagevol.VerbWriteAttributes}, {Verb: storagevol.VerbCheck},
	} {
		if got, err := storagevol.ParseCommand(c.Args()); err != nil || got != c {
			t.Errorf("%v: %+v %v", c.Args(), got, err)
		}
	}
	for _, a := range [][]string{
		{""}, {"sh"}, {"probe", "x"}, {"probe", "--a=b"}, {"copy"}, {"copy", "all"}, {"copy", "live", "--fence=now"}, {"copy", "live", "--x=1"},
		{"format", "--device=8:16", "--size=5", "--serial="}, {"format", "--size=5", "--device=8:16", "--serial=", "--uuid=" + uuid},
		{"identify", "--device=8:16", "--size=05", "--serial="}, {"identify", "--device=../x", "--size=5", "--serial="}, {"empty", "/"},
	} {
		if c, err := storagevol.ParseCommand(a); err == nil {
			t.Errorf("%q accepted as %+v", a, c)
		}
	}
}

func TestCapabilities(t *testing.T) {
	place := &storagevol.Place{Name: "lr-v_0123456789abcdef", Storage: "sto_x"}
	all := []string{"CHOWN", "DAC_OVERRIDE", "FOWNER", "SETGID"}
	for v, want := range map[storagevol.Verb][]string{
		storagevol.VerbCopy: all, storagevol.VerbEmpty: all, storagevol.VerbMeasure: {"DAC_OVERRIDE"}, storagevol.VerbSpeed: nil,
		storagevol.VerbReadAttributes: {"DAC_OVERRIDE"}, storagevol.VerbWriteAttributes: {"DAC_OVERRIDE", "FOWNER"},
		storagevol.VerbProbe: nil, storagevol.VerbNone: nil, storagevol.VerbFormat: nil, storagevol.VerbIdentify: nil,
		storagevol.VerbCheck: {"CHOWN"},
	} {
		h := storagevol.Helper{Image: "x", Server: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9M8", Storage: "sto_01J9Z8X7W6V5T4S3R2Q1P0N9M8", HostDevice: "/dev/sdb",
			Command: storagevol.Command{Verb: v, Pass: state.CopyLive, Disk: state.StorageDevice{Device: "8:16"}}}
		switch v {
		case storagevol.VerbCopy:
			h.Source, h.Target = place, place
		case storagevol.VerbMeasure, storagevol.VerbReadAttributes:
			h.Source = place
		case storagevol.VerbEmpty, storagevol.VerbSpeed, storagevol.VerbWriteAttributes, storagevol.VerbCheck:
			h.Target = place
		case storagevol.VerbNone, storagevol.VerbProbe, storagevol.VerbFormat, storagevol.VerbIdentify:
		}
		cfg, hc, err := h.Container()
		if err != nil {
			t.Fatal(v, err)
		}
		if !slices.Equal(hc.CapAdd, want) || !hc.ReadonlyRootfs || hc.NetworkMode != "none" || !cfg.NetworkDisabled {
			t.Errorf("%s: %+v", v, hc)
		}
		// Only format gets the server's own device node, and only that disk.
		own := len(hc.Mounts) == 1 && hc.Mounts[0].Type == mount.TypeBind && hc.Mounts[0].Source == "/dev/sdb" && hc.Mounts[0].Target == storagevol.Device
		if (v == storagevol.VerbFormat) != (own && slices.Equal(hc.DeviceCgroupRules, []string{"b 8:16 rw"})) {
			t.Errorf("%s: mounts %+v, device rules %q", v, hc.Mounts, hc.DeviceCgroupRules)
		}
		if (v == storagevol.VerbIdentify) != (len(hc.Devices) == 1 && hc.Devices[0].CgroupPermissions == "r") {
			t.Errorf("%s: devices %+v", v, hc.Devices)
		}
		// What Docker hands back after a JSON round trip is still the helper.
		raw, _ := json.Marshal(hc)
		var back container.HostConfig
		_ = json.Unmarshal(raw, &back)
		for i := range back.CapAdd {
			back.CapAdd[i] = "CAP_" + back.CapAdd[i]
		}
		back.CgroupnsMode, back.ShmSize = "private", 64<<20
		rc, rh := storagevol.Requested(cfg, &back)
		if err := h.SameContainer(rc, rh); err != nil {
			t.Errorf("%s: %v", v, err)
		}
		rh.CapAdd = append(rh.CapAdd, "SYS_ADMIN")
		if h.SameContainer(rc, rh) == nil {
			t.Errorf("%s: an extra capability passed", v)
		}
	}
}
