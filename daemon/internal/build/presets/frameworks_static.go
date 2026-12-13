package presets

import (
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type staticSPA struct{}

func (staticSPA) Name() string { return "static-spa" }
func (staticSPA) Version() int { return 2 }

func (staticSPA) Match(_ Facts, i Info) bool { return i.Metadata["nodeIsSPA"] == "true" }

func (staticSPA) Propose(f Facts, i Info) Proposal {
	framework := i.Metadata["nodeRuntime"]
	if framework == "" || framework == "node" {
		framework = "static"
		for _, d := range []string{"vite", "react-scripts", "@angular/core", "astro", "next"} {
			if _, ok := f.PackageJSON.Dep(d); ok {
				framework = strings.TrimPrefix(strings.Split(d, "/")[0], "@")
				break
			}
		}
	}
	if framework == "react-scripts" {
		framework = "cra"
	}
	return Proposal{
		Framework: framework, Port: 8080, HealthPath: "/",
		Decisions: []Decision{{
			ID: "spa-fallback", Title: "Serve as a static site with SPA fallback",
			Detail: "Caddy serves the build output and falls back to index.html (set RAILPACK_NO_SPA=1 to disable, RAILPACK_SPA_OUTPUT_DIR to change the directory).",
		}, edgeStaticDecision},
	}
}

// edgeStaticDecision: the edge serves the build output, no container
// (D149). Turning it off keeps the container ("Run as a container"); the
// build package reads it from disabledDecisions.
var edgeStaticDecision = Decision{
	ID: state.EdgeStaticDecision, Title: "Served by the edge",
	Detail: "No container: every edge serves the build output, hashed files cached for a year. Turn off to run it as a container.",
}

// staticFiles is a plain static site (HTML in the repository, Railpack's
// staticfile provider).
type staticFiles struct{}

func (staticFiles) Name() string { return "static-files" }
func (staticFiles) Version() int { return 1 }

func (staticFiles) Match(_ Facts, i Info) bool { return i.Provider == "staticfile" }

func (staticFiles) Propose(Facts, Info) Proposal {
	return Proposal{Framework: "static", Port: 8080, HealthPath: "/", Decisions: []Decision{edgeStaticDecision}}
}
