package build

import (
	"os"
	"path/filepath"
	"testing"
	"testing/fstest"
)

func TestComposerAllows(t *testing.T) {
	for c, w := range map[string]string{
		"^8.1":             "8.2 8.3 8.4 8.5",
		"^8.2.5":           "8.2 8.3 8.4 8.5",
		"~8.2":             "8.2 8.3 8.4 8.5",
		"~8.2.0":           "8.2",
		"~8.3.0 || ~8.4.0": "8.3 8.4",
		"^8.2|^8.3":        "8.2 8.3 8.4 8.5",
		">=8.1 <8.4":       "8.2 8.3",
		">= 8.2, < 8.4":    "8.2 8.3",
		">8.3":             "8.3 8.4 8.5",
		"<=8.3":            "8.2 8.3",
		"<8.3":             "8.2",
		"8.3.*":            "8.3",
		"8.*":              "8.2 8.3 8.4 8.5",
		"8.2 - 8.3":        "8.2 8.3",
		"8.4":              "8.4",
		"8.4.3":            "8.4",
		"*":                "8.2 8.3 8.4 8.5",
		"^7.4":             "",
		"^7.4|^8.0":        "8.2 8.3 8.4 8.5",
		">=8.2 !=8.3.1":    "8.2 8.3 8.4 8.5",
		"^8.2@dev":         "8.2 8.3 8.4 8.5",
		"^9.0":             "",
	} {
		allowed, known := supportedWithin(c)
		if !known {
			t.Errorf("%q: not read", c)
			continue
		}
		got := ""
		for i, m := range allowed {
			if i > 0 {
				got += " "
			}
			got += m.String()
		}
		if got != w {
			t.Errorf("supportedWithin(%q) = %q, want %q", c, got, w)
		}
	}
	for _, c := range []string{"dev-main", "^", "8.x-dev weird"} {
		if _, known := supportedWithin(c); known {
			t.Errorf("%q should not be read", c)
		}
	}
}

func TestChoosePhp(t *testing.T) {
	newest := frankenPHPMinors[len(frankenPHPMinors)-1]
	for name, tc := range map[string]struct {
		fs      fstest.MapFS
		ok      bool
		version phpMinor
		limited string
	}{
		"no require.php":  {fs: fstest.MapFS{"composer.json": file(`{"require":{"laravel/framework":"^12"}}`)}},
		"unreadable":      {fs: fstest.MapFS{"composer.json": file(`{"require":{"php":"dev-main"}}`)}},
		"newest":          {fs: fstest.MapFS{"composer.json": file(`{"require":{"php":"^8.1"}}`)}, ok: true, version: newest},
		"capped by json":  {fs: fstest.MapFS{"composer.json": file(`{"require":{"php":"~8.3.0"}}`)}, ok: true, version: phpMinor{8, 3}},
		"capped by lock":  {fs: fstest.MapFS{"composer.json": file(`{"require":{"php":"^8.2"}}`), "composer.lock": file(`{"packages-dev":[{"name":"x/y","require":{"php":"<8.4"}}]}`)}, ok: true, version: phpMinor{8, 3}, limited: "x/y"},
		"lock conflicts":  {fs: fstest.MapFS{"composer.json": file(`{"require":{"php":"^8.4"}}`), "composer.lock": file(`{"packages":[{"name":"x/y","require":{"php":"<8.3"}}]}`)}, ok: true, version: newest},
		"platform pinned": {fs: fstest.MapFS{"composer.json": file(`{"require":{"php":"^8.2"},"config":{"platform":{"php":"8.2.0"}}}`), "composer.lock": file(`{"packages":[{"name":"x/y","require":{"php":"<8.3"}}]}`)}, ok: true, version: newest},
	} {
		c, ok, err := choosePhp(tc.fs)
		if err != nil || ok != tc.ok || ok && (c.Version != tc.version || c.LimitedBy != tc.limited) {
			t.Errorf("%s: %+v ok=%v err=%v", name, c, ok, err)
		}
	}
	if _, _, err := choosePhp(fstest.MapFS{"composer.json": file(`{"require":{"php":"^7.4"}}`)}); err == nil {
		t.Fatal("^7.4 must fail")
	}
}

func TestPresentComposerPhpRestores(t *testing.T) {
	dir := t.TempDir()
	original := `{"name":"a/b","require":{"php":"^8.1","x/y":"^1"}}`
	if err := os.WriteFile(filepath.Join(dir, "composer.json"), []byte(original), 0o640); err != nil {
		t.Fatal(err)
	}
	restore, err := presentComposerPhp(dir, phpMinor{8, 5})
	if err != nil {
		t.Fatal(err)
	}
	if raw, _ := os.ReadFile(filepath.Join(dir, "composer.json")); string(raw) != `{"name":"a/b","require":{"php":"8.5","x/y":"^1"}}` {
		t.Fatalf("presented %s", raw)
	}
	if err := restore(); err != nil {
		t.Fatal(err)
	}
	if raw, _ := os.ReadFile(filepath.Join(dir, "composer.json")); string(raw) != original {
		t.Fatalf("restored %s", raw)
	}
	// A symlink is never followed.
	other := t.TempDir()
	_ = os.Remove(filepath.Join(dir, "composer.json"))
	if err := os.Symlink(filepath.Join(other, "c.json"), filepath.Join(dir, "composer.json")); err != nil {
		t.Fatal(err)
	}
	if _, err := presentComposerPhp(dir, phpMinor{8, 5}); err == nil {
		t.Fatal("a symlinked composer.json must be refused")
	}
}
