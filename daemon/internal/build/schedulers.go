package build

import (
	"bufio"
	"encoding/json"
	"io"
	"io/fs"
	"path"
	"regexp"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// In-process schedulers (docs/24 §3.3): libraries that run scheduled or
// repeating jobs inside the app's own process. They don't run while the app
// hibernates, so the dashboard asks before turning hibernation on. Only the
// app's own (direct, non-dev) dependencies count; a missing or unreadable
// manifest is no fact, never an error. Nothing here executes repository code.

// Limits of the scheduler scan.
const (
	maxSchedulerManifestBytes = 1 << 20
	// The JVM annotation scan reads at most this many files and bytes below src/.
	maxSchedulerSourceFiles = 2000
	maxSchedulerSourceBytes = 8 << 20
)

// Library names for facts that aren't a dependency name.
const (
	// schedulerLaravelWork is Laravel's `artisan schedule:work` as the start
	// command (the grammar has no ':', so it is named after the framework).
	schedulerLaravelWork = "laravel/schedule-work"
	schedulerSpring      = "@Scheduled"
)

var (
	nodeSchedulers = []string{"node-cron", "cron", "node-schedule", "croner", "agenda", "bree", "bull", "bullmq", "@nestjs/schedule"}
	// Python names in PEP 503 normal form.
	pythonSchedulers = []string{"apscheduler", "schedule", "rq-scheduler", "django-q", "django-q2", "huey"}
	rubySchedulers   = []string{"sidekiq-cron", "sidekiq-scheduler", "rufus-scheduler", "clockwork", "whenever"}
	phpSchedulers    = []string{"spatie/laravel-cronless-schedule"}
	goSchedulers     = []string{"github.com/robfig/cron", "github.com/go-co-op/gocron"}

	rePyNormal     = regexp.MustCompile(`[-_.]+`)
	rePyReqName    = regexp.MustCompile(`^([A-Za-z0-9][A-Za-z0-9._-]*)`)
	rePyQuoted     = regexp.MustCompile(`["']([A-Za-z0-9][A-Za-z0-9._-]*)\s*(?:\[[^\]]*\])?\s*(?:[<>=!~;@ ]|["'])`)
	rePyKey        = regexp.MustCompile(`^([A-Za-z0-9][A-Za-z0-9._-]*)\s*=`)
	reGemLine      = regexp.MustCompile(`(?m)^\s*gem\s+['"]([A-Za-z0-9_.-]+)['"]`)
	reLockDep      = regexp.MustCompile(`^  ([A-Za-z0-9_.-]+)`)
	reGoRequire    = regexp.MustCompile(`^\s*(?:require\s+)?([A-Za-z0-9._~/-]+)\s+v[0-9]`)
	reGoMajor      = regexp.MustCompile(`/v[0-9]+$`)
	reMixDep       = regexp.MustCompile(`\{\s*:([a-z_][a-z0-9_]*)\s*,`)
	rePackageRef   = regexp.MustCompile(`(?i)<PackageReference\s+Include\s*=\s*"([A-Za-z0-9._-]+)"`)
	reCeleryBeat   = regexp.MustCompile(`\bcelery\b.*(?:\sbeat\b|\s-B\b|\s--beat\b)`)
	reLaravelWork  = regexp.MustCompile(`\bartisan\s+schedule:work\b`)
	reGoodJobCron  = regexp.MustCompile(`good_job\.(?:cron|enable_cron)\b`)
	reObanCron     = regexp.MustCompile(`Oban\.Plugins\.Cron\b`)
	reSpringSched  = regexp.MustCompile(`@Scheduled\b`)
	reSpringEnable = regexp.MustCompile(`@EnableScheduling\b`)
)

// schedulerScan collects facts, the first source per library.
type schedulerScan struct {
	fsys  fs.FS
	found map[string]state.RelPath
}

func (s *schedulerScan) add(library, source string) {
	if _, dup := s.found[library]; dup {
		return
	}
	s.found[library] = state.RelPath(source)
}

func (s *schedulerScan) read(name string) (string, bool) {
	f, err := s.fsys.Open(name)
	if err != nil {
		return "", false
	}
	defer func() { _ = f.Close() }()
	if st, err := f.Stat(); err != nil || !st.Mode().IsRegular() {
		return "", false
	}
	b, err := io.ReadAll(io.LimitReader(f, maxSchedulerManifestBytes))
	if err != nil {
		return "", false
	}
	return string(b), true
}

// detectSchedulers returns the in-process schedulers the app directory
// fsys shows (sorted by library, at most state.MaxSchedulerFacts, each valid
// by the protocol's grammar). startCommand is the build's start command:
// Laravel's schedule:work and a celery beat count only as the command the
// service runs (or the Procfile's web process).
func detectSchedulers(fsys fs.FS, startCommand string) []state.SchedulerFact {
	s := &schedulerScan{fsys: fsys, found: map[string]state.RelPath{}}
	s.node()
	s.python()
	s.ruby()
	s.php()
	s.jvm()
	s.golang()
	s.elixir()
	s.dotnet()
	s.commands(startCommand)

	libs := make([]string, 0, len(s.found))
	for l := range s.found {
		libs = append(libs, l)
	}
	slices.Sort(libs)
	var out []state.SchedulerFact
	for _, l := range libs {
		f := state.SchedulerFact{Library: state.SchedulerLibrary(l), Source: s.found[l]}
		if f.Library.Validate() != nil {
			continue
		}
		if f.Source != "" && f.Source.Validate() != nil {
			f.Source = ""
		}
		out = append(out, f)
		if len(out) == state.MaxSchedulerFacts {
			break
		}
	}
	return out
}

// node: package.json dependencies (devDependencies aren't in the running app).
func (s *schedulerScan) node() {
	raw, ok := s.read("package.json")
	if !ok {
		return
	}
	var pkg struct {
		Dependencies map[string]any `json:"dependencies"`
	}
	if json.Unmarshal([]byte(raw), &pkg) != nil {
		return
	}
	for _, l := range nodeSchedulers {
		if _, ok := pkg.Dependencies[l]; ok {
			s.add(l, "package.json")
		}
	}
}

func pyNormal(name string) string { return strings.ToLower(rePyNormal.ReplaceAllString(name, "-")) }

// python: requirements files, pyproject.toml (runtime dependency sections)
// and Pipfile [packages].
func (s *schedulerScan) python() {
	deps := map[string]string{}
	add := func(name, source string) {
		n := pyNormal(name)
		if _, ok := deps[n]; !ok {
			deps[n] = source
		}
	}
	for _, n := range []string{"requirements.txt", "requirements/base.txt", "requirements/prod.txt", "requirements/production.txt"} {
		raw, ok := s.read(n)
		if !ok {
			continue
		}
		sc := bufio.NewScanner(strings.NewReader(raw))
		for sc.Scan() {
			line := strings.TrimSpace(sc.Text())
			if line == "" || strings.HasPrefix(line, "#") || strings.HasPrefix(line, "-") {
				continue
			}
			if m := rePyReqName.FindStringSubmatch(line); m != nil {
				add(m[1], n)
			}
		}
	}
	if raw, ok := s.read("pyproject.toml"); ok {
		// [project] dependencies = [...] (PEP 621) and the keys of
		// [tool.poetry.dependencies]; never dev, test or optional groups.
		section, inArray := "", false
		sc := bufio.NewScanner(strings.NewReader(raw))
		for sc.Scan() {
			line := strings.TrimSpace(sc.Text())
			if inArray {
				if strings.HasPrefix(line, "]") {
					inArray = false
					continue
				}
				for _, m := range rePyQuoted.FindAllStringSubmatch(line+" ", -1) {
					add(m[1], "pyproject.toml")
				}
				continue
			}
			if strings.HasPrefix(line, "[") {
				section = strings.ToLower(line)
				continue
			}
			switch {
			case section == "[project]" && strings.HasPrefix(line, "dependencies") && strings.Contains(line, "["):
				inArray = !strings.Contains(line, "]")
				for _, m := range rePyQuoted.FindAllStringSubmatch(line+" ", -1) {
					add(m[1], "pyproject.toml")
				}
			case section == "[tool.poetry.dependencies]":
				if m := rePyKey.FindStringSubmatch(line); m != nil && strings.ToLower(m[1]) != "python" {
					add(m[1], "pyproject.toml")
				}
			}
		}
	}
	if raw, ok := s.read("Pipfile"); ok {
		in := false
		sc := bufio.NewScanner(strings.NewReader(raw))
		for sc.Scan() {
			line := strings.TrimSpace(sc.Text())
			if strings.HasPrefix(line, "[") {
				in = line == "[packages]"
				continue
			}
			if m := rePyKey.FindStringSubmatch(line); in && m != nil {
				add(m[1], "Pipfile")
			}
		}
	}
	for _, l := range pythonSchedulers {
		if src, ok := deps[l]; ok {
			s.add(l, src)
		}
	}
}

// ruby: the Gemfile's gems and Gemfile.lock's DEPENDENCIES (direct gems only).
func (s *schedulerScan) ruby() {
	gems := map[string]string{}
	if raw, ok := s.read("Gemfile"); ok {
		for _, m := range reGemLine.FindAllStringSubmatch(raw, -1) {
			gems[m[1]] = "Gemfile"
		}
	}
	if raw, ok := s.read("Gemfile.lock"); ok {
		in := false
		sc := bufio.NewScanner(strings.NewReader(raw))
		for sc.Scan() {
			line := sc.Text()
			if line != "" && line[0] != ' ' {
				in = line == "DEPENDENCIES"
				continue
			}
			if m := reLockDep.FindStringSubmatch(line); in && m != nil {
				if _, ok := gems[m[1]]; !ok {
					gems[m[1]] = "Gemfile.lock"
				}
			}
		}
	}
	if len(gems) == 0 {
		return
	}
	for _, l := range rubySchedulers {
		if src, ok := gems[l]; ok {
			s.add(l, src)
		}
	}
	// good_job and solid_queue are job queues first; they schedule only with
	// their cron or recurring configuration.
	if src, ok := gems["good_job"]; ok && s.configMatches("config", ".rb", reGoodJobCron) {
		s.add("good_job", src)
	}
	if src, ok := gems["solid_queue"]; ok {
		if _, ok := s.read("config/recurring.yml"); ok {
			s.add("solid_queue", src)
		}
	}
}

// configMatches reports whether a file directly in dir (or one level below)
// with the extension matches re.
func (s *schedulerScan) configMatches(dir, ext string, re *regexp.Regexp) bool {
	found := false
	_ = fs.WalkDir(s.fsys, dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil || found {
			return fs.SkipAll
		}
		if d.IsDir() {
			if p != dir && strings.Count(strings.TrimPrefix(p, dir+"/"), "/") >= 1 {
				return fs.SkipDir
			}
			return nil
		}
		if !d.Type().IsRegular() || path.Ext(p) != ext {
			return nil
		}
		if raw, ok := s.read(p); ok && re.MatchString(raw) {
			found = true
			return fs.SkipAll
		}
		return nil
	})
	return found
}

// php: composer.json require (require-dev isn't deployed by intent).
func (s *schedulerScan) php() {
	raw, ok := s.read("composer.json")
	if !ok {
		return
	}
	var c struct {
		Require map[string]any `json:"require"`
	}
	if json.Unmarshal([]byte(raw), &c) != nil {
		return
	}
	for _, l := range phpSchedulers {
		if _, ok := c.Require[l]; ok {
			s.add(l, "composer.json")
		}
	}
}

// jvm: Quartz in the build file, Spring's @Scheduled with @EnableScheduling
// in the sources below src/.
func (s *schedulerScan) jvm() {
	build := ""
	for _, n := range []string{"pom.xml", "build.gradle", "build.gradle.kts"} {
		raw, ok := s.read(n)
		if !ok {
			continue
		}
		if build == "" {
			build = n
		}
		if strings.Contains(raw, "org.quartz-scheduler") || strings.Contains(raw, "spring-boot-starter-quartz") {
			s.add("org.quartz-scheduler", n)
		}
	}
	if build == "" {
		return
	}
	scheduled, enabled := "", false
	files, bytes := 0, 0
	_ = fs.WalkDir(s.fsys, "src", func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil //nolint:nilerr // best effort: skip unreadable entries
		}
		if d.IsDir() || !d.Type().IsRegular() {
			return nil // symlinks are never followed
		}
		if ext := path.Ext(p); ext != ".java" && ext != ".kt" {
			return nil
		}
		if files >= maxSchedulerSourceFiles || bytes >= maxSchedulerSourceBytes {
			return fs.SkipAll
		}
		files++
		raw, ok := s.read(p)
		if !ok {
			return nil
		}
		bytes += len(raw)
		if scheduled == "" && reSpringSched.MatchString(raw) {
			scheduled = p
		}
		enabled = enabled || reSpringEnable.MatchString(raw)
		if scheduled != "" && enabled {
			return fs.SkipAll
		}
		return nil
	})
	if scheduled != "" && enabled {
		s.add(schedulerSpring, scheduled)
	}
}

// golang: go.mod's direct requirements, reported without the major
// version suffix (github.com/robfig/cron/v3 is github.com/robfig/cron).
func (s *schedulerScan) golang() {
	raw, ok := s.read("go.mod")
	if !ok {
		return
	}
	sc := bufio.NewScanner(strings.NewReader(raw))
	for sc.Scan() {
		line := sc.Text()
		if strings.Contains(line, "// indirect") {
			continue
		}
		m := reGoRequire.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		if base := reGoMajor.ReplaceAllString(m[1], ""); slices.Contains(goSchedulers, base) {
			s.add(base, "go.mod")
		}
	}
}

// elixir: quantum, and oban only with its Cron plugin configured.
func (s *schedulerScan) elixir() {
	raw, ok := s.read("mix.exs")
	if !ok {
		return
	}
	deps := map[string]bool{}
	for _, m := range reMixDep.FindAllStringSubmatch(raw, -1) {
		deps[m[1]] = true
	}
	if deps["quantum"] {
		s.add("quantum", "mix.exs")
	}
	if deps["oban"] && s.configMatches("config", ".exs", reObanCron) {
		s.add("oban", "mix.exs")
	}
}

// dotnet: PackageReferences of the project files in the app root.
func (s *schedulerScan) dotnet() {
	entries, err := fs.ReadDir(s.fsys, ".")
	if err != nil {
		return
	}
	for _, e := range entries {
		ext := path.Ext(e.Name())
		if !e.Type().IsRegular() || (ext != ".csproj" && ext != ".fsproj" && ext != ".vbproj") {
			continue
		}
		raw, ok := s.read(e.Name())
		if !ok {
			continue
		}
		for _, m := range rePackageRef.FindAllStringSubmatch(raw, -1) {
			name := m[1]
			switch {
			case strings.EqualFold(name, "Hangfire") || strings.HasPrefix(strings.ToLower(name), "hangfire."):
				s.add("Hangfire", e.Name())
			case strings.EqualFold(name, "Quartz") || strings.HasPrefix(strings.ToLower(name), "quartz."):
				s.add("Quartz", e.Name())
			}
		}
	}
}

// commands: what the service runs. Laravel's schedule:work and a celery
// worker with an embedded beat (-B, --beat, or celery beat itself).
func (s *schedulerScan) commands(startCommand string) {
	check := func(cmd, source string) {
		if reLaravelWork.MatchString(cmd) {
			s.add(schedulerLaravelWork, source)
		}
		if reCeleryBeat.MatchString(cmd + " ") {
			s.add("celery", source)
		}
	}
	check(startCommand, "")
	if raw, ok := s.read("Procfile"); ok {
		sc := bufio.NewScanner(strings.NewReader(raw))
		for sc.Scan() {
			if cmd, ok := strings.CutPrefix(strings.TrimSpace(sc.Text()), "web:"); ok {
				check(cmd, "Procfile")
			}
		}
	}
}
