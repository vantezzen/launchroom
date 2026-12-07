package guard

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Foreign reads (D143, docs/09 R53): with the host switch on and before its
// expiry, requests carrying X-Launchroom-Scope: foreign may read containers,
// volumes and networks launchroom didn't create, through five GET calls.
// Every answer is decoded from Docker into a typed struct and re-encoded
// as a guardapi projection, so nothing outside the allow-listed fields
// crosses the guard. launchroom's own objects, those of the install's
// compose project, and every other method or path are refused under the
// header. Nothing is ever changed.

// maxForeignFilter bounds the filters argument of a foreign list.
const maxForeignFilter = 8 << 10

// Compose projects whose objects are never foreign: the control plane's
// and launchroomd's (deploy/control-plane, deploy/daemon), plus the one the
// guard discovered for its own install.
var installProjects = []string{controlPlaneProject, "launchroomd"}

func (s *Server) hostInspectionOn() bool {
	h := s.o.HostInspection
	return h.Read && s.o.Now().Before(h.Until)
}

func (s *Server) serveForeign(w http.ResponseWriter, r *http.Request) error {
	if vs := r.Header.Values(guardapi.ScopeHeader); len(vs) != 1 || vs[0] != guardapi.ScopeForeign {
		return deny("%s must be %q", guardapi.ScopeHeader, guardapi.ScopeForeign)
	}
	if r.Method != http.MethodGet {
		return deny("foreign reads are GET only, not %s", state.Shorten(r.Method, 16))
	}
	if !s.hostInspectionOn() {
		return deny("%s (LR_HOST_INSPECTION in the server's .env, or it expired)", guardapi.HostInspectionOffMarker)
	}
	q, err := parseRequest(r)
	if err != nil {
		return deny("%v", err)
	}
	ctx := r.Context()
	switch q.op {
	case opContainerList:
		if err := onlyQuery(q.query, "all", "filters"); err != nil {
			return err
		}
		filters, err := foreignFilters(q.query.Get("filters"), "label", "status", "volume", "name")
		if err != nil {
			return err
		}
		query := url.Values{}
		if v := q.query.Get("all"); v != "" {
			query.Set("all", v)
		}
		if filters != "" {
			query.Set("filters", filters)
		}
		out, err := s.foreignContainers(ctx, q, query)
		if err != nil {
			return err
		}
		writeJSON(w, http.StatusOK, out)
	case opContainerInspect:
		if err := onlyQuery(q.query); err != nil {
			return err
		}
		out, err := s.foreignContainer(ctx, q, q.id)
		if err != nil {
			return err
		}
		writeJSON(w, http.StatusOK, out)
	case opVolumeList:
		if err := onlyQuery(q.query, "filters"); err != nil {
			return err
		}
		filters, err := foreignFilters(q.query.Get("filters"), "label", "name", "dangling")
		if err != nil {
			return err
		}
		query := url.Values{}
		if filters != "" {
			query.Set("filters", filters)
		}
		out, err := s.foreignVolumes(ctx, q, query)
		if err != nil {
			return err
		}
		writeJSON(w, http.StatusOK, out)
	case opVolumeInspect:
		if err := onlyQuery(q.query); err != nil {
			return err
		}
		out, err := s.foreignVolume(ctx, q, q.id)
		if err != nil {
			return err
		}
		writeJSON(w, http.StatusOK, out)
	case opNetworkInspect:
		if err := onlyQuery(q.query); err != nil {
			return err
		}
		out, err := s.foreignNetwork(ctx, q, q.id)
		if err != nil {
			return err
		}
		writeJSON(w, http.StatusOK, out)
	default:
		return deny("%s %s is not a foreign read", r.Method, state.Shorten(r.URL.Path, 128))
	}
	return nil
}

func onlyQuery(q url.Values, keys ...string) error {
	for k := range q {
		if !slices.Contains(keys, k) {
			return deny("query parameter %q is not allowed in a foreign read", state.Shorten(k, 32))
		}
	}
	return nil
}

// foreignFilters checks a filters argument against keys and re-encodes it.
func foreignFilters(raw string, keys ...string) (string, error) {
	if raw == "" {
		return "", nil
	}
	if len(raw) > maxForeignFilter {
		return "", deny("filters longer than %d bytes", maxForeignFilter)
	}
	f := map[string]map[string]bool{}
	dec := json.NewDecoder(strings.NewReader(raw))
	if err := dec.Decode(&f); err != nil {
		return "", deny("filters: %v", err)
	}
	if dec.More() {
		return "", deny("filters: trailing data")
	}
	for k, vs := range f {
		if !slices.Contains(keys, k) {
			return "", deny("filter %q is not allowed in a foreign read", state.Shorten(k, 32))
		}
		if len(vs) > 32 {
			return "", deny("too many %s filters", k)
		}
	}
	b, err := json.Marshal(f)
	return string(b), err
}

// foreignLabels reports whether labels belong to no launchroom object and
// no compose project of the install.
func (s *Server) foreignLabels(labels map[string]string) bool {
	for k := range labels {
		if strings.HasPrefix(k, "launchroom.") {
			return false
		}
	}
	p := labels[labelComposeProject]
	if p == "" {
		return true
	}
	s.mu.Lock()
	own := s.installProject
	s.mu.Unlock()
	return !slices.Contains(installProjects, p) && p != own
}

func notForeign(kind, ref string) error {
	return deny("%s %s belongs to launchroom, not to another platform", kind, short(ref))
}

// Docker's shapes, decoded with only the fields that may cross.

type dockerMount struct {
	Type        string
	Name        string
	Source      string
	Destination string
	RW          bool
}

type dockerEndpoint struct {
	NetworkID string
	IPAddress string
	Aliases   []string
	DNSNames  []string
}

func mounts(in []dockerMount) []guardapi.ForeignMount {
	out := make([]guardapi.ForeignMount, 0, len(in))
	for _, m := range in {
		fm := guardapi.ForeignMount{Type: m.Type, Destination: m.Destination, RW: m.RW}
		switch m.Type {
		case "volume":
			fm.Name = m.Name
		case "bind":
			fm.Source = m.Source
		}
		out = append(out, fm)
	}
	return out
}

func endpoints(in map[string]dockerEndpoint) map[string]guardapi.ForeignEndpoint {
	out := make(map[string]guardapi.ForeignEndpoint, len(in))
	for name, e := range in {
		out[name] = guardapi.ForeignEndpoint{NetworkID: e.NetworkID, IPAddress: e.IPAddress, Aliases: e.Aliases, DNSNames: e.DNSNames}
	}
	return out
}

func (s *Server) foreignContainers(ctx context.Context, q *request, query url.Values) ([]guardapi.ForeignContainerSummary, error) {
	status, raw, err := s.get(ctx, q, "/containers/json", query)
	if err != nil {
		return nil, err
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("docker: list containers: HTTP %d", status)
	}
	var rows []struct {
		ID      string `json:"Id"`
		Names   []string
		Image   string
		ImageID string
		Labels  map[string]string
		State   string
		Status  string
		Created int64
		Ports   []struct {
			IP          string
			PrivatePort uint16
			PublicPort  uint16
			Type        string
		}
		Mounts          []dockerMount
		NetworkSettings struct {
			Networks map[string]dockerEndpoint
		}
	}
	if err := json.Unmarshal(raw, &rows); err != nil {
		return nil, fmt.Errorf("docker: list containers: %w", err)
	}
	out := make([]guardapi.ForeignContainerSummary, 0, len(rows))
	for _, c := range rows {
		if !reExecID.MatchString(c.ID) || !s.foreignLabels(c.Labels) {
			continue
		}
		ports := make([]guardapi.ForeignPort, 0, len(c.Ports))
		for _, p := range c.Ports {
			ports = append(ports, guardapi.ForeignPort{PrivatePort: p.PrivatePort, PublicPort: p.PublicPort, Type: p.Type, IP: p.IP})
		}
		out = append(out, guardapi.ForeignContainerSummary{
			ID: c.ID, Names: c.Names, Image: c.Image, ImageID: c.ImageID, Labels: c.Labels, State: c.State, Status: c.Status,
			Created: c.Created, Ports: ports, Mounts: mounts(c.Mounts), Networks: endpoints(c.NetworkSettings.Networks),
		})
	}
	return out, nil
}

func (s *Server) foreignContainer(ctx context.Context, q *request, ref string) (*guardapi.ForeignContainer, error) {
	status, raw, err := s.get(ctx, q, "/containers/"+ref+"/json", nil)
	if err != nil {
		return nil, err
	}
	if status == http.StatusNotFound {
		return nil, notFound("container", ref)
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("docker: inspect container %s: HTTP %d", short(ref), status)
	}
	var c struct {
		ID      string `json:"Id"`
		Name    string
		Created string
		Image   string
		State   struct {
			Status     string
			Running    bool
			StartedAt  string
			FinishedAt string
			ExitCode   int
		}
		Config struct {
			Image        string
			Env          []string
			Cmd          []string
			Entrypoint   []string
			WorkingDir   string
			User         string
			ExposedPorts map[string]struct{}
			Healthcheck  *struct {
				Test        []string
				Interval    int64
				Timeout     int64
				StartPeriod int64
				Retries     int
			}
			Labels      map[string]string
			StopSignal  string
			StopTimeout *int
		}
		HostConfig struct {
			NetworkMode    string
			PortBindings   map[string][]guardapi.ForeignPortBinding
			RestartPolicy  guardapi.ForeignRestartPolicy
			Privileged     bool
			CapAdd         []string
			ReadonlyRootfs bool
			Memory         int64
			NanoCpus       int64
			ShmSize        int64
			Tmpfs          map[string]string
			PidMode        string
			IpcMode        string
			ExtraHosts     []string
			Devices        []json.RawMessage
		}
		Mounts          []dockerMount
		NetworkSettings struct {
			Networks map[string]dockerEndpoint
		}
	}
	if err := json.Unmarshal(raw, &c); err != nil {
		return nil, fmt.Errorf("docker: inspect container: %w", err)
	}
	if !reExecID.MatchString(c.ID) {
		return nil, errors.New("docker: inspect container: unexpected id")
	}
	if !s.foreignLabels(c.Config.Labels) {
		return nil, notForeign("container", ref)
	}
	out := &guardapi.ForeignContainer{
		ID: c.ID, Name: c.Name, Created: c.Created, Image: c.Image,
		State: guardapi.ForeignContainerState{
			Status: c.State.Status, Running: c.State.Running, StartedAt: c.State.StartedAt, FinishedAt: c.State.FinishedAt, ExitCode: c.State.ExitCode,
		},
		Config: guardapi.ForeignConfig{
			Image: c.Config.Image, Env: c.Config.Env, Cmd: c.Config.Cmd, Entrypoint: c.Config.Entrypoint, WorkingDir: c.Config.WorkingDir,
			User: c.Config.User, ExposedPorts: c.Config.ExposedPorts, Labels: c.Config.Labels, StopSignal: c.Config.StopSignal, StopTimeout: c.Config.StopTimeout,
		},
		HostConfig: guardapi.ForeignHostConfig{
			NetworkMode: c.HostConfig.NetworkMode, PortBindings: c.HostConfig.PortBindings, RestartPolicy: c.HostConfig.RestartPolicy,
			Privileged: c.HostConfig.Privileged, CapAdd: c.HostConfig.CapAdd, ReadonlyRootfs: c.HostConfig.ReadonlyRootfs,
			Memory: c.HostConfig.Memory, NanoCpus: c.HostConfig.NanoCpus, ShmSize: c.HostConfig.ShmSize, PidMode: c.HostConfig.PidMode,
			IpcMode: c.HostConfig.IpcMode, ExtraHosts: c.HostConfig.ExtraHosts, Devices: len(c.HostConfig.Devices),
		},
		Mounts:   mounts(c.Mounts),
		Networks: endpoints(c.NetworkSettings.Networks),
	}
	if h := c.Config.Healthcheck; h != nil {
		out.Config.Healthcheck = &guardapi.ForeignHealthcheck{
			Interval: h.Interval, Timeout: h.Timeout, StartPeriod: h.StartPeriod, Retries: h.Retries,
			Disabled: len(h.Test) > 0 && h.Test[0] == "NONE",
		}
	}
	for p := range c.HostConfig.Tmpfs {
		out.HostConfig.Tmpfs = append(out.HostConfig.Tmpfs, p)
	}
	slices.Sort(out.HostConfig.Tmpfs)
	return out, nil
}

type dockerVolume struct {
	Name      string
	Driver    string
	Labels    map[string]string
	Scope     string
	CreatedAt string
	Options   map[string]string
}

func (v dockerVolume) projection() guardapi.ForeignVolume {
	return guardapi.ForeignVolume{
		Name: v.Name, Driver: v.Driver, Labels: v.Labels, Scope: v.Scope, CreatedAt: v.CreatedAt,
		BindsHostPath: len(v.Options) > 0,
	}
}

func (s *Server) foreignVolumes(ctx context.Context, q *request, query url.Values) (*guardapi.ForeignVolumeList, error) {
	status, raw, err := s.get(ctx, q, "/volumes", query)
	if err != nil {
		return nil, err
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("docker: list volumes: HTTP %d", status)
	}
	var list struct {
		Volumes []dockerVolume
	}
	if err := json.Unmarshal(raw, &list); err != nil {
		return nil, fmt.Errorf("docker: list volumes: %w", err)
	}
	out := &guardapi.ForeignVolumeList{Volumes: []guardapi.ForeignVolume{}}
	for _, v := range list.Volumes {
		if s.foreignLabels(v.Labels) {
			out.Volumes = append(out.Volumes, v.projection())
		}
	}
	return out, nil
}

func (s *Server) foreignVolume(ctx context.Context, q *request, name string) (*guardapi.ForeignVolume, error) {
	status, raw, err := s.get(ctx, q, "/volumes/"+name, nil)
	if err != nil {
		return nil, err
	}
	if status == http.StatusNotFound {
		return nil, notFound("volume", name)
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("docker: inspect volume %s: HTTP %d", short(name), status)
	}
	var v dockerVolume
	if err := json.Unmarshal(raw, &v); err != nil {
		return nil, fmt.Errorf("docker: inspect volume: %w", err)
	}
	if v.Name != name {
		return nil, errors.New("docker: inspect volume: unexpected name")
	}
	if !s.foreignLabels(v.Labels) {
		return nil, notForeign("volume", name)
	}
	p := v.projection()
	return &p, nil
}

func (s *Server) foreignNetwork(ctx context.Context, q *request, ref string) (*guardapi.ForeignNetwork, error) {
	status, raw, err := s.get(ctx, q, "/networks/"+ref, nil)
	if err != nil {
		return nil, err
	}
	if status == http.StatusNotFound {
		return nil, notFound("network", ref)
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("docker: inspect network %s: HTTP %d", short(ref), status)
	}
	var n struct {
		ID     string `json:"Id"`
		Name   string
		Driver string
		Scope  string
		IPAM   struct {
			Config []struct {
				Subnet string
			}
		}
		Labels     map[string]string
		Containers map[string]guardapi.ForeignNetworkMember
	}
	if err := json.Unmarshal(raw, &n); err != nil {
		return nil, fmt.Errorf("docker: inspect network: %w", err)
	}
	if !reExecID.MatchString(n.ID) {
		return nil, errors.New("docker: inspect network: unexpected id")
	}
	if !s.foreignLabels(n.Labels) {
		return nil, notForeign("network", ref)
	}
	out := &guardapi.ForeignNetwork{
		ID: n.ID, Name: n.Name, Driver: n.Driver, Scope: n.Scope, Labels: n.Labels,
		Subnets: []string{}, Containers: map[string]guardapi.ForeignNetworkMember{},
	}
	for _, c := range n.IPAM.Config {
		if c.Subnet != "" {
			out.Subnets = append(out.Subnets, c.Subnet)
		}
	}
	for id, m := range n.Containers {
		out.Containers[id] = guardapi.ForeignNetworkMember{Name: m.Name, IPv4Address: m.IPv4Address}
	}
	return out, nil
}
