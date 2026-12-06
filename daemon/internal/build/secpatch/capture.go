package secpatch

import (
	"strings"
	"sync"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Sink receives build log lines (build.LogSink).
type Sink interface {
	Line(step string, stream state.LogStream, text string)
}

// Capture reads the check script's report lines out of the build log and
// writes a sentence per patch in their place: the raw lines are for
// launchroomd, the sentences for people.
type Capture struct {
	sink    Sink
	plan    *Plan
	mu      sync.Mutex
	reports map[string]Report
}

// NewCapture wraps sink for the plan's groups.
func NewCapture(sink Sink, plan *Plan) *Capture {
	return &Capture{sink: sink, plan: plan, reports: map[string]Report{}}
}

// Line implements Sink.
func (c *Capture) Line(step string, stream state.LogStream, text string) {
	i := strings.Index(text, ReportPrefix+"{")
	if i < 0 {
		c.sink.Line(step, stream, text)
		return
	}
	r, ok := ParseReport(text[i:])
	if !ok {
		return
	}
	k := string(r.Ecosystem) + " " + r.Name
	c.mu.Lock()
	old, seen := c.reports[k]
	c.reports[k] = r
	c.mu.Unlock()
	if seen && old.Lock == r.Lock && strings.Join(old.Versions, ",") == strings.Join(r.Versions, ",") {
		return
	}
	for _, res := range c.plan.Results(map[string]Report{k: r}) {
		if string(res.Ecosystem) == string(r.Ecosystem) && string(res.Name) == r.Name {
			c.sink.Line(step, state.StreamStdout, Describe(res))
		}
	}
}

// Results is the plan's results with the reports read so far.
func (c *Capture) Results() []state.SecurityPatchResult {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.plan.Results(c.reports)
}

// skipText says in a few words why a patch was skipped.
var skipText = map[state.PatchSkipReason]string{
	state.SkipDockerfile:       "the service builds with its own Dockerfile, which launchroom doesn't change",
	state.SkipNotFound:         "this build doesn't contain that version",
	state.SkipAlreadyFixed:     "the lockfile already asks for a fixed version",
	state.SkipNoLockfile:       "there is no lockfile to update",
	state.SkipUnsupported:      "launchroom can't update this lockfile or package manager",
	state.SkipOwnOverride:      "the project already overrides this package itself",
	state.SkipOwnInstall:       "the service sets its own install command",
	state.SkipSeveralLines:     "yarn 1 can't update one major version of a package that is installed in several",
	state.SkipResolutionFailed: "the package manager couldn't move to the fixed version (version constraints or conflicts)",
	state.SkipInstallFailed:    "the install failed with the fixed version, so this build installs the old one",
	state.SkipNotVerified:      "after the install, the lockfile still had an affected version",
	state.SkipNoRelease:        "no release of that line with the fix is available yet",
	state.SkipSetInLaunchroom:  "the version is set in the service's build settings",
}

// Describe is the build log's sentence for a result.
func Describe(r state.SecurityPatchResult) string {
	name := string(r.Name)
	if r.Ecosystem == state.EcosystemGo && r.Name == "stdlib" {
		name = "Go"
	}
	if r.Status == state.PatchApplied {
		if IsRuntimeResult(r) {
			if r.Source != "" {
				return "Security update: " + string(r.Source) + " asks for " + runtimeLabel(name) + " " + string(r.Version) + "; this build uses " + string(r.To) + " instead, which fixes a security issue. Update " + string(r.Source) + " next time you work on this project."
			}
			return "Security update: this build uses " + runtimeLabel(name) + " " + string(r.To) + " instead of " + string(r.Version) + ", which fixes a security issue."
		}
		source := string(r.Source)
		if source == "" {
			source = "The lockfile"
		}
		return "Security update: " + source + " wants " + name + " " + string(r.Version) + "; this build uses " + string(r.To) + " instead. Update your lockfile next time you work on this project."
	}
	why := skipText[r.Reason]
	if why == "" {
		why = string(r.Reason)
	}
	return "Security update for " + runtimeLabel(name) + " " + string(r.Version) + " not applied: " + why + "."
}

// IsRuntimeResult says whether a result is a runtime's.
func IsRuntimeResult(r state.SecurityPatchResult) bool { return state.IsRuntime(r.Ecosystem, r.Name) }

func runtimeLabel(name string) string {
	switch name {
	case "node":
		return "Node.js"
	case "python":
		return "Python"
	case "ruby":
		return "Ruby"
	}
	return name
}
