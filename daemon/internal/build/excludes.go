package build

import (
	"path"
	"regexp"
	"slices"
	"strings"

	rpplan "github.com/railwayapp/railpack/core/plan"
)

// appFilesStep is the step removeExcluded adds.
const appFilesStep = "launchroom:app-files"

// plainPath is a path below /app without pattern characters.
var plainPath = regexp.MustCompile(`^[A-Za-z0-9._][A-Za-z0-9._-]*(/[A-Za-z0-9._][A-Za-z0-9._-]*)*$`)

// removeExcluded deletes the folders the image leaves out of /app (such as
// node_modules) in a step of their own, instead of only excluding them from
// the copy. BuildKit identifies a copy by its files' checksums, and with an
// exclude pattern it reads the excluded files too, and every file again for
// each folder above it (contenthash includedPaths, v0.34): 4 to 9 minutes
// for a Laravel app on a small server. A copy without a pattern reads each
// file once.
func removeExcluded(p *rpplan.BuildPlan) {
	if slices.ContainsFunc(p.Steps, func(s rpplan.Step) bool { return s.Name == appFilesStep }) {
		return
	}
	for i := range p.Deploy.Inputs {
		in := &p.Deploy.Inputs[i]
		if in.Step == "" || !slices.Equal(in.Include, []string{"."}) || len(in.Exclude) == 0 {
			continue
		}
		args := []string{"rm", "-rf", "--"}
		for _, name := range in.Exclude {
			if !plainPath.MatchString(name) || slices.Contains(strings.Split(name, "/"), "..") {
				return
			}
			args = append(args, "/app/"+name)
		}
		step := rpplan.NewStep(appFilesStep)
		step.Secrets = nil
		step.Inputs = []rpplan.Layer{rpplan.NewStepLayer(in.Step)}
		step.Commands = []rpplan.Command{rpplan.NewExecCommand(strings.Join(args, " "),
			rpplan.ExecOptions{CustomName: "leave out " + strings.Join(in.Exclude, ", ")})}
		p.Steps = append(p.Steps, *step)
		in.Step = appFilesStep
		// Railpack merges layers instead of copying them only while they
		// don't overlap, and the pattern is what tells it so.
		if !otherAppLayer(p.Deploy.Inputs, i) {
			in.Exclude = nil
		}
		return
	}
}

// otherAppLayer reports whether another input brings files below /app.
func otherAppLayer(inputs []rpplan.Layer, self int) bool {
	for i, in := range inputs {
		if i == self {
			continue
		}
		for _, inc := range in.Include {
			if !path.IsAbs(inc) {
				return true
			}
			if c := path.Clean(inc); c == "/" || c == "/app" || strings.HasPrefix(c, "/app/") {
				return true
			}
		}
	}
	return false
}
