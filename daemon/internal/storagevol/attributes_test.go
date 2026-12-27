package storagevol_test

import (
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// The order must be the one Docker writes an archive in (filepath.WalkDir).
func TestComparePathsIsTheArchiveOrder(t *testing.T) {
	dir := t.TempDir()
	for _, f := range []string{"a/b", "a.b/c", "a-b", "a/b.c/d", "a/b", "ab", "b/a/a", "b/a.a", "b/a b", "z", "é/x", "A"} {
		p := filepath.Join(dir, f)
		if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	var walked []string
	if err := filepath.WalkDir(dir, func(p string, _ fs.DirEntry, err error) error {
		rel, _ := filepath.Rel(dir, p)
		walked = append(walked, rel)
		return err
	}); err != nil {
		t.Fatal(err)
	}
	for i, a := range walked {
		for k, b := range walked {
			got := storagevol.ComparePaths([]byte(a), []byte(b))
			if (got < 0) != (i < k) || (got == 0) != (i == k) {
				t.Errorf("%q against %q: %d", a, b, got)
			}
		}
	}
}

func TestFileAttributesValidate(t *testing.T) {
	attr := func(name string, value int) []storagevol.Attribute {
		return []storagevol.Attribute{{Name: []byte(name), Value: make([]byte, value)}}
	}
	for _, f := range []storagevol.FileAttributes{
		{Path: []byte("."), Folder: true, Attributes: attr("user.acl", 10)},
		{Path: []byte("a/..b/\xff"), Attributes: attr("user.a b", 0)},
		{Path: []byte("a"), Attributes: attr("user.big", 64<<10)},
	} {
		if err := f.Validate(); err != nil {
			t.Errorf("%q: %v", f.Path, err)
		}
	}
	many := slices.Repeat(attr("user.x", 1), 2)
	for what, f := range map[string]storagevol.FileAttributes{
		"up":        {Path: []byte("a/../../b"), Attributes: attr("user.x", 1)},
		"dot":       {Path: []byte("./a"), Attributes: attr("user.x", 1)},
		"absolute":  {Path: []byte("/etc/passwd"), Attributes: attr("user.x", 1)},
		"empty":     {Attributes: attr("user.x", 1)},
		"nul":       {Path: []byte("a\x00b"), Attributes: attr("user.x", 1)},
		"slashes":   {Path: []byte("a//b"), Attributes: attr("user.x", 1)},
		"long part": {Path: []byte(strings.Repeat("a", 256)), Attributes: attr("user.x", 1)},
		"none":      {Path: []byte("a")},
		"security":  {Path: []byte("a"), Attributes: attr("security.capability", 1)},
		"trusted":   {Path: []byte("a"), Attributes: attr("trusted.x", 1)},
		"no name":   {Path: []byte("a"), Attributes: attr("user.", 1)},
		"equals":    {Path: []byte("a"), Attributes: attr("user.a=b", 1)},
		"twice":     {Path: []byte("a"), Attributes: many},
		"too large": {Path: []byte("a"), Attributes: attr("user.x", storagevol.MaxAttributeBytes)},
	} {
		if f.Validate() == nil {
			t.Errorf("%s was accepted", what)
		}
	}
}
