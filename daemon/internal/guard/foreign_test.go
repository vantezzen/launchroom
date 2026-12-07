package guard

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
)

var foreignNow = time.Date(2026, 12, 7, 10, 0, 0, 0, time.UTC)

// foreignHarness is a guard with the host switch on until a week after
// foreignNow, and a clock the test can move.
func foreignHarness(t testing.TB, until time.Time) (*harness, *time.Time) {
	t.Helper()
	now := foreignNow
	h := newHarness(t, func(o *Options) {
		o.HostInspection = guardapi.HostInspectionStatus{Read: true, Until: until}
		o.Now = func() time.Time { return now }
	})
	return h, &now
}

func (h *harness) foreign(method, target string) *httptest.ResponseRecorder {
	h.t.Helper()
	r := httptest.NewRequestWithContext(context.Background(), method, "http://docker"+target, nil)
	r.Header.Set(guardapi.ScopeHeader, guardapi.ScopeForeign)
	w := httptest.NewRecorder()
	h.h.ServeHTTP(w, r)
	return w
}

func golden(t *testing.T, name string) map[string]any {
	t.Helper()
	raw, err := os.ReadFile("testdata/" + name)
	if err != nil {
		t.Fatal(err)
	}
	var v map[string]any
	if err := json.Unmarshal(raw, &v); err != nil {
		t.Fatal(err)
	}
	return v
}

const foreignID = "4f1c1a2b3c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f708192a3b4c5d6e7"

func TestForeignReadsNeedTheHostSwitch(t *testing.T) {
	c := golden(t, "container-inspect.json")
	c["Id"] = foreignID

	off := newHarness(t)
	off.fake.containers[foreignID] = c
	refused(t, off.foreign(http.MethodGet, "/v1.52/containers/"+foreignID+"/json"), guardapi.HostInspectionOffMarker)
	var st guardapi.Status
	_ = json.Unmarshal(off.do(http.MethodGet, StatusPath, nil).Body.Bytes(), &st)
	if st.HostInspection.Read {
		t.Fatalf("status reports the switch on: %+v", st)
	}

	h, now := foreignHarness(t, foreignNow.Add(7*24*time.Hour))
	h.fake.containers[foreignID] = c
	ok(t, h.foreign(http.MethodGet, "/v1.52/containers/"+foreignID+"/json"))
	_ = json.Unmarshal(h.do(http.MethodGet, StatusPath, nil).Body.Bytes(), &st)
	if !st.HostInspection.Read || !st.HostInspection.Until.Equal(foreignNow.Add(7*24*time.Hour)) {
		t.Fatalf("status: %+v", st.HostInspection)
	}

	// The guard reads its own clock: after the expiry everything is refused
	// again, and the status no longer reports the switch.
	*now = foreignNow.Add(7 * 24 * time.Hour)
	before := h.fake.count()
	refused(t, h.foreign(http.MethodGet, "/v1.52/containers/"+foreignID+"/json"), guardapi.HostInspectionOffMarker)
	refused(t, h.foreign(http.MethodGet, "/v1.52/containers/json?all=1"), guardapi.HostInspectionOffMarker)
	if h.fake.count() != before {
		t.Fatal("an expired switch still reached Docker")
	}
	st = guardapi.Status{}
	_ = json.Unmarshal(h.do(http.MethodGet, StatusPath, nil).Body.Bytes(), &st)
	if st.HostInspection.Read {
		t.Fatalf("status reports an expired switch: %+v", st.HostInspection)
	}
}

// Under the foreign scope only five GET calls exist; everything else is
// refused before anything reaches Docker, whatever the normal route table
// allows.
func TestForeignAllowListRefusesEverythingElse(t *testing.T) {
	h, _ := foreignHarness(t, foreignNow.Add(time.Hour))
	h.fake.addContainer(foreignID, "shop-web-1", map[string]string{"com.docker.compose.project": "shop"})
	id := foreignID
	paths := []string{
		"/containers/json", "/containers/create", "/containers/" + id + "/json", "/containers/" + id + "/start",
		"/containers/" + id + "/stop", "/containers/" + id + "/restart", "/containers/" + id + "/kill", "/containers/" + id,
		"/containers/" + id + "/logs?stdout=1", "/containers/" + id + "/stats", "/containers/" + id + "/top",
		"/containers/" + id + "/changes", "/containers/" + id + "/archive?path=/", "/containers/" + id + "/exec",
		"/containers/" + id + "/attach", "/containers/" + id + "/export", "/exec/" + strings.Repeat("e", 64) + "/start",
		"/volumes", "/volumes/shop_db", "/volumes/create", "/networks", "/networks/shop_default", "/networks/create",
		"/networks/shop_default/connect", "/images/busybox/json", "/images/create?fromImage=x", "/info", "/version",
		"/system/df", "/_ping", "/swarm", "/services", "/tasks", "/secrets", "/configs", "/plugins", "/build",
	}
	// GET /volumes/create and /networks/create are inspections of objects
	// named "create".
	allowed := []string{"/containers/json", "/containers/" + id + "/json", "/volumes", "/volumes/shop_db", "/networks/shop_default", "/volumes/create", "/networks/create"}
	before := h.fake.count()
	for _, p := range paths {
		for _, m := range []string{http.MethodPost, http.MethodPut, http.MethodDelete, http.MethodHead, http.MethodPatch, http.MethodOptions} {
			w := h.foreign(m, "/v1.52"+p)
			if w.Code != http.StatusForbidden {
				t.Errorf("%s %s under the foreign scope: HTTP %d", m, p, w.Code)
			}
		}
		if slices.Contains(allowed, p) {
			continue
		}
		if w := h.foreign(http.MethodGet, "/v1.52"+p); w.Code != http.StatusForbidden {
			t.Errorf("GET %s under the foreign scope: HTTP %d", p, w.Code)
		}
	}
	if h.fake.count() != before {
		t.Fatalf("%d refused foreign requests reached Docker", h.fake.count()-before)
	}

	// Queries beyond the foreign allow-list.
	for _, target := range []string{
		"/containers/json?size=1", "/containers/json?limit=5", `/containers/json?filters={"id":{"x":true}}`,
		`/containers/json?filters={"label":{"a":true}}x`, "/containers/" + id + "/json?size=1",
		`/volumes?filters={"driver":{"local":true}}`, "/networks/shop_default?verbose=false",
	} {
		refused(t, h.foreign(http.MethodGet, "/v1.52"+target), "")
	}

	// The scope header must say exactly "foreign", once.
	r := httptest.NewRequestWithContext(context.Background(), http.MethodGet, "http://docker/v1.52/containers/json", nil)
	r.Header.Set(guardapi.ScopeHeader, "Foreign")
	w := httptest.NewRecorder()
	h.h.ServeHTTP(w, r)
	refused(t, w, guardapi.ScopeHeader)
	r = httptest.NewRequestWithContext(context.Background(), http.MethodGet, "http://docker/v1.52/containers/json", nil)
	r.Header.Add(guardapi.ScopeHeader, guardapi.ScopeForeign)
	r.Header.Add(guardapi.ScopeHeader, guardapi.ScopeForeign)
	w = httptest.NewRecorder()
	h.h.ServeHTTP(w, r)
	refused(t, w, guardapi.ScopeHeader)

	// Without the header, foreign objects stay invisible as before.
	refused(t, h.do(http.MethodGet, "/v1.52/containers/"+id+"/json", nil), NotManagedMarker)
}

// keys collects every key path of a JSON value ("Config.Env", "Mounts[].Source").
func keys(prefix string, v any, out map[string]bool) {
	switch x := v.(type) {
	case map[string]any:
		for k, e := range x {
			p := k
			if prefix != "" {
				p = prefix + "." + k
			}
			out[p] = true
			keys(p, e, out)
		}
	case []any:
		for _, e := range x {
			keys(prefix+"[]", e, out)
		}
	}
}

func TestForeignContainerProjection(t *testing.T) {
	h, _ := foreignHarness(t, foreignNow.Add(time.Hour))
	c := golden(t, "container-inspect.json")
	c["Id"] = foreignID
	h.fake.containers[foreignID] = c
	w := h.foreign(http.MethodGet, "/v1.52/containers/"+foreignID+"/json")
	ok(t, w)
	var got map[string]any
	if err := json.Unmarshal(w.Body.Bytes(), &got); err != nil {
		t.Fatal(err)
	}
	seen := map[string]bool{}
	keys("", got, seen)
	allowed := []string{
		"Id", "Name", "Created", "Image", "State", "State.Status", "State.Running", "State.StartedAt", "State.FinishedAt", "State.ExitCode",
		"Config", "Config.Image", "Config.Env", "Config.Cmd", "Config.Entrypoint", "Config.WorkingDir", "Config.User", "Config.ExposedPorts",
		"Config.Healthcheck", "Config.Healthcheck.Interval", "Config.Healthcheck.Timeout", "Config.Healthcheck.StartPeriod",
		"Config.Healthcheck.Retries", "Config.Healthcheck.Disabled", "Config.Labels", "Config.StopSignal", "Config.StopTimeout",
		"HostConfig", "HostConfig.NetworkMode", "HostConfig.PortBindings", "HostConfig.RestartPolicy", "HostConfig.RestartPolicy.Name",
		"HostConfig.RestartPolicy.MaximumRetryCount", "HostConfig.Privileged", "HostConfig.CapAdd", "HostConfig.ReadonlyRootfs",
		"HostConfig.Memory", "HostConfig.NanoCpus", "HostConfig.ShmSize", "HostConfig.Tmpfs", "HostConfig.PidMode", "HostConfig.IpcMode",
		"HostConfig.ExtraHosts", "HostConfig.Devices", "Mounts", "Mounts[].Type", "Mounts[].Name", "Mounts[].Source", "Mounts[].Destination",
		"Mounts[].RW", "Networks", "Networks.bridge", "Networks.bridge.NetworkID", "Networks.bridge.IPAddress",
		"Networks.bridge.Aliases", "Networks.bridge.DNSNames",
	}
	for k := range seen {
		// Free-form maps: label keys, exposed ports and port bindings.
		if strings.HasPrefix(k, "Config.Labels.") || strings.HasPrefix(k, "Config.ExposedPorts.") || strings.HasPrefix(k, "HostConfig.PortBindings.") {
			continue
		}
		if !slices.Contains(allowed, k) {
			t.Errorf("projection carries %q", k)
		}
	}
	body := w.Body.String()
	for _, never := range []string{
		"ResolvConfPath", "HostsPath", "LogPath", "GraphDriver", "AppArmorProfile", "ProcessLabel", "LogConfig", "max-size",
		"/dev/xnull", "Binds", "Authorization", "Bearer tok", "size=64m", "1.1.1.1", "SecurityOpt",
	} {
		if strings.Contains(body, never) {
			t.Errorf("projection contains %q", never)
		}
	}
	var pc guardapi.ForeignContainer
	if err := json.Unmarshal(w.Body.Bytes(), &pc); err != nil {
		t.Fatal(err)
	}
	if pc.HostConfig.Devices != 1 || !pc.HostConfig.Privileged || !slices.Equal(pc.HostConfig.Tmpfs, []string{"/run"}) ||
		pc.HostConfig.Memory != 256<<20 || pc.Config.Healthcheck == nil || len(pc.Config.Env) < 2 {
		t.Fatalf("projection lost allowed fields: %+v", pc)
	}
	var bind, vol bool
	for _, m := range pc.Mounts {
		switch m.Type {
		case "bind":
			bind = m.Source == "/tmp" && m.Destination == "/hostdir" && !m.RW
		case "volume":
			vol = m.Name == "launchroom-dev-p3b1-bindvol" && m.Source == ""
		}
	}
	if !bind || !vol {
		t.Fatalf("mounts: %+v", pc.Mounts)
	}
}

func TestForeignRefusesLaunchroomAndInstallObjects(t *testing.T) {
	h, _ := foreignHarness(t, foreignNow.Add(time.Hour))
	h.srv.installProject = "lr-custom"
	mk := func(id string, labels map[string]string) {
		c := golden(t, "container-inspect.json")
		c["Id"] = id
		c["Config"].(map[string]any)["Labels"] = labels
		h.fake.containers[id] = c
	}
	cases := map[string]map[string]string{
		strings.Repeat("1", 64): managed(),
		strings.Repeat("2", 64): {"com.docker.compose.project": "launchroom", "com.docker.compose.service": "postgres"},
		strings.Repeat("3", 64): {"com.docker.compose.project": "launchroomd"},
		strings.Repeat("4", 64): {"com.docker.compose.project": "lr-custom"},
		strings.Repeat("5", 64): {"launchroom.role": "doctor"},
	}
	var rows []map[string]any
	for id, labels := range cases {
		mk(id, labels)
		refused(t, h.foreign(http.MethodGet, "/v1.52/containers/"+id+"/json"), "belongs to launchroom")
		rows = append(rows, map[string]any{"Id": id, "Names": []string{"/x"}, "Labels": labels})
	}
	rows = append(rows, map[string]any{"Id": foreignID, "Names": []string{"/shop-web-1"}, "Labels": map[string]string{"com.docker.compose.project": "shop"},
		"Mounts":     []map[string]any{{"Type": "bind", "Source": "/srv/shop", "Destination": "/app", "RW": true, "Propagation": "rprivate", "Mode": ""}},
		"HostConfig": map[string]any{"NetworkMode": "shop_default"}, "SizeRw": 12})
	h.fake.lists["/containers/json"] = rows
	w := h.foreign(http.MethodGet, `/v1.52/containers/json?all=1&filters={"status":{"running":true}}`)
	ok(t, w)
	var list []guardapi.ForeignContainerSummary
	if err := json.Unmarshal(w.Body.Bytes(), &list); err != nil {
		t.Fatal(err)
	}
	if len(list) != 1 || list[0].ID != foreignID || list[0].Mounts[0].Source != "/srv/shop" {
		t.Fatalf("list: %+v", list)
	}
	for _, never := range []string{"HostConfig", "SizeRw", "Propagation"} {
		if strings.Contains(w.Body.String(), never) {
			t.Errorf("list row carries %s", never)
		}
	}
	r, _ := h.fake.last()
	if r == nil || r.URL.Query().Get("filters") != `{"status":{"running":true}}` || r.URL.Query().Get("all") != "1" {
		t.Fatalf("forwarded list query: %v", r)
	}

	// Volumes: launchroom's and the install's are left out; driver options
	// become one flag and never cross.
	vols := []map[string]any{
		{"Name": "lr-v_data", "Driver": "local", "Labels": managed()},
		{"Name": "launchroom_postgres", "Driver": "local", "Labels": map[string]string{"com.docker.compose.project": "launchroom"}},
		{"Name": "shop_db-data", "Driver": "local", "Labels": map[string]string{"com.docker.compose.project": "shop"}, "Mountpoint": "/var/lib/docker/volumes/shop_db-data/_data"},
		golden(t, "volume-inspect.json"),
	}
	h.fake.lists["/volumes"] = map[string]any{"Volumes": vols, "Warnings": []string{}}
	w = h.foreign(http.MethodGet, "/v1.52/volumes")
	ok(t, w)
	var vl guardapi.ForeignVolumeList
	_ = json.Unmarshal(w.Body.Bytes(), &vl)
	if len(vl.Volumes) != 2 || vl.Volumes[0].Name != "shop_db-data" || vl.Volumes[0].BindsHostPath || !vl.Volumes[1].BindsHostPath {
		t.Fatalf("volumes: %+v", vl.Volumes)
	}
	for _, never := range []string{"Mountpoint", "/var/lib/docker", "device", "Options"} {
		if strings.Contains(w.Body.String(), never) {
			t.Errorf("volume list carries %q", never)
		}
	}
	h.fake.addVolume("lr-v_mine", managed())
	refused(t, h.foreign(http.MethodGet, "/v1.52/volumes/lr-v_mine"), "belongs to launchroom")
	h.fake.volumes["launchroom-dev-p3b1-bindvol"] = golden(t, "volume-inspect.json")
	w = h.foreign(http.MethodGet, "/v1.52/volumes/launchroom-dev-p3b1-bindvol")
	ok(t, w)
	if strings.Contains(w.Body.String(), "device") || !strings.Contains(w.Body.String(), `"BindsHostPath":true`) {
		t.Fatalf("volume: %s", w.Body.String())
	}

	// Networks: launchroom's are refused; a foreign one lists subnets and members.
	refused(t, h.foreign(http.MethodGet, "/v1.52/networks/lr-e_abc"), "belongs to launchroom")
	h.fake.networks["shop_default"] = map[string]any{
		"Id": strings.Repeat("c", 64), "Name": "shop_default", "Driver": "bridge", "Scope": "local",
		"IPAM":       map[string]any{"Driver": "default", "Options": map[string]string{"x": "y"}, "Config": []map[string]any{{"Subnet": "172.20.0.0/16", "Gateway": "172.20.0.1"}}},
		"Options":    map[string]string{"com.docker.network.bridge.name": "br-shop"},
		"Containers": map[string]any{foreignID: map[string]any{"Name": "shop-web-1", "EndpointID": "e", "MacAddress": "02:42", "IPv4Address": "172.20.0.2/16"}},
		"Labels":     map[string]string{"com.docker.compose.project": "shop"},
	}
	w = h.foreign(http.MethodGet, "/v1.52/networks/shop_default")
	ok(t, w)
	var n guardapi.ForeignNetwork
	_ = json.Unmarshal(w.Body.Bytes(), &n)
	if !slices.Equal(n.Subnets, []string{"172.20.0.0/16"}) || n.Containers[foreignID].IPv4Address != "172.20.0.2/16" {
		t.Fatalf("network: %+v", n)
	}
	for _, never := range []string{"MacAddress", "EndpointID", "br-shop", "Gateway"} {
		if strings.Contains(w.Body.String(), never) {
			t.Errorf("network carries %q", never)
		}
	}
}
