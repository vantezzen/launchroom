package guard

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/names"
)

// maxDiskUsageBody bounds Docker's disk usage answer the guard re-encodes.
const maxDiskUsageBody = 64 << 20

// Disk usage (GET /system/df) lists every object on the host. launchroomd
// needs sizes and image references, never another platform's container
// commands, labels or mounts, so the guard answers with a projection: image
// summaries without labels, containers as state and sizes only, launchroom's
// own volumes with labels and sizes, and other volumes (names and sizes)
// only while host inspection is on (D143). Both answer forms are handled:
// API ≥ 1.52 (ImageUsage, ContainerUsage, …) and the older flat lists.

type dfImage struct {
	ID          string   `json:"Id"`
	ParentID    string   `json:"ParentId,omitempty"`
	RepoTags    []string `json:"RepoTags"`
	RepoDigests []string `json:"RepoDigests"`
	Created     int64    `json:"Created"`
	Size        int64    `json:"Size"`
	SharedSize  int64    `json:"SharedSize"`
	Containers  int64    `json:"Containers"`
}

type dfContainer struct {
	State      string `json:"State"`
	SizeRw     int64  `json:"SizeRw,omitempty"`
	SizeRootFs int64  `json:"SizeRootFs,omitempty"`
}

type dfVolumeUsage struct {
	Size     int64 `json:"Size"`
	RefCount int64 `json:"RefCount"`
}

type dfVolume struct {
	Name      string            `json:"Name"`
	Driver    string            `json:"Driver,omitempty"`
	Labels    map[string]string `json:"Labels,omitempty"`
	Scope     string            `json:"Scope,omitempty"`
	UsageData *dfVolumeUsage    `json:"UsageData,omitempty"`
}

type dfBuildCache struct {
	Size   int64 `json:"Size"`
	Shared bool  `json:"Shared"`
	InUse  bool  `json:"InUse"`
}

// dfTotals are the aggregate fields of one API ≥ 1.52 usage section.
type dfTotals struct {
	ActiveCount int64 `json:"ActiveCount,omitempty"`
	Reclaimable int64 `json:"Reclaimable,omitempty"`
	TotalCount  int64 `json:"TotalCount,omitempty"`
	TotalSize   int64 `json:"TotalSize,omitempty"`
}

type dfSection[T any] struct {
	dfTotals
	Items []T `json:"Items,omitempty"`
}

type diskUsage struct {
	ImageUsage      *dfSection[dfImage]      `json:"ImageUsage,omitempty"`
	ContainerUsage  *dfSection[dfContainer]  `json:"ContainerUsage,omitempty"`
	VolumeUsage     *dfSection[dfVolume]     `json:"VolumeUsage,omitempty"`
	BuildCacheUsage *dfSection[dfBuildCache] `json:"BuildCacheUsage,omitempty"`
	// API < 1.52.
	LayersSize int64          `json:"LayersSize,omitempty"`
	Images     []dfImage      `json:"Images,omitempty"`
	Containers []dfContainer  `json:"Containers,omitempty"`
	Volumes    []dfVolume     `json:"Volumes,omitempty"`
	BuildCache []dfBuildCache `json:"BuildCache,omitempty"`
}

// diskUsage forwards GET /system/df as the projection above.
func (s *Server) diskUsage(w http.ResponseWriter, r *http.Request, q *request) error {
	status, raw, err := s.fetch(r.Context(), q.apiPath("/system/df"), q.query, maxDiskUsageBody)
	if err != nil {
		return err
	}
	if status != http.StatusOK {
		writeStatus(w, status, raw)
		return nil
	}
	var du diskUsage
	if err := json.Unmarshal(raw, &du); err != nil {
		return fmt.Errorf("docker: disk usage: %w", err)
	}
	foreign := s.hostInspectionOn()
	keep := func(vs []dfVolume) []dfVolume {
		out := make([]dfVolume, 0, len(vs))
		for _, v := range vs {
			switch {
			case isManaged(v.Labels):
				out = append(out, dfVolume{Name: v.Name, Driver: v.Driver, Labels: v.Labels, Scope: v.Scope, UsageData: v.UsageData})
			case foreign:
				out = append(out, dfVolume{Name: v.Name, UsageData: v.UsageData})
			}
		}
		return out
	}
	if du.VolumeUsage != nil {
		du.VolumeUsage.Items = keep(du.VolumeUsage.Items)
	}
	du.Volumes = keep(du.Volumes)
	body, err := json.Marshal(du)
	if err != nil {
		return err
	}
	writeRaw(w, body)
	return nil
}

// imageInspect forwards GET /images/<ref>/json in full for launchroom's
// images (and for any image while host inspection is on); for another
// platform's image the answer carries no Config (its ENV often holds
// credentials) and no labels: only what launchroomd needs to tell it isn't
// its own (id, references, platform, size).
func (s *Server) imageInspect(w http.ResponseWriter, r *http.Request, q *request) error {
	status, raw, err := s.fetch(r.Context(), q.apiPath("/images/"+q.id+"/json"), nil, 8<<20)
	if err != nil {
		return err
	}
	if status != http.StatusOK {
		writeStatus(w, status, raw)
		return nil
	}
	var img struct {
		ID           string   `json:"Id"`
		RepoTags     []string `json:"RepoTags"`
		RepoDigests  []string `json:"RepoDigests"`
		Created      string   `json:"Created,omitempty"`
		Size         int64    `json:"Size"`
		Os           string   `json:"Os,omitempty"`
		Architecture string   `json:"Architecture,omitempty"`
		Variant      string   `json:"Variant,omitempty"`
	}
	if err := json.Unmarshal(raw, &img); err != nil {
		return fmt.Errorf("docker: inspect image: %w", err)
	}
	own := s.launchroomImage(q.id)
	for _, ref := range append(append([]string{}, img.RepoTags...), img.RepoDigests...) {
		own = own || s.launchroomImage(ref)
	}
	if own || s.hostInspectionOn() {
		writeRaw(w, raw)
		return nil
	}
	body, err := json.Marshal(img)
	if err != nil {
		return err
	}
	writeRaw(w, body)
	return nil
}

// launchroomImage reports whether ref names one of launchroom's images:
// from an allowed registry, built or imported locally (lr-…,
// launchroom-local/…), or a pinned system image digest.
func (s *Server) launchroomImage(ref string) bool {
	if names.Managed(ref) || strings.HasPrefix(ref, names.LocalImagePrefix) {
		return true
	}
	pol := s.Policy()
	for _, p := range pol.AllowedRegistries {
		if strings.HasPrefix(ref, p) {
			return true
		}
	}
	if _, digest, ok := strings.Cut(ref, "@"); ok {
		for _, ds := range pol.SystemImageDigests {
			for _, d := range ds {
				if d == digest {
					return true
				}
			}
		}
	}
	return false
}

// fetch is one of the guard's own GET calls bounded by the request's
// context (disk usage can take longer than CallTimeout on big hosts).
func (s *Server) fetch(ctx context.Context, path string, query url.Values, limit int64) (int, []byte, error) {
	u := &url.URL{Scheme: "http", Host: "docker", Path: path}
	if len(query) > 0 {
		u.RawQuery = query.Encode()
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
	if err != nil {
		return 0, nil, err
	}
	res, err := s.upstream.Do(req) //nolint:gosec // G704: the transport only dials the local Docker socket
	if err != nil {
		return 0, nil, fmt.Errorf("docker: %w", err)
	}
	defer func() { _ = res.Body.Close() }()
	b, err := io.ReadAll(io.LimitReader(res.Body, limit+1))
	if err != nil {
		return 0, nil, err
	}
	if int64(len(b)) > limit {
		return 0, nil, fmt.Errorf("docker: answer of %s larger than %d bytes", path, limit)
	}
	return res.StatusCode, b, nil
}

// writeStatus passes one of Docker's error answers through.
func writeStatus(w http.ResponseWriter, status int, raw []byte) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_, _ = w.Write(raw)
}
