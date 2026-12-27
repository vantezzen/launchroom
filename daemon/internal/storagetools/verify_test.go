//go:build linux

package storagetools

import (
	"bytes"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func contentOf(path string, data []byte) storagevol.FileContent {
	c := storagevol.NewContent()
	c.Add(0, data)
	s := c.Sum(int64(len(data)))
	return storagevol.FileContent{Path: []byte(path), Size: int64(len(data)), Sum: s[:]}
}

func listOf(t *testing.T, fs ...storagevol.FileContent) *bytes.Reader {
	t.Helper()
	var b bytes.Buffer
	enc := json.NewEncoder(&b)
	for _, f := range fs {
		must(t, enc.Encode(f))
	}
	return bytes.NewReader(b.Bytes())
}

func TestVerify(t *testing.T) {
	big := append(bytes.Repeat([]byte("launchroom"), 300_000), make([]byte, 2<<20)...)
	files := map[string][]byte{"a": []byte("hello"), "d/e/f": big, "d/g": nil, "z": {0}}
	setup := func(t *testing.T) (string, []storagevol.FileContent) {
		t.Helper()
		root := t.TempDir()
		var list []storagevol.FileContent
		for _, n := range []string{"a", "d/e/f", "d/g", "z"} {
			must(t, os.MkdirAll(filepath.Dir(filepath.Join(root, n)), 0o750), os.WriteFile(filepath.Join(root, n), files[n], 0o600))
			list = append(list, contentOf(n, files[n]))
		}
		return root, list
	}
	root, list := setup(t)
	v, err := Verify(t.Context(), root, listOf(t, list...), nil)
	if err != nil || v.Differs != nil || v.Files != 4 {
		t.Fatalf("%+v %v", v, err)
	}
	if v, err := Verify(t.Context(), root, listOf(t), nil); err != nil || v.Files != 0 {
		t.Fatalf("empty: %+v %v", v, err)
	}
	for what, damage := range map[string]func(root string) (string, error){
		"zeroed end": func(r string) (string, error) {
			f, err := os.OpenFile(filepath.Join(r, "d/e/f"), os.O_RDWR, 0) //nolint:gosec // test file
			if err != nil {
				return "", err
			}
			defer func() { _ = f.Close() }()
			_, err = f.WriteAt(make([]byte, 4096), 3_000_000-4096)
			return "d/e/f", err
		},
		"cut off": func(r string) (string, error) { return "d/e/f", os.Truncate(filepath.Join(r, "d/e/f"), 3_000_000) },
		"one byte": func(r string) (string, error) {
			return "a", os.WriteFile(filepath.Join(r, "a"), []byte("hellp"), 0o600)
		},
		"longer":      func(r string) (string, error) { return "d/g", os.WriteFile(filepath.Join(r, "d/g"), []byte{0}, 0o600) },
		"missing":     func(r string) (string, error) { return "z", os.Remove(filepath.Join(r, "z")) },
		"folder gone": func(r string) (string, error) { return "d/e/f", os.RemoveAll(filepath.Join(r, "d/e")) },
		"a link": func(r string) (string, error) {
			return "a", errors.Join(os.Rename(filepath.Join(r, "a"), filepath.Join(r, "b")), os.Symlink("b", filepath.Join(r, "a")))
		},
	} {
		t.Run(what, func(t *testing.T) {
			root, list := setup(t)
			want, err := damage(root)
			must(t, err)
			v, err := Verify(t.Context(), root, listOf(t, list...), nil)
			if err != nil || string(v.Differs) != want {
				t.Fatalf("%+v %v, want %s", v, err, want)
			}
		})
	}
	for _, bad := range []string{"{", `{"p":"Li4vYQ==","h":""}`, strings.Repeat("x", 1<<20)} {
		if _, err := Verify(t.Context(), root, strings.NewReader(bad), nil); err == nil {
			t.Errorf("accepted %.20q", bad)
		}
	}
}
