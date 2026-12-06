//go:build integration

package integration

import (
	"context"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/build"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// versionsScript lists every installed version of a package below
// node_modules (npm and yarn hoist it, pnpm keeps it in .pnpm).
const versionsScript = `const fs=require('fs'),path=require('path');const want=process.argv[1];const out=new Set();
(function walk(dir,depth){let names;try{names=fs.readdirSync(dir)}catch{return}
for(const n of names){const p=path.join(dir,n);if(n===want){try{out.add(JSON.parse(fs.readFileSync(path.join(p,'package.json'),'utf8')).version)}catch{}}
if(depth<8&&(n==='node_modules'||n.startsWith('@')||n==='.pnpm'||dir.endsWith('.pnpm')||dir.endsWith('node_modules')))walk(p,depth+1)}})('node_modules',0);
console.log('versions:'+[...out].sort().join(','))`

// Security patches at build time (D140): fixture apps whose lockfiles have
// a vulnerable transitive dependency build with the fixed version, checked
// by launchroomd after the install, and the image runs it; the repository's
// lockfile is unchanged.
func TestBuildAppliesSecurityPatches(t *testing.T) {
	be := setupBuild(t)
	ctx, cancel := context.WithTimeout(t.Context(), 60*time.Minute)
	defer cancel()

	cases := []struct {
		fixture, lockfile string
		patch             state.SecurityPatch
		run               []string
	}{
		{"security-npm", "package-lock.json", state.SecurityPatch{Ecosystem: state.EcosystemNpm, Name: "nanoid", Version: "3.3.6", Fixed: "3.3.8"}, []string{"node", "-e", versionsScript, "nanoid"}},
		{"security-pnpm", "pnpm-lock.yaml", state.SecurityPatch{Ecosystem: state.EcosystemNpm, Name: "nanoid", Version: "3.3.6", Fixed: "3.3.8"}, []string{"node", "-e", versionsScript, "nanoid"}},
		{"security-yarn", "yarn.lock", state.SecurityPatch{Ecosystem: state.EcosystemNpm, Name: "nanoid", Version: "3.3.6", Fixed: "3.3.8"}, []string{"node", "-e", versionsScript, "nanoid"}},
		{"security-composer", "composer.lock", state.SecurityPatch{Ecosystem: state.EcosystemPackagist, Name: "guzzlehttp/psr7", Version: "2.4.4", Fixed: "2.4.5"}, []string{"php", "public/index.php"}},
	}
	for i, c := range cases {
		t.Run(c.fixture, func(t *testing.T) {
			inputs := be.inputs(c.fixture, state.BuilderAuto)
			// Not a fix: proves a patch for a package the build doesn't have is reported, not failed.
			inputs.SecurityPatches = []state.SecurityPatch{c.patch, {Ecosystem: c.patch.Ecosystem, Name: "left-pad", Version: "1.3.0", Fixed: "1.3.1"}}
			if c.patch.Ecosystem == state.EcosystemPackagist {
				inputs.SecurityPatches[1].Name = "left/pad"
			}
			if err := inputs.SecurityPatches[0].Fixed.Validate(); err != nil {
				t.Fatal(err)
			}
			task := state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0SP0" + "ABCDEFGH"[i:i+1])
			be.lease(task)
			sink := &captureSink{}
			out, err := be.builder.Run(ctx, build.Job{Task: task, Inputs: inputs, Image: appImage, Sink: sink})
			logs := sink.all()
			if err != nil {
				t.Fatalf("build: %v\n%s", err, tail(logs, 150))
			}
			results := out.Summary.SecurityPatches
			t.Logf("results %+v", results)
			if len(results) != 2 || results[0].Status != state.PatchApplied || results[0].To.Compare(c.patch.Fixed) < 0 || string(results[0].Source) != c.lockfile {
				t.Fatalf("patch result %+v\n%s", results, tail(logs, 80))
			}
			if results[1].Status != state.PatchSkipped || results[1].Reason != state.SkipNotFound {
				t.Fatalf("absent package %+v", results[1])
			}
			sentence := "Security update: " + c.lockfile + " wants " + string(c.patch.Name) + " " + string(c.patch.Version) + "; this build uses " + string(results[0].To) + " instead."
			if !strings.Contains(logs, sentence) {
				t.Fatalf("build log lacks %q:\n%s", sentence, tail(logs, 80))
			}
			if strings.Contains(logs, "launchroom-security {") {
				t.Fatalf("the raw report reached the build log:\n%s", tail(logs, 40))
			}
			// What the dashboard receives must pass the protocol's checks.
			completion := state.TaskCompletion{TypeMeta: state.NewTypeMeta(state.KindTaskCompletion), Attempt: 1, Outcome: state.OutcomeSucceeded,
				TaskResults: state.TaskResults{Build: &state.BuildResult{Image: out.Image, DurationMs: 1, Summary: &out.Summary}}}
			if err := completion.Validate(); err != nil {
				t.Fatalf("completion: %v", err)
			}

			id := runImage(ctx, t, be, out.Image, c.run, []string{"PORT=3000"})
			waitExited(ctx, t, be.api, id)
			got := containerLogs(t, be.api, id) //nolint:contextcheck // reads the logs on the test's own context (t.Context)
			want := string(results[0].To)
			if c.patch.Ecosystem == state.EcosystemPackagist {
				want = "psr7 " + strings.TrimPrefix(want, "v")
			}
			if !strings.Contains(got, want) || strings.Contains(got, string(c.patch.Version)+"\n") || strings.Contains(got, ","+string(c.patch.Version)) || strings.Contains(got, ":"+string(c.patch.Version)) {
				t.Fatalf("the image runs %q, want %s", got, want)
			}
		})
	}
}

// A Dockerfile build reports every patch as skipped: launchroom doesn't
// change a repository's Dockerfile.
func TestBuildSecurityPatchSkips(t *testing.T) {
	be := setupBuild(t)
	ctx, cancel := context.WithTimeout(t.Context(), 20*time.Minute)
	defer cancel()
	inputs := be.inputs("dockerfile-secret", state.BuilderAuto)
	inputs.SecurityPatches = []state.SecurityPatch{{Ecosystem: state.EcosystemNpm, Name: "nanoid", Version: "3.3.6", Fixed: "3.3.8"}}
	task := state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0SP1A")
	be.lease(task)
	out, err := be.builder.Run(ctx, build.Job{Task: task, Inputs: inputs, Sink: &captureSink{}})
	if err != nil {
		t.Fatalf("plan: %v", err)
	}
	if got := out.Summary.SecurityPatches; len(got) != 1 || got[0].Reason != state.SkipDockerfile {
		t.Fatalf("results %+v", got)
	}
}
