package guard

import (
	"context"
	"encoding/json"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"testing"

	"github.com/moby/moby/api/types/container"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// FuzzParseRequest: the route parser never panics, and whatever it accepts
// is a clean, allow-listed path with allow-listed query keys.
func FuzzParseRequest(f *testing.F) {
	for _, s := range []string{
		"GET /v1.52/containers/json?all=1", "POST /v1.52/containers/create?name=lr-x", "GET /images/a/b@sha256:x/json",
		"DELETE /v1.52/images/127.0.0.1:5000/x", "POST /exec/" + strings.Repeat("a", 64) + "/start", "GET /v1.52/../info",
		"PUT /containers/x/archive?path=/data", "GET /containers/x/logs?tail=all&tail=1", "POST /v1.99/build",
		"GET /v1.52/containers/" + strings.Repeat("a", 64) + "/changes", "GET /v1.52/containers/" + strings.Repeat("a", 64) + "/top",
		"GET /v1.52/containers/" + strings.Repeat("a", 64) + "/top?ps_args=aux", "GET /containers/x/top?ps_args=-ef&ps_args=",
		"POST /v1.52/volumes/create", "PUT /v1.52/containers/lr-sts-0123456789ab/archive?path=/storage", "GET /v1.52/containers/json?all=1&filters=%7B%7D",
		"GET /v1.52/containers/" + strings.Repeat("a", 64) + "/changes?kind=1",
	} {
		f.Add(s)
	}
	f.Fuzz(func(t *testing.T, s string) {
		m, rest, _ := strings.Cut(s, " ")
		u, err := url.ParseRequestURI(rest)
		if err != nil || len(m) == 0 || len(m) > 10 {
			return
		}
		r := &http.Request{Method: m, URL: u, Header: http.Header{}}
		q, err := parseRequest(r)
		if err != nil {
			return
		}
		if (q.op == opContainerChanges || q.op == opContainerTop) && len(q.query) != 0 {
			t.Fatalf("accepted a query for an inspection route: %q", u.RawQuery)
		}
		p := u.EscapedPath()
		if strings.Contains(p, "..") && q.op != opImageInspect && q.op != opImageRemove {
			t.Fatalf("accepted %q", p)
		}
		if strings.Contains(p, "%") || strings.Contains(p, "//") {
			t.Fatalf("accepted unclean %q", p)
		}
		if q.op == opImageInspect || q.op == opImageRemove {
			if strings.Contains(q.id, "..") || strings.Contains(q.id, "//") {
				t.Fatalf("accepted image ref %q", q.id)
			}
		}
	})
}

// FuzzCheckCreate: arbitrary create bodies never panic the checks, and
// nothing privileged ever passes.
func FuzzCheckCreate(f *testing.F) {
	raw, _ := json.Marshal(workload())
	f.Add("lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8", raw)
	f.Add("lr-system-caddy", []byte(`{"Image":"x","HostConfig":{"NetworkMode":"host","Privileged":true}}`))
	f.Add("lr-x", []byte(`{"HostConfig":{"Binds":["/:/h"]}}`))
	h := newStorageHarness(f)
	disk, _ := json.Marshal(onStorage(diskVol, "no"))
	f.Add("lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8", disk)
	for _, c := range []storagevol.Helper{
		{Storage: diskID, Command: storagevol.Command{Verb: storagevol.VerbProbe}},
		{HostDevice: "/dev/sdb", Command: storagevol.Command{Verb: storagevol.VerbFormat, UUID: diskUUID, Disk: state.StorageDevice{Device: "8:16", SizeBytes: 1 << 20, Serial: "S1"}}},
		{Target: &storagevol.Place{Name: diskVol, Storage: diskID}, Command: storagevol.Command{Verb: storagevol.VerbEmpty}},
		{Target: &storagevol.Place{Name: diskVol, Storage: diskID}, Command: storagevol.Command{Verb: storagevol.VerbWriteAttributes}},
	} {
		c.Image, c.Server = names.StorageToolsImage+"@"+testDigest, testServer
		cfg, hc, err := c.Container()
		if err != nil {
			f.Fatal(err)
		}
		b, _ := json.Marshal(container.CreateRequest{Config: cfg, HostConfig: hc})
		f.Add(c.NewName(), b)
	}
	f.Fuzz(func(t *testing.T, name string, body []byte) {
		err := h.srv.CheckCreate(context.Background(), name, body)
		if err != nil {
			return
		}
		var req container.CreateRequest
		if json.Unmarshal(body, &req) != nil || req.HostConfig == nil {
			t.Fatal("accepted an undecodable body")
		}
		hc := req.HostConfig
		if hc.Privileged || len(hc.Binds) > 0 || hc.PidMode != "" || hc.IpcMode == "host" || hc.UsernsMode != "" || len(hc.DeviceRequests) > 0 {
			t.Fatalf("accepted a privileged container: %s", body)
		}
		// Only the format helper has a device rule and a bind, both of its disk.
		format := req.Labels[names.LabelHelper] == names.HelperStorageFormat
		if len(hc.DeviceCgroupRules) > 0 && (!format || !slices.Equal(hc.DeviceCgroupRules, []string{"b 8:16 rw"})) {
			t.Fatalf("accepted device rules %q", hc.DeviceCgroupRules)
		}
		for _, m := range hc.Mounts {
			if format && len(hc.Mounts) == 1 && m.Type == "bind" && m.Source == "/dev/sdb" && m.Target == storagevol.Device {
				continue
			}
			if m.Type != "volume" {
				t.Fatalf("accepted a %s mount", m.Type)
			}
			// A subpath is the volume's own folder, a whole storage only the
			// probe's and setup's.
			helper := req.Labels[names.LabelHelper]
			if sub := storagevol.Subpath(m); sub != "" && sub != "launchroom/"+m.Source {
				t.Fatalf("accepted subpath %q of %s", sub, m.Source)
			}
			if names.ReStorageVolume.MatchString(m.Source) && helper != names.HelperStorageProbe && helper != names.HelperStorageSetup {
				t.Fatalf("a whole storage in %q", helper)
			}
		}
		for _, d := range hc.Devices {
			if d.PathOnHost != "/dev/net/tun" && (d.PathInContainer != storagevol.Device || d.PathOnHost != "/dev/sdb") {
				t.Fatalf("accepted device %+v", d)
			}
		}
	})
}
