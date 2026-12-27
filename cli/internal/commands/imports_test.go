package commands

import (
	"context"
	"encoding/json"
	"net/http"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/exitcode"
)

const platformToken = "rw_secret_token_123"

// importsAPI fakes the project import routes (docs/25, D134).
type importsAPI struct {
	calls  []string
	bodies map[string]map[string]any

	ability       bool
	status        string // the run's status
	readingFailed bool
	finalStatus   string // what a running import ends as
	startQuestion bool   // the plan holds an open choose_server question
	itemStatus    string // the database row's status
}

func addImports(t *testing.T, f *fakeAPI) *importsAPI {
	t.Helper()
	m := &importsAPI{bodies: map[string]map[string]any{}, ability: true, status: "discovering", finalStatus: "finished", itemStatus: "running"}
	mux, ok := f.srv.Config.Handler.(*http.ServeMux)
	if !ok {
		t.Fatal("fake API has no mux")
	}
	handle := func(pattern string, fn func(w http.ResponseWriter, r *http.Request)) {
		mux.HandleFunc(pattern, func(w http.ResponseWriter, r *http.Request) {
			body := map[string]any{}
			_ = json.NewDecoder(r.Body).Decode(&body)
			f.mu.Lock()
			defer f.mu.Unlock()
			key := r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v1")
			m.calls = append(m.calls, key)
			if len(body) > 0 {
				m.bodies[key] = body
			}
			if !m.ability {
				writeJSON(w, 403, map[string]any{"error": map[string]any{"code": "missing_ability", "message": "This token can't do that.", "ability": "projects:import"}})
				return
			}
			fn(w, r)
		})
	}
	data := func(w http.ResponseWriter, status int, v any) { writeJSON(w, status, map[string]any{"data": v}) }
	list := func(w http.ResponseWriter, v any) {
		writeJSON(w, 200, map[string]any{"data": v, "meta": map[string]any{"nextCursor": nil}})
	}
	handle("GET /api/v1/import-platforms", func(w http.ResponseWriter, _ *http.Request) {
		list(w, []any{
			platformJSON("railway", "Railway", true, false),
			platformJSON("coolify", "Coolify", true, true),
			platformJSON("heroku", "Heroku", false, false),
		})
	})
	handle("POST /api/v1/import-sources", func(w http.ResponseWriter, _ *http.Request) {
		data(w, 201, m.run())
	})
	handle("POST /api/v1/import-sources/{isr}/runs", func(w http.ResponseWriter, _ *http.Request) {
		data(w, 201, m.run())
	})
	handle("GET /api/v1/import-runs", func(w http.ResponseWriter, _ *http.Request) {
		list(w, []any{
			map[string]any{"id": "irn_2", "status": "finished", "finished": true, "sourceKind": "vercel", "sourceLabel": "Vercel", "projectsTotal": 1, "projectsReady": 1, "createdAt": "2026-11-21T10:00:00Z", "startedAt": nil, "finishedAt": "2026-11-21T11:00:00Z", "href": "http://x/imports/irn_2"},
			map[string]any{"id": "irn_1", "status": m.status, "finished": slices.Contains([]string{"finished", "finished_with_issues", "cancelled"}, m.status), "sourceKind": "railway", "sourceLabel": "Railway", "projectsTotal": 1, "projectsReady": 0, "createdAt": "2026-11-20T10:00:00Z", "startedAt": nil, "finishedAt": nil, "href": "http://x/imports/irn_1"},
		})
	})
	handle("GET /api/v1/import-runs/{run}", func(w http.ResponseWriter, _ *http.Request) {
		switch m.status {
		case "discovering":
			if !m.readingFailed {
				m.status = "planning"
			}
		case "running":
			m.status = m.finalStatus
		}
		data(w, 200, m.run())
	})
	handle("GET /api/v1/import-runs/{run}/inventory", func(w http.ResponseWriter, _ *http.Request) {
		data(w, 200, map[string]any{"source": "railway", "account": "ada", "readAt": "2026-11-20T10:00:00Z", "warnings": []any{}, "projects": []any{
			map[string]any{"ref": "rp_1", "name": "Shop", "chosen": true, "environments": []any{}},
			map[string]any{"ref": "rp_2", "name": "Blog", "chosen": true, "environments": []any{}},
		}})
	})
	handle("GET /api/v1/import-runs/{run}/plan", func(w http.ResponseWriter, _ *http.Request) { data(w, 200, m.plan()) })
	handle("PUT /api/v1/import-runs/{run}/choices", func(w http.ResponseWriter, _ *http.Request) { data(w, 200, m.plan()) })
	handle("POST /api/v1/import-runs/{run}/answers", func(w http.ResponseWriter, _ *http.Request) {
		m.startQuestion = false
		data(w, 200, m.plan())
	})
	handle("POST /api/v1/import-runs/{run}/start", func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Idempotency-Key") == "" {
			t.Error("start must send an Idempotency-Key")
		}
		m.status = "running"
		data(w, 200, m.run())
	})
	handle("POST /api/v1/import-runs/{run}/cancel", func(w http.ResponseWriter, _ *http.Request) {
		m.status = "cancelled"
		data(w, 200, m.run())
	})
	handle("POST /api/v1/import-runs/{run}/items/{item}/{action}", func(w http.ResponseWriter, r *http.Request) {
		m.itemStatus = map[string]string{"retry": "pending", "skip": "skipped"}[r.PathValue("action")]
		data(w, 200, m.run())
	})
	return m
}

func platformJSON(kind, label string, available, needsURL bool) map[string]any {
	return map[string]any{
		"kind": kind, "label": label, "group": "hosted", "available": available, "summary": "Apps, databases and domains", "needsBaseUrl": needsURL,
		"baseUrlPlaceholder": "https://coolify.example.com", "tokenLabel": "API token", "tokenWhere": "Account Settings → Tokens → Create Token",
		"scopes": []any{"Read projects"}, "readOnly": "launchroom only reads.", "prerequisite": nil, "tokenNote": nil, "tokenCommand": nil,
		"scopeLabel": nil, "scopeHint": nil, "scopePlaceholder": nil, "docs": "migrate/from-another-platform#" + kind,
	}
}

func (m *importsAPI) run() map[string]any {
	finished := slices.Contains([]string{"finished", "finished_with_issues", "cancelled"}, m.status)
	var discovery any
	if m.status == "discovering" {
		d := map[string]any{"phase": "services", "done": 3, "total": 8, "resumeAt": nil, "failure": nil, "missingScopes": []any{}, "reconnect": false}
		if m.readingFailed {
			d["failure"], d["reconnect"] = "missing_scope", true
			d["missingScopes"] = []any{map[string]any{"scope": "Read databases", "reason": "to copy the data"}}
		}
		discovery = d
	}
	dbStatus := m.itemStatus
	if m.status == "finished" {
		dbStatus = "done"
	}
	var questions []any
	if m.status == "needs_you" {
		questions = []any{questionJSON("value_unknown:web:STRIPE_KEY", "value_unknown", "deploy", "What is STRIPE_KEY of web?", "provide_value", "leave_empty")}
	}
	var progress any
	if m.status != "discovering" && m.status != "planning" {
		progress = map[string]any{"projectsTotal": 1, "projectsReady": 0, "bytesExpected": 3_000_000_000, "bytesCopied": 1_200_000_000, "issues": 0, "resumedAt": nil}
	}
	return map[string]any{
		"id": "irn_1", "status": m.status, "finished": finished, "sourceKind": "railway", "sourceLabel": "Railway", "account": "ada", "source": nil,
		"createdAt": "2026-11-20T10:00:00Z", "startedAt": nil, "finishedAt": nil, "error": nil, "url": "http://x/imports/irn_1",
		"discovery": discovery, "progress": progress,
		"projects": []any{map[string]any{
			"key": "shop", "name": "Shop", "projectId": nil, "href": nil,
			"project":      itemJSON("iri_1", "project", "Shop", "deploy", "running"),
			"environments": []any{},
			"databases":    []any{itemJSON("iri_2", "database", "postgres", "copy", dbStatus)},
			"volumes":      []any{}, "domains": []any{itemJSON("iri_3", "domain", "shop.example.com", "dns", "pending")},
		}},
		"questions": questions, "done": nil,
	}
}

func itemJSON(id, kind, label, step, status string) map[string]any {
	failed := status == "failed"
	return map[string]any{
		"id": id, "kind": kind, "key": label, "label": label, "detail": nil, "step": step, "steps": []any{step}, "status": status,
		"failedStep": nil, "message": nil, "expectedBytes": 3_000_000_000, "copiedBytes": 1_200_000_000, "attempts": 1, "startedAt": nil, "finishedAt": nil,
		"href": nil, "question": nil, "resumeAt": nil, "canRetry": failed, "canSkip": failed || kind == "database", "skipWarning": "Its apps start on an empty database.",
		"canCopyLatest": false, "canUpload": false,
	}
}

func questionJSON(id, typ, wait, title string, choices ...string) map[string]any {
	return map[string]any{"id": id, "type": typ, "wait": wait, "subject": "shop", "title": title, "choices": choices,
		"servers": []any{map[string]any{"id": "srv_1", "name": "hetzner-1"}}}
}

func (m *importsAPI) plan() map[string]any {
	questions := []any{questionJSON("name_taken:shop", "name_taken", "nothing", "A project called Shop exists", "use_suggested_name", "rename")}
	if m.startQuestion {
		questions = append(questions, questionJSON("choose_server:shop", "choose_server", "start", "Which server runs Shop?", "use_server"))
	}
	parent := "web"
	return map[string]any{
		"run": "irn_1", "status": "planning", "canStart": !m.startQuestion, "startBlocked": nil,
		"stats":   map[string]any{"projects": 1, "environments": 1, "apps": 2, "databases": 1, "crons": 0, "volumes": 0, "domains": 1, "expectedBytes": 3_000_000_000, "unchanged": 0, "imported": 0},
		"choices": map[string]any{"everything": true, "projects": []any{}, "leaveOut": []any{}, "importAgain": []any{}, "names": map[string]any{}, "answers": []any{}},
		"projects": []any{map[string]any{"key": "shop", "name": "Shop", "sourceProjects": []any{"Shop"}, "joinedBecause": "Joined because web and worker share postgres.",
			"services": []any{
				map[string]any{"key": "web", "name": "web", "kind": "app", "parent": nil, "notes": []any{}},
				map[string]any{"key": "worker", "name": "worker", "kind": "worker", "parent": parent, "notes": []any{}},
				map[string]any{"key": "postgres", "name": "postgres", "kind": "database", "parent": nil, "notes": []any{}},
			}, "notes": []any{}, "fits": true, "serverName": "hetzner-1", "memoryMb": 512, "diskMb": 2048, "problems": []any{}}},
		"environments": []any{},
		"items": []any{
			map[string]any{"ref": "svc_web", "name": "web", "sourceProject": "Shop", "status": "ready"},
			map[string]any{"ref": "svc_ftp", "name": "ftp", "sourceProject": "Shop", "status": "cant_import", "reason": "It uses a TCP proxy."},
		},
		"data": []any{}, "domains": []any{}, "questions": questions, "warnings": []any{"Railway's private networking becomes launchroom's."},
		"servers": []any{map[string]any{"id": "srv_1", "name": "hetzner-1"}}, "repositories": []any{map[string]any{"id": "gir_1", "name": "acme/shop"}, map[string]any{"id": "gir_2", "name": "acme/web"}},
	}
}

func importsHarness(t *testing.T) (*harness, *importsAPI) {
	t.Helper()
	f := newFakeAPI(t)
	m := addImports(t, f)
	h := newHarness(t, f.srv.URL)
	h.app.Sleep = func(context.Context, time.Duration) error { return nil }
	return h, m
}

func (h *harness) input(s string) {
	h.app.Stdin = strings.NewReader(s)
	h.app.stdin = nil
}

func TestImportFromScripts(t *testing.T) {
	h, m := importsHarness(t)
	h.input(platformToken + "\n")
	if code := h.run("import", "--source", "railway", "--token-stdin", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	body := m.bodies["POST /import-sources"]
	if body["kind"] != "railway" || body["token"] != platformToken {
		t.Fatalf("connect body = %v", body)
	}
	if strings.Contains(h.out.String()+h.err.String(), platformToken) {
		t.Fatal("the platform token was printed")
	}
	for _, want := range []string{"Reading Railway: services (3 of 8)", "Started the import from Railway"} {
		if !strings.Contains(h.err.String(), want) {
			t.Errorf("stderr lacks %q:\n%s", want, h.err)
		}
	}
	out := h.out.String()
	for _, want := range []string{
		"1 project, 1 environment, 2 apps, 1 database, 1 domain, about 3.0 GB of data to copy",
		"Joined because web and worker share postgres.", "worker of web", "Can't be imported", "ftp (Shop): It uses a TCP proxy.",
		"Railway's private networking becomes launchroom's.", "Import from Railway (ada)  ✓ finished", "postgres (database)",
	} {
		if !strings.Contains(out, want) {
			t.Errorf("stdout lacks %q:\n%s", want, out)
		}
	}
	if !slices.Contains(m.calls, "POST /import-runs/irn_1/start") || slices.Contains(m.calls, "PUT /import-runs/irn_1/choices") {
		t.Errorf("calls = %v", m.calls)
	}
}

func TestImportReadsTheTokenFromTheEnvironmentAndNeverFromArgv(t *testing.T) {
	h, m := importsHarness(t)
	if code := h.run("import", "--source", "railway", "--yes"); code != exitcode.Usage || !strings.Contains(h.err.String(), "--token-stdin") {
		t.Fatalf("no token: %d %s", code, h.err)
	}
	if code := h.run("import", "--source", "railway", "--token", "x"); code != exitcode.Usage {
		t.Fatalf("--token must not exist: %d", code)
	}
	h.env[importTokenEnv] = platformToken
	if code := h.run("import", "--source", "railway", "--yes", "--detach", "--json"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	if m.bodies["POST /import-sources"]["token"] != platformToken {
		t.Fatalf("body = %v", m.bodies)
	}
	if doc := jsonOnly(t, h.out.Bytes()); doc["id"] != "irn_1" || doc["status"] != "running" {
		t.Fatalf("--json = %v", doc)
	}
	if code := h.run("import", "--source", "heroku", "--yes"); code != exitcode.Refused {
		t.Fatalf("unavailable platform: %d %s", code, h.err)
	}
	if code := h.run("import", "--source", "coolify", "--yes"); code != exitcode.Usage || !strings.Contains(h.err.String(), "--url") {
		t.Fatalf("panel without --url: %d %s", code, h.err)
	}
}

func TestImportPrintsStartQuestionsWithoutATerminal(t *testing.T) {
	h, m := importsHarness(t)
	m.startQuestion = true
	h.env[importTokenEnv] = platformToken
	code := h.run("import", "--source", "railway", "--yes")
	if code != exitcode.Usage {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	if want := "launchroom import answer irn_1 choose_server:shop use_server --server srv_1"; !strings.Contains(h.out.String(), want) {
		t.Errorf("stdout lacks %q:\n%s", want, h.out)
	}
	if strings.Contains(h.out.String(), "name_taken:shop") {
		t.Error("a question with a default must not be listed as open")
	}
	if slices.Contains(m.calls, "POST /import-runs/irn_1/start") {
		t.Error("started with an open start question")
	}
}

func TestImportOnATerminal(t *testing.T) {
	h, m := importsHarness(t)
	m.startQuestion = true
	h.app.Printer.TTY = true
	// Railway, the token, project 2, start (the only choice and the only
	// server are taken without asking).
	h.input("1\n" + platformToken + "\n2\ny\n")
	if code := h.run("import"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	if m.bodies["POST /import-sources"]["token"] != platformToken {
		t.Fatalf("connect = %v", m.bodies)
	}
	if p, _ := m.bodies["PUT /import-runs/irn_1/choices"]["projects"].([]any); len(p) != 1 || p[0] != "rp_2" {
		t.Fatalf("choices = %v", m.bodies["PUT /import-runs/irn_1/choices"])
	}
	if a := m.bodies["POST /import-runs/irn_1/answers"]; a["questionId"] != "choose_server:shop" || a["choice"] != "use_server" || a["serverId"] != "srv_1" {
		t.Fatalf("answer = %v", a)
	}
	for _, want := range []string{"Create a API token at Railway: Account Settings → Tokens → Create Token", "Which server runs Shop?", "Start the import of 1 project from Railway?"} {
		if !strings.Contains(h.err.String(), want) {
			t.Errorf("stderr lacks %q:\n%s", want, h.err)
		}
	}
}

func TestImportChoosesProjectsAndServicesFromFlags(t *testing.T) {
	h, m := importsHarness(t)
	h.env[importTokenEnv] = platformToken
	if code := h.run("import", "--source", "railway", "--project", "shop", "--leave-out", "ftp", "--yes", "--detach"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	choices := m.bodies["PUT /import-runs/irn_1/choices"]
	if p, _ := choices["projects"].([]any); len(p) != 1 || p[0] != "rp_1" || choices["everything"] != false {
		t.Fatalf("choices = %v", choices)
	}
	if l, _ := choices["leaveOut"].([]any); len(l) != 1 || l[0] != "svc_ftp" {
		t.Fatalf("leaveOut = %v", choices)
	}
	m.status = "discovering"
	if code := h.run("import", "--source", "railway", "--project", "nope", "--yes"); code != exitcode.NotFound || !strings.Contains(h.err.String(), "Shop, Blog") {
		t.Fatalf("unknown project: %d %s", code, h.err)
	}
}

func TestImportReadingFailureNamesTheMissingScopes(t *testing.T) {
	h, m := importsHarness(t)
	m.readingFailed = true
	h.env[importTokenEnv] = platformToken
	code := h.run("import", "--source", "railway", "--yes")
	if code != exitcode.TransferFailed || !strings.Contains(h.err.String(), "The token lacks Read databases: to copy the data") || !strings.Contains(h.err.String(), "new token") {
		t.Fatalf("exit %d: %s", code, h.err)
	}
}

func TestImportStatus(t *testing.T) {
	h, m := importsHarness(t)
	m.status = "running"
	if code := h.run("import", "status"); code != 0 || !strings.Contains(h.out.String(), "✓ finished") {
		t.Fatalf("follow: %d %s %s", code, h.out, h.err)
	}
	if !slices.Contains(m.calls, "GET /import-runs/irn_1") {
		t.Errorf("must default to the newest open import: %v", m.calls)
	}
	m.status, m.itemStatus = "finished_with_issues", "failed"
	if code := h.run("import", "status", "irn_1", "--no-follow"); code != exitcode.TransferFailed {
		t.Fatalf("issues: %d %s", code, h.err)
	}
	if !strings.Contains(h.out.String(), "launchroom import status irn_1 --retry iri_2") || !strings.Contains(h.out.String(), "1.2 GB of 3.0 GB") {
		t.Errorf("stdout:\n%s", h.out)
	}
	m.status = "needs_you"
	if code := h.run("import", "status", "irn_1"); code != exitcode.Usage {
		t.Fatalf("needs input: %d %s", code, h.err)
	}
	if !strings.Contains(h.out.String(), "launchroom import answer irn_1 value_unknown:web:STRIPE_KEY provide_value --value-stdin") {
		t.Errorf("stdout:\n%s", h.out)
	}
	m.status = "cancelled"
	if code := h.run("import", "status", "irn_1"); code != exitcode.Refused {
		t.Fatalf("cancelled: %d", code)
	}
}

func TestImportStatusRetryAndSkip(t *testing.T) {
	h, m := importsHarness(t)
	m.status, m.itemStatus = "needs_you", "failed"
	if code := h.run("import", "status", "irn_1", "--skip", "postgres"); code != exitcode.Usage || !strings.Contains(h.err.String(), "--yes") {
		t.Fatalf("skip a database without --yes: %d %s", code, h.err)
	}
	if slices.Contains(m.calls, "POST /import-runs/irn_1/items/iri_2/skip") {
		t.Fatal("skipped without confirmation")
	}
	m.status = "running"
	if code := h.run("import", "status", "irn_1", "--skip", "iri_2", "--yes", "--no-follow"); code != 0 {
		t.Fatalf("skip: %d %s", code, h.err)
	}
	if m.bodies["POST /import-runs/irn_1/items/iri_2/skip"]["confirmed"] != true {
		t.Fatalf("skip body = %v", m.bodies)
	}
	if code := h.run("import", "status", "irn_1", "--retry", "iri_2", "--no-follow"); code != 0 || !slices.Contains(m.calls, "POST /import-runs/irn_1/items/iri_2/retry") {
		t.Fatalf("retry: %d %s %v", code, h.err, m.calls)
	}
	if code := h.run("import", "status", "irn_1", "--retry", "iri_9"); code != exitcode.NotFound {
		t.Fatalf("unknown row: %d", code)
	}
}

func TestImportAnswerLsCancel(t *testing.T) {
	h, m := importsHarness(t)
	m.status = "planning"
	if code := h.run("import", "answer", "irn_1", "value_unknown:web:STRIPE_KEY", "provide_value"); code != exitcode.Usage || !strings.Contains(h.err.String(), "--value-stdin") {
		t.Fatalf("value without stdin: %d %s", code, h.err)
	}
	h.input("sk_live_123\n")
	if code := h.run("import", "answer", "irn_1", "value_unknown:web:STRIPE_KEY", "provide_value", "--value-stdin"); code != 0 {
		t.Fatalf("answer: %d %s", code, h.err)
	}
	if b := m.bodies["POST /import-runs/irn_1/answers"]; b["value"] != "sk_live_123" || b["choice"] != "provide_value" {
		t.Fatalf("answer body = %v", b)
	}
	if strings.Contains(h.out.String()+h.err.String(), "sk_live_123") {
		t.Fatal("the value was printed")
	}
	// A link to a dump (heroku pg:backups:url) carries access: stdin only, like a value.
	h.input("https://xfrtu.s3.amazonaws.com/b001.dump?X-Amz-Signature=abc\n")
	if code := h.run("import", "answer", "irn_1", "reach_database:db", "backup_link", "--value-stdin"); code != 0 {
		t.Fatalf("backup link: %d %s", code, h.err)
	}
	if b := m.bodies["POST /import-runs/irn_1/answers"]; b["value"] != "https://xfrtu.s3.amazonaws.com/b001.dump?X-Amz-Signature=abc" || b["choice"] != "backup_link" {
		t.Fatalf("backup link body = %v", b)
	}
	if code := h.run("import", "answer", "irn_1", "q", "maybe"); code != exitcode.Usage {
		t.Fatalf("unknown choice: %d", code)
	}
	if code := h.run("import", "ls"); code != 0 || !strings.Contains(h.out.String(), "irn_1") || !strings.Contains(h.out.String(), "Vercel") {
		t.Fatalf("ls: %d %s", code, h.out)
	}
	m.status = "needs_you"
	if code := h.run("import", "cancel"); code != exitcode.Usage {
		t.Fatalf("cancel without --yes: %d", code)
	}
	if code := h.run("import", "cancel", "--yes"); code != 0 || !slices.Contains(m.calls, "POST /import-runs/irn_1/cancel") {
		t.Fatalf("cancel: %d %s", code, h.err)
	}
}

func TestImportNamesTheMissingAbility(t *testing.T) {
	h, m := importsHarness(t)
	m.ability = false
	if code := h.run("import", "ls"); code != exitcode.NotAllowed || !strings.Contains(h.err.String(), "launchroom login --abilities read,projects:import") {
		t.Fatalf("no ability: %d %s", code, h.err)
	}
}

func TestImportSourceNamesTheAccountOnce(t *testing.T) {
	acme := "Acme"
	for _, c := range []struct {
		label   string
		account *string
		want    string
	}{
		{"Netlify (Acme)", &acme, "Netlify (Acme)"},
		{"Netlify", &acme, "Netlify (Acme)"},
		{"Heroku", nil, "Heroku"},
	} {
		if got := importSource(api.ProjectImport{SourceLabel: c.label, Account: c.account}); got != c.want {
			t.Errorf("importSource(%q) = %q, want %q", c.label, got, c.want)
		}
	}
}

func TestImportAnswerPicksARepositoryByName(t *testing.T) {
	h, m := importsHarness(t)
	m.status = "planning"
	// Without --repository: the repositories to pick from, and the question stays open.
	if code := h.run("import", "answer", "irn_1", "pick_repository:web", "pick_repository"); code != exitcode.Usage ||
		!strings.Contains(h.out.String(), "acme/shop") || !strings.Contains(h.out.String(), "gir_2") || !strings.Contains(h.err.String(), "--repository") {
		t.Fatalf("list: %d %s %s", code, h.out, h.err)
	}
	if _, ok := m.bodies["POST /import-runs/irn_1/answers"]; ok {
		t.Fatal("listing answered the question")
	}
	// By name (any case) or by id.
	if code := h.run("import", "answer", "irn_1", "pick_repository:web", "pick_repository", "--repository", "ACME/web"); code != 0 {
		t.Fatalf("by name: %d %s", code, h.err)
	}
	if b := m.bodies["POST /import-runs/irn_1/answers"]; b["repositoryId"] != "gir_2" || b["choice"] != "pick_repository" {
		t.Fatalf("answer body = %v", b)
	}
	if code := h.run("import", "answer", "irn_1", "pick_repository:web", "pick_repository", "--repository", "gir_1"); code != 0 || m.bodies["POST /import-runs/irn_1/answers"]["repositoryId"] != "gir_1" {
		t.Fatalf("by id: %d %s", code, h.err)
	}
	if code := h.run("import", "answer", "irn_1", "pick_repository:web", "pick_repository", "--repository", "eve/other"); code != exitcode.Usage {
		t.Fatalf("unknown repository: %d", code)
	}
	if code := h.run("import", "answer", "irn_1", "q", "leave_empty", "--repository", "acme/shop"); code != exitcode.Usage {
		t.Fatalf("--repository with another choice: %d", code)
	}
}
