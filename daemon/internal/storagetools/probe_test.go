//go:build linux

package storagetools

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func serverID(i int) state.ServerID {
	return state.ServerID(fmt.Sprintf("srv_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z%02d", i))
}

func serverFile(t *testing.T, id state.ServerID) []byte {
	t.Helper()
	b, err := json.Marshal(state.StorageServerFile{Version: 1, Storage: "sto_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A", Server: id})
	must(t, err)
	return b
}

func TestProbeReadsServerFiles(t *testing.T) {
	root := t.TempDir()
	dir := filepath.Join(root, names.StorageFolder)
	must(t, os.MkdirAll(filepath.Join(dir, "lr-v_0000000000000001"), 0o750))
	path := func(i int) string { return filepath.Join(dir, names.StorageServerFile(serverID(i))) }
	probe := func() (*storagevol.Probe, map[string]bool) {
		p, err := probeAt(root, hostmounts.Mount{})
		must(t, err)
		usable := map[string]bool{}
		for _, f := range p.Servers {
			usable[f.Name] = f.File != nil
		}
		return p, usable
	}
	must(t, os.WriteFile(path(1), serverFile(t, serverID(1)), 0o600),
		os.WriteFile(path(2), serverFile(t, serverID(3)), 0o600), // names another server
		os.Symlink(path(1), path(4)),
		os.WriteFile(path(5), make([]byte, storagevol.MaxServerFileBytes+1), 0o600))
	p, usable := probe()
	if p.Others != 0 || len(p.Folders) != 1 || len(usable) != 4 {
		t.Fatalf("%+v", p)
	}
	for i, want := range map[int]bool{1: true, 2: false, 4: false, 5: false} {
		if usable[names.StorageServerFile(serverID(i))] != want {
			t.Errorf("file %d: usable %t", i, !want)
		}
	}
	for _, i := range []int{2, 4, 5} {
		must(t, os.Remove(path(i)))
	}

	// Rewritten the way Docker unpacks: gone and cut off for a moment.
	stop, done := make(chan struct{}), make(chan struct{})
	go func() {
		defer close(done)
		b := serverFile(t, serverID(1))
		for {
			select {
			case <-stop:
				return
			default:
			}
			_ = os.Remove(path(1))
			time.Sleep(20 * time.Millisecond)
			_ = os.WriteFile(path(1), b[:10], 0o600)
			time.Sleep(20 * time.Millisecond)
			_ = os.WriteFile(path(1), b, 0o600)
			time.Sleep(300 * time.Millisecond)
		}
	}()
	for range 5 {
		if _, usable := probe(); !usable[names.StorageServerFile(serverID(1))] {
			t.Error("a file that is being replaced is lost")
		}
	}
	close(stop)
	<-done

	for i := range storagevol.MaxServerFiles + 1 {
		must(t, os.WriteFile(path(i), serverFile(t, serverID(i)), 0o600))
	}
	p, usable = probe()
	bad := 0
	for _, ok := range usable {
		if !ok {
			bad++
		}
	}
	if bad == 0 || len(p.Servers) > storagevol.MaxServerFiles+1 {
		t.Errorf("too many files have to show: %d files, %d unusable", len(p.Servers), bad)
	}
}
