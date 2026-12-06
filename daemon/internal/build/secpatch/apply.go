package secpatch

import (
	_ "embed"
	"encoding/json"
	"fmt"
	"maps"
	"slices"
	"strings"

	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

//go:embed scripts/check.mjs
var checkJS string

//go:embed scripts/check.php
var checkPHP string

// workRoot holds launchroom's files in the build container: outside /app,
// so the app's image never takes them from the install step.
const workRoot = "/opt/launchroom/security/"

// assetPrefix names launchroom's plan assets (as the build package's).
const assetPrefix = "launchroom:"

// lockUpdate is how each package manager updates only the lockfile,
// without running install scripts.
var lockUpdate = map[lockKind]string{
	lockNpm:   "npm install --package-lock-only --ignore-scripts --no-audit --no-fund",
	lockPnpm:  "pnpm install --lockfile-only --ignore-scripts --no-frozen-lockfile",
	lockYarn1: "yarn install --ignore-scripts --non-interactive --no-progress",
	lockBerry: "YARN_ENABLE_IMMUTABLE_INSTALLS=false yarn install --mode=update-lockfile",
}

// installPrefixes find Railpack's install command in a step.
var installPrefixes = map[lockKind][]string{
	lockNpm:      {"npm install", "npm ci"},
	lockPnpm:     {"pnpm install"},
	lockYarn1:    {"yarn install"},
	lockBerry:    {"yarn install"},
	lockComposer: {"composer install"},
}

// installSteps are the Railpack steps that install each ecosystem's
// dependencies (node provider, PHP provider with and without Node).
var installSteps = map[state.PackageEcosystem][]string{
	state.EcosystemNpm:       {"install", "install:node"},
	state.EcosystemPackagist: {"install:composer"},
}

func (g *group) dir() string {
	if g.eco == state.EcosystemPackagist {
		return workRoot + "composer"
	}
	return workRoot + "npm"
}

// prepareScript backs up the manifest and lockfile, puts the patched
// manifest in place and updates the lockfile; on failure the originals
// come back. It never fails the step.
func (g *group) prepareScript() string {
	d := g.dir()
	var b strings.Builder
	fmt.Fprintf(&b, "# launchroom security updates (D140), written by launchroomd for this build.\n")
	fmt.Fprintf(&b, "d=%s\n", d)
	if g.eco == state.EcosystemNpm {
		fmt.Fprintf(&b, "cp package.json \"$d/package.json.orig\" && cp %s \"$d/lock.orig\" && cp \"$d/package.json.patched\" package.json || { echo failed > \"$d/status\"; exit 0; }\n", g.lockfile)
		fmt.Fprintf(&b, "if %s; then\n", lockUpdate[g.kind])
	} else {
		fmt.Fprintf(&b, "cp composer.lock \"$d/lock.orig\" || { echo failed > \"$d/status\"; exit 0; }\n")
		// COMPOSER_NO_BLOCKING: Composer 2.9+ refuses versions with advisories
		// and, from 2.10, new releases (cooldown); the fix may be both. Older
		// Composers ignore the variable.
		fmt.Fprintf(&b, "if COMPOSER_NO_BLOCKING=1 composer update %s --no-install --no-scripts --no-plugins --no-interaction --no-progress --no-audit; then\n", strings.Join(g.composerArgs, " "))
	}
	b.WriteString("  echo updated > \"$d/status\"\nelse\n")
	b.WriteString(g.restore("  "))
	b.WriteString("  echo failed > \"$d/status\"\n")
	b.WriteString("  echo \"launchroom: the package manager couldn't move to the fixed versions, so this build installs without the security updates\" >&2\nfi\nexit 0\n")
	return b.String()
}

func (g *group) restore(indent string) string {
	if g.eco == state.EcosystemNpm {
		return fmt.Sprintf("%scp \"$d/package.json.orig\" package.json\n%scp \"$d/lock.orig\" %s\n", indent, indent, g.lockfile)
	}
	return fmt.Sprintf("%scp \"$d/lock.orig\" composer.lock\n", indent)
}

// installScript runs Railpack's install; when it fails with the patches,
// the originals come back and it runs once more.
func (g *group) installScript(install string) string {
	var b strings.Builder
	fmt.Fprintf(&b, "# launchroom security updates (D140), written by launchroomd for this build.\n")
	fmt.Fprintf(&b, "d=%s\n%s\nrc=$?\n", g.dir(), install)
	b.WriteString("if [ \"$rc\" -ne 0 ] && [ \"$(cat \"$d/status\" 2>/dev/null)\" = updated ]; then\n")
	b.WriteString("  echo \"launchroom: the install failed with the security updates, so it runs again without them\" >&2\n")
	b.WriteString(g.restore("  "))
	b.WriteString("  echo install_failed > \"$d/status\"\n")
	fmt.Fprintf(&b, "  %s\n  rc=$?\nfi\nexit $rc\n", install)
	return b.String()
}

func (g *group) checkConfig() (string, error) {
	names := make([]string, 0, len(g.targets))
	for _, t := range g.targets {
		names = append(names, t.name)
	}
	slices.Sort(names)
	raw, err := json.Marshal(map[string]any{"kind": g.kind, "lockfile": g.lockfile, "names": slices.Compact(names)})
	return string(raw), err
}

const safeCommandRunes = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 -=._/"

// safeCommand: Railpack's install command goes into a script verbatim, so
// it must be one of the plain commands Railpack writes itself.
func safeCommand(cmd string) bool {
	return cmd != "" && strings.IndexFunc(cmd, func(r rune) bool { return !strings.ContainsRune(safeCommandRunes, r) }) < 0
}

// Apply adds the groups to the Railpack plan: files and the prepare step
// before the install command, the install wrapped, the check after it, and
// a last command of the build step that prints the reports again (nonce
// makes it run in every build, also when the install step is cached). A
// group whose install step can't be found is dropped (its patches become
// not_verified, the build goes on unchanged).
func (p *Plan) Apply(bp *rpplan.BuildPlan, nonce string) {
	var applied []*group
	for _, g := range p.groups {
		if g.apply(bp) == nil {
			applied = append(applied, g)
			continue
		}
		for _, t := range g.targets {
			p.skipTarget(t, state.SkipUnsupported, p.repoPath(g.lockfile))
		}
	}
	p.groups = applied
	if len(applied) == 0 {
		return
	}
	idx := slices.IndexFunc(bp.Steps, func(s rpplan.Step) bool { return s.Name == "build" })
	if idx < 0 {
		return
	}
	cmd := fmt.Sprintf("cat /app/.launchroom-security-*.txt 2>/dev/null; rm -rf /app/.launchroom-security-*.txt %s; exit 0 # %s", strings.TrimSuffix(workRoot, "/"), safeNonce(nonce))
	bp.Steps[idx].Commands = append(bp.Steps[idx].Commands, rpplan.NewExecShellCommand(cmd, rpplan.ExecOptions{CustomName: "Report security updates"}))
}

func safeNonce(s string) string {
	return strings.Map(func(r rune) rune {
		if r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '_' || r == '-' {
			return r
		}
		return -1
	}, s)
}

func (g *group) apply(bp *rpplan.BuildPlan) error {
	for _, name := range installSteps[g.eco] {
		si := slices.IndexFunc(bp.Steps, func(s rpplan.Step) bool { return s.Name == name })
		if si < 0 {
			continue
		}
		st := &bp.Steps[si]
		ci := slices.IndexFunc(st.Commands, func(c rpplan.Command) bool {
			ex, ok := c.(rpplan.ExecCommand)
			if !ok {
				return false
			}
			return slices.ContainsFunc(installPrefixes[g.kind], func(pre string) bool { return ex.Cmd == pre || strings.HasPrefix(ex.Cmd, pre+" ") })
		})
		if ci < 0 {
			continue
		}
		install := st.Commands[ci].(rpplan.ExecCommand)
		if !safeCommand(install.Cmd) {
			return fmt.Errorf("install command %q", install.Cmd)
		}
		check, err := g.checkConfig()
		if err != nil {
			return err
		}
		d := g.dir()
		files := map[string]string{
			d + "/prepare.sh": g.prepareScript(),
			d + "/install.sh": g.installScript(install.Cmd),
			d + "/check.json": check,
		}
		checkCmd := "php " + d + "/check.php"
		if g.eco == state.EcosystemNpm {
			files[d+"/package.json.patched"] = string(g.manifest)
			files[d+"/check.mjs"] = checkJS
			checkCmd = "node " + d + "/check.mjs"
		} else {
			files[d+"/check.php"] = checkPHP
		}
		if st.Assets == nil {
			st.Assets = map[string]string{}
		}
		var cmds []rpplan.Command
		for _, path := range slices.Sorted(maps.Keys(files)) {
			st.Assets[assetPrefix+path] = files[path]
			cmds = append(cmds, rpplan.NewFileCommand(path, assetPrefix+path, rpplan.FileOptions{CustomName: "write " + path}))
		}
		label := "Apply security updates"
		cmds = append(cmds,
			rpplan.NewExecCommand("sh "+d+"/prepare.sh", rpplan.ExecOptions{CustomName: label}),
			rpplan.NewExecCommand("sh "+d+"/install.sh", rpplan.ExecOptions{CustomName: install.Cmd}),
			rpplan.NewExecCommand(checkCmd, rpplan.ExecOptions{CustomName: "Check security updates"}),
		)
		out := slices.Clone(st.Commands[:ci])
		out = append(out, cmds...)
		st.Commands = append(out, st.Commands[ci+1:]...)
		return nil
	}
	return errNoStep
}
