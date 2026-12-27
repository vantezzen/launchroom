//go:build linux

package storagetools

import (
	"bytes"
	"encoding/json"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func setAttr(t *testing.T, p, name, value string) {
	t.Helper()
	err := unix.Setxattr(p, name, []byte(value), 0)
	if err == unix.ENOTSUP { //nolint:errorlint // straight from the kernel
		t.Skip("this filesystem has no user attributes")
	}
	must(t, err)
}

func attrOf(p, name string) string {
	b := make([]byte, 100)
	n, err := unix.Lgetxattr(p, name, b)
	if err != nil {
		return err.Error()
	}
	return string(b[:n])
}

func TestAttributesRoundTrip(t *testing.T) {
	p := newPair(t)
	for _, f := range []string{"b/2", "b/1", "b.txt", "a", "plain", "gone", "link", "was-file"} {
		p.write(f, f)
	}
	must(t, unix.Mkfifo(filepath.Join(p.src, "pipe"), 0o600), os.Symlink("a", filepath.Join(p.src, "sym")), os.Link(filepath.Join(p.src, "a"), filepath.Join(p.src, "second")))
	setAttr(t, p.src, "user.root", "r")
	setAttr(t, filepath.Join(p.src, "b"), "user.acl", "bucket")
	for _, f := range []string{"b/2", "b/1", "b.txt", "a", "gone", "link", "was-file"} {
		setAttr(t, filepath.Join(p.src, f), "user.etag", f+"\x00\n")
	}
	var list bytes.Buffer
	var paths []string
	enc := json.NewEncoder(&list)
	done, err := ReadAttributes(t.Context(), p.src, func(f storagevol.FileAttributes) error {
		must(t, f.Validate())
		paths = append(paths, string(f.Path))
		return enc.Encode(f)
	})
	must(t, err)
	want := []string{".", "a", "b", "b/1", "b/2", "b.txt", "gone", "link", "second", "was-file"}
	if !slices.Equal(paths, want) || done.Files != int64(len(want)) || done.Skipped != 0 {
		t.Fatalf("%q %+v", paths, done)
	}

	// The same files elsewhere; some are something else there.
	outside := filepath.Join(t.TempDir(), "outside")
	must(t, os.WriteFile(outside, nil, 0o600))
	q := pair{t: t, src: p.dst}
	for _, f := range []string{"b/2", "b/1", "b.txt", "a"} {
		q.write(f, f)
	}
	must(t, os.Symlink(outside, filepath.Join(p.dst, "link")), unix.Mkfifo(filepath.Join(p.dst, "was-file"), 0o600), os.Chmod(filepath.Join(p.dst, "a"), 0o600))
	done, err = WriteAttributes(t.Context(), p.dst, &list)
	must(t, err)
	if done.Files != 6 || done.Skipped != 4 {
		t.Errorf("%+v", done)
	}
	for f, v := range map[string]string{"b/2": "b/2\x00\n", "b/1": "b/1\x00\n", "b.txt": "b.txt\x00\n", "a": "a\x00\n"} {
		if got := attrOf(filepath.Join(p.dst, f), "user.etag"); got != v {
			t.Errorf("%s: %q", f, got)
		}
	}
	if attrOf(p.dst, "user.root") != "r" || attrOf(filepath.Join(p.dst, "b"), "user.acl") != "bucket" {
		t.Error("a folder lost its attributes")
	}
	if n, _ := unix.Listxattr(outside, nil); n != 0 {
		t.Error("a link was followed")
	}
}

// A list comes from a backup or an upload.
func TestWriteAttributesStaysInside(t *testing.T) {
	p := newPair(t)
	victim := t.TempDir()
	must(t, os.WriteFile(filepath.Join(victim, "f"), nil, 0o600), os.Symlink(victim, filepath.Join(p.dst, "dir")))
	entry := func(path, name string) string {
		b, _ := json.Marshal(storagevol.FileAttributes{Path: []byte(path), Attributes: []storagevol.Attribute{{Name: []byte(name), Value: []byte("x")}}})
		return string(b) + "\n"
	}
	done, err := WriteAttributes(t.Context(), p.dst, strings.NewReader(entry("dir/f", "user.x")))
	must(t, err)
	if done.Files != 0 || done.Skipped != 1 {
		t.Errorf("through a linked folder: %+v", done)
	}
	for _, in := range []string{
		entry("../"+filepath.Base(victim)+"/f", "user.x"), entry(filepath.Join(victim, "f"), "user.x"), entry("a", "security.capability"),
		entry("a", "trusted.x"), "{", "null\n", strings.Repeat("x", maxAttributesLine+1),
	} {
		if _, err := WriteAttributes(t.Context(), p.dst, strings.NewReader(in)); err == nil {
			t.Errorf("accepted %.60q", in)
		}
	}
	if n, _ := unix.Listxattr(filepath.Join(victim, "f"), nil); n != 0 {
		t.Error("a file outside the volume got attributes")
	}
}
