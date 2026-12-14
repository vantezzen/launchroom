package reconcile

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"slices"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Meilisearch services (D161): a workload with WorkloadSpec.meilisearch gets
// launchroom's API keys once its container runs (and its probe passed), and
// again after every start (a restored dump may not hold them): a key with
// each uid is created when missing and recreated when its access differs.
// Meilisearch derives the key's value from the master key and the uid, so
// the values the dashboard handed the apps work as soon as the key exists.
// Through the keys API on the container's own address, with the master key
// from the workload's own sealed env; other keys are never touched. Off the
// pass, retried with backoff; a failure that holds is the workload issue
// "search_keys".

const (
	meiliSetupTimeout = time.Minute
	meiliRetryFirst   = 10 * time.Second
	meiliRetryMax     = 10 * time.Minute
	meiliIssueAfter   = time.Minute
)

// MeilisearchSetup makes sure a Meilisearch service's keys exist at ap.
type MeilisearchSetup func(ctx context.Context, ap netip.AddrPort, spec *state.MeilisearchSpec, master secret.Secret) error

// SetupMeilisearch is the default MeilisearchSetup.
func SetupMeilisearch(ctx context.Context, ap netip.AddrPort, spec *state.MeilisearchSpec, master secret.Secret) error {
	c := meiliClient{base: "http://" + ap.String(), master: master, http: &http.Client{Transport: workloadOnly(ap), Timeout: 30 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}}
	for _, k := range spec.Keys {
		if err := c.ensure(ctx, k); err != nil {
			return fmt.Errorf("key %s: %w", k.Access, err)
		}
	}
	return nil
}

// workloadOnly dials only the workload's own address, never a proxy.
func workloadOnly(ap netip.AddrPort) *http.Transport {
	want := ap.String()
	d := net.Dialer{Timeout: 10 * time.Second}
	return &http.Transport{
		Proxy: nil,
		DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
			if addr != want {
				return nil, errors.New("refusing an address other than the workload's own")
			}
			return d.DialContext(ctx, "tcp", want)
		},
		DisableCompression: true,
	}
}

type meiliClient struct {
	base   string
	master secret.Secret
	http   *http.Client
}

type meiliKey struct {
	UID         string   `json:"uid"`
	Name        string   `json:"name,omitempty"`
	Description string   `json:"description,omitempty"`
	Actions     []string `json:"actions"`
	Indexes     []string `json:"indexes"`
	ExpiresAt   *string  `json:"expiresAt"`
}

func (c meiliClient) do(ctx context.Context, method, path string, body any) (int, []byte, error) {
	var rd io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return 0, nil, err
		}
		rd = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.base+path, rd)
	if err != nil {
		return 0, nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.master.Reveal())
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	res, err := c.http.Do(req)
	if err != nil {
		return 0, nil, errors.New("meilisearch did not answer") // the error may carry the URL only, but stay terse
	}
	defer func() { _ = res.Body.Close() }()
	out, err := io.ReadAll(io.LimitReader(res.Body, 64<<10))
	return res.StatusCode, out, err
}

// meiliError is the message of a Meilisearch error answer (never a key).
func meiliError(status int, body []byte) error {
	var e struct {
		Code string `json:"code"`
	}
	_ = json.Unmarshal(body, &e)
	if e.Code != "" {
		return fmt.Errorf("meilisearch answered %d (%s)", status, e.Code)
	}
	return fmt.Errorf("meilisearch answered %d", status)
}

func (c meiliClient) ensure(ctx context.Context, k state.MeilisearchKey) error {
	want := meiliKey{
		UID: string(k.UID), Name: "launchroom " + string(k.Access), Actions: k.Access.Actions(), Indexes: []string{"*"},
		Description: "Managed by launchroom. The value comes from the master key; don't delete it.",
	}
	status, body, err := c.do(ctx, http.MethodGet, "/keys/"+string(k.UID), nil)
	if err != nil {
		return err
	}
	switch status {
	case http.StatusOK:
		var have meiliKey
		if err := json.Unmarshal(body, &have); err != nil {
			return fmt.Errorf("reading the key: %w", err)
		}
		if slices.Equal(have.Actions, want.Actions) && slices.Equal(have.Indexes, want.Indexes) && have.ExpiresAt == nil {
			return nil
		}
		// Actions, indexes and expiry can't be changed: the key is replaced
		// under the same uid (so with the same value).
		if status, body, err = c.do(ctx, http.MethodDelete, "/keys/"+string(k.UID), nil); err != nil {
			return err
		} else if status != http.StatusNoContent && status != http.StatusNotFound {
			return meiliError(status, body)
		}
	case http.StatusNotFound:
	default:
		return meiliError(status, body)
	}
	status, body, err = c.do(ctx, http.MethodPost, "/keys", want)
	if err != nil {
		return err
	}
	if status != http.StatusCreated {
		return meiliError(status, body)
	}
	return nil
}

type meiliFailure struct {
	key      string
	since    time.Time
	next     time.Time
	attempts int
}

// meiliBook is the Meilisearch keys step's state (its own lock: the
// goroutines never take r.mu).
type meiliBook struct {
	mu       sync.Mutex
	done     map[state.WorkloadID]string
	inflight map[state.WorkloadID]bool
	failing  map[state.WorkloadID]meiliFailure
}

func (b *meiliBook) init() {
	if b.done == nil {
		b.done, b.inflight, b.failing = map[state.WorkloadID]string{}, map[state.WorkloadID]bool{}, map[state.WorkloadID]meiliFailure{}
	}
}

// meiliKeyOf identifies one container start and spec: a restart (after a
// restore, launchroomd starts the same container again) runs the step again.
func meiliKeyOf(container string, started time.Time, s *state.MeilisearchSpec) string {
	h := sha256.New()
	_, _ = fmt.Fprintf(h, "%s|%d|%d|%s", container, started.UnixNano(), s.Port, s.MasterKeyEnv)
	for _, k := range s.Keys {
		h.Write([]byte("|" + string(k.UID) + ":" + string(k.Access)))
	}
	return hex.EncodeToString(h.Sum(nil))
}

type meiliJob struct {
	spec *state.WorkloadSpec
	ap   netip.AddrPort
	key  string
}

// meilisearch starts the step for the workloads that need it (after a refresh).
func (r *Reconciler) meilisearch(ctx context.Context, ns *state.NodeState) {
	if r.o.OpenEnv == nil {
		return
	}
	setup := r.o.MeilisearchSetup
	if setup == nil {
		setup = SetupMeilisearch
	}
	now := r.o.Now()
	var jobs []meiliJob
	r.mu.Lock()
	want := map[state.WorkloadID]bool{}
	for i := range ns.Workloads {
		s := &ns.Workloads[i]
		if s.Meilisearch == nil || s.Role != state.RoleServing {
			continue
		}
		want[s.ID] = true
		o, ok := r.observed[s.ID]
		if !ok || !o.c.Running() || o.c.Restarting() || !o.ip.IsValid() || !r.readyLocked(s, o) {
			continue
		}
		jobs = append(jobs, meiliJob{spec: s, ap: netip.AddrPortFrom(o.ip, uint16(s.Meilisearch.Port)), key: meiliKeyOf(o.c.ID, o.c.StartedAt, s.Meilisearch)}) //nolint:gosec // validated 1-65535
	}
	r.mu.Unlock()

	b := &r.meiliBook
	b.mu.Lock()
	b.init()
	for id := range b.done {
		if !want[id] {
			delete(b.done, id)
		}
	}
	for id := range b.failing {
		if !want[id] {
			delete(b.failing, id)
		}
	}
	var start []meiliJob
	for _, j := range jobs {
		id := j.spec.ID
		if b.done[id] == j.key || b.inflight[id] {
			continue
		}
		if f, ok := b.failing[id]; ok && f.key == j.key && now.Before(f.next) {
			continue
		}
		b.inflight[id] = true
		start = append(start, j)
	}
	b.mu.Unlock()

	for _, j := range start {
		env, err := r.o.OpenEnv(j.spec)
		var master secret.Secret
		if err == nil {
			if master = env[string(j.spec.Meilisearch.MasterKeyEnv)]; master.IsZero() {
				err = fmt.Errorf("the workload has no %s", j.spec.Meilisearch.MasterKeyEnv)
			}
		}
		go func(j meiliJob) {
			if err == nil {
				sctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), meiliSetupTimeout)
				err = setup(sctx, j.ap, j.spec.Meilisearch, master)
				cancel()
			}
			r.meiliDone(j, err)
		}(j)
	}
}

func (r *Reconciler) meiliDone(j meiliJob, err error) {
	now := r.o.Now()
	b := &r.meiliBook
	b.mu.Lock()
	id := j.spec.ID
	delete(b.inflight, id)
	_, wasFailing := b.failing[id]
	reported := false
	if err == nil {
		b.done[id] = j.key
		if f, ok := b.failing[id]; ok {
			reported = now.Sub(f.since) >= meiliIssueAfter
		}
		delete(b.failing, id)
	} else {
		f := b.failing[id]
		if f.key != j.key {
			f = meiliFailure{key: j.key, since: now}
		}
		f.attempts++
		f.next = now.Add(min(meiliRetryFirst<<min(f.attempts-1, 10), meiliRetryMax))
		b.failing[id] = f
		reported = now.Sub(f.since) >= meiliIssueAfter
	}
	b.mu.Unlock()
	if err != nil {
		r.o.Log.Warn("meilisearch: setting up the API keys failed; trying again", "workload", id, "err", err)
	} else if wasFailing {
		r.o.Log.Info("meilisearch: API keys set up", "workload", id)
	}
	if reported {
		r.o.OnProgress()
	}
}

// meiliIssue is the workload's "search_keys" issue while a failure holds.
func (r *Reconciler) meiliIssue(id state.WorkloadID, now time.Time) *state.WorkloadIssue {
	b := &r.meiliBook
	b.mu.Lock()
	defer b.mu.Unlock()
	f, ok := b.failing[id]
	if !ok || now.Sub(f.since) < meiliIssueAfter {
		return nil
	}
	return &state.WorkloadIssue{Kind: state.IssueSearchKeys, Since: f.since.UTC()}
}
