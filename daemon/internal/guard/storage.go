package guard

import (
	"archive/tar"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"net/http"
	"net/url"
	"path"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/moby/moby/api/pkg/stdcopy"
	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/api/types/volume"

	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Storage (D170, docs/09 §6.7): volumes with driver options, the subpath
// rule and the storage helpers. A storage volume can reach a filesystem of
// the server, so the guard decides from the server's own mount table, from
// Docker's answer about the volume's real options, and from a probe of its
// own that shows which filesystem the volume really is. Without the table
// everything here is refused.

const (
	probePassTTL     = 60 * time.Second
	probeTimeout     = 20 * time.Second
	maxSetupUpload   = 512 << 10
	maxProbeOutput   = 4 << 20
	storageNoTable   = "dockerd-guard can't read the server's mount table (its compose file is older than Storage)"
	storageNoRootful = "storages need Docker running as root on Linux"
)

// StorageOptions is where the guard reads the server's disks.
type StorageOptions struct {
	// MountTable is the server's mount table ("" = no storages at all).
	MountTable string
	// SysRoot and SwapFile default to /sys and /proc/swaps.
	SysRoot, SwapFile string
	// DataRoot is Docker's data folder (Discover reads it from Docker).
	DataRoot string
}

// probePasses remembers which storages passed the guard's own probe.
type probePasses struct {
	mu   sync.Mutex
	pass map[string]time.Time
	// locks lets one storage's probe wait without holding up the others.
	locks map[string]*sync.Mutex
}

func (p *probePasses) lock(volume string) *sync.Mutex {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.locks == nil {
		p.locks, p.pass = map[string]*sync.Mutex{}, map[string]time.Time{}
	}
	if p.locks[volume] == nil {
		p.locks[volume] = &sync.Mutex{}
	}
	return p.locks[volume]
}

func (p *probePasses) passed(key string, now time.Time) bool {
	p.mu.Lock()
	defer p.mu.Unlock()
	at, ok := p.pass[key]
	return ok && now.Sub(at) < probePassTTL && !now.Before(at)
}

func (p *probePasses) add(key string, now time.Time) {
	p.mu.Lock()
	defer p.mu.Unlock()
	maps.DeleteFunc(p.pass, func(_ string, at time.Time) bool { return now.Sub(at) >= probePassTTL })
	p.pass[key] = now
}

func (s *Server) dataRoot() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.o.Storage.DataRoot
}

// hostTable reads the server's mounts now, or refuses.
func (s *Server) hostTable() (hostmounts.Table, string, error) {
	if s.o.Rootless != nil {
		return nil, "", deny(storageNoRootful)
	}
	root := s.dataRoot()
	if s.o.Storage.MountTable == "" || root == "" {
		return nil, "", deny(storageNoTable)
	}
	t, err := hostmounts.Read(s.o.Storage.MountTable)
	if err != nil {
		s.o.Log.Warn("mount table", "err", err)
		return nil, "", deny(storageNoTable)
	}
	return t, root, nil
}

// checkVolumeRequest decides about POST /volumes/create.
func (s *Server) checkVolumeRequest(req *volume.CreateRequest) error {
	id := state.StorageID(req.Labels[names.LabelStorage])
	if len(req.DriverOpts) == 0 {
		if id != "" || names.ReStorageVolume.MatchString(req.Name) {
			return deny("volume %s: a storage volume needs its driver options", state.Shorten(req.Name, 64))
		}
		return nil
	}
	if id.Validate() != nil {
		return deny("volumes with driver options carry their storage's id (%s)", names.LabelStorage)
	}
	if !names.ReServiceVolume.MatchString(req.Name) && req.Name != names.StorageVolume(id) {
		return deny("volume %s: driver options are only allowed on a generated storage volume name", state.Shorten(req.Name, 64))
	}
	return s.checkShape(req.DriverOpts)
}

// checkShape allows exactly the storage shapes, and a mount point only while
// the server's table shows a filesystem of its own there.
func (s *Server) checkShape(opts map[string]string) error {
	t, root, err := s.hostTable()
	if err != nil {
		return err
	}
	shape, err := storagevol.ParseOptions(opts)
	if err != nil {
		return deny("volume driver options: %v", err)
	}
	if shape.Kind == state.StorageMount {
		if _, err := t.CheckMountPoint(shape.MountPoint, root); err != nil {
			return deny("storage: %v", err)
		}
	}
	return nil
}

// createStorageVolume creates the volume and reads it back: Docker answers a
// create for an existing name with the existing volume, whatever its options.
func (s *Server) createStorageVolume(w http.ResponseWriter, r *http.Request, q *request, req *volume.CreateRequest) error {
	status, raw, err := s.call(r.Context(), http.MethodPost, q.apiPath("/volumes/create"), nil, req)
	if err != nil {
		return err
	}
	if status/100 == 2 {
		v, _, err := s.inspectVolume(r.Context(), q, req.Name)
		if err != nil {
			return err
		}
		if v.Driver != "local" || !maps.Equal(v.Options, req.DriverOpts) || v.Labels[names.LabelStorage] != req.Labels[names.LabelStorage] || !isManaged(v.Labels) {
			return deny("volume %s already exists with other options", req.Name)
		}
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_, _ = w.Write(raw)
	return nil
}

// checkVolumeMount is the storage rule for one mount of a launchroom volume
// (v is nil when it doesn't exist yet). It holds at create and at start.
func (s *Server) checkVolumeMount(ctx context.Context, cls class, m mount.Mount, v *volumeInfo, restart container.RestartPolicyMode) error {
	if v == nil {
		if storagevol.Subpath(m) != "" || names.ReStorageVolume.MatchString(m.Source) {
			return deny("storage volume %s doesn't exist", state.Shorten(m.Source, 64))
		}
		return nil
	}
	if len(v.Options) == 0 {
		if names.ReStorageVolume.MatchString(m.Source) {
			return deny("volume %s stands for a storage but has no driver options", m.Source)
		}
		if err := storagevol.CheckSubpath(m, false); err != nil {
			return deny("%v", err)
		}
		return nil
	}
	id := state.StorageID(v.Labels[names.LabelStorage])
	if id.Validate() != nil {
		return deny("volume %s has driver options but no storage", state.Shorten(m.Source, 64))
	}
	if err := s.checkShape(v.Options); err != nil {
		return err
	}
	shape, _ := storagevol.ParseOptions(v.Options)
	if shape.Kind != state.StorageDisk && restart != "" && restart != container.RestartPolicyDisabled {
		// Docker's own restarts don't pass the guard: a missing share would
		// start the service on the empty folder underneath, and an NFS share
		// would be mounted without a look at who answers there.
		return deny("containers on a network share or a mount of the server need the restart policy no: launchroomd restarts them")
	}
	if cls == classStorageProbe || cls == classStorageSetup {
		if m.Source != names.StorageVolume(id) || storagevol.Subpath(m) != "" {
			return deny("this helper mounts a whole storage only")
		}
		if cls == classStorageProbe {
			return nil // read-only, and what the pass below is made of
		}
	} else if err := storagevol.CheckSubpath(m, true); err != nil {
		return deny("%v", err)
	}
	return s.storagePassed(ctx, id, v, shape)
}

// storagePassed makes sure the storage is a filesystem the server doesn't
// use itself. The options alone don't say that for a UUID, and a mount can
// vanish between two looks at the table, so a probe of the guard's own
// mounts the storage read-only and reports the device number it got.
func (s *Server) storagePassed(ctx context.Context, id state.StorageID, v *volumeInfo, shape storagevol.Shape) error {
	whole := names.StorageVolume(id)
	l := s.probes.lock(whole)
	l.Lock()
	defer l.Unlock()

	t, root, err := s.hostTable()
	if err != nil {
		return err
	}
	opts, _ := json.Marshal(v.Options) // a map of strings
	key := whole + " " + string(opts) + " " + t.Key(root)
	if s.probes.passed(key, s.o.Now()) {
		return nil
	}
	wv, _, err := s.inspectVolume(ctx, nil, whole)
	if err != nil {
		return err
	}
	if wv.Driver != "local" || !isManaged(wv.Labels) || wv.Labels[names.LabelStorage] != string(id) || !maps.Equal(wv.Options, v.Options) {
		return deny("volume %s isn't on the storage its label names", v.Name)
	}
	p, err := s.runProbe(ctx, id, state.ServerID(wv.Labels[names.LabelServer]))
	if err != nil {
		s.o.Log.Warn("storage probe", "storage", id, "err", err)
		return deny("storage %s couldn't be checked: %s", id, state.Shorten(err.Error(), 300))
	}
	// The table again: the probe's answer belongs to the mounts of now.
	if t, root, err = s.hostTable(); err != nil {
		return err
	}
	if err := judgeProbe(p, shape, t, root); err != nil {
		return deny("storage %s: %v", id, err)
	}
	s.probes.add(whole+" "+string(opts)+" "+t.Key(root), s.o.Now())
	return nil
}

// judgeProbe compares the filesystem the probe got with the server's table.
func judgeProbe(p *storagevol.Probe, shape storagevol.Shape, t hostmounts.Table, root string) error {
	if err := p.Device.Validate(); err != nil {
		return err
	}
	if use := t.SystemUse(p.Device, root); use != "" {
		return fmt.Errorf("its filesystem is also the server's own (%s)", use)
	}
	if shape.Kind != state.StorageMount {
		want := shape.Filesystem
		if shape.Kind == state.StorageNFS {
			want = state.FilesystemNFS4
		}
		if p.Filesystem != want {
			return fmt.Errorf("it is %s, not %s", state.Shorten(string(p.Filesystem), 32), want)
		}
		return nil
	}
	m, err := t.CheckMountPoint(shape.MountPoint, root)
	if err != nil {
		return err
	}
	if m.Device != p.Device {
		return fmt.Errorf("another filesystem is at %s for Docker than for the server", shape.MountPoint)
	}
	return nil
}

// runProbe runs the guard's own probe container and removes it.
func (s *Server) runProbe(ctx context.Context, id state.StorageID, server state.ServerID) (*storagevol.Probe, error) {
	digests := s.Policy().SystemImageDigests[names.SystemStorage]
	if len(digests) == 0 {
		return nil, errors.New("no storage tools image is pinned on this server")
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), probeTimeout)
	defer cancel()
	var lastErr error
	for _, d := range slices.Backward(digests) {
		h := storagevol.Helper{Image: state.ImageRef(names.StorageToolsImage + "@" + d), Server: server, Storage: id, Command: storagevol.Command{Verb: storagevol.VerbProbe}}
		p, missing, err := s.probeWith(ctx, h)
		if err == nil {
			return p, nil
		}
		lastErr = err
		if !missing {
			break
		}
	}
	return nil, lastErr
}

func (s *Server) probeWith(ctx context.Context, h storagevol.Helper) (p *storagevol.Probe, imageMissing bool, err error) {
	cfg, hc, err := h.Container()
	if err != nil {
		return nil, false, err
	}
	name := h.NewName()
	status, raw, err := s.call(ctx, http.MethodPost, "/containers/create", url.Values{"name": {name}}, container.CreateRequest{Config: cfg, HostConfig: hc})
	if err != nil {
		return nil, false, err
	}
	if status != http.StatusCreated {
		return nil, status == http.StatusNotFound, dockerError("create the probe", status, raw)
	}
	defer func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
		defer cancel()
		if _, _, err := s.call(rctx, http.MethodDelete, "/containers/"+name, url.Values{"force": {"1"}}, nil); err != nil {
			s.o.Log.Warn("remove the storage probe", "container", name, "err", err)
		}
	}()
	if status, raw, err := s.call(ctx, http.MethodPost, "/containers/"+name+"/start", nil, nil); err != nil || status/100 != 2 {
		return nil, false, errors.Join(err, dockerError("start the probe", status, raw))
	}
	if status, raw, err := s.call(ctx, http.MethodPost, "/containers/"+name+"/wait", nil, nil); err != nil || status != http.StatusOK {
		return nil, false, errors.Join(err, dockerError("wait for the probe", status, raw))
	}
	status, raw, err = s.call(ctx, http.MethodGet, "/containers/"+name+"/logs", url.Values{"stdout": {"1"}}, nil)
	if err != nil || status != http.StatusOK {
		return nil, false, errors.Join(err, dockerError("read the probe", status, raw))
	}
	var out bytes.Buffer
	if _, err := stdcopy.StdCopy(&out, io.Discard, bytes.NewReader(raw)); err != nil {
		return nil, false, err
	}
	l, err := storagevol.LastLine(out.Bytes())
	if err != nil {
		return nil, false, err
	}
	if l.Probe == nil {
		return nil, false, storagevol.ErrNoResult
	}
	return l.Probe, false, nil
}

func dockerError(what string, status int, raw []byte) error {
	if status/100 == 2 {
		return nil
	}
	var m struct{ Message string }
	_ = json.Unmarshal(raw, &m)
	return fmt.Errorf("%s: HTTP %d %s", what, status, state.Shorten(m.Message, 300))
}

// call is one of the guard's own requests to Docker with a JSON body.
func (s *Server) call(ctx context.Context, method, p string, query url.Values, body any) (int, []byte, error) {
	var rd io.Reader = http.NoBody
	if body != nil {
		enc, err := encode(body)
		if err != nil {
			return 0, nil, err
		}
		rd = enc
	}
	u := &url.URL{Scheme: "http", Host: "docker", Path: p, RawQuery: query.Encode()}
	req, err := http.NewRequestWithContext(ctx, method, u.String(), rd)
	if err != nil {
		return 0, nil, err
	}
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	res, err := s.upstream.Do(req) //nolint:gosec // G704: the transport only dials the local Docker socket
	if err != nil {
		return 0, nil, fmt.Errorf("docker: %w", err)
	}
	defer func() { _ = res.Body.Close() }()
	b, err := io.ReadAll(io.LimitReader(res.Body, maxProbeOutput))
	return res.StatusCode, b, err
}

// storageClasses are the helpers of the storage tools image.
var storageClasses = map[string]class{
	names.HelperStorageProbe: classStorageProbe, names.HelperStorageSetup: classStorageSetup, names.HelperStorageFormat: classStorageFormat,
	names.HelperStorageIdentify: classStorageIdentify, names.HelperStorageData: classStorageData,
}

func (c class) storageHelper() bool {
	return c == classStorageProbe || c == classStorageSetup || c == classStorageFormat || c == classStorageIdentify || c == classStorageData
}

// checkStorageHelper requires the request to be exactly the container
// storagevol builds for its command: image, limits, labels, mounts,
// capabilities and the one device. self is the helper's own id at start.
func (s *Server) checkStorageHelper(ctx context.Context, cls class, name, self string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool) error {
	grammar := map[class]interface{ MatchString(string) bool }{
		classStorageProbe: names.ReStorageProbe, classStorageSetup: names.ReStorageSetup, classStorageFormat: names.ReStorageFormat,
		classStorageIdentify: names.ReStorageIdentify, classStorageData: names.ReStorageData,
	}[cls]
	if !grammar.MatchString(name) {
		return deny("storage helper name %q is not generated", state.Shorten(name, 64))
	}
	if len(endpoints) > 0 {
		return deny("storage helpers have no network")
	}
	img := state.ImageRef(cfg.Image)
	if policy.CheckSystemImage(names.SystemStorage, img, s.Policy()) != nil {
		return deny("storage helpers run the pinned storage tools image only")
	}
	cmd, err := storagevol.ParseCommand(cfg.Cmd)
	if err != nil {
		return deny("storage helper command %q is not allowed", shortArgv(cfg.Cmd))
	}
	h := storagevol.Helper{Image: img, Server: state.ServerID(cfg.Labels[names.LabelServer]), Command: cmd}
	switch cls {
	case classStorageProbe, classStorageSetup:
		h.Storage = state.StorageID(cfg.Labels[names.LabelStorage])
	case classStorageFormat, classStorageIdentify:
		if h.HostDevice, err = s.checkDisk(cmd); err != nil {
			return err
		}
	case classStorageData:
		for _, m := range hc.Mounts {
			if !names.Managed(m.Source) || names.System(m.Source) || names.ReStorageVolume.MatchString(m.Source) {
				return deny("volume %s is not a launchroom workload volume", state.Shorten(m.Source, 64))
			}
			p := &storagevol.Place{Name: m.Source}
			if storagevol.Subpath(m) != "" {
				p.Storage = "on" // only whether there is a subpath; the volume's options decide below
			}
			switch m.Target {
			case storagevol.SourceMount:
				h.Source = p
			case storagevol.TargetMount:
				h.Target = p
			}
		}
	default:
		return deny("not a storage helper")
	}
	if h.Kind() != cfg.Labels[names.LabelHelper] {
		return deny("storage helper command %q doesn't belong to this helper", shortArgv(cfg.Cmd))
	}
	if err := h.SameContainer(cfg, hc); err != nil {
		return deny("storage helper: %v", err)
	}
	if cls == classStorageFormat {
		return nil // its one mount is the device checkDisk found
	}
	if err := s.checkMounts(ctx, cls, hc, nil); err != nil {
		return err
	}
	if cls != classStorageData {
		return nil
	}
	return s.checkDataHelper(ctx, h, self)
}

// checkDataHelper: the data helper only sees volumes that exist, both of one
// service volume for a copy, and writes only where no container is.
func (s *Server) checkDataHelper(ctx context.Context, h storagevol.Helper, self string) error {
	var ids []string
	for _, p := range []*storagevol.Place{h.Source, h.Target} {
		if p == nil {
			continue
		}
		v, _, err := s.inspectVolume(ctx, nil, p.Name)
		if err != nil {
			return err
		}
		ids = append(ids, v.Labels[names.LabelVolume])
	}
	if h.Command.Verb == storagevol.VerbCopy && (ids[0] == "" || ids[0] != ids[1]) {
		return deny("a copy needs two places of the same volume")
	}
	if h.Target == nil {
		return nil
	}
	f, _ := json.Marshal(map[string]map[string]bool{"volume": {h.Target.Name: true}})
	status, raw, err := s.get(ctx, nil, "/containers/json", url.Values{"all": {"1"}, "filters": {string(f)}})
	if err != nil {
		return err
	}
	var list []struct {
		ID string `json:"Id"`
	}
	if status != http.StatusOK || json.Unmarshal(raw, &list) != nil {
		return fmt.Errorf("docker: list containers: HTTP %d", status)
	}
	for _, c := range list {
		if c.ID != self {
			return deny("volume %s is used by container %s", h.Target.Name, short(c.ID))
		}
	}
	return nil
}

// checkDisk finds the one disk a format or identify helper may get and
// returns its device path, derived from sysfs and never from the request.
func (s *Server) checkDisk(cmd storagevol.Command) (string, error) {
	t, root, err := s.hostTable()
	if err != nil {
		return "", err
	}
	host := hostmounts.Host{SysRoot: s.o.Storage.SysRoot, SwapFile: s.o.Storage.SwapFile, Table: t, DataRoot: root}
	d, err := host.Idle(cmd.Disk.Device)
	if err != nil {
		return "", deny("disk %s: %v", cmd.Disk.Device, err)
	}
	if !d.Matches(cmd.Disk) {
		return "", deny("disk %s isn't the one described (size or serial changed)", cmd.Disk.Device)
	}
	if cmd.Verb == storagevol.VerbFormat {
		switch {
		case d.Parent != "":
			return "", deny("only whole disks are formatted, %s is a partition", d.Name)
		case d.ReadOnly:
			return "", deny("disk %s is read-only", d.Name)
		case d.Temporary != nil && *d.Temporary:
			return "", deny("disk %s is a temporary disk of the provider", d.Name)
		}
	}
	return "/dev/" + d.Name, nil
}

// checkStart repeats the storage rules right before a start: the container
// may be days old and the disk another one.
func (s *Server) checkStart(ctx context.Context, c *ctr) error {
	cls := c.class()
	if cls.storageHelper() {
		if c.config == nil || c.hostConfig == nil {
			return errors.New("docker: inspect container: no config")
		}
		cfg, hc := storagevol.Requested(c.config, c.hostConfig)
		return s.checkStorageHelper(ctx, cls, c.Name, c.ID, cfg, hc, nil)
	}
	if c.hostConfig == nil {
		return nil
	}
	for _, m := range c.hostConfig.Mounts {
		if m.Type != mount.TypeVolume || names.System(m.Source) || !names.Managed(m.Source) {
			continue
		}
		v, _, err := s.inspectVolume(ctx, nil, m.Source)
		var re *refusal
		if err != nil && (!asRefusal(err, &re) || re.status != http.StatusNotFound) {
			return err
		}
		if err := s.checkVolumeMount(ctx, cls, m, v, c.hostConfig.RestartPolicy.Name); err != nil {
			return err
		}
	}
	return nil
}

// setupUpload re-encodes an upload into the setup helper: the launchroom
// folder, volume folders and the two marker files, nothing else, owned by
// root with fixed modes (docs/09 R35).
func (s *Server) setupUpload(w http.ResponseWriter, r *http.Request, q *request, c *ctr, p string) error {
	// Not "/": Docker refuses that for a container with a read-only root.
	if dst := q.query.Get("path"); dst != storagevol.Root {
		return deny("uploads into setup helpers extract at "+storagevol.Root+" only, not %q", state.Shorten(dst, 64))
	}
	body, err := rewriteSetupTar(r.Body, names.StorageServerFile(state.ServerID(c.Labels[names.LabelServer])))
	if err != nil {
		return err
	}
	// A share can be gone since the create, and Docker mounts it again for
	// this upload.
	if err := s.checkStart(r.Context(), c); err != nil {
		return err
	}
	return s.forward(w, r, q, q.apiPath(p), url.Values{"path": {storagevol.Root}}, bytes.NewReader(body), "application/x-tar")
}

// rewriteSetupTar: own is the file of the server that uploads. Another
// server's file is never written.
func rewriteSetupTar(src io.Reader, own string) ([]byte, error) {
	raw, err := io.ReadAll(io.LimitReader(src, maxSetupUpload+1))
	if err != nil {
		return nil, err
	}
	if len(raw) > maxSetupUpload {
		return nil, deny("setup upload larger than %d bytes", maxSetupUpload)
	}
	tr := tar.NewReader(bytes.NewReader(raw))
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	const base = names.StorageFolder
	seen := map[string]bool{}
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return nil, deny("setup upload: %v", err)
		}
		name := strings.TrimSuffix(h.Name, "/")
		rel, below := strings.CutPrefix(name, base+"/")
		folder := name == base || below && names.ReServiceVolume.MatchString(rel)
		marker := below && (rel == storagevol.MarkerFile || rel == storagevol.MarkerPreviousFile || rel == own)
		if path.Clean(name) != name || seen[name] || (h.Typeflag != tar.TypeDir || !folder) && (h.Typeflag != tar.TypeReg || !marker) {
			return nil, deny("setup upload: entry %q is not allowed", state.Shorten(h.Name, 64))
		}
		seen[name] = true
		out := &tar.Header{Typeflag: tar.TypeDir, Name: name + "/", Mode: 0o755, ModTime: h.ModTime, Format: tar.FormatPAX}
		if marker {
			out.Typeflag, out.Name, out.Mode, out.Size = tar.TypeReg, name, 0o644, h.Size
		}
		if err := tw.WriteHeader(out); err != nil {
			return nil, err
		}
		if marker {
			if _, err := io.CopyN(tw, tr, h.Size); err != nil {
				return nil, deny("setup upload: %v", err)
			}
		}
	}
	if err := tw.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

// attachHelper attaches launchroomd to a data helper that reads or writes
// file attributes, and to nothing else: a workload's streams stay its own.
func (s *Server) attachHelper(w http.ResponseWriter, r *http.Request, q *request) error {
	c, err := s.managedContainer(r.Context(), q)
	if err != nil {
		return err
	}
	if c.kind() != kindServer || c.class() != classStorageData || c.config == nil {
		return deny("launchroomd may not attach to %s", c.Name)
	}
	if cmd, err := storagevol.ParseCommand(c.config.Cmd); err != nil || !cmd.Verb.Attached() {
		return deny("launchroomd may not attach to %s", c.Name)
	}
	if !strings.EqualFold(r.Header.Get("Upgrade"), "tcp") {
		return deny("attach needs an upgraded connection")
	}
	return s.hijack(w, r, q.apiPath("/containers/"+c.ID+"/attach"), q.query, nil)
}
