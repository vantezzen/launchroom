package doctor

import (
	"cmp"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/update"
)

// leftover is one thing of launchroom's own that the free-disk fix removes.
type leftover struct {
	kind leftoverKind
	// what names it in a sentence ("the pre-update database copy").
	what   string
	bytes  uint64
	remove func(ctx context.Context) error
}

type leftoverKind int

const (
	leftoverDump leftoverKind = iota
	leftoverDownloads
	leftoverContainers
)

func dumpPath(dir string) string {
	return filepath.Join(dir, "data", "postgres", "launchroom-pre-upgrade.dump")
}

// leftovers lists what the free-disk fix removes right now: the pre-update
// database copy once no update can need it, the installer's download folder
// and finished helper containers. The checks offer the fix from this list
// and the fix works through it, so they can't disagree.
func (r *run) leftovers() []leftover {
	var out []leftover
	if r.o.Mode == ModeControlPlane {
		dump := dumpPath(r.o.Dir)
		_, ferr := update.FindFailedRollback(r.o.Dir, "")
		if st, err := os.Stat(dump); err == nil && r.updateIdle() && errors.Is(ferr, update.ErrNothingToFinish) {
			out = append(out, leftover{kind: leftoverDump, what: "the pre-update database copy", bytes: uint64(st.Size()), //nolint:gosec // non-negative
				remove: func(context.Context) error { return os.Remove(dump) }})
		}
		tmp := filepath.Join(r.o.Dir, ".tmp")
		if n := treeSize(tmp); n > 0 {
			out = append(out, leftover{kind: leftoverDownloads, what: "the installer's downloads", bytes: n,
				remove: func(context.Context) error { return os.RemoveAll(tmp) }})
		}
	}
	var done []Container
	for _, c := range r.containers {
		if !c.Running && (c.Role == names.RoleUpdater || c.Role == roleDoctor) {
			done = append(done, c)
		}
	}
	if len(done) > 0 {
		what := fmt.Sprintf("%d finished helper containers", len(done))
		if len(done) == 1 {
			what = "1 finished helper container"
		}
		out = append(out, leftover{kind: leftoverContainers, what: what, remove: func(ctx context.Context) error {
			var errs []error
			for _, c := range done {
				errs = append(errs, r.o.Engine.Remove(ctx, c))
			}
			return errors.Join(errs...)
		}})
	}
	return out
}

func sumLeftovers(ls []leftover) (names string, bytes uint64) {
	what := make([]string, len(ls))
	for i, l := range ls {
		what[i], bytes = l.what, bytes+l.bytes
	}
	return joinAnd(what), bytes
}

func joinAnd(s []string) string {
	if len(s) < 2 {
		return strings.Join(s, "")
	}
	return strings.Join(s[:len(s)-1], ", ") + " and " + s[len(s)-1]
}

// freeDiskFix offers the free-disk fix with what it frees; nil when it
// would remove nothing.
func freeDiskFix(ls []leftover) *FixRef {
	if len(ls) == 0 {
		return nil
	}
	what, n := sumLeftovers(ls)
	return &FixRef{ID: FixFreeDisk, Does: fmt.Sprintf("Removes %s. Frees %s.", what, freedWord(n))}
}

func freedWord(n uint64) string {
	if n < 1<<20 {
		return "less than 1 MB"
	}
	return "about " + bytesWord(n)
}

// noLeftovers is what the free-disk fix answers when it has nothing to do.
const noLeftovers = "launchroom has no leftovers to remove."

// freeDisk removes launchroom's own leftovers.
func (r *run) freeDisk(ctx context.Context) (string, error) {
	var gone []leftover
	var errs []error
	for _, l := range r.leftovers() {
		if err := l.remove(ctx); err != nil {
			errs = append(errs, fmt.Errorf("removing %s: %w", l.what, err))
			continue
		}
		gone = append(gone, l)
	}
	if len(gone) == 0 {
		if err := errors.Join(errs...); err != nil {
			return "", err
		}
		return noLeftovers, nil
	}
	what, n := sumLeftovers(gone)
	return fmt.Sprintf("Removed %s. Freed %s.", what, freedWord(n)), errors.Join(errs...)
}

// --- What takes the space ---------------------------------------------------

// VolumeSize is one Docker volume and the space it takes.
type VolumeSize struct {
	Name string
	// ID is launchroom's volume id (or "system-…"), "" for other volumes.
	ID    string
	Bytes uint64
}

// DiskUse is Docker's own accounting of its disk.
type DiskUse struct {
	Volumes []VolumeSize
	// Images is everything images take, Reclaimable the part no container uses.
	Images, Reclaimable uint64
	BuildCache          uint64
}

// diskUseTimeout bounds measuring the volumes: Docker walks every one.
const diskUseTimeout = 25 * time.Second

// maxConsumers is how many consumers a full disk's result names.
const maxConsumers = 5

type consumer struct {
	name  string
	bytes uint64
}

// diskCause says what takes the space and what to do about it, for a disk
// that is filling up.
func (r *run) diskCause(ctx context.Context) []string {
	if r.dockerErr != nil {
		return []string{"Docker isn't answering, so the largest volumes couldn't be measured."}
	}
	var use DiskUse
	var err error
	r.within(ctx, diskUseTimeout, func(ctx context.Context) { use, err = r.o.Engine.DiskUse(ctx) })
	if err != nil {
		return []string{"Measuring what takes the space took too long. To see it yourself: docker system df -v"}
	}
	owners := r.volumeOwners(ctx)
	var list []consumer
	for _, v := range use.Volumes {
		list = append(list, consumer{volumeWord(v, owners), v.Bytes})
	}
	list = append(list, consumer{"container images", use.Images}, consumer{"Docker's build cache", use.BuildCache})
	list = append(list, r.walBacklog(use.Volumes, owners)...)
	list = slices.DeleteFunc(list, func(c consumer) bool { return c.bytes < 100<<20 })
	slices.SortStableFunc(list, func(a, b consumer) int { return cmp.Compare(b.bytes, a.bytes) })
	if len(list) == 0 {
		return []string{"Docker's volumes and images take little of it. Something outside launchroom fills this disk; to find it: sudo du -xh --max-depth=2 / | sort -h | tail"}
	}
	out := []string{"Takes the most space:"}
	for _, c := range list[:min(len(list), maxConsumers)] {
		out = append(out, fmt.Sprintf("  %s  %s", bytesWord(c.bytes), c.name))
	}
	return append(out, nextStep(list[0], use))
}

// nextStep is the one thing that helps with the largest consumer.
func nextStep(top consumer, use DiskUse) string {
	if use.Reclaimable >= gib && use.Reclaimable*2 >= top.bytes {
		return fmt.Sprintf("Next: %s of images aren't used by any container. In the dashboard, open Servers, this server, Disk and choose Free space now.", bytesWord(use.Reclaimable))
	}
	return "Next: delete data you don't need in the largest one, or grow the disk. The dashboard lists every volume under Servers, this server, Disk."
}

// systemVolumes are launchroom's own volumes in plain words.
var systemVolumes = map[string]string{
	names.BuildkitStateVolume: "launchroom's build cache",
	names.CaddyDataVolume:     "certificates of the web server",
	names.StaticVolume:        "static sites",
}

func volumeWord(v VolumeSize, owners map[string]string) string {
	if w, ok := systemVolumes[v.Name]; ok {
		return w
	}
	if o := owners[v.ID]; v.ID != "" && o != "" {
		return "data of " + o
	}
	if names.Managed(v.Name) {
		return "volume " + v.Name + " (the dashboard has no service for it)"
	}
	return "volume " + clip(v.Name, 80) + " (not launchroom's)"
}

// volumeOwnersSQL names every volume's service. Fixed text, read-only.
const volumeOwnersSQL = `select v.public_id, s.name, p.name, e.name from volumes v
join service_instances si on si.id = v.service_instance_id join services s on s.id = si.service_id
join environments e on e.id = si.environment_id join projects p on p.id = e.project_id limit 5000`

// volumeOwners maps volume ids to their service: from the dashboard's
// database where it answers ("umami-db (Analytics / production)"), else the
// service's internal name in this server's last desired state.
func (r *run) volumeOwners(ctx context.Context) map[string]string {
	out := map[string]string{}
	if ns := r.desiredState(); ns != nil {
		for _, w := range ns.Workloads {
			if len(w.Networks) == 0 || len(w.Networks[0].Aliases) == 0 {
				continue
			}
			for _, m := range w.Mounts {
				out[string(m.Volume)] = string(w.Networks[0].Aliases[0])
			}
		}
	}
	c, ok := r.service("postgres")
	if r.o.Mode != ModeControlPlane || !ok || !c.Running {
		return out
	}
	r.within(ctx, 0, func(ctx context.Context) {
		code, res, err := r.o.Engine.Exec(ctx, c, []string{"psql", "-U", "launchroom", "-d", "launchroom", "-tAF", "\t", "-c", volumeOwnersSQL})
		if err != nil || code != 0 {
			return
		}
		for _, line := range strings.Split(res, "\n") {
			if f := strings.Split(strings.TrimSpace(line), "\t"); len(f) == 4 && state.VolumeID(f[0]).Validate() == nil {
				out[f[0]] = clip(fmt.Sprintf("%s (%s / %s)", f[1], f[2], f[3]), 160)
			}
		}
	})
	return out
}

// desiredState reads the server's last desired state for display only: its
// signature isn't checked, so nothing may act on it.
func (r *run) desiredState() *state.NodeState {
	b, err := os.ReadFile(filepath.Join(r.o.DataDir, "state.json"))
	if err != nil {
		return nil
	}
	var st struct {
		Body string `json:"body"`
	}
	if json.Unmarshal(b, &st) != nil {
		return nil
	}
	raw, err := base64.StdEncoding.DecodeString(st.Body)
	if err != nil {
		return nil
	}
	var ns state.NodeState
	if state.DecodeStrict(raw, &ns) != nil {
		return nil
	}
	return &ns
}

// walBacklog measures the WAL segments waiting for their backup, where the
// host's files are visible (control-plane server). They are part of the
// database's volume, and a backlog means its backups don't get through.
func (r *run) walBacklog(vols []VolumeSize, owners map[string]string) []consumer {
	ns := r.desiredState()
	if ns == nil || r.o.HostRoot == "" || r.info.DockerRootDir == "" {
		return nil
	}
	var out []consumer
	for _, w := range ns.Workloads {
		if w.WalArchive == nil {
			continue
		}
		for _, m := range w.Mounts {
			rel, err := filepath.Rel(string(m.Target), string(w.WalArchive.Directory))
			i := slices.IndexFunc(vols, func(v VolumeSize) bool { return v.ID == string(m.Volume) })
			if err != nil || !filepath.IsLocal(rel) || i < 0 {
				continue
			}
			n := treeSize(filepath.Join(r.o.HostRoot, r.info.DockerRootDir, "volumes", filepath.Base(vols[i].Name), "_data", rel))
			out = append(out, consumer{"changes waiting for their backup, part of the data of " + cmp.Or(owners[string(m.Volume)], "a database") + " (check the backup destination)", n})
		}
	}
	return out
}
