package build

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	bkclient "github.com/moby/buildkit/client"
)

// Images noted as downloaded are left alone; a failure leaves no note, so
// the next start tries again.
func TestPrepareOncePerVersion(t *testing.T) {
	dir := t.TempDir()
	asked := 0
	b := New(Options{DataDir: dir, BuildKit: func(context.Context, func(string)) (*bkclient.Client, error) {
		asked++
		return nil, errors.New("not running")
	}})
	mark := filepath.Join(dir, "build-images-"+RailpackVersion)
	if err := b.Prepare(t.Context()); err == nil {
		t.Fatal("prepared without BuildKit")
	}
	if _, err := os.Stat(mark); err == nil {
		t.Fatal("a failed download was noted as done")
	}
	if asked == 0 {
		t.Skip("less than 10 GB of free disk")
	}
	if err := os.WriteFile(mark, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := b.Prepare(t.Context()); err != nil || asked != 1 {
		t.Fatalf("err = %v, asked BuildKit %d times", err, asked)
	}
}
