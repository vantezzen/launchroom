package presets

import (
	"testing"
	"testing/fstest"
)

func TestPHPNeedsNode(t *testing.T) {
	base := map[string]string{
		"artisan":       "",
		"composer.json": `{"require":{"laravel/framework":"^13.0"}}`,
		"package.json":  `{"scripts":{"build":"vite build","build:ssr":"vite build && vite build --ssr","dev":"node dev.js","postinstall":"node x.js"}}`,
		"app/Http/A.php": `<?php
// npm run dev starts the assets
class A { public string $type = 'inode'; }`,
		"config/inertia.php": `<?php return ['ssr' => ['enabled' => true, 'runtime' => env('INERTIA_SSR_RUNTIME', 'node')]];`,
	}
	for name, c := range map[string]struct {
		file, content string
		want          bool
	}{
		"assets only":       {"README.md", "", false},
		"server rendering":  {"package.json", `{"scripts":{"build":"vite build && vite build --ssr"}}`, true},
		"a Node.js process": {"package.json", `{"scripts":{"build":"vite build","socket":"node server.js"}}`, true},
		"Browsershot":       {"composer.json", `{"require":{"laravel/framework":"^13.0","spatie/browsershot":"^5.0"}}`, true},
		"a dependency's":    {"composer.lock", "{\n  \"packages\": [\n    {\n      \"name\": \"spatie/shiki-php\",\n", true},
		"runs node":         {"app/B.php", `<?php Process::run(['node', 'x.js']);`, true},
		"reads npm files":   {"resources/views/a.blade.php", `{{ file_get_contents(base_path('node_modules/x/a.svg')) }}`, true},
		"Procfile":          {"Procfile", "ws: npm run socket\n", true},
	} {
		files := fstest.MapFS{}
		for p, s := range base {
			files[p] = &fstest.MapFile{Data: []byte(s)}
		}
		files[c.file] = &fstest.MapFile{Data: []byte(c.content)}
		if got := Gather(files, nil).PHP.NodeAtRuntime; got != c.want {
			t.Errorf("%s: %v, want %v", name, got, c.want)
		}
	}
}

func TestCommandsNeedNode(t *testing.T) {
	for _, c := range []struct {
		build, start string
		want         bool
	}{
		{"", "", false},
		{"npm run build", "php artisan serve", false},
		{"npm run build:ssr", "", true},
		{"", "php artisan inertia:start-ssr", true},
		{"", "node server.js", true},
	} {
		if got := CommandsNeedNode(c.build, c.start); got != c.want {
			t.Errorf("%+v: %v", c, got)
		}
	}
}
