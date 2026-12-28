package commands

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/dotenv"
	"github.com/vantezzen/launchroom/cli/internal/exitcode"
	"github.com/vantezzen/launchroom/cli/internal/gitignore"
	"github.com/vantezzen/launchroom/cli/internal/link"
)

// localEnvFile holds a person's own values for `launchroom run`; they win
// over launchroom's (docs/16 §3.3). Frameworks that read `.env` files give
// it the same place above `.env`, which `env pull` writes.
const localEnvFile = ".env.local"

// pulledHeader starts every file `env pull` writes.
const pulledHeader = "Pulled by launchroom from "

// localEnv is the .env.local that applies here.
type localEnv struct {
	path   string // "" when there is none
	values map[string]string
	pulled bool // `env pull .env.local` wrote it: not a person's values
}

// readLocalEnv finds the nearest .env.local from the working directory up to
// the linked directory (only the working directory without a link).
func (a *App) readLocalEnv() (localEnv, error) {
	dir, err := a.Getwd()
	if err != nil {
		return localEnv{}, err
	}
	if dir, err = filepath.Abs(dir); err != nil {
		return localEnv{}, err
	}
	_, top, err := link.Find(dir)
	if err != nil {
		return localEnv{}, err
	}
	if top == "" {
		top = dir
	}
	for {
		path := filepath.Join(dir, localEnvFile)
		b, err := os.ReadFile(path) //nolint:gosec // the person's own file in the linked project
		if err == nil {
			if isPulled(b) {
				return localEnv{path: path, pulled: true}, nil
			}
			values, err := dotenv.Parse(string(b))
			if err != nil {
				return localEnv{}, exitcode.New(exitcode.Usage, fmt.Errorf("%s, %w", path, err))
			}
			return localEnv{path: path, values: values}, nil
		}
		if !errors.Is(err, fs.ErrNotExist) {
			return localEnv{}, err
		}
		if dir == top || dir == filepath.Dir(dir) {
			return localEnv{}, nil
		}
		dir = filepath.Dir(dir)
	}
}

func isPulled(content []byte) bool {
	return strings.HasPrefix(string(content), "# "+pulledHeader)
}

// notIgnoredWarning is set when git would commit file.
func notIgnoredWarning(file string) string {
	if res, err := gitignore.Check(file); err == nil && res.InRepo && !res.Ignored {
		return fmt.Sprintf("%s is not git-ignored: add it to .gitignore so it is never committed", file)
	}
	return ""
}

// withheldWhy says why the dashboard left secrets out and what helps.
func (a *App) withheldWhy(env api.ResolvedEnv, t *target) string {
	var reason string
	if env.WithheldReason != nil {
		reason = *env.WithheldReason
	}
	switch reason {
	case api.WithheldReasonNotRequested:
		return "--no-secrets leaves them out."
	case api.WithheldReasonRole:
		return "Your role can't read secrets. Ask an owner or admin."
	case api.WithheldReasonToken:
		if a.Getenv("LAUNCHROOM_TOKEN") != "" {
			return "LAUNCHROOM_TOKEN can't read secrets. Use a token with the permission \"Read secret values\"."
		}
		return "This sign-in can't read secrets. Run `launchroom login` again and allow \"Read secret values\"."
	case api.WithheldReasonProduction:
		return "You can read secrets outside production only. Use --environment or `launchroom link` for another environment."
	case api.WithheldReasonUsedInProduction:
		return fmt.Sprintf("Production uses them or used them, and you can read secrets outside production only. Give %s its own values.", t.Environment.Name)
	default:
		return "Your role or this sign-in can't read secrets."
	}
}

var hostKey = regexp.MustCompile(`(?i)(HOST|HOSTNAME|SERVER)$`)

// privateAddresses are the keys of vars whose value is the private address
// of one of the environment's services, which answers inside it only.
func privateAddresses(vars map[string]string, services []api.Service) []string {
	names := make([]string, 0, len(services))
	for _, svc := range services {
		if svc.Slug != "" {
			names = append(names, regexp.QuoteMeta(svc.Slug))
		}
	}
	if len(names) == 0 {
		return nil
	}
	name := "(" + strings.Join(names, "|") + ")"
	inURL := regexp.MustCompile(`^[a-zA-Z][a-zA-Z0-9+.-]*://([^/?#]*@)?` + name + `(:[0-9]+)?([/?#]|$)`)
	withPort := regexp.MustCompile(`^` + name + `:[0-9]+$`)
	bare := regexp.MustCompile(`^` + name + `$`)
	keys := []string{}
	for k, v := range vars {
		if strings.HasPrefix(k, "LAUNCHROOM_") {
			continue
		}
		if inURL.MatchString(v) || withPort.MatchString(v) || hostKey.MatchString(k) && bare.MatchString(v) {
			keys = append(keys, k)
		}
	}
	slices.Sort(keys)
	return keys
}
