package commands

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"os"
	"os/exec"
	"os/signal"
	"slices"
	"sort"
	"strings"
	"syscall"

	"github.com/spf13/cobra"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/exitcode"
)

func (a *App) runCmd() *cobra.Command {
	var noSecrets bool
	var allowEnv []string
	var databases string
	cmd := &cobra.Command{
		Use:   "run [--databases MODE] [--no-secrets] [--allow-env NAME] -- COMMAND [ARGS...]",
		Short: "Run a local command with the service's variables injected",
		Long: "Starts COMMAND directly (no shell) with the resolved variables of the last deployed revision on top of your environment. Exits with COMMAND's exit code.\n\n" +
			"Your own values go into .env.local, in this directory or above it up to the linked one. They win over launchroom's, for example a DATABASE_URL of a local database. Keep the file git-ignored.\n\n" +
			"Outside production, the PostgreSQL, Redis and Valkey databases the variables point to are opened for your address while COMMAND runs, with temporary credentials. This needs Data access and a sign-in with \"Connect to databases\". Rows only, never the schema: run migrations against a local database.\n\n" +
			"Variables that change how programs on your machine start (PATH, LD_PRELOAD, NODE_OPTIONS, BASH_ENV, GIT_SSH_COMMAND and the like) keep your own values: " +
			"anyone who can change the service's variables could otherwise run code on your machine. Pass --allow-env NAME to take one from launchroom anyway.",
		Args: cobra.MinimumNArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			ctx := cmd.Context()
			if !slices.Contains([]string{databasesWrite, databasesRead, databasesOff}, databases) {
				return exitcode.Usagef("--databases takes write, read or off")
			}
			s, t, env, err := a.fetchEnv(ctx, !noSecrets)
			if err != nil {
				return err
			}
			local, err := a.readLocalEnv()
			if err != nil {
				return err
			}
			vars, skipped := withoutLaunchVariables(env.Variables, allowEnv)
			maps.DeleteFunc(vars, func(k, _ string) bool { _, ok := local.values[k]; return ok })
			a.describeRun(t, env, local)
			// Only for hints and databases: the command also runs without the list.
			services, _ := s.Client.Services(ctx, t.Environment.ID)
			opened := a.openDatabases(ctx, s, t, services, vars, databases)
			defer opened.close(ctx)
			if keys := privateAddresses(vars, services); len(keys) > 0 {
				a.warn("%s %s to a private address, which works inside %s only. Set your own %s in %s: %s", strings.Join(keys, ", "), plural(len(keys), "points", "point"), t.Environment.Name, plural(len(keys), "value", "values"), localEnvFile, workLocallyURL)
			}
			maps.Copy(vars, local.values)
			skipped = slices.DeleteFunc(skipped, func(k string) bool { _, ok := local.values[k]; return ok })
			if len(skipped) > 0 {
				// On stderr even with --json: stdout belongs to COMMAND.
				a.Printer.Warning("Kept your own %s: %s how programs start on your machine. Pass --allow-env NAME to use launchroom's value.", strings.Join(skipped, ", "), plural(len(skipped), "it changes", "they change"))
			}
			code, err := a.RunCommand(ctx, args, mergeEnv(os.Environ(), vars), Stdio{In: a.Stdin, Out: a.Printer.Out, Err: a.Printer.Err})
			if err != nil {
				return err
			}
			if code != 0 {
				return &childExit{code}
			}
			return nil
		},
	}
	cmd.Flags().StringVar(&databases, "databases", databasesWrite, "the environment's databases: write (read and change rows), read, or off")
	cmd.Flags().BoolVar(&noSecrets, "no-secrets", false, "leave secret values out")
	cmd.Flags().StringArrayVar(&allowEnv, "allow-env", nil, "take this variable from launchroom even though it changes how programs start (repeatable)")
	cmd.Flags().SetInterspersed(false)
	return cmd
}

// describeRun says on stderr which values COMMAND gets that a person may
// not expect: production's and their own, and which are missing.
func (a *App) describeRun(t *target, env api.ResolvedEnv, local localEnv) {
	p := a.Printer
	if p.JSON {
		return
	}
	if t.Environment.Kind == api.EnvironmentKindProduction {
		p.Warning("Running with production's variables.")
	}
	if local.pulled {
		p.Warning("%s was written by `launchroom env pull`, so its values are not used as yours. Replace it with your own values.", local.path)
	} else if len(local.values) > 0 {
		p.Info("%s", p.Dim(fmt.Sprintf("Your own values from %s: %s", local.path, strings.Join(slices.Sorted(maps.Keys(local.values)), ", "))))
	}
	if warning := notIgnoredWarning(local.path); local.path != "" && warning != "" {
		p.Warning("%s", warning)
	}
	missing := slices.DeleteFunc(slices.Clone(env.Withheld), func(k string) bool { _, ok := local.values[k]; return ok })
	if len(missing) > 0 {
		p.Warning("Running without %d secret %s: %s. %s", len(missing), plural(len(missing), "value", "values"), strings.Join(missing, ", "), a.withheldWhy(env, t))
	}
}

const workLocallyURL = "https://launchroom.vantezzen.io/docs/projects/work-locally"

// childExit passes the child's exit code through without printing an error.
type childExit struct{ code int }

func (c *childExit) Error() string { return "" }

// ExitCode returns the child's code.
func (c *childExit) ExitCode() int { return c.code }

// launchVariables change how programs start on this machine (which binary
// runs, what a shell, the dynamic linker or an interpreter loads first, the
// commands git and ssh run) or where launchroom's own token goes. A remote
// value for them would be code execution on the developer's machine for
// anyone who can change a service's variables (API-2), so `run` keeps the
// local value unless --allow-env names the key. Matched case-insensitively.
var (
	launchVariables = map[string]bool{
		"PATH": true, "HOME": true, "SHELL": true, "ENV": true, "BASH_ENV": true, "IFS": true, "CDPATH": true,
		"PS4": true, "PROMPT_COMMAND": true, "ZDOTDIR": true, "SHELLOPTS": true, "BASHOPTS": true, "GLOBIGNORE": true,
		"TMPDIR": true, "EDITOR": true, "VISUAL": true, "PAGER": true, "BROWSER": true, "GCONV_PATH": true,
		"NODE_OPTIONS": true, "NODE_PATH": true, "NODE_REPL_EXTERNAL_MODULE": true,
		"PYTHONPATH": true, "PYTHONHOME": true, "PYTHONSTARTUP": true, "PYTHONINSPECT": true, "PYTHONUSERBASE": true,
		"PYTHONWARNINGS": true, "PYTHONEXECUTABLE": true, "PYTHONBREAKPOINT": true,
		"GIT_SSH": true, "GIT_SSH_COMMAND": true, "GIT_ASKPASS": true, "GIT_EXEC_PATH": true, "GIT_EDITOR": true,
		"GIT_PAGER": true, "GIT_EXTERNAL_DIFF": true, "GIT_PROXY_COMMAND": true, "GIT_TEMPLATE_DIR": true,
		"GIT_DIR": true, "GIT_WORK_TREE": true, "LAUNCHROOM_TOKEN": true, "LAUNCHROOM_URL": true, "LAUNCHROOM_INSECURE_HTTP": true,
		"LAUNCHROOM_CREDENTIALS_STORE": true, "LAUNCHROOM_IMPORT_TOKEN": true,
		"LUA_INIT": true, "LUA_PATH": true, "LUA_CPATH": true, "R_PROFILE": true, "R_PROFILE_USER": true, "R_ENVIRON": true,
		"MAVEN_OPTS": true, "GRADLE_OPTS": true, "RUSTC_WRAPPER": true, "BUNDLE_GEMFILE": true, "GEM_HOME": true, "GEM_PATH": true,
		"PIP_INDEX_URL": true, "PIP_EXTRA_INDEX_URL": true, "UV_INDEX_URL": true, "UV_EXTRA_INDEX_URL": true,
		"RUBYOPT": true, "RUBYLIB": true, "PERLLIB": true, "PHPRC": true, "PHP_INI_SCAN_DIR": true,
		"JAVA_TOOL_OPTIONS": true, "_JAVA_OPTIONS": true, "JDK_JAVA_OPTIONS": true, "CLASSPATH": true,
		"DOTNET_STARTUP_HOOKS": true, "CORECLR_PROFILER_PATH": true, "CORECLR_ENABLE_PROFILING": true,
		"SSH_ASKPASS": true, "SUDO_ASKPASS": true, "GOFLAGS": true, "CGO_LDFLAGS": true,
		"HTTP_PROXY": true, "HTTPS_PROXY": true, "ALL_PROXY": true, "NO_PROXY": true,
	}
	launchPrefixes = []string{"LD_", "DYLD_", "PERL5", "GIT_CONFIG", "NPM_CONFIG_", "YARN_", "BUN_CONFIG_"}
)

// isLaunchVariable reports whether key is one of launchVariables.
func isLaunchVariable(key string) bool {
	k := strings.ToUpper(key)
	if launchVariables[k] {
		return true
	}
	for _, p := range launchPrefixes {
		if strings.HasPrefix(k, p) {
			return true
		}
	}
	return false
}

// withoutLaunchVariables drops launchVariables from vars unless allowed;
// returns the remaining variables and the dropped keys, sorted.
func withoutLaunchVariables(vars map[string]string, allow []string) (map[string]string, []string) {
	allowed := map[string]bool{}
	for _, k := range allow {
		allowed[strings.ToUpper(k)] = true
	}
	out := make(map[string]string, len(vars))
	skipped := []string{}
	for k, v := range vars {
		if isLaunchVariable(k) && !allowed[strings.ToUpper(k)] {
			skipped = append(skipped, k)
			continue
		}
		out[k] = v
	}
	sort.Strings(skipped)
	return out, skipped
}

// mergeEnv puts vars over base (launchroom's values win), sorted.
func mergeEnv(base []string, vars map[string]string) []string {
	m := map[string]string{}
	for _, kv := range base {
		if k, v, ok := strings.Cut(kv, "="); ok {
			m[k] = v
		}
	}
	for k, v := range vars {
		m[k] = v
	}
	out := make([]string, 0, len(m))
	for k, v := range m {
		out = append(out, k+"="+v)
	}
	sort.Strings(out)
	return out
}

// runChild starts argv (no shell), forwards SIGINT/SIGTERM and returns
// its exit code.
func runChild(ctx context.Context, argv []string, env []string, stdio Stdio) (int, error) {
	path, err := exec.LookPath(argv[0])
	if err != nil {
		return 0, exitcode.New(exitcode.Usage, err)
	}
	// No CommandContext: the child gets the terminal's signals (forwarded
	// below) and decides itself when to exit; we never SIGKILL it.
	c := exec.Command(path, argv[1:]...) //nolint:forbidigo,gosec,noctx // `launchroom run` exists to start the user's own command, as argv (docs/16 §3.3)
	c.Env = env
	c.Stdin, c.Stdout, c.Stderr = stdio.In, stdio.Out, stdio.Err
	if err := c.Start(); err != nil {
		return 0, err
	}
	sigs := make(chan os.Signal, 2)
	signal.Notify(sigs, os.Interrupt, syscall.SIGTERM)
	defer signal.Stop(sigs)
	done := make(chan error, 1)
	go func() { done <- c.Wait() }()
	for {
		select {
		case sig := <-sigs:
			_ = c.Process.Signal(sig)
		case <-ctx.Done():
			// The parent context ends on our own signal handler too; the
			// child got the signal from the terminal's process group or
			// from the case above, so wait for it to exit.
			err := <-done
			return exitCodeOf(err)
		case err := <-done:
			return exitCodeOf(err)
		}
	}
}

func exitCodeOf(err error) (int, error) {
	if err == nil {
		return 0, nil
	}
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		if ws, ok := ee.Sys().(syscall.WaitStatus); ok && ws.Signaled() {
			return 128 + int(ws.Signal()), nil
		}
		return ee.ExitCode(), nil
	}
	return 0, err
}
