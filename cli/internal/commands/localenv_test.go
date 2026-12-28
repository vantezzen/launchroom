package commands

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/exitcode"
	"github.com/vantezzen/launchroom/cli/internal/link"
)

func writeFile(t *testing.T, path, content string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
}

func TestRunLetsLocalValuesWin(t *testing.T) {
	f := newFakeAPI(t)
	f.envKind = api.EnvironmentKindPersistent
	h := newHarness(t, f.srv.URL)
	h.linkTo(t, f.srv.URL)
	root := h.dir
	if err := os.Mkdir(filepath.Join(root, ".git"), 0o755); err != nil {
		t.Fatal(err)
	}
	writeFile(t, filepath.Join(root, ".env.local"), "# mine\nDATABASE_URL=postgres://me@localhost:5432/shop # local\nAPI_KEY='test'\nNODE_OPTIONS=--inspect\n")
	f.secretsOK, f.withheldWhy = false, api.WithheldReasonRole
	// The file of the linked directory also applies below it.
	h.dir = filepath.Join(root, "apps", "web")
	if err := os.MkdirAll(h.dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if code := h.run("run", "--", "node"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	for _, want := range []string{"DATABASE_URL=postgres://me@localhost:5432/shop", "API_KEY=test", "NODE_OPTIONS=--inspect", "APP_NAME=shop"} {
		if !slices.Contains(h.ranEnv, want) {
			t.Errorf("missing %s", want)
		}
	}
	got := h.err.String()
	if !strings.Contains(got, "API_KEY, DATABASE_URL, NODE_OPTIONS") || !strings.Contains(got, "not git-ignored") {
		t.Errorf("stderr = %s", got)
	}
	if strings.Contains(got, "Running without") || strings.Contains(got, "private address") || strings.Contains(got, "postgres://") {
		t.Errorf("values set locally are not missing, and never printed: %s", got)
	}

	writeFile(t, filepath.Join(h.dir, ".env.local"), "API_KEY=nearer\n")
	if code := h.run("run", "--", "node"); code != 0 || !slices.Contains(h.ranEnv, "API_KEY=nearer") {
		t.Fatalf("the nearest file applies: exit %d %s", code, h.err)
	}
	if !strings.Contains(h.err.String(), "DATABASE_URL points to a private address, which works inside staging only") {
		t.Errorf("stderr = %s", h.err)
	}
}

func TestRunIgnoresAPulledLocalFileAndRefusesABrokenOne(t *testing.T) {
	f := newFakeAPI(t)
	h := newHarness(t, f.srv.URL)
	h.linkTo(t, f.srv.URL)
	if code := h.run("env", "pull", ".env.local"); code != 0 {
		t.Fatalf("exit %d: %s", code, h.err)
	}
	f.extraEnv = map[string]string{"APP_NAME": "renamed"}
	if code := h.run("run", "--", "node"); code != 0 || !slices.Contains(h.ranEnv, "APP_NAME=renamed") {
		t.Fatalf("an older pull must not win: exit %d", code)
	}
	if !strings.Contains(h.err.String(), "was written by `launchroom env pull`") {
		t.Errorf("stderr = %s", h.err)
	}
	writeFile(t, filepath.Join(h.dir, ".env.local"), "A=1\nhunter2\n")
	if code := h.run("run", "--", "node"); code != exitcode.Usage || !strings.Contains(h.err.String(), "line 2") || strings.Contains(h.err.String(), "hunter2") {
		t.Fatalf("exit %d: %s", code, h.err)
	}
}

func TestWithheldNamesTheReason(t *testing.T) {
	f := newFakeAPI(t)
	f.secretsOK = false
	h := newHarness(t, f.srv.URL)
	h.linkTo(t, f.srv.URL)
	for reason, want := range map[string]string{
		api.WithheldReasonRole:             "Your role can't read secrets. Ask an owner or admin.",
		api.WithheldReasonToken:            "LAUNCHROOM_TOKEN can't read secrets.",
		api.WithheldReasonProduction:       "outside production only. Use --environment",
		api.WithheldReasonUsedInProduction: "Production uses them or used them",
		"":                                 "Your role or this sign-in can't read secrets.",
	} {
		f.withheldWhy = reason
		for _, args := range [][]string{{"run", "--", "node"}, {"env", "pull", "--yes"}} {
			if code := h.run(args...); code != 0 || !strings.Contains(h.err.String(), want) || !strings.Contains(h.err.String(), "API_KEY") {
				t.Errorf("%q %v: exit %d, stderr = %s", reason, args, code, h.err)
			}
		}
	}
}

func TestLinkAsksBeforeProduction(t *testing.T) {
	f := newFakeAPI(t)
	h := newHarness(t, f.srv.URL)
	h.app.Printer.TTY = true
	h.app.Stdin = strings.NewReader("n\ny\n")
	args := []string{"link", "--project", "shop", "--service", "web"}
	if code := h.run(args...); code != exitcode.Refused || !strings.Contains(h.err.String(), "links the directory to production") {
		t.Fatalf("declined: exit %d: %s", code, h.err)
	}
	if l, _, _ := link.Find(h.dir); l != nil {
		t.Fatal("declining must not link")
	}
	if code := h.run(args...); code != 0 {
		t.Fatalf("confirmed: exit %d: %s", code, h.err)
	}
	// Named: a warning, no question.
	if code := h.run(append(args, "--environment", "production")...); code != 0 || !strings.Contains(h.err.String(), "links the directory to production") {
		t.Fatalf("named: exit %d: %s", code, h.err)
	}
	f.envKind = api.EnvironmentKindPersistent
	if code := h.run(args...); code != 0 || strings.Contains(h.err.String(), "to production") {
		t.Fatalf("staging: exit %d: %s", code, h.err)
	}
}

func TestPrivateAddresses(t *testing.T) {
	services := []api.Service{{Slug: "postgres"}, {Slug: "api"}}
	got := privateAddresses(map[string]string{
		"DATABASE_URL": "postgresql://postgres:x@postgres:5432/app", "DB_HOST": "postgres", "API": "http://api/v1", "PEER": "api:8080",
		"PGHOST": "postgres", "DB_USERNAME": "postgres", "PUBLIC": "https://api.example.com", "LOCAL": "postgresql://postgres:x@localhost/postgres", "LAUNCHROOM_PRIVATE_HOST": "api",
	}, services)
	if strings.Join(got, ",") != "API,DATABASE_URL,DB_HOST,PEER,PGHOST" {
		t.Fatalf("got %v", got)
	}
}
