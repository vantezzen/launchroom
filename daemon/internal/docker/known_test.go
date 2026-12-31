package docker

import (
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"

	"github.com/moby/moby/api/types/container"
)

// listServer is a Docker with containers "a" (workload) and "b" (system).
type listServer struct {
	mu     sync.Mutex
	labels map[string]string // id → labels JSON
	mounts string
	lists  int
	infos  int
}

func (l *listServer) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	l.mu.Lock()
	defer l.mu.Unlock()
	w.Header().Set("Content-Type", "application/json")
	p := r.URL.Path
	id := strings.TrimSuffix(p[strings.LastIndex(strings.TrimSuffix(p, "/json"), "/")+1:], "/json")
	switch {
	case strings.HasSuffix(p, "/_ping"):
		w.Header().Set("Api-Version", "1.51")
	case strings.HasSuffix(p, "/info"):
		l.infos++
		_, _ = w.Write([]byte(`{"DockerRootDir":"/var/lib/docker","NCPU":2,"ServerVersion":"29.0.0"}`))
	case strings.HasSuffix(p, "/containers/json"):
		l.lists++
		var out []string
		for _, id := range []string{"a", "b", "c"} {
			if labels, ok := l.labels[id]; ok {
				out = append(out, fmt.Sprintf(`{"Id":%q,"Names":["/lr-%s"],"Labels":%s,"State":"running","Mounts":[%s]}`, id, id, labels, l.mounts))
			}
		}
		_, _ = fmt.Fprintf(w, "[%s]", strings.Join(out, ","))
	case strings.HasSuffix(p, "/containers/create"):
		l.labels["c"] = `{"launchroom.managed":"true","launchroom.server":"srv_X"}`
		w.WriteHeader(http.StatusCreated)
		_, _ = w.Write([]byte(`{"Id":"c"}`))
	case l.labels[id] != "":
		_, _ = fmt.Fprintf(w, `{"Id":%q,"Name":"/lr-%s","Config":{"Labels":%s},"State":{"Status":"running"}}`, id, id, l.labels[id]) //nolint:gosec // a test server, not a page
	default:
		w.WriteHeader(http.StatusNotFound)
		_, _ = w.Write([]byte(`{"message":"no such container"}`))
	}
}

func TestListContainersAsksDockerOnce(t *testing.T) {
	l := &listServer{labels: map[string]string{
		"a": `{"launchroom.managed":"true","launchroom.server":"srv_X"}`,
		"b": `{"launchroom.managed":"true","launchroom.server":"srv_X","launchroom.system":"caddy"}`,
	}}
	srv := httptest.NewServer(l)
	defer srv.Close()
	e, err := NewEngine(EngineOptions{ServerID: "srv_X", Host: "tcp://" + strings.TrimPrefix(srv.URL, "http://")})
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = e.Close() }()
	expect := func(labels map[string]string, lists int, ids ...string) {
		t.Helper()
		cs, err := e.ListContainers(t.Context(), labels)
		if err != nil {
			t.Fatal(err)
		}
		var got []string
		for _, c := range cs {
			got = append(got, c.ID)
		}
		if strings.Join(got, ",") != strings.Join(ids, ",") || l.lists != lists {
			t.Fatalf("got %v after %d lists, want %v after %d", got, l.lists, ids, lists)
		}
	}
	expect(nil, 1, "a", "b")
	expect(nil, 1, "a", "b")
	expect(map[string]string{"launchroom.system": "caddy"}, 1, "b")

	// Removed by anyone: the inspect says so.
	l.mu.Lock()
	delete(l.labels, "a")
	l.mu.Unlock()
	expect(nil, 1, "b")

	// Created by something else: a workload asked for by name is looked up.
	l.mu.Lock()
	l.labels["a"] = `{"launchroom.managed":"true","launchroom.server":"srv_X","launchroom.workload":"wl_A"}`
	l.mu.Unlock()
	expect(map[string]string{"launchroom.workload": "wl_A"}, 2, "a")
	expect(map[string]string{"launchroom.workload": "wl_A"}, 2, "a")
	l.mu.Lock()
	delete(l.labels, "a")
	l.mu.Unlock()

	// Created by launchroomd: listed right away.
	if _, err := e.CreateContainer(t.Context(), &ContainerCreate{
		Name: "lr-c", Config: &container.Config{Image: "x", Labels: map[string]string{"launchroom.managed": "true", "launchroom.server": "srv_X"}}, HostConfig: &container.HostConfig{},
	}); err != nil {
		t.Fatal(err)
	}
	expect(nil, 3, "b", "c")
	expect(nil, 3, "b", "c")

	// An archive helper is reported from the list, so it is never remembered.
	e.known.forget()
	l.mu.Lock()
	l.labels["a"] = `{"launchroom.managed":"true","launchroom.server":"srv_X","launchroom.helper":"volume"}`
	l.mu.Unlock()
	expect(nil, 4, "a", "b", "c")
	expect(nil, 5, "a", "b", "c")
}

// A list that was asked for before a container was created isn't remembered.
func TestKnownDropsAnOutdatedList(t *testing.T) {
	var k known
	_, gen, _ := k.get()
	k.forget()
	k.put(gen, []container.Summary{{ID: "a"}})
	if _, _, ok := k.get(); ok {
		t.Fatal("remembered an outdated list")
	}
}

func TestInfoAsksDockerOnce(t *testing.T) {
	l := &listServer{}
	srv := httptest.NewServer(l)
	defer srv.Close()
	e, err := NewEngine(EngineOptions{ServerID: "srv_X", Host: "tcp://" + strings.TrimPrefix(srv.URL, "http://")})
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = e.Close() }()
	for range 3 {
		root, err := e.RootDir(t.Context())
		if err != nil || root != "/var/lib/docker" {
			t.Fatalf("root dir %q, %v", root, err)
		}
		if info, err := e.Info(t.Context()); err != nil || info.CPUs != 2 || info.Version != "29.0.0" {
			t.Fatalf("info %+v, %v", info, err)
		}
	}
	if l.infos != 1 {
		t.Fatalf("asked %d times, want once", l.infos)
	}
	e.info.at = e.info.at.Add(-infoFor)
	if _, err := e.Info(t.Context()); err != nil || l.infos != 2 {
		t.Fatalf("old info: asked %d times, %v", l.infos, err)
	}
}
