package guard

import (
	"encoding/json"
	"net/http"
	"strings"
	"testing"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func staticReadRequest() container.CreateRequest {
	labels := managed()
	labels[names.LabelHelper] = names.HelperStatic
	hc := policy.BaseHostConfig()
	hc.NetworkMode = "none"
	return container.CreateRequest{
		Config:     &container.Config{Image: "127.0.0.1:5000/apps/svc_01j9z8x7w6v5t4s3r2q1p0n9n2@" + testDigest, Labels: labels, NetworkDisabled: true},
		HostConfig: hc,
	}
}

// TestStaticReadHelper (D149, docs/09 R57): the helper a static site's
// files are read from is an app image with no network, no mounts and no
// start, upload or exec.
func TestStaticReadHelper(t *testing.T) {
	const name = "lr-stat-0123456789ab"
	h := newHarness(t)
	check := func(n string, req container.CreateRequest) error {
		raw, err := json.Marshal(req)
		if err != nil {
			t.Fatal(err)
		}
		return h.srv.CheckCreate(t.Context(), n, raw)
	}
	if err := check(name, staticReadRequest()); err != nil {
		t.Fatalf("static helper refused: %v", err)
	}
	mut := func(f func(*container.CreateRequest)) container.CreateRequest {
		r := staticReadRequest()
		f(&r)
		return r
	}
	for what, req := range map[string]container.CreateRequest{
		"mirror image": mut(func(r *container.CreateRequest) { r.Image = "127.0.0.1:5000/mirror/caddy@" + testDigest }),
		"tag":          mut(func(r *container.CreateRequest) { r.Image = "127.0.0.1:5000/apps/svc:latest" }),
		"network":      mut(func(r *container.CreateRequest) { r.HostConfig.NetworkMode = "lr-e_abc"; r.NetworkDisabled = false }),
		"mount": mut(func(r *container.CreateRequest) {
			r.HostConfig.Mounts = []mount.Mount{{Type: mount.TypeVolume, Source: names.StaticVolume, Target: "/static"}}
		}),
		"env":     mut(func(r *container.CreateRequest) { r.Env = []string{"A=b"} }),
		"cap add": mut(func(r *container.CreateRequest) { r.HostConfig.CapAdd = []string{"NET_ADMIN"} }),
	} {
		if err := check(name, req); err == nil {
			t.Errorf("%s: passed", what)
		}
	}
	if err := check("lr-vol-0123456789ab", staticReadRequest()); err == nil {
		t.Error("static helper under another name passed")
	}

	labels := managed()
	labels[names.LabelHelper] = names.HelperStatic
	h.fake.addContainer(strings.Repeat("4", 64), name, labels)
	refused(t, h.do(http.MethodPost, "/v1.52/containers/"+name+"/start", nil), "never started")
	refused(t, h.do(http.MethodPut, "/v1.52/containers/"+name+"/archive?path=/app", tarOf(t, "x").Bytes()), "no uploads")
	ok(t, h.do(http.MethodGet, "/v1.52/containers/"+name+"/archive?path=/app/dist", nil))
}

// TestCaddyStaticVolume (D149): Caddy may mount the static volume read-only
// when only the managed label is on it (the install's compose file creates
// it); an unmanaged volume of that name is refused, and so is the static
// volume in any other container.
func TestCaddyStaticVolume(t *testing.T) {
	marshal := func(cc *docker.ContainerCreate) []byte {
		b, _ := json.Marshal(container.CreateRequest{Config: cc.Config, HostConfig: cc.HostConfig, NetworkingConfig: cc.Networking})
		return b
	}
	spec := func() *docker.ContainerCreate {
		cc := caddy.ContainerSpec(testServer, state.ImageRef("docker.io/library/caddy@"+testDigest), "")
		caddy.WithStaticMount(cc)
		return cc
	}
	h := newHarness(t)
	h.fake.addVolume(names.StaticVolume, map[string]string{names.LabelManaged: "true", "com.docker.compose.project": "launchroom"})
	if err := h.srv.CheckCreate(t.Context(), names.CaddyContainer, marshal(spec())); err != nil {
		t.Fatalf("caddy with the compose-made static volume: %v", err)
	}
	h2 := newHarness(t)
	h2.fake.addVolume(names.StaticVolume, map[string]string{"com.docker.compose.project": "other"})
	if err := h2.srv.CheckCreate(t.Context(), names.CaddyContainer, marshal(spec())); err == nil {
		t.Fatal("caddy with an unmanaged lr-system-static passed")
	}
	h3 := newHarness(t)
	h3.fake.addVolume("lr-system-other", map[string]string{names.LabelManaged: "true"})
	cc := spec()
	cc.HostConfig.Mounts[len(cc.HostConfig.Mounts)-1].Source = "lr-system-other"
	if err := h3.srv.CheckCreate(t.Context(), names.CaddyContainer, marshal(cc)); err == nil {
		t.Fatal("caddy with another managed volume passed")
	}
	wl := workload()
	wl.HostConfig.Mounts = []mount.Mount{{Type: mount.TypeVolume, Source: names.StaticVolume, Target: "/static"}}
	raw, _ := json.Marshal(wl)
	if err := h.srv.CheckCreate(t.Context(), "lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8", raw); err == nil {
		t.Fatal("a workload mounting the static volume passed")
	}
}
