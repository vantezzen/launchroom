package docker

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"time"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// ErrHostInspectionOff is returned for foreign reads while the server's
// host switch is off or expired (D143), or without dockerd-guard.
var ErrHostInspectionOff = errors.New("reading this server's other containers isn't allowed on the server itself (LR_HOST_INSPECTION)")

// maxForeignBody bounds one foreign-read answer.
const maxForeignBody = 32 << 20

// ForeignOps reads containers, volumes and networks launchroom didn't
// create, through dockerd-guard's foreign-read allow-list (D143, docs/09
// R53). Every call carries the foreign scope header; the guard answers
// only while the host switch is on and only with its projections. Without
// the guard there is no switch, so every call fails with
// ErrHostInspectionOff.
type ForeignOps interface {
	// HostInspection is the switch as the guard reports it (zero: off or no guard).
	HostInspection(ctx context.Context) (guardapi.HostInspectionStatus, error)
	ForeignContainers(ctx context.Context) ([]guardapi.ForeignContainerSummary, error)
	ForeignContainer(ctx context.Context, id string) (guardapi.ForeignContainer, error)
	ForeignVolumes(ctx context.Context) ([]guardapi.ForeignVolume, error)
	ForeignNetwork(ctx context.Context, ref string) (guardapi.ForeignNetwork, error)
	// ImageDefaults reads an image's configured env, command, entrypoint
	// and registry digests (GET /images/{ref}/json, not scoped).
	ImageDefaults(ctx context.Context, ref string) (ImageDefaults, error)
	// VolumeSizes are the sizes of all volumes from Docker's disk usage.
	VolumeSizes(ctx context.Context) (map[string]int64, error)
	// DockerFacts are the engine's version and swarm role.
	DockerFacts(ctx context.Context) (EngineFacts, error)
}

// ImageDefaults is what an image sets that a container inherits.
type ImageDefaults struct {
	ID          string
	Env         []string
	Cmd         []string
	Entrypoint  []string
	RepoDigests []string
}

// EngineFacts are the engine's version and swarm membership.
type EngineFacts struct {
	Version string
	// Swarm is "inactive", "worker" or "manager".
	Swarm    string
	Rootless bool
}

var _ ForeignOps = (*Engine)(nil)

// SameHostOps are the foreign reads of same-host copies (D142): the
// container list and network inspection the import relay resolves its
// source with, and one volume with the containers that mount it for a
// stopped-source volume copy.
type SameHostOps interface {
	HostInspection(ctx context.Context) (guardapi.HostInspectionStatus, error)
	ForeignContainers(ctx context.Context) ([]guardapi.ForeignContainerSummary, error)
	ForeignContainer(ctx context.Context, id string) (guardapi.ForeignContainer, error)
	ForeignNetwork(ctx context.Context, ref string) (guardapi.ForeignNetwork, error)
	ForeignVolume(ctx context.Context, name string) (guardapi.ForeignVolume, error)
	VolumeSizes(ctx context.Context) (map[string]int64, error)
	// ForeignVolumeUsers are the foreign containers, running or not, that
	// mount the volume.
	ForeignVolumeUsers(ctx context.Context, volume string) ([]guardapi.ForeignContainerSummary, error)
}

var _ SameHostOps = (*Engine)(nil)

// HostInspection implements ForeignOps.
func (e *Engine) HostInspection(ctx context.Context) (guardapi.HostInspectionStatus, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	var st guardapi.Status
	code, err := e.guardCall(ctx, http.MethodGet, guardapi.StatusPath, &st)
	if err != nil {
		return guardapi.HostInspectionStatus{}, fmt.Errorf("docker: guard status: %w", err)
	}
	if code != http.StatusOK || !st.Guard {
		return guardapi.HostInspectionStatus{}, nil
	}
	return st.HostInspection, nil
}

// foreignGet performs one foreign read and decodes the projection.
func (e *Engine) foreignGet(ctx context.Context, path string, query url.Values, out any) error {
	ctx, cancel := e.call(ctx)
	defer cancel()
	dial := e.api.Dialer()
	hc := &http.Client{Transport: &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) { return dial(ctx) }}, Timeout: e.callTimeout}
	defer hc.CloseIdleConnections()
	u := url.URL{Scheme: "http", Host: "docker", Path: e.versioned(path)}
	if len(query) > 0 {
		u.RawQuery = query.Encode()
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), http.NoBody)
	if err != nil {
		return err
	}
	req.Header.Set(guardapi.ScopeHeader, guardapi.ScopeForeign)
	res, err := hc.Do(req)
	if err != nil {
		return fmt.Errorf("docker: foreign read: %w", err)
	}
	defer func() { _ = res.Body.Close() }()
	raw, err := io.ReadAll(io.LimitReader(res.Body, maxForeignBody+1))
	if err != nil {
		return fmt.Errorf("docker: foreign read: %w", err)
	}
	if len(raw) > maxForeignBody {
		return errors.New("docker: foreign read: answer too large")
	}
	switch res.StatusCode {
	case http.StatusOK:
	case http.StatusNotFound:
		return ErrNotFound
	default:
		var m struct {
			Message string `json:"message"`
		}
		_ = json.Unmarshal(raw, &m)
		if strings.Contains(m.Message, guardapi.HostInspectionOffMarker) {
			return ErrHostInspectionOff
		}
		if !strings.HasPrefix(m.Message, guardapi.RefusalPrefix) {
			// Not the guard: a plain Docker daemon ignores the scope
			// header, so its answers are never trusted as projections.
			return ErrHostInspectionOff
		}
		return fmt.Errorf("docker: foreign read: HTTP %d: %s", res.StatusCode, state.Shorten(m.Message, 200))
	}
	if err := json.Unmarshal(raw, out); err != nil {
		return fmt.Errorf("docker: foreign read: %w", err)
	}
	return nil
}

// ensureGuarded refuses foreign reads unless the guard reports the switch
// on: a plain Docker daemon would answer them unfiltered.
func (e *Engine) ensureGuarded(ctx context.Context) error {
	st, err := e.HostInspection(ctx)
	if err != nil {
		return err
	}
	if !st.Read || !time.Now().Before(st.Until) {
		return ErrHostInspectionOff
	}
	return nil
}

// ForeignContainers implements ForeignOps: every foreign container, running or not.
func (e *Engine) ForeignContainers(ctx context.Context) ([]guardapi.ForeignContainerSummary, error) {
	if err := e.ensureGuarded(ctx); err != nil {
		return nil, err
	}
	var out []guardapi.ForeignContainerSummary
	if err := e.foreignGet(ctx, "/containers/json", url.Values{"all": {"1"}}, &out); err != nil {
		return nil, err
	}
	return out, nil
}

// ForeignContainer implements ForeignOps.
func (e *Engine) ForeignContainer(ctx context.Context, id string) (guardapi.ForeignContainer, error) {
	var out guardapi.ForeignContainer
	if !validObjectRef(id) {
		return out, fmt.Errorf("docker: invalid container reference %q", state.Shorten(id, 64))
	}
	if err := e.ensureGuarded(ctx); err != nil {
		return out, err
	}
	err := e.foreignGet(ctx, "/containers/"+id+"/json", nil, &out)
	return out, err
}

// ForeignVolumes implements ForeignOps.
func (e *Engine) ForeignVolumes(ctx context.Context) ([]guardapi.ForeignVolume, error) {
	if err := e.ensureGuarded(ctx); err != nil {
		return nil, err
	}
	var out guardapi.ForeignVolumeList
	if err := e.foreignGet(ctx, "/volumes", nil, &out); err != nil {
		return nil, err
	}
	return out.Volumes, nil
}

// ForeignVolume implements ForeignOps.
func (e *Engine) ForeignVolume(ctx context.Context, name string) (guardapi.ForeignVolume, error) {
	var out guardapi.ForeignVolume
	if !validObjectRef(name) {
		return out, fmt.Errorf("docker: invalid volume reference %q", state.Shorten(name, 64))
	}
	if err := e.ensureGuarded(ctx); err != nil {
		return out, err
	}
	err := e.foreignGet(ctx, "/volumes/"+name, nil, &out)
	return out, err
}

// ForeignVolumeUsers implements ForeignOps.
func (e *Engine) ForeignVolumeUsers(ctx context.Context, volume string) ([]guardapi.ForeignContainerSummary, error) {
	if !validObjectRef(volume) {
		return nil, fmt.Errorf("docker: invalid volume reference %q", state.Shorten(volume, 64))
	}
	if err := e.ensureGuarded(ctx); err != nil {
		return nil, err
	}
	filters, err := json.Marshal(map[string]map[string]bool{"volume": {volume: true}})
	if err != nil {
		return nil, err
	}
	var out []guardapi.ForeignContainerSummary
	if err := e.foreignGet(ctx, "/containers/json", url.Values{"all": {"1"}, "filters": {string(filters)}}, &out); err != nil {
		return nil, err
	}
	return out, nil
}

// ForeignNetwork implements ForeignOps.
func (e *Engine) ForeignNetwork(ctx context.Context, ref string) (guardapi.ForeignNetwork, error) {
	var out guardapi.ForeignNetwork
	if !validObjectRef(ref) {
		return out, fmt.Errorf("docker: invalid network reference %q", state.Shorten(ref, 64))
	}
	if err := e.ensureGuarded(ctx); err != nil {
		return out, err
	}
	err := e.foreignGet(ctx, "/networks/"+ref, nil, &out)
	return out, err
}

// ImageDefaults implements ForeignOps.
func (e *Engine) ImageDefaults(ctx context.Context, ref string) (ImageDefaults, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	res, err := e.api.ImageInspect(ctx, ref)
	if err != nil {
		return ImageDefaults{}, wrap("inspect image", err)
	}
	out := ImageDefaults{ID: res.ID, RepoDigests: slices.Clone(res.RepoDigests)}
	if cfg := res.Config; cfg != nil {
		out.Env, out.Cmd, out.Entrypoint = slices.Clone(cfg.Env), slices.Clone(cfg.Cmd), slices.Clone(cfg.Entrypoint)
	}
	return out, nil
}

// VolumeSizes implements ForeignOps.
func (e *Engine) VolumeSizes(ctx context.Context) (map[string]int64, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	var df struct {
		Volumes []struct {
			Name      string
			UsageData *struct {
				Size int64
			}
		}
	}
	code, err := e.dockerGet(ctx, "/system/df", url.Values{"type": {"volume"}}, &df)
	if err != nil {
		return nil, fmt.Errorf("docker: disk usage: %w", err)
	}
	if code != http.StatusOK {
		return nil, fmt.Errorf("docker: disk usage: HTTP %d", code)
	}
	out := make(map[string]int64, len(df.Volumes))
	for _, v := range df.Volumes {
		size := int64(-1)
		if v.UsageData != nil && v.UsageData.Size >= 0 {
			size = v.UsageData.Size
		}
		out[v.Name] = size
	}
	return out, nil
}

// DockerFacts implements ForeignOps.
func (e *Engine) DockerFacts(ctx context.Context) (EngineFacts, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	res, err := e.api.Info(ctx, client.InfoOptions{})
	if err != nil {
		return EngineFacts{}, wrap("info", err)
	}
	f := EngineFacts{Version: res.Info.ServerVersion, Swarm: "inactive", Rootless: slices.Contains(res.Info.SecurityOptions, "name=rootless")}
	switch {
	case res.Info.Swarm.ControlAvailable:
		f.Swarm = "manager"
	case res.Info.Swarm.LocalNodeState == "active" || res.Info.Swarm.LocalNodeState == "pending":
		f.Swarm = "worker"
	}
	return f, nil
}

// dockerGet is a plain GET on the Docker connection (bounded body).
func (e *Engine) dockerGet(ctx context.Context, path string, query url.Values, out any) (int, error) {
	dial := e.api.Dialer()
	hc := &http.Client{Transport: &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) { return dial(ctx) }}, Timeout: e.callTimeout}
	defer hc.CloseIdleConnections()
	u := url.URL{Scheme: "http", Host: "docker", Path: e.versioned(path), RawQuery: query.Encode()}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), http.NoBody)
	if err != nil {
		return 0, err
	}
	res, err := hc.Do(req)
	if err != nil {
		return 0, err
	}
	defer func() { _ = res.Body.Close() }()
	raw, err := io.ReadAll(io.LimitReader(res.Body, maxForeignBody))
	if err != nil {
		return res.StatusCode, err
	}
	if res.StatusCode == http.StatusOK {
		if err := json.Unmarshal(raw, out); err != nil {
			return res.StatusCode, err
		}
	}
	return res.StatusCode, nil
}

// validObjectRef is Docker's object name or id grammar.
func validObjectRef(s string) bool {
	if s == "" || len(s) > 128 {
		return false
	}
	for i, r := range s {
		switch {
		case r >= 'a' && r <= 'z', r >= 'A' && r <= 'Z', r >= '0' && r <= '9':
		case i > 0 && (r == '_' || r == '.' || r == '-'):
		default:
			return false
		}
	}
	return true
}

// fallbackAPIVersion is the Engine API version of a foreign read before
// the client negotiated one (Docker 25 and later speak it).
const fallbackAPIVersion = "1.44"

// versioned prefixes an Engine API path with the client's API version:
// dockerd-guard reads unversioned paths that start with "/v" (like
// "/volumes") as an unsupported version prefix.
func (e *Engine) versioned(path string) string {
	v := e.api.ClientVersion()
	if v == "" {
		v = fallbackAPIVersion
	}
	return "/v" + v + path
}
