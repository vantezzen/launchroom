package build

import (
	"path"
	"slices"
	"strings"

	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/nextadapter"
)

// shareStandaloneModules gives the packages in a Next.js standalone output a
// layer of their own. They are 39 of the 42 MB of a small app and stay the
// same until its dependencies change, but in one layer with the app they were
// copied, packed, uploaded, downloaded and unpacked on every push (D192).
//
// The adapter's finalize command moves out of the "build" step into a step
// that also deletes the packages, so the image can take them from the one and
// everything else from the other. BuildKit identifies a copy by its files, so
// unchanged packages are the layer the last deployment already has. Leaving
// them out with an exclude pattern instead would read every file once per
// folder level (removeExcluded). Packages elsewhere in the output (an app's
// own node_modules in a workspace) stay with the app.
func shareStandaloneModules(p *rpplan.BuildPlan) {
	if slices.ContainsFunc(p.Steps, func(s rpplan.Step) bool { return s.Name == appFilesStep }) {
		return
	}
	build := slices.IndexFunc(p.Steps, func(s rpplan.Step) bool { return s.Name == "build" })
	input := slices.IndexFunc(p.Deploy.Inputs, func(l rpplan.Layer) bool {
		return l.Step == "build" && len(l.Include) == 1 && len(l.Exclude) == 0 &&
			strings.HasSuffix("/"+l.Include[0], "/.next/standalone") && plainPath.MatchString(l.Include[0])
	})
	if build < 0 || input < 0 || len(p.Steps[build].Commands) == 0 {
		return
	}
	cmds := p.Steps[build].Commands
	finalize, ok := cmds[len(cmds)-1].(rpplan.ExecCommand)
	if !ok || !strings.HasSuffix(finalize.CustomName, nextadapter.FinalizeCommand) {
		return
	}
	standalone := p.Deploy.Inputs[input].Include[0]
	modules := path.Join(standalone, "node_modules")

	step := rpplan.NewStep(appFilesStep)
	step.Secrets = nil
	step.Inputs = []rpplan.Layer{rpplan.NewStepLayer("build")}
	step.Commands = []rpplan.Command{rpplan.NewExecShellCommand(
		finalize.CustomName+" && rm -rf -- /app/"+modules, rpplan.ExecOptions{CustomName: finalize.CustomName})}
	p.Steps[build].Commands = cmds[:len(cmds)-1]
	p.Steps = append(p.Steps, *step)
	p.Deploy.Inputs = slices.Replace(p.Deploy.Inputs, input, input+1,
		rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{modules}}),
		rpplan.NewStepLayer(appFilesStep, rpplan.Filter{Include: []string{standalone}}))
}
