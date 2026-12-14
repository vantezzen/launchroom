package reconcile

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// fakeMeili is the keys API of a Meilisearch (GET/POST/DELETE /keys).
type fakeMeili struct {
	mu     sync.Mutex
	master string
	keys   map[string]meiliKey
	calls  []string
}

func (f *fakeMeili) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls = append(f.calls, r.Method+" "+r.URL.Path)
	if r.Header.Get("Authorization") != "Bearer "+f.master {
		w.WriteHeader(http.StatusForbidden)
		_, _ = w.Write([]byte(`{"code":"invalid_api_key","message":"nope"}`))
		return
	}
	uid := strings.TrimPrefix(r.URL.Path, "/keys/")
	switch {
	case r.Method == http.MethodGet && strings.HasPrefix(r.URL.Path, "/keys/"):
		k, ok := f.keys[uid]
		if !ok {
			w.WriteHeader(http.StatusNotFound)
			return
		}
		_ = json.NewEncoder(w).Encode(k)
	case r.Method == http.MethodDelete:
		delete(f.keys, uid)
		w.WriteHeader(http.StatusNoContent)
	case r.Method == http.MethodPost && r.URL.Path == "/keys":
		var k meiliKey
		_ = json.NewDecoder(r.Body).Decode(&k)
		if _, ok := f.keys[k.UID]; ok {
			w.WriteHeader(http.StatusConflict)
			_, _ = w.Write([]byte(`{"code":"api_key_already_exists"}`))
			return
		}
		f.keys[k.UID] = k
		w.WriteHeader(http.StatusCreated)
		_ = json.NewEncoder(w).Encode(k)
	default:
		w.WriteHeader(http.StatusNotFound)
	}
}

func meiliSpec() *state.MeilisearchSpec {
	return &state.MeilisearchSpec{Port: 7700, MasterKeyEnv: "MEILI_MASTER_KEY", Keys: []state.MeilisearchKey{
		{UID: "6c61756e-6368-4000-8000-000000000001", Access: state.AccessSearch},
		{UID: "6c61756e-6368-4000-8000-000000000002", Access: state.AccessAdmin},
	}}
}

func TestSetupMeilisearchCreatesAndRepairsKeys(t *testing.T) {
	f := &fakeMeili{master: "master-key-0123456789", keys: map[string]meiliKey{
		// Another key and a launchroom key with the wrong access.
		"aaaaaaaa-0000-4000-8000-000000000000": {UID: "aaaaaaaa-0000-4000-8000-000000000000", Actions: []string{"*"}, Indexes: []string{"*"}},
		"6c61756e-6368-4000-8000-000000000001": {UID: "6c61756e-6368-4000-8000-000000000001", Actions: []string{"*"}, Indexes: []string{"*"}},
	}}
	hs := httptest.NewServer(f)
	defer hs.Close()
	ap := netip.MustParseAddrPort(hs.Listener.Addr().String())
	for range 2 { // idempotent
		if err := SetupMeilisearch(context.Background(), ap, meiliSpec(), "master-key-0123456789"); err != nil {
			t.Fatal(err)
		}
	}
	if k := f.keys["6c61756e-6368-4000-8000-000000000001"]; len(k.Actions) != 1 || k.Actions[0] != "search" {
		t.Fatalf("search key %+v", k)
	}
	if k := f.keys["6c61756e-6368-4000-8000-000000000002"]; len(k.Actions) != 1 || k.Actions[0] != "*" || k.Indexes[0] != "*" {
		t.Fatalf("admin key %+v", k)
	}
	if _, ok := f.keys["aaaaaaaa-0000-4000-8000-000000000000"]; !ok {
		t.Fatal("another key was removed")
	}
	if err := SetupMeilisearch(context.Background(), ap, meiliSpec(), "wrong-master-key-000"); err == nil || !strings.Contains(err.Error(), "invalid_api_key") || strings.Contains(err.Error(), "wrong-master") {
		t.Fatalf("wrong key: %v", err)
	}
}

func TestMeiliKeyChangesWithEveryStart(t *testing.T) {
	s := meiliSpec()
	a := meiliKeyOf("c1", testTime(1), s)
	if a != meiliKeyOf("c1", testTime(1), s) || a == meiliKeyOf("c1", testTime(2), s) || a == meiliKeyOf("c2", testTime(1), s) {
		t.Fatal("key must follow the container and its start")
	}
}

func testTime(s int64) time.Time { return time.Unix(1_800_000_000+s, 0) }
