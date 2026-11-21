package build

import (
	"fmt"
	"slices"
	"strings"
	"testing"
	"testing/fstest"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func schedFS(files map[string]string) fstest.MapFS {
	m := fstest.MapFS{}
	for name, body := range files {
		m[name] = &fstest.MapFile{Data: []byte(body)}
	}
	return m
}

func describeSchedulers(facts []state.SchedulerFact) string {
	parts := make([]string, 0, len(facts))
	for _, f := range facts {
		parts = append(parts, string(f.Library)+"@"+string(f.Source))
	}
	return strings.Join(parts, ",")
}

func TestDetectSchedulers(t *testing.T) {
	cases := []struct {
		name  string
		files map[string]string
		start string
		want  string
	}{
		{"none", map[string]string{"package.json": `{"dependencies":{"express":"^4"}}`}, "", ""},
		{"node deps", map[string]string{"package.json": `{"dependencies":{"node-cron":"^3","bullmq":"^5","@nestjs/schedule":"^4","express":"^4"}}`}, "",
			"@nestjs/schedule@package.json,bullmq@package.json,node-cron@package.json"},
		{"node devDependencies don't count", map[string]string{"package.json": `{"devDependencies":{"node-cron":"^3"}}`}, "", ""},
		{"node malformed", map[string]string{"package.json": `{"dependencies":`}, "", ""},
		{"python requirements, PEP 503 names", map[string]string{"requirements.txt": "Django==5.0\nAPScheduler>=3.10\n# schedule\nRQ_Scheduler==0.13\n-r base.txt\n"}, "",
			"apscheduler@requirements.txt,rq-scheduler@requirements.txt"},
		{"python pyproject PEP 621", map[string]string{"pyproject.toml": "[project]\nname = \"schedule-app\"\ndependencies = [\n  \"huey>=2\",\n  \"fastapi[standard]>=0.1\",\n]\n[project.optional-dependencies]\ndev = [\"apscheduler\"]\n"}, "",
			"huey@pyproject.toml"},
		{"python poetry", map[string]string{"pyproject.toml": "[tool.poetry.dependencies]\npython = \"^3.12\"\ndjango-q2 = \"^1\"\n[tool.poetry.group.dev.dependencies]\nschedule = \"*\"\n"}, "",
			"django-q2@pyproject.toml"},
		{"python Pipfile packages only", map[string]string{"Pipfile": "[packages]\nschedule = \"*\"\n[dev-packages]\nhuey = \"*\"\n"}, "", "schedule@Pipfile"},
		{"celery without beat", map[string]string{"requirements.txt": "celery==5\n", "Procfile": "web: celery -A proj worker\n"}, "celery -A proj worker", ""},
		{"celery with beat in the start command", map[string]string{"requirements.txt": "celery==5\n"}, "celery -A proj worker -B", "celery@"},
		{"celery beat in the Procfile web process", map[string]string{"Procfile": "web: celery -A proj beat\nworker: celery -A proj worker\n"}, "", "celery@Procfile"},
		{"celery beat in another Procfile process", map[string]string{"Procfile": "web: gunicorn app\nclock: celery -A proj beat\n"}, "", ""},
		{"ruby Gemfile and lock", map[string]string{
			"Gemfile":      "source 'https://rubygems.org'\ngem 'rails'\ngem \"sidekiq-cron\"\n",
			"Gemfile.lock": "GEM\n  specs:\n    rufus-scheduler (3.9)\n\nDEPENDENCIES\n  rails\n  whenever\n  sidekiq-cron\n",
		}, "", "sidekiq-cron@Gemfile,whenever@Gemfile.lock"},
		{"ruby transitive gems don't count", map[string]string{"Gemfile": "gem 'good_job'\n", "Gemfile.lock": "GEM\n  specs:\n    rufus-scheduler (3.9)\n"}, "", ""},
		{"good_job with cron", map[string]string{"Gemfile": "gem 'good_job'\n", "config/initializers/good_job.rb": "Rails.application.configure do\n  config.good_job.enable_cron = true\n  config.good_job.cron = {}\nend\n"}, "", "good_job@Gemfile"},
		{"solid_queue with recurring tasks", map[string]string{"Gemfile": "gem 'solid_queue'\n", "config/recurring.yml": "production:\n  x: {}\n"}, "", "solid_queue@Gemfile"},
		{"solid_queue without recurring tasks", map[string]string{"Gemfile": "gem 'solid_queue'\n"}, "", ""},
		{"php composer require only", map[string]string{"composer.json": `{"require":{"spatie/laravel-cronless-schedule":"^1"},"require-dev":{"x/y":"1"}}`}, "", "spatie/laravel-cronless-schedule@composer.json"},
		{"php dev requirement doesn't count", map[string]string{"composer.json": `{"require-dev":{"spatie/laravel-cronless-schedule":"^1"}}`}, "", ""},
		{"laravel schedule:work", map[string]string{"composer.json": `{"require":{}}`}, "php artisan schedule:work", "laravel/schedule-work@"},
		{"laravel schedule:work in the Procfile", map[string]string{"Procfile": "web: php artisan schedule:work\n"}, "", "laravel/schedule-work@Procfile"},
		{"spring scheduled with enable", map[string]string{
			"pom.xml":                     "<project></project>",
			"src/main/java/app/Jobs.java": "class Jobs { @Scheduled(fixedRate = 1000) void run() {} }",
			"src/main/java/app/App.java":  "@SpringBootApplication\n@EnableScheduling\nclass App {}",
		}, "", "@Scheduled@src/main/java/app/Jobs.java"},
		{"spring scheduled without enable", map[string]string{
			"build.gradle.kts":            "plugins {}",
			"src/main/kotlin/app/Jobs.kt": "class Jobs { @Scheduled(cron = \"0 * * * * *\") fun run() {} }",
		}, "", ""},
		{"scheduled sources without a JVM build file", map[string]string{
			"src/App.java": "@EnableScheduling class App { @Scheduled void x() {} }",
		}, "", ""},
		{"quartz", map[string]string{"build.gradle": "dependencies { implementation 'org.quartz-scheduler:quartz:2.3.2' }"}, "", "org.quartz-scheduler@build.gradle"},
		{"go modules without major suffix", map[string]string{"go.mod": "module x\n\ngo 1.22\n\nrequire (\n\tgithub.com/robfig/cron/v3 v3.0.1\n\tgithub.com/go-co-op/gocron/v2 v2.2.0 // indirect\n)\n"}, "",
			"github.com/robfig/cron@go.mod"},
		{"go single require", map[string]string{"go.mod": "module x\nrequire github.com/go-co-op/gocron v1.37.0\n"}, "", "github.com/go-co-op/gocron@go.mod"},
		{"elixir quantum, oban without cron", map[string]string{"mix.exs": "defp deps do\n  [{:quantum, \"~> 3.0\"}, {:oban, \"~> 2.17\"}]\nend\n", "config/config.exs": "config :app, Oban, queues: [default: 10]\n"}, "", "quantum@mix.exs"},
		{"elixir oban with cron", map[string]string{"mix.exs": "[{:oban, \"~> 2.17\"}]", "config/config.exs": "config :app, Oban, plugins: [{Oban.Plugins.Cron, crontab: []}]\n"}, "", "oban@mix.exs"},
		{"dotnet", map[string]string{"App.csproj": `<Project><ItemGroup><PackageReference Include="Hangfire.AspNetCore" Version="1" /><PackageReference Include="Quartz" Version="3" /></ItemGroup></Project>`}, "",
			"Hangfire@App.csproj,Quartz@App.csproj"},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			got := describeSchedulers(detectSchedulers(schedFS(tc.files), tc.start))
			if got != tc.want {
				t.Fatalf("got %q, want %q", got, tc.want)
			}
		})
	}
}

func TestDetectSchedulersValidAndBounded(t *testing.T) {
	deps := map[string]string{}
	for _, l := range nodeSchedulers {
		deps[l] = "1"
	}
	files := map[string]string{
		"package.json": fmt.Sprintf(`{"dependencies":{%s}}`, strings.Join(func() []string {
			var out []string
			for k := range deps {
				out = append(out, fmt.Sprintf("%q:\"1\"", k))
			}
			return out
		}(), ",")),
		"requirements.txt": strings.Join(pythonSchedulers, "\n"),
		"Gemfile":          "gem 'sidekiq-cron'\ngem 'sidekiq-scheduler'\ngem 'rufus-scheduler'\ngem 'clockwork'\ngem 'whenever'\n",
	}
	got := detectSchedulers(schedFS(files), "php artisan schedule:work")
	if len(got) != state.MaxSchedulerFacts {
		t.Fatalf("got %d facts, want %d", len(got), state.MaxSchedulerFacts)
	}
	if !slices.IsSortedFunc(got, func(a, b state.SchedulerFact) int { return strings.Compare(string(a.Library), string(b.Library)) }) {
		t.Fatalf("not sorted: %s", describeSchedulers(got))
	}
	summary := state.BuildSummary{Schedulers: got}
	for _, f := range summary.Schedulers {
		if err := f.Library.Validate(); err != nil {
			t.Fatal(err)
		}
		if f.Source != "" {
			if err := f.Source.Validate(); err != nil {
				t.Fatal(err)
			}
		}
	}
}
