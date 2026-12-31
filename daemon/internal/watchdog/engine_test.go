package watchdog

import (
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// composeServer is a Docker with the control plane's containers.
type composeServer struct {
	ids   map[state.ControlPlaneService]string
	lists int
}

func (s *composeServer) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Content-Type", "application/json")
	switch p := r.URL.Path; {
	case strings.HasSuffix(p, "/_ping"):
		w.Header().Set("Api-Version", "1.51")
	case strings.HasSuffix(p, "/containers/json"):
		s.lists++
		var out []string
		for svc, id := range s.ids {
			out = append(out, fmt.Sprintf(`{"Id":%q,"Labels":{"com.docker.compose.service":%q}}`, id, svc))
		}
		_, _ = fmt.Fprintf(w, "[%s]", strings.Join(out, ","))
	default:
		for _, id := range s.ids {
			if strings.HasSuffix(p, "/containers/"+id+"/json") {
				_, _ = fmt.Fprintf(w, `{"Id":%q,"State":{"Status":"running","Running":true}}`, id)
				return
			}
		}
		w.WriteHeader(http.StatusNotFound)
		_, _ = w.Write([]byte(`{"message":"no such container"}`))
	}
}

func TestEngineListsOnlyWhenAContainerChanged(t *testing.T) {
	s := &composeServer{ids: map[state.ControlPlaneService]string{}}
	for _, svc := range allServices {
		s.ids[svc] = "old-" + string(svc)
	}
	srv := httptest.NewServer(s)
	defer srv.Close()
	api, err := client.New(client.WithHost("tcp://" + strings.TrimPrefix(srv.URL, "http://")))
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = api.Close() }()
	e := NewEngine(api)
	expect := func(what string, lists, containers int) {
		t.Helper()
		cs, err := e.Containers(t.Context())
		if err != nil {
			t.Fatal(err)
		}
		if s.lists != lists || len(cs) != containers {
			t.Fatalf("%s: %d containers after %d lists, want %d after %d", what, len(cs), s.lists, containers, lists)
		}
		for _, c := range cs {
			if s.ids[c.Service] != c.ID {
				t.Fatalf("%s: %s is %s, want %s", what, c.Service, c.ID, s.ids[c.Service])
			}
		}
	}
	all := len(allServices)
	expect("first look", 1, all)
	expect("nothing changed", 1, all)

	s.ids[state.CPHorizon] = "new-horizon"
	expect("recreated", 2, all)
	expect("nothing changed since", 2, all)

	// While a service is missing, only a list shows that it came back.
	delete(s.ids, state.CPZot)
	expect("removed", 3, all-1)
	expect("still missing", 4, all-1)
	s.ids[state.CPZot] = "new-zot"
	expect("back", 5, all)
	expect("complete again", 5, all)
}
