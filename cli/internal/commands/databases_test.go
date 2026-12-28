package commands

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"net/url"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/exitcode"
)

func ptr[T any](v T) *T { return &v }

func TestUseDatabaseRewritesOnlyItsVariables(t *testing.T) {
	vars := map[string]string{
		"DATABASE_URL": "postgresql://postgres:old@postgres:5432/app?schema=public",
		"DB_HOST":      "postgres", "DB_PORT": "5432", "DB_USERNAME": "postgres", "DB_PASSWORD": "old", "DB_DATABASE": "app",
		"PGHOST": "postgres", "PGUSER": "postgres",
		"HOST": "postgres", "PORT": "3000", "USER": "me",
		"REDIS_URL": "redis://default:x@redis:6379",
	}
	got := useDatabase(vars, "postgres", api.DatabaseAccess{Username: "lr_tmp_a", Password: ptr("p@ss")}, 40000)
	want := map[string]string{
		"DATABASE_URL": "postgresql://lr_tmp_a:" + url.QueryEscape("p@ss") + "@127.0.0.1:40000/app?schema=public",
		"DB_HOST":      "127.0.0.1", "DB_PORT": "40000", "DB_USERNAME": "lr_tmp_a", "DB_PASSWORD": "p@ss", "DB_DATABASE": "app",
		"PGHOST": "127.0.0.1", "PGUSER": "lr_tmp_a",
		"HOST": "127.0.0.1", "PORT": "3000", "USER": "me",
		"REDIS_URL": "redis://default:x@redis:6379",
	}
	for k, v := range want {
		if vars[k] != v {
			t.Errorf("%s = %q, want %q", k, vars[k], v)
		}
	}
	if !slices.Contains(got, "DB_PASSWORD") || slices.Contains(got, "PORT") {
		t.Errorf("changed = %v", got)
	}
}

// accessAPI adds the database access endpoints in front of the fake API.
func accessAPI(t *testing.T, f *fakeAPI, open func(w http.ResponseWriter, body map[string]any)) (string, *[]string) {
	t.Helper()
	calls := &[]string{}
	mux := http.NewServeMux()
	mux.Handle("/", f.srv.Config.Handler)
	mux.HandleFunc("POST /api/v1/environments/env_1/services/svc_2/database-accesses", func(w http.ResponseWriter, r *http.Request) {
		var body map[string]any
		_ = json.NewDecoder(r.Body).Decode(&body)
		*calls = append(*calls, "open")
		open(w, body)
	})
	mux.HandleFunc("GET /api/v1/database-accesses/acc_1", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, 200, map[string]any{"data": map[string]any{"id": "acc_1", "status": "ended", "endReason": "The server doesn’t allow this access."}})
	})
	mux.HandleFunc("DELETE /api/v1/database-accesses/acc_1", func(w http.ResponseWriter, _ *http.Request) {
		*calls = append(*calls, "end")
		w.WriteHeader(204)
	})
	srv := httptest.NewServer(mux)
	t.Cleanup(srv.Close)
	return srv.URL, calls
}

func TestRunSaysWhichDatabaseStayedClosed(t *testing.T) {
	refuse := func(status int, code, message string) func(http.ResponseWriter, map[string]any) {
		return func(w http.ResponseWriter, _ map[string]any) {
			writeJSON(w, status, map[string]any{"error": map[string]any{"code": code, "message": message, "ability": map[bool]string{true: "databases:connect"}[code == "missing_ability"]}})
		}
	}
	pending := func(w http.ResponseWriter, body map[string]any) {
		if body["allowWrites"] != true {
			t.Errorf("body = %v", body)
		}
		writeJSON(w, 201, map[string]any{"data": map[string]any{"id": "acc_1", "status": "pending"}})
	}
	for name, c := range map[string]struct {
		open  func(http.ResponseWriter, map[string]any)
		want  string
		calls string
	}{
		"ability":       {refuse(403, "missing_ability", "x"), "to allow it, use a LAUNCHROOM_TOKEN with the permission \"Connect to databases\".", "open"},
		"limit":         {refuse(409, "rule_violation", "You have two temporary accesses open already."), "postgres of staging wasn't opened: You have two temporary accesses open already.", "open"},
		"old dashboard": {refuse(404, "not_found", "x"), "DATABASE_URL points to a private address", "open"},
		"refused later": {pending, "The server doesn’t allow this access.", "open end"},
	} {
		t.Run(name, func(t *testing.T) {
			f := newFakeAPI(t)
			f.envKind = api.EnvironmentKindPersistent
			u, calls := accessAPI(t, f, c.open)
			h := newHarness(t, u)
			h.linkTo(t, u)
			if code := h.run("run", "--", "node"); code != 0 || len(h.ran) != 1 {
				t.Fatalf("the command starts either way: exit %d %s", code, h.err)
			}
			if !strings.Contains(h.err.String(), c.want) || !strings.Contains(h.err.String(), "DATABASE_URL points to a private address") {
				t.Errorf("stderr = %s", h.err)
			}
			if got := strings.Join(*calls, " "); got != c.calls {
				t.Errorf("calls = %s", got)
			}
		})
	}
}

func TestRunOpensNothingItShouldNot(t *testing.T) {
	f := newFakeAPI(t)
	u, calls := accessAPI(t, f, func(w http.ResponseWriter, _ map[string]any) { w.WriteHeader(500) })
	h := newHarness(t, u)
	h.linkTo(t, u)
	if code := h.run("run", "--", "node"); code != 0 { // production
		t.Fatalf("exit %d: %s", code, h.err)
	}
	f.envKind = api.EnvironmentKindPersistent
	if code := h.run("run", "--databases", "off", "--", "node"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	if code := h.run("run", "--databases", "some", "--", "node"); code != exitcode.Usage {
		t.Fatalf("exit %d", code)
	}
	writeFile(t, h.dir+"/.env.local", "DATABASE_URL=postgres://localhost/app\n")
	if code := h.run("run", "--", "node"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	if len(*calls) != 0 {
		t.Fatalf("calls = %v", *calls)
	}
}

func TestARefusedConnectionIsExplained(t *testing.T) {
	for name, c := range map[string]struct {
		data map[string]any
		want string
	}{
		"open":          {map[string]any{"status": "open", "engine": "postgres", "connectionsPerMinute": 300, "connectionLimit": 25}, "300 new ones a minute and 25 at a time. Let your app reuse them with a connection pool of 25 or less."},
		"old server":    {map[string]any{"status": "open", "engine": "postgres", "connectionsPerMinute": 20, "connectionLimit": 10}, "20 new ones a minute and 10 at a time"},
		"old dashboard": {map[string]any{"status": "open", "engine": "postgres"}, "20 new ones a minute and 10 at a time"},
		"valkey":        {map[string]any{"status": "open", "engine": "valkey"}, "20 new ones a minute and 32 at a time"},
		"ended":         {map[string]any{"status": "ended"}, "has ended"},
	} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			writeJSON(w, 200, map[string]any{"data": c.data})
		}))
		t.Cleanup(srv.Close)
		h := newHarness(t, srv.URL)
		r := &refusals{databases: &databases{app: h.app, client: api.New(srv.URL, "t", "test")}, id: "acc_1", name: "postgres"}
		r.explain(context.Background())
		r.explain(context.Background())
		if got := h.err.String(); strings.Count(got, c.want) != 1 {
			t.Errorf("%s: stderr = %s", name, got)
		}
	}
}

func TestRunSaysHowASignInGetsDatabases(t *testing.T) {
	f := newFakeAPI(t)
	f.envKind = api.EnvironmentKindPersistent
	u, _ := accessAPI(t, f, func(w http.ResponseWriter, _ map[string]any) {
		writeJSON(w, 403, map[string]any{"error": map[string]any{"code": "missing_ability", "message": "x", "ability": "databases:connect"}})
	})
	h := newHarness(t, u)
	h.linkTo(t, u)
	delete(h.env, "LAUNCHROOM_TOKEN")
	if _, err := h.app.credentials().Save(u, testToken); err != nil {
		t.Fatal(err)
	}
	if code := h.run("run", "--", "node"); code != 0 {
		t.Fatalf("exit %d %s", code, h.err)
	}
	if want := "to allow it, run `launchroom login` again and tick \"Connect to databases\" under Custom or Full access."; !strings.Contains(h.err.String(), want) {
		t.Errorf("stderr = %s", h.err)
	}
}
