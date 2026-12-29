package build

import (
	"slices"

	rpplan "github.com/railwayapp/railpack/core/plan"
)

const (
	composerStep = "install:composer"
	vendorSum    = "/opt/launchroom/vendor.sum"
	// listVendor writes one line per file below /app/vendor with everything
	// that changes when a file does (ctime included, which no tool can set
	// back). Folders without their times: overlayfs reports others per step.
	// Railpack puts build commands in single quotes, so it has none.
	listVendor = `find /app/vendor -type d -printf "%p %m\n" -o -printf "%p %y %m %s %T@ %C@ %l\n" | LC_ALL=C sort > /tmp/launchroom-vendor`
	// rememberVendor writes no sum for an empty listing, so a listing that
	// failed never matches.
	rememberVendor = listVendor + `; if [ -s /tmp/launchroom-vendor ]; then mkdir -p /opt/launchroom && sha256sum < /tmp/launchroom-vendor > ` + vendorSum + `; fi; rm -f /tmp/launchroom-vendor`
	dropVendor     = listVendor + `; if [ -s ` + vendorSum + ` ] && [ "$(sha256sum < /tmp/launchroom-vendor)" = "$(cat ` + vendorSum + `)" ]; then rm -rf /app/vendor; fi; rm -f /tmp/launchroom-vendor`
)

// shareVendor keeps a PHP app's vendor folder once in the image. The image
// starts from the step that ran composer install, which has the folder, and
// the copy of /app brought it a second time: 184 of 187 MB in every push of
// a Laravel app, packed, uploaded, downloaded and unpacked although nothing
// in it had changed. The folder is left out of the copy when the build
// didn't touch it; otherwise, and when that can't be told, it is copied.
func shareVendor(p *rpplan.BuildPlan) {
	if p.Deploy.Base.Step != composerStep {
		return
	}
	composer := slices.IndexFunc(p.Steps, func(s rpplan.Step) bool { return s.Name == composerStep })
	input := slices.IndexFunc(p.Deploy.Inputs, func(l rpplan.Layer) bool {
		return (l.Step == appFilesStep || l.Step == "build") && slices.Equal(l.Include, []string{"."})
	})
	if composer < 0 || input < 0 {
		return
	}
	in := &p.Deploy.Inputs[input]
	if in.Step == "build" {
		if len(in.Exclude) > 0 {
			return // removeExcluded couldn't express the pattern
		}
		step := rpplan.NewStep(appFilesStep)
		step.Secrets = nil
		step.Inputs = []rpplan.Layer{rpplan.NewStepLayer(in.Step)}
		p.Steps = append(p.Steps, *step)
		in.Step = appFilesStep
	}
	p.Steps[composer].Commands = append(p.Steps[composer].Commands,
		rpplan.NewExecShellCommand(rememberVendor, rpplan.ExecOptions{CustomName: "remember the files in vendor"}))
	files := slices.IndexFunc(p.Steps, func(s rpplan.Step) bool { return s.Name == appFilesStep })
	p.Steps[files].Commands = append(p.Steps[files].Commands,
		rpplan.NewExecShellCommand(dropVendor, rpplan.ExecOptions{CustomName: "leave out vendor if the build didn't change it"}))
}
