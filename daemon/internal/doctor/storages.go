package doctor

import (
	"fmt"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

// storageStale is when launchroomd's last look is too old to trust.
const storageStale = 20 * time.Minute

// checkStorages reports the server's storages (D170) as launchroomd last
// saw them: the doctor has none of them mounted.
func (r *run) checkStorages() {
	s, ok, err := storage.ReadStatus(r.o.DataDir)
	if err != nil {
		r.add(Result{ID: "host.storage", Group: groupHost, Title: "Storage", Status: StatusSkip, Summary: "Couldn't read what launchroomd knows about the storages."})
		return
	}
	if !ok {
		return
	}
	for _, it := range s.Storages {
		res := storageResult(it)
		if age := r.o.Now().Sub(s.At); age > storageStale {
			res.Status = StatusWarn
			res.Detail = append(res.Detail, "launchroomd last checked it "+ago(r.o.Now(), s.At)+".")
		}
		r.add(res)
	}
}

func storageResult(it storage.StatusItem) Result {
	id, name := "host.storage."+string(it.ID), "the storage on "+it.What
	if it.State != state.StorageReady {
		res := Result{ID: id, Group: groupHost, Title: "Storage", Status: StatusFail}
		switch it.State {
		case state.StorageMissing:
			res.Summary = fmt.Sprintf("%s isn't connected or mounted. Services on it wait until it is back.", upperFirst(name))
		case state.StorageMismatch:
			res.Summary = fmt.Sprintf("Something else is connected in place of %s. Services on it don't start.", name)
		case state.StorageReadOnly:
			res.Summary = fmt.Sprintf("%s is read-only. Services on it don't start.", upperFirst(name))
		default:
			res.Summary = fmt.Sprintf("launchroomd can't use %s.", name)
		}
		if it.Message != "" {
			res.Detail = []string{it.Message}
		}
		return res
	}
	total, free := uint64(max(it.TotalBytes, 0)), uint64(max(it.FreeBytes, 0)) //nolint:gosec // clamped
	u := fsUsage{Total: total, Free: free}
	if total > 0 {
		u.FreePct = float64(free) * 100 / float64(total)
	}
	res := diskResult(id, name, u)
	res.Title = "Storage"
	return res
}

func upperFirst(s string) string { return "T" + s[1:] }
