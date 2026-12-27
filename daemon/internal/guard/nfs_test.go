package guard

import (
	"net/http"
	"net/netip"
	"strings"
	"testing"

	"github.com/moby/moby/api/types/container"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	shareID  = state.StorageID("sto_01J9Z8X7W6V5T4S3R2Q1P0N9MA")
	shareVol = "lr-v_00000000000000cc"
)

func shareOptions(addr string) map[string]string {
	return storagevol.Shape{Kind: state.StorageNFS, Address: netip.MustParseAddr(addr), Port: 2049, ExportPath: "/vol1", Version: state.NFS42}.Options()
}

func shareHarness(t *testing.T) *storageHarness {
	h := newStorageHarness(t)
	h.fake.addStorageVolume(names.StorageVolume(shareID), shareID, shareOptions("192.168.1.20"))
	h.fake.addStorageVolume(shareVol, shareID, shareOptions("192.168.1.20"))
	h.fake.probes[names.StorageVolume(shareID)] = storagevol.Probe{Device: "0:90", Filesystem: "nfs4"}
	return h
}

func TestNetworkStorageVolumeCreate(t *testing.T) {
	h := newStorageHarness(t)
	create := func(opts map[string]string) map[string]any {
		l := managed()
		l[names.LabelStorage] = string(shareID)
		return map[string]any{"Name": shareVol, "Driver": "local", "Labels": l, "DriverOpts": opts}
	}
	const p = "/v1.52/volumes/create"
	for _, a := range []string{"192.168.1.20", "fd00::20", "203.0.113.20", "100.64.0.9"} {
		h.fake.addStorageVolume(shareVol, shareID, shareOptions(a)) // Docker answers with it
		ok(t, h.do(http.MethodPost, p, create(shareOptions(a))))
	}
	for _, a := range []string{"127.0.0.1", "169.254.169.254", "168.63.129.16", "::1", "fe80::1", "fd00:ec2::254", "::ffff:192.168.1.20", "64:ff9b::c0a8:114", "2002:c0a8:114::1"} {
		refused(t, h.do(http.MethodPost, p, create(shareOptions(a))), "range launchroom doesn't use")
	}
	change := func(from, to string) map[string]string {
		o := shareOptions("192.168.1.20")
		o["o"] = strings.Replace(o["o"], from, to, 1)
		return o
	}
	for what, o := range map[string]map[string]string{
		"a name": change("192.168.1.20", "nas.example.com"), "soft": change("hard", "soft"), "no nosuid": change(",nosuid", ""),
		"another proto": change("proto=tcp", "proto=tcp6"), "port 0": change("2049", "0"), "port 65536": change("2049", "65536"), "one more": change("hard", "hard,exec"),
	} {
		t.Run(what, func(t *testing.T) { refused(t, h.do(http.MethodPost, p, create(o)), "driver options") })
	}
}

func TestNetworkStorageMounts(t *testing.T) {
	h := shareHarness(t)
	ok(t, h.do(http.MethodPost, createPath, onStorage(shareVol, "no")))
	for _, r := range []container.RestartPolicyMode{"always", "unless-stopped", "on-failure"} {
		refused(t, h.do(http.MethodPost, createPath, onStorage(shareVol, r)), "restart policy no")
	}
	whole := onStorage(shareVol, "no")
	whole.HostConfig.Mounts[0].VolumeOptions = nil
	refused(t, h.do(http.MethodPost, createPath, whole), "only be mounted with the subpath")
	for what, c := range map[string]struct {
		probe storagevol.Probe
		want  string
	}{
		"not nfs4":               {storagevol.Probe{Device: "0:90", Filesystem: "ext4"}, "it is ext4, not nfs4"},
		"version 3":              {storagevol.Probe{Device: "0:90", Filesystem: "nfs"}, "it is nfs, not nfs4"},
		"the server's own disk":  {storagevol.Probe{Device: "8:1", Filesystem: "nfs4"}, "the server's own (/)"},
		"no answer about itself": {storagevol.Probe{Filesystem: "nfs4"}, "device number"},
	} {
		t.Run(what, func(t *testing.T) {
			h := shareHarness(t)
			h.fake.probes[names.StorageVolume(shareID)] = c.probe
			refused(t, h.do(http.MethodPost, createPath, onStorage(shareVol, "no")), c.want)
		})
	}
	// A service's entry on an address the storage itself no longer has.
	h = shareHarness(t)
	h.fake.addStorageVolume(shareVol, shareID, shareOptions("192.168.1.21"))
	refused(t, h.do(http.MethodPost, createPath, onStorage(shareVol, "no")), "isn't on the storage")
}

// The check of a share may write into its own empty folder and change
// owners, and nothing else.
func TestNetworkStorageCheckHelper(t *testing.T) {
	h := shareHarness(t)
	build := func() (string, container.CreateRequest) {
		hp := storagevol.Helper{
			Image: state.ImageRef(names.StorageToolsImage + "@" + testDigest), Server: testServer, Command: storagevol.Command{Verb: storagevol.VerbCheck},
			Target: &storagevol.Place{Name: shareVol, Storage: shareID},
		}
		cfg, hc, err := hp.Container()
		if err != nil {
			t.Fatal(err)
		}
		return "/v1.52/containers/create?name=" + hp.NewName(), container.CreateRequest{Config: cfg, HostConfig: hc}
	}
	p, req := build()
	if got := req.HostConfig.CapAdd; len(got) != 1 || got[0] != "CHOWN" {
		t.Fatalf("capabilities %v", got)
	}
	ok(t, h.do(http.MethodPost, p, req))
	for what, mut := range map[string]func(*container.CreateRequest){
		"another capability": func(r *container.CreateRequest) { r.HostConfig.CapAdd = []string{"CHOWN", "DAC_OVERRIDE"} },
		"network":            func(r *container.CreateRequest) { r.HostConfig.NetworkMode = "bridge" },
		"another mount": func(r *container.CreateRequest) {
			m := storagevol.Place{Name: oldVol}.Mount(storagevol.SourceMount, true)
			r.HostConfig.Mounts = append(r.HostConfig.Mounts, m)
		},
		"the whole share": func(r *container.CreateRequest) {
			r.HostConfig.Mounts[0].Source, r.HostConfig.Mounts[0].VolumeOptions = names.StorageVolume(shareID), nil
		},
		"an argument": func(r *container.CreateRequest) { r.Cmd = append(r.Cmd, "x") },
	} {
		t.Run(what, func(t *testing.T) {
			p, req := build()
			mut(&req)
			if w := h.do(http.MethodPost, p, req); w.Code != http.StatusForbidden {
				t.Fatalf("HTTP %d %s", w.Code, w.Body)
			}
		})
	}
	h.fake.lists["/containers/json"] = []any{map[string]any{"Id": strings.Repeat("d", 64)}}
	p, req = build()
	refused(t, h.do(http.MethodPost, p, req), "is used by container")
}
