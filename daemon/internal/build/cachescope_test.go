package build

import (
	"os"
	"path/filepath"
	"testing"

	"github.com/moby/buildkit/session/auth"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	scopeSvc = state.ServiceID("svc_01J9Z8X7W6V5T4S3R2Q1P0N9N2")
	scopeEnv = state.EnvironmentID("env_01J9Z8X7W6V5T4S3R2Q1P0N9N3")
	scopeDpl = state.DeploymentID("dpl_01J9Z8X7W6V5T4S3R2Q1P0N9N4")
)

func TestCacheScopesSeparateTrustDomains(t *testing.T) {
	const host = "registry.launchroom.internal:5000"
	cases := []struct {
		name     string
		scope    state.CacheScope
		key      state.CacheKey
		noCache  bool
		wantKey  state.CacheKey
		wantRef  string
		wantFail bool
	}{
		{name: "lasting", key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", wantKey: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", wantRef: host + "/cache/svc_01j9z8x7w6v5t4s3r2q1p0n9n2:buildcache"},
		{name: "lasting without cache", key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", noCache: true, wantKey: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2-nocache-dpl_01j9z8x7w6v5t4s3r2q1p0n9n4", wantRef: host + "/cache/svc_01j9z8x7w6v5t4s3r2q1p0n9n2:buildcache"},
		{name: "preview", scope: state.CacheScopePreview, key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.preview", wantKey: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.preview", wantRef: host + "/cache/svc_01j9z8x7w6v5t4s3r2q1p0n9n2:preview"},
		{name: "fork", scope: state.CacheScopeFork, key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.fork.env_01j9z8x7w6v5t4s3r2q1p0n9n3", wantKey: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.fork.env_01j9z8x7w6v5t4s3r2q1p0n9n3"},
		// A fork preview build sent with production's key (or another
		// service's) never gets production's mounts.
		{name: "fork with the lasting key", scope: state.CacheScopeFork, key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", wantFail: true},
		{name: "preview with the lasting key", scope: state.CacheScopePreview, key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", wantFail: true},
		{name: "another service's key", key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n9", wantFail: true},
		{name: "fork of another environment", scope: state.CacheScopeFork, key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.fork.env_01j9z8x7w6v5t4s3r2q1p0n9n9", wantFail: true},
		{name: "unknown scope", scope: "trusted", key: "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", wantFail: true},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			in := state.BuildInputs{Service: scopeSvc, Environment: scopeEnv, Deployment: scopeDpl, CacheKey: c.key, CacheScope: c.scope, NoCache: c.noCache}
			got, err := mountCacheKey(in)
			if c.wantFail {
				if err == nil {
					t.Fatalf("mount key %q accepted", got)
				}
				return
			}
			if err != nil || got != c.wantKey {
				t.Fatalf("mount key = %q, %v; want %q", got, err, c.wantKey)
			}
			if err := got.Validate(); err != nil {
				t.Fatalf("mount key grammar: %v", err)
			}
			if ref := registryCacheRef(host, in); ref != c.wantRef {
				t.Fatalf("cache ref = %q, want %q", ref, c.wantRef)
			}
		})
	}
}

func TestForkBuildTokensNeverCoverTheCache(t *testing.T) {
	b := New(Options{RegistryHost: "registry.launchroom.internal:5000"})
	for _, c := range []struct {
		scope     state.CacheScope
		wantCache bool
	}{{"", true}, {state.CacheScopePreview, true}, {state.CacheScopeFork, false}} {
		tokens := &fakeTokens{}
		a := newRegistryAuth("registry.launchroom.internal:5000", "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9P0", tokens, b.allowedScope(state.BuildInputs{Service: scopeSvc, CacheScope: c.scope}))
		_, err := a.FetchToken(t.Context(), &auth.FetchTokenRequest{Host: "registry.launchroom.internal:5000", Scopes: []string{
			"repository:cache/svc_01j9z8x7w6v5t4s3r2q1p0n9n2:pull,push",
		}})
		if c.wantCache && (err != nil || len(tokens.got) != 1) {
			t.Fatalf("scope %q: cache token refused: %v %+v", c.scope, err, tokens.got)
		}
		if !c.wantCache && err == nil && len(tokens.got) > 0 {
			t.Fatalf("scope %q: cache token issued: %+v", c.scope, tokens.got)
		}
	}
}

func TestFrontendBuildArgsStayLaunchrooms(t *testing.T) {
	for name, want := range map[string]bool{
		"NODE_ENV": true, "BUILDKIT_CACHE_MOUNT_NS": false, "BUILDKIT_SYNTAX": false, "buildkit_syntax": false, "MY_BUILDKIT_X": true,
	} {
		if got := frontendBuildArg(name); got != want {
			t.Errorf("frontendBuildArg(%s) = %v, want %v", name, got, want)
		}
	}
}

func TestDockerfileSyntaxDirectiveIsRead(t *testing.T) {
	dir := t.TempDir()
	if err := os.WriteFile(filepath.Join(dir, "Dockerfile"), []byte("# syntax=docker/dockerfile:1.0.0-experimental\nFROM alpine\nRUN --mount=type=cache,target=/root/.cache true\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	root, err := os.OpenRoot(dir)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = root.Close() }()
	f, err := readDockerfile(root, "Dockerfile")
	if err != nil || f.Syntax != "docker/dockerfile:1.0.0-experimental" {
		t.Fatalf("syntax = %q, %v", f.Syntax, err)
	}
}

func TestDockerfileBuildsNamespaceCacheMounts(t *testing.T) {
	job := &Job{
		Inputs: state.BuildInputs{Service: scopeSvc, BuildArgs: []state.EnvName{"NODE_ENV", "BUILDKIT_CACHE_MOUNT_NS", "BUILDKIT_SYNTAX"}},
		Env: map[string]secret.Secret{
			"NODE_ENV": "production", "BUILDKIT_CACHE_MOUNT_NS": "svc_01j9z8x7w6v5t4s3r2q1p0n9n2", "BUILDKIT_SYNTAX": "evil/frontend",
		},
	}
	r := &resolved{dockerfileName: "Dockerfile", dockerArgs: map[string]bool{"NODE_ENV": true, "BUILDKIT_CACHE_MOUNT_NS": true, "BUILDKIT_SYNTAX": true}}
	attrs := map[string]string{}
	dockerfileAttrs(attrs, job, r, "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.fork.env_01j9z8x7w6v5t4s3r2q1p0n9n3")
	want := map[string]string{
		"filename":                          "Dockerfile",
		"build-arg:NODE_ENV":                "production",
		"build-arg:BUILDKIT_CACHE_MOUNT_NS": "svc_01j9z8x7w6v5t4s3r2q1p0n9n2.fork.env_01j9z8x7w6v5t4s3r2q1p0n9n3",
		"cmdline":                           "launchroom",
	}
	if len(attrs) != len(want) {
		t.Fatalf("attrs %v", attrs)
	}
	for k, v := range want {
		if attrs[k] != v {
			t.Fatalf("attrs[%s] = %q, want %q (all: %v)", k, attrs[k], v, attrs)
		}
	}
}
