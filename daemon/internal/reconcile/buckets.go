package reconcile

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"net/netip"
	"strconv"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Bucket services (D144): a workload with WorkloadSpec.buckets gets its
// buckets once its container runs (and its probe passed): created when
// missing, public ones with the fixed read-only policy, private ones without
// a policy. Through the S3 API on the container's own address, with the
// keys from the workload's own sealed env; never deleting a bucket or an
// object. Done once per container and spec, off the pass, retried with
// backoff; a failure that holds is the workload issue "bucket_setup".

const (
	bucketSetupTimeout = 2 * time.Minute
	bucketRetryFirst   = 15 * time.Second
	bucketRetryMax     = 10 * time.Minute
	// bucketIssueAfter: failures are reported once they held this long
	// (versitygw may refuse while it starts).
	bucketIssueAfter = time.Minute
)

// BucketSetup creates a Bucket service's buckets on the S3 API at ap.
type BucketSetup func(ctx context.Context, ap netip.AddrPort, spec *state.BucketsSpec, access, secretKey secret.Secret) error

// SetupBuckets is the default BucketSetup.
func SetupBuckets(ctx context.Context, ap netip.AddrPort, spec *state.BucketsSpec, access, secretKey secret.Secret) error {
	c, err := s3.New(s3.Config{Endpoint: "http://" + ap.String(), Region: string(spec.Region), PathStyle: true, Access: access, Secret: secretKey, Transport: s3.WorkloadTransport(ap)})
	if err != nil {
		return err
	}
	for _, b := range spec.Buckets {
		name := string(b.Name)
		if err := c.HeadBucket(ctx, name); err != nil {
			if !s3.IsNotFound(err) {
				return fmt.Errorf("bucket %s: %w", name, err)
			}
			if err := c.CreateBucket(ctx, name, string(spec.Region)); err != nil {
				return fmt.Errorf("creating bucket %s: %w", name, err)
			}
		}
		if b.Public {
			if err := c.PutBucketPolicy(ctx, name, s3.PublicReadPolicy(name)); err != nil {
				return fmt.Errorf("making bucket %s public: %w", name, err)
			}
		} else if err := c.DeleteBucketPolicy(ctx, name); err != nil {
			return fmt.Errorf("making bucket %s private: %w", name, err)
		}
	}
	return nil
}

type bucketFailure struct {
	key      string
	since    time.Time
	next     time.Time
	attempts int
}

// bucketBook is the Bucket service step's state (its own lock: the
// goroutines never take r.mu).
type bucketBook struct {
	mu       sync.Mutex
	done     map[state.WorkloadID]string
	inflight map[state.WorkloadID]bool
	failing  map[state.WorkloadID]bucketFailure
}

func (b *bucketBook) init() {
	if b.done == nil {
		b.done, b.inflight, b.failing = map[state.WorkloadID]string{}, map[state.WorkloadID]bool{}, map[state.WorkloadID]bucketFailure{}
	}
}

// bucketKey identifies one container and spec: a new container or another
// bucket list runs the step again.
func bucketKey(container string, s *state.BucketsSpec) string {
	h := sha256.New()
	_, _ = fmt.Fprintf(h, "%s|%d|%s|%s|%s", container, s.Port, s.AccessKeyEnv, s.SecretKeyEnv, s.Region)
	for _, b := range s.Buckets {
		h.Write([]byte("|" + string(b.Name) + ":" + strconv.FormatBool(b.Public)))
	}
	return hex.EncodeToString(h.Sum(nil))
}

type bucketJob struct {
	spec *state.WorkloadSpec
	ap   netip.AddrPort
	key  string
}

// buckets starts the step for the workloads that need it (after a refresh).
func (r *Reconciler) buckets(ctx context.Context, ns *state.NodeState) {
	if r.o.OpenEnv == nil {
		return
	}
	setup := r.o.BucketSetup
	if setup == nil {
		setup = SetupBuckets
	}
	now := r.o.Now()
	var jobs []bucketJob
	r.mu.Lock()
	want := map[state.WorkloadID]bool{}
	for i := range ns.Workloads {
		s := &ns.Workloads[i]
		if s.Buckets == nil || s.Role != state.RoleServing {
			continue
		}
		want[s.ID] = true
		o, ok := r.observed[s.ID]
		if !ok || !o.c.Running() || o.c.Restarting() || !o.ip.IsValid() || !r.readyLocked(s, o) {
			continue
		}
		jobs = append(jobs, bucketJob{spec: s, ap: netip.AddrPortFrom(o.ip, uint16(s.Buckets.Port)), key: bucketKey(o.c.ID, s.Buckets)}) //nolint:gosec // validated 1-65535
	}
	r.mu.Unlock()

	b := &r.bucketBook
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
	var start []bucketJob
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
		var access, secretKey secret.Secret
		if err == nil {
			access, secretKey = env[string(j.spec.Buckets.AccessKeyEnv)], env[string(j.spec.Buckets.SecretKeyEnv)]
			if access.IsZero() || secretKey.IsZero() {
				err = fmt.Errorf("the workload has no %s or %s", j.spec.Buckets.AccessKeyEnv, j.spec.Buckets.SecretKeyEnv)
			}
		}
		go func(j bucketJob) {
			if err == nil {
				sctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), bucketSetupTimeout)
				err = setup(sctx, j.ap, j.spec.Buckets, access, secretKey)
				cancel()
			}
			r.bucketDone(j, err)
		}(j)
	}
}

func (r *Reconciler) bucketDone(j bucketJob, err error) {
	now := r.o.Now()
	b := &r.bucketBook
	b.mu.Lock()
	id := j.spec.ID
	delete(b.inflight, id)
	_, wasFailing := b.failing[id]
	reported := false
	if err == nil {
		b.done[id] = j.key
		if f, ok := b.failing[id]; ok {
			reported = now.Sub(f.since) >= bucketIssueAfter
		}
		delete(b.failing, id)
	} else {
		f := b.failing[id]
		if f.key != j.key {
			f = bucketFailure{key: j.key, since: now}
		}
		f.attempts++
		delay := min(bucketRetryFirst<<min(f.attempts-1, 10), bucketRetryMax)
		f.next = now.Add(delay)
		b.failing[id] = f
		reported = now.Sub(f.since) >= bucketIssueAfter
	}
	b.mu.Unlock()
	if err != nil {
		r.o.Log.Warn("bucket service: setting up the buckets failed; trying again", "workload", id, "err", err)
	} else if wasFailing {
		r.o.Log.Info("bucket service: buckets set up", "workload", id)
	}
	if reported {
		r.o.OnProgress()
	}
}

// bucketIssue is the workload's "bucket_setup" issue while a failure holds.
func (r *Reconciler) bucketIssue(id state.WorkloadID, now time.Time) *state.WorkloadIssue {
	b := &r.bucketBook
	b.mu.Lock()
	defer b.mu.Unlock()
	f, ok := b.failing[id]
	if !ok || now.Sub(f.since) < bucketIssueAfter {
		return nil
	}
	return &state.WorkloadIssue{Kind: state.IssueBucketSetup, Since: f.since.UTC()}
}
