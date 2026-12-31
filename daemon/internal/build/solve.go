package build

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"maps"
	"regexp"
	"slices"
	"strings"
	"sync"
	"time"

	bkclient "github.com/moby/buildkit/client"
	"github.com/moby/buildkit/session"
	"github.com/moby/buildkit/session/secrets/secretsprovider"
	"github.com/opencontainers/go-digest"
	"github.com/tonistiigi/fsutil"
	"golang.org/x/sync/errgroup"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// SBOMGenerator is the BuildKit SBOM scanner image (Syft, stable-1), digest-pinned and
// pulled through the docker.io mirror.
const SBOMGenerator = "docker.io/docker/buildkit-syft-scanner@sha256:ae4f3b554449e7e25548e7d8ccc029d17357348e30c6e3df01b92bc93654d6a9"

type solveRequest struct {
	Frontend      string
	FrontendAttrs map[string]string
	Locals        map[string]string // name → directory
	Secrets       map[string][]byte
	Auth          session.Attachable
	// ImageName is the full name to push ("host/apps/x:tag"); empty = no export.
	ImageName string
	CacheRef  string
	// NoCacheImport skips importing CacheRef (rebuild without cache); the
	// cache is still exported.
	NoCacheImport bool
	// NoCacheExport keeps the cache in BuildKit's own store only (1-2 CPU
	// hosts, docs/04 §5.2).
	NoCacheExport bool
	StepOf        func(vertexName string) string
	Sink          LogSink
	// Idle cancels the solve when BuildKit reports nothing (no vertex, log or
	// progress update) for this long; 0 = no idle limit.
	Idle time.Duration
}

// errBuildIdle is the cause of a solve canceled for printing nothing for
// solveRequest.Idle.
type errBuildIdle struct {
	idle time.Duration
	step string
}

func (e errBuildIdle) Error() string {
	return fmt.Sprintf("the build printed nothing for %s during %s", e.idle.Round(time.Minute), e.step)
}

type solveResult struct {
	Digest string
	// Tail are the last log lines (for error hints).
	Tail       string
	FailedStep string
}

// exports are the image to push and the caches to read and write.
func (r solveRequest) exports() (images []bkclient.ExportEntry, cacheTo, cacheFrom []bkclient.CacheOptionsEntry) {
	if r.ImageName != "" {
		images = []bkclient.ExportEntry{{
			Type: bkclient.ExporterImage,
			// zstd at its fastest level: new layers take a fraction of
			// gzip's CPU time to pack and unpack. Base image layers stay as
			// they are.
			Attrs: map[string]string{
				"name": r.ImageName, "push": "true", "oci-mediatypes": "true",
				"compression": "zstd", "compression-level": "1",
			},
		}}
	}
	if r.CacheRef == "" {
		return images, nil, nil
	}
	if !r.NoCacheExport {
		cacheTo = []bkclient.CacheOptionsEntry{{Type: "registry", Attrs: map[string]string{
			"ref": r.CacheRef, "mode": "max", "image-manifest": "true", "oci-mediatypes": "true", "ignore-error": "true",
			// The image's compression, or every layer is packed twice.
			"compression": "zstd", "compression-level": "1",
		}}}
	}
	if !r.NoCacheImport {
		cacheFrom = []bkclient.CacheOptionsEntry{{Type: "registry", Attrs: map[string]string{"ref": r.CacheRef}}}
	}
	return images, cacheTo, cacheFrom
}

func solve(ctx context.Context, c *bkclient.Client, r solveRequest) (*solveResult, error) {
	mounts := map[string]fsutil.FS{}
	for name, dir := range r.Locals {
		fs, err := fsutil.NewFS(dir)
		if err != nil {
			return nil, err
		}
		mounts[name] = fs
	}
	attach := []session.Attachable{secretsprovider.FromMap(r.Secrets)}
	if r.Auth != nil {
		attach = append(attach, r.Auth)
	}
	opt := bkclient.SolveOpt{
		Frontend:      r.Frontend,
		FrontendAttrs: maps.Clone(r.FrontendAttrs),
		LocalMounts:   mounts,
		Session:       attach,
	}
	opt.Exports, opt.CacheExports, opt.CacheImports = r.exports()

	statusCh := make(chan *bkclient.SolveStatus)
	lg := newLogMapper(r.StepOf, r.Sink)
	var resp *bkclient.SolveResponse
	sctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	activity := make(chan struct{}, 1)
	eg, egctx := errgroup.WithContext(sctx)
	eg.Go(func() error {
		var err error
		resp, err = c.Solve(egctx, nil, opt, statusCh)
		return err
	})
	eg.Go(func() error {
		for st := range statusCh {
			lg.status(st)
			select {
			case activity <- struct{}{}:
			default:
			}
		}
		return nil
	})
	if r.Idle > 0 {
		go watchIdle(sctx, r.Idle, activity, func() { cancel(errBuildIdle{idle: r.Idle, step: lg.currentStep()}) })
	}
	err := eg.Wait()
	lg.flush()
	out := &solveResult{Tail: lg.tail(), FailedStep: lg.failedStep()}
	var idle errBuildIdle
	if err != nil && errors.As(context.Cause(sctx), &idle) {
		out.FailedStep = idle.step
		return out, idle
	}
	if err != nil {
		return out, err
	}
	if resp != nil {
		out.Digest = resp.ExporterResponse["containerimage.digest"]
	}
	return out, nil
}

// watchIdle calls idle when no activity arrives for d, until ctx ends.
func watchIdle(ctx context.Context, d time.Duration, activity <-chan struct{}, idle func()) {
	t := time.NewTimer(d)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-activity:
			t.Reset(d)
		case <-t.C:
			idle()
			return
		}
	}
}

// LogSink receives build log lines (already grouped by step).
type LogSink interface {
	Line(step string, stream state.LogStream, text string)
}

type logMapper struct {
	stepOf func(string) string
	sink   LogSink

	mu       sync.Mutex
	vertices map[digest.Digest]*vertexInfo
	n        int
	last     []string
	failed   string
	partial  map[digest.Digest][]byte
	// current is the step of the last line (what an idle build was doing).
	current string
}

type vertexInfo struct {
	num     int
	name    string
	step    string
	started bool
	done    bool
}

func newLogMapper(stepOf func(string) string, sink LogSink) *logMapper {
	return &logMapper{stepOf: stepOf, sink: sink, vertices: map[digest.Digest]*vertexInfo{}, partial: map[digest.Digest][]byte{}}
}

const tailLines = 50

func (m *logMapper) emit(step string, stream state.LogStream, text string) {
	m.current = step
	m.last = append(m.last, text)
	if len(m.last) > tailLines {
		m.last = m.last[len(m.last)-tailLines:]
	}
	if m.sink != nil {
		m.sink.Line(step, stream, text)
	}
}

func (m *logMapper) status(st *bkclient.SolveStatus) {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, v := range st.Vertexes {
		vi := m.vertices[v.Digest]
		if vi == nil {
			m.n++
			vi = &vertexInfo{num: m.n, name: v.Name, step: m.stepOf(v.Name)}
			m.vertices[v.Digest] = vi
		}
		if v.Started != nil && !vi.started {
			vi.started = true
			m.emit(vi.step, state.StreamStdout, fmt.Sprintf("#%d %s", vi.num, v.Name))
		}
		if vi.done {
			continue
		}
		switch {
		case v.Error != "" && isCacheImport(vi.name):
			vi.done = true
			m.emit(vi.step, state.StreamStdout, fmt.Sprintf("#%d %s", vi.num, cacheImportNote(v.Error)))
		case v.Error != "":
			vi.done = true
			if m.failed == "" {
				m.failed = vi.step
			}
			m.emit(vi.step, state.StreamStderr, fmt.Sprintf("#%d ERROR: %s", vi.num, v.Error))
		case v.Cached:
			vi.done = true
			m.emit(vi.step, state.StreamStdout, fmt.Sprintf("#%d CACHED", vi.num))
		case v.Completed != nil:
			vi.done = true
			d := time.Duration(0)
			if v.Started != nil {
				d = v.Completed.Sub(*v.Started)
			}
			m.emit(vi.step, state.StreamStdout, fmt.Sprintf("#%d DONE %.1fs", vi.num, d.Seconds()))
		}
	}
	for _, l := range st.Logs {
		vi := m.vertices[l.Vertex]
		step, num := "build", 0
		if vi != nil {
			step, num = vi.step, vi.num
		}
		stream := state.StreamStdout
		if l.Stream == 2 {
			stream = state.StreamStderr
		}
		data := append(m.partial[l.Vertex], l.Data...)
		for {
			i := bytes.IndexByte(data, '\n')
			if i < 0 {
				break
			}
			m.emit(step, stream, fmt.Sprintf("#%d %s", num, strings.TrimRight(string(data[:i]), "\r")))
			data = data[i+1:]
		}
		if len(data) > 8192 {
			m.emit(step, stream, fmt.Sprintf("#%d %s", num, string(data)))
			data = nil
		}
		m.partial[l.Vertex] = data
	}
	for _, w := range st.Warnings {
		step := "build"
		if vi := m.vertices[w.Vertex]; vi != nil {
			step = vi.step
		}
		m.emit(step, state.StreamStderr, "WARNING: "+string(w.Short))
	}
}

// flush emits the unterminated last line of every vertex: the last thing a
// build printed before it was killed is often the reason.
func (m *logMapper) flush() {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, d := range slices.Sorted(maps.Keys(m.partial)) {
		data := m.partial[d]
		if len(bytes.TrimSpace(data)) == 0 {
			continue
		}
		step, num := "build", 0
		if vi := m.vertices[d]; vi != nil {
			step, num = vi.step, vi.num
		}
		m.emit(step, state.StreamStdout, fmt.Sprintf("#%d %s", num, strings.TrimRight(string(data), "\r")))
	}
	clear(m.partial)
}

func (m *logMapper) currentStep() string {
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.current == "" {
		return "build"
	}
	return m.current
}

func (m *logMapper) tail() string {
	m.mu.Lock()
	defer m.mu.Unlock()
	return strings.Join(m.last, "\n")
}

func (m *logMapper) failedStep() string {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.failed
}

// NoCacheYet replaces BuildKit's "cache importer … not found" error while no
// cache/<service>:buildcache was pushed: on the first build of a service, and
// on every build of small servers, which don't export it (D187).
const NoCacheYet = "No build cache yet for this service in the registry. Steps this server built before are reused."

// isCacheImport is BuildKit's "importing cache manifest from <ref>" vertex.
// Its errors never fail the solve: a cache source that can't be loaded just
// has no records (llbsolver lazyCacheManager), so the build runs uncached.
func isCacheImport(name string) bool {
	return strings.HasPrefix(name, "importing cache manifest")
}

// cacheImportNote is the log line for a failed cache import: a plain note,
// never an "ERROR" line or the build's failed step.
func cacheImportNote(err string) string {
	if strings.Contains(err, "not found") {
		return NoCacheYet
	}
	reason := err
	if i := strings.LastIndex(err, "cache importer: "); i >= 0 {
		reason = err[i+len("cache importer: "):]
	}
	return "WARNING: Couldn't load the build cache, building without it (" + reason + ")"
}

var reStage = regexp.MustCompile(`^\[([A-Za-z0-9_.-]+)(?: [0-9]+/[0-9]+)?\]`)

// dockerfileStep groups Dockerfile vertices by stage ("[builder 3/5] RUN …").
func dockerfileStep(name string) string {
	if s := exportStep(name); s != "" {
		return s
	}
	if m := reStage.FindStringSubmatch(name); m != nil {
		switch m[1] {
		case "internal", "auth":
			return "setup"
		}
		if strings.Contains(m[1], "/") || m[1] == "" {
			return "build"
		}
		if _, err := fmt.Sscanf(m[1], "%d", new(int)); err == nil {
			return "build"
		}
		return m[1]
	}
	return "build"
}

func exportStep(name string) string {
	switch {
	case strings.HasPrefix(name, "importing cache"), strings.HasPrefix(name, "exporting cache"):
		return "cache"
	case strings.HasPrefix(name, "exporting"), strings.HasPrefix(name, "pushing"), strings.HasPrefix(name, "naming to"),
		strings.HasPrefix(name, "writing image"), strings.HasPrefix(name, "preparing layers"):
		return "push"
	case strings.HasPrefix(name, "resolve image config"), strings.HasPrefix(name, "[auth]"):
		return "setup"
	}
	return ""
}

func railpackStepper(names map[string]string) func(string) string {
	var mu sync.Mutex
	lastStep := "setup"
	return func(name string) string {
		mu.Lock()
		defer mu.Unlock()
		if s := exportStep(name); s != "" {
			return s
		}
		if s, ok := names[name]; ok {
			lastStep = s
			return s
		}
		if strings.HasPrefix(name, "[railpack]") || strings.HasPrefix(name, "load build definition") || strings.HasPrefix(name, "[internal]") {
			return "setup"
		}
		if strings.HasPrefix(name, "mise ") || strings.Contains(name, "mise install") {
			return "packages"
		}
		return lastStep
	}
}
