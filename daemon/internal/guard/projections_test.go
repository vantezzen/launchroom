package guard

import (
	"encoding/json"
	"net/http"
	"strings"
	"testing"
	"time"
)

// foreignDF is a disk usage answer with another platform's objects in it.
func foreignDF() map[string]any {
	return map[string]any{
		"ImageUsage": map[string]any{"TotalCount": 2, "TotalSize": 300, "Items": []map[string]any{
			{"Id": "sha256:" + strings.Repeat("a", 64), "RepoTags": []string{"redis:7"}, "Size": 100, "Containers": 1, "Labels": map[string]string{"secret": "image-label"}},
		}},
		"ContainerUsage": map[string]any{"TotalCount": 1, "TotalSize": 50, "Items": []map[string]any{
			{"Id": strings.Repeat("c", 64), "Names": []string{"/coolify-redis"}, "Command": "redis-server --requirepass hunter2",
				"Labels": map[string]string{"coolify.secret": "x"}, "Mounts": []map[string]any{{"Source": "/srv/secret"}}, "State": "running", "SizeRw": 50},
		}},
		"VolumeUsage": map[string]any{"TotalCount": 2, "Items": []map[string]any{
			{"Name": "lr-v_data", "Labels": managed(), "Mountpoint": "/var/lib/docker/volumes/lr-v_data/_data", "UsageData": map[string]any{"Size": 4096, "RefCount": 1}},
			{"Name": "coolify-db", "Labels": map[string]string{"coolify.secret": "x"}, "Mountpoint": "/var/lib/docker/volumes/coolify-db/_data", "UsageData": map[string]any{"Size": 8192, "RefCount": 1}},
		}},
		"BuildCacheUsage": map[string]any{"TotalCount": 1, "Items": []map[string]any{{"ID": "x", "Description": "RUN echo $TOKEN", "Size": 10}}},
		// The pre-1.52 form of the same lists.
		"Containers": []map[string]any{{"Command": "redis-server --requirepass hunter2", "State": "running", "SizeRw": 50}},
		"Volumes":    []map[string]any{{"Name": "coolify-db", "Labels": map[string]string{"coolify.secret": "x"}, "UsageData": map[string]any{"Size": 8192}}},
		"BuildCache": []map[string]any{{"Description": "RUN echo $TOKEN", "Size": 10}},
	}
}

func TestDiskUsageIsAProjection(t *testing.T) {
	h := newHarness(t)
	h.fake.lists["/system/df"] = foreignDF()
	w := h.do(http.MethodGet, "/v1.52/system/df?type=container&type=volume&type=image&type=build-cache&verbose=1", nil)
	ok(t, w)
	body := w.Body.String()
	for _, leak := range []string{"hunter2", "coolify", "/srv/secret", "Mountpoint", "image-label", "$TOKEN", "Names"} {
		if strings.Contains(body, leak) {
			t.Errorf("disk usage leaks %q: %s", leak, body)
		}
	}
	var du diskUsage
	if err := json.Unmarshal(w.Body.Bytes(), &du); err != nil {
		t.Fatal(err)
	}
	if du.ImageUsage == nil || len(du.ImageUsage.Items) != 1 || du.ImageUsage.Items[0].RepoTags[0] != "redis:7" || du.ImageUsage.TotalSize != 300 {
		t.Errorf("images: %+v", du.ImageUsage)
	}
	if du.ContainerUsage == nil || du.ContainerUsage.TotalSize != 50 || du.ContainerUsage.Items[0].SizeRw != 50 || du.ContainerUsage.Items[0].State != "running" {
		t.Errorf("containers: %+v", du.ContainerUsage)
	}
	if du.VolumeUsage == nil || len(du.VolumeUsage.Items) != 1 || du.VolumeUsage.Items[0].Name != "lr-v_data" || du.VolumeUsage.Items[0].UsageData.Size != 4096 {
		t.Errorf("volumes: %+v", du.VolumeUsage)
	}
	if len(du.Volumes) != 0 {
		t.Errorf("legacy volumes: %+v", du.Volumes)
	}

	// With host inspection on, other volumes' names and sizes are there
	// (a same-host copy sizes them), still without their labels.
	on, _ := foreignHarness(t, foreignNow.Add(7*24*time.Hour))
	on.fake.lists["/system/df"] = foreignDF()
	w = on.do(http.MethodGet, "/v1.52/system/df?type=volume", nil)
	ok(t, w)
	if body := w.Body.String(); !strings.Contains(body, `"coolify-db"`) || strings.Contains(body, "coolify.secret") || strings.Contains(body, "hunter2") {
		t.Errorf("disk usage with host inspection: %s", body)
	}
}

func TestImageInspectOfForeignImages(t *testing.T) {
	h := newHarness(t)
	full := func(refs ...string) map[string]any {
		return map[string]any{"Id": "sha256:" + strings.Repeat("d", 64), "RepoTags": refs, "Os": "linux", "Architecture": "amd64",
			"Config": map[string]any{"Env": []string{"DATABASE_URL=postgres://u:hunter2@db/x"}, "User": "app"}}
	}
	h.fake.lists["/images/ghcr.io/other/app:1/json"] = full("ghcr.io/other/app:1")
	w := h.do(http.MethodGet, "/v1.52/images/ghcr.io/other/app:1/json", nil)
	ok(t, w)
	if body := w.Body.String(); strings.Contains(body, "hunter2") || strings.Contains(body, "Config") || !strings.Contains(body, "ghcr.io/other/app:1") || !strings.Contains(body, "amd64") {
		t.Errorf("foreign image inspect: %s", body)
	}
	// By id: the references decide.
	id := "sha256:" + strings.Repeat("d", 64)
	h.fake.lists["/images/"+id+"/json"] = full("ghcr.io/other/app:1")
	if body := h.do(http.MethodGet, "/v1.52/images/"+id+"/json", nil).Body.String(); strings.Contains(body, "hunter2") {
		t.Errorf("foreign image by id: %s", body)
	}
	h.fake.lists["/images/"+id+"/json"] = full("127.0.0.1:5000/apps/svc:dpl", "ghcr.io/other/app:1")
	if body := h.do(http.MethodGet, "/v1.52/images/"+id+"/json", nil).Body.String(); !strings.Contains(body, "hunter2") {
		t.Errorf("launchroom image by id lost its config: %s", body)
	}
	// launchroom's own images come back whole.
	ref := "127.0.0.1:5000/apps/svc@" + testDigest
	h.fake.lists["/images/"+ref+"/json"] = full()
	if body := h.do(http.MethodGet, "/v1.52/images/"+ref+"/json", nil).Body.String(); !strings.Contains(body, `"User":"app"`) {
		t.Errorf("own image: %s", body)
	}
	pinned := "docker.io/library/caddy@" + testDigest
	h.fake.lists["/images/"+pinned+"/json"] = full()
	if body := h.do(http.MethodGet, "/v1.52/images/"+pinned+"/json", nil).Body.String(); !strings.Contains(body, `"User":"app"`) {
		t.Errorf("pinned system image: %s", body)
	}
	// Host inspection on: imports read a foreign image's defaults.
	on, _ := foreignHarness(t, foreignNow.Add(7*24*time.Hour))
	on.fake.lists["/images/ghcr.io/other/app:1/json"] = full("ghcr.io/other/app:1")
	if body := on.do(http.MethodGet, "/v1.52/images/ghcr.io/other/app:1/json", nil).Body.String(); !strings.Contains(body, "hunter2") {
		t.Errorf("foreign image with host inspection on: %s", body)
	}
}
