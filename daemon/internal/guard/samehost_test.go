package guard

import (
	"encoding/json"
	"net/http"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/api/types/network"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// TestImportThrowawayJoinsTheRelayNetwork (D142): an import throwaway may
// join lr-system-import beside its environment network; nothing else may
// join it, and the throwaway may not run on it alone.
func TestImportThrowawayJoinsTheRelayNetwork(t *testing.T) {
	h := newHarness(t)
	h.fake.addNetwork(names.ImportNetwork, managed())
	cc, err := backup.ImportContainer(testServer, state.ImageRef("127.0.0.1:5000/mirror/postgres@"+testDigest), "lr-e_abc", names.ImportNetwork, state.Resources{CPUs: 1, MemoryMB: 1024, Pids: 512}, 3600, policy.DefaultConfig())
	if err != nil {
		t.Fatal(err)
	}
	check := func(cc container.CreateRequest) error {
		raw, err := json.Marshal(cc)
		if err != nil {
			t.Fatal(err)
		}
		return h.srv.CheckCreate(t.Context(), "lr-import-0123456789ab", raw)
	}
	req := container.CreateRequest{Config: cc.Config, HostConfig: cc.HostConfig, NetworkingConfig: cc.Networking}
	if err := check(req); err != nil {
		t.Fatalf("import throwaway with the relay network refused: %v", err)
	}
	if ep := cc.Networking.EndpointsConfig["lr-e_abc"]; ep == nil || ep.GwPriority < 1 {
		t.Fatalf("the environment network isn't the default gateway: %+v", cc.Networking.EndpointsConfig)
	}

	// A workload is no import throwaway.
	wl := workload()
	wl.NetworkingConfig.EndpointsConfig[names.ImportNetwork] = &network.EndpointSettings{}
	raw, _ := json.Marshal(wl)
	if err := h.srv.CheckCreate(t.Context(), "lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8", raw); err == nil || !strings.Contains(err.Error(), "only import throwaways") {
		t.Fatalf("workload on the relay network: %v", err)
	}
	// A throwaway on the relay network alone.
	alone := req
	hc := *cc.HostConfig
	hc.NetworkMode = names.ImportNetwork
	alone.HostConfig = &hc
	if err := check(alone); err == nil {
		t.Fatal("throwaway with the relay network as its network mode passed")
	}
	// Other system networks stay closed to it.
	other := req
	other.NetworkingConfig = &network.NetworkingConfig{EndpointsConfig: map[string]*network.EndpointSettings{"lr-e_abc": {}, names.ImportNetwork: {}, "lr-system-build": {}}}
	if err := check(other); err == nil || !strings.Contains(err.Error(), "system network") {
		t.Fatalf("throwaway on the build network: %v", err)
	}
	// An unmanaged network of that name is not the relay's.
	h2 := newHarness(t)
	h2.fake.addNetwork(names.ImportNetwork, nil)
	raw, _ = json.Marshal(req)
	if err := h2.srv.CheckCreate(t.Context(), "lr-import-0123456789ab", raw); err == nil {
		t.Fatal("throwaway on an unmanaged lr-system-import passed")
	}
}

func foreignReadRequest(volume string) container.CreateRequest {
	labels := managed()
	labels[names.LabelHelper] = names.HelperForeignRead
	hc := policy.BaseHostConfig()
	hc.NetworkMode = "none"
	hc.Mounts = []mount.Mount{{Type: mount.TypeVolume, Source: volume, Target: names.HelperMount, ReadOnly: true}}
	return container.CreateRequest{
		Config:     &container.Config{Image: names.VolumeHelperImage, Labels: labels, Cmd: []string{"/launchroom-volume-helper"}, NetworkDisabled: true},
		HostConfig: hc,
	}
}

// TestForeignReadHelper (D142, docs/09 R54): the helper of a same-host
// volume copy mounts one foreign volume read-only, never starts, takes no
// upload or exec, and exists only while the switch allows volume reads.
func TestForeignReadHelper(t *testing.T) {
	const name = "lr-xvol-0123456789ab"
	until := foreignNow.Add(24 * time.Hour)
	h := newHarness(t, func(o *Options) {
		o.HostInspection = guardapi.HostInspectionStatus{Read: true, Volumes: true, Until: until}
		o.Now = func() time.Time { return foreignNow }
	})
	h.fake.addVolume("shop_db-data", map[string]string{"com.docker.compose.project": "shop"})
	h.fake.addVolume("launchroom_postgres", map[string]string{"com.docker.compose.project": "launchroom"})
	h.fake.volumes["bound"] = map[string]any{"Name": "bound", "Driver": "local", "Options": map[string]string{"o": "bind", "device": "/"}}
	h.fake.volumes["nfs"] = map[string]any{"Name": "nfs", "Driver": "nfs"}
	h.fake.addVolume("tagged", map[string]string{"launchroom.volume": "vol_x"})
	check := func(srv *Server, req container.CreateRequest) error {
		raw, err := json.Marshal(req)
		if err != nil {
			t.Fatal(err)
		}
		return srv.CheckCreate(t.Context(), name, raw)
	}
	if err := check(h.srv, foreignReadRequest("shop_db-data")); err != nil {
		t.Fatalf("foreign-read helper refused: %v", err)
	}
	for vol, want := range map[string]string{
		"launchroom_postgres": "belongs to launchroom", "bound": "driver options", "nfs": "another driver",
		"tagged": "belongs to launchroom", "lr-v_data": "not another platform's", "missing": "no such",
	} {
		if err := check(h.srv, foreignReadRequest(vol)); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("volume %s: %v (want %q)", vol, err, want)
		}
	}
	mut := func(f func(*container.CreateRequest)) container.CreateRequest {
		r := foreignReadRequest("shop_db-data")
		f(&r)
		return r
	}
	for what, req := range map[string]container.CreateRequest{
		"writable": mut(func(r *container.CreateRequest) { r.HostConfig.Mounts[0].ReadOnly = false }),
		"network":  mut(func(r *container.CreateRequest) { r.HostConfig.NetworkMode = "lr-e_abc"; r.NetworkDisabled = false }),
		"two mounts": mut(func(r *container.CreateRequest) {
			r.HostConfig.Mounts = append(r.HostConfig.Mounts, r.HostConfig.Mounts[0])
		}),
		"bind":  mut(func(r *container.CreateRequest) { r.HostConfig.Mounts[0].Type = mount.TypeBind }),
		"image": mut(func(r *container.CreateRequest) { r.Image = "busybox" }),
		"env":   mut(func(r *container.CreateRequest) { r.Env = []string{"A=b"} }),
		"subpath": mut(func(r *container.CreateRequest) {
			r.HostConfig.Mounts[0].VolumeOptions = &mount.VolumeOptions{Subpath: "x"}
		}),
	} {
		if err := check(h.srv, req); err == nil {
			t.Errorf("%s: passed", what)
		}
	}
	// The name must be generated.
	raw, _ := json.Marshal(foreignReadRequest("shop_db-data"))
	if err := h.srv.CheckCreate(t.Context(), "lr-vol-0123456789ab", raw); err == nil {
		t.Error("foreign-read helper with a volume helper's name passed")
	}

	// Without the volumes part of the switch, or after the expiry: refused.
	for _, sw := range []guardapi.HostInspectionStatus{{Read: true, Until: until}, {Read: true, Volumes: true, Until: foreignNow}} {
		off := newHarness(t, func(o *Options) {
			o.HostInspection = sw
			o.Now = func() time.Time { return foreignNow }
		})
		off.fake.addVolume("shop_db-data", map[string]string{"com.docker.compose.project": "shop"})
		if err := check(off.srv, foreignReadRequest("shop_db-data")); err == nil || !strings.Contains(err.Error(), "LR_HOST_INSPECTION") {
			t.Errorf("switch %+v: %v", sw, err)
		}
	}

	// Never started, no upload, no exec; reading its archive is allowed.
	labels := managed()
	labels[names.LabelHelper] = names.HelperForeignRead
	h.fake.addContainer(strings.Repeat("3", 64), name, labels)
	refused(t, h.do(http.MethodPost, "/v1.52/containers/"+name+"/start", nil), "never started")
	refused(t, h.do(http.MethodPut, "/v1.52/containers/"+name+"/archive?path=/data", tarOf(t, "x").Bytes()), "no uploads")
	refused(t, h.do(http.MethodPost, "/v1.52/containers/"+name+"/exec", map[string]any{"Cmd": []string{"cat", "/data/x"}}), "no exec")
	ok(t, h.do(http.MethodGet, "/v1.52/containers/"+name+"/archive?path=/data", nil))
}
