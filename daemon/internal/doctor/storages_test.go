package doctor

import (
	"encoding/json"
	"path/filepath"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

func TestStorages(t *testing.T) {
	const id = "host.storage.sto_1"
	for name, tc := range map[string]struct {
		it   storage.StatusItem
		age  time.Duration
		want Status
	}{
		"ready":     {storage.StatusItem{State: state.StorageReady, TotalBytes: 100 << 30, FreeBytes: 50 << 30}, time.Minute, StatusOK},
		"full":      {storage.StatusItem{State: state.StorageReady, TotalBytes: 100 << 30, FreeBytes: 1 << 20}, time.Minute, StatusFail},
		"missing":   {storage.StatusItem{State: state.StorageMissing}, time.Minute, StatusFail},
		"other":     {storage.StatusItem{State: state.StorageMismatch}, time.Minute, StatusFail},
		"read-only": {storage.StatusItem{State: state.StorageReadOnly}, time.Minute, StatusFail},
		"stale":     {storage.StatusItem{State: state.StorageReady, TotalBytes: 100 << 30, FreeBytes: 50 << 30}, time.Hour, StatusWarn},
	} {
		t.Run(name, func(t *testing.T) {
			f := newFixture(t)
			tc.it.ID, tc.it.What = "sto_1", "the disk x"
			b, err := json.Marshal(storage.Status{At: f.o.Now().Add(-tc.age), Storages: []storage.StatusItem{tc.it}})
			if err != nil {
				t.Fatal(err)
			}
			write(t, filepath.Join(f.o.DataDir, "storages.json"), string(b))
			if r := result(t, Run(t.Context(), f.o), id); r.Status != tc.want {
				t.Errorf("%+v", r)
			}
		})
	}
}
