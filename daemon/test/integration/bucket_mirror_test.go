//go:build integration

package integration

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"net/netip"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/bucketmirror"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// A standby copy of a Bucket service (D160) against real versitygw servers
// in the dind daemon: the primary (posix on /tmp) and the standby (posix on
// its own volume, like the copy's workload). The dind has no mesh, so the
// copy's address check accepts the standby's container address in place
// of a mesh-published port (the policy floor itself is unit-tested).
// (a) a first pass copies everything, a multipart object included; (b)
// objects added, changed (also with the same size) and deleted on the
// primary reach the copy within one pass; (c) a mass deletion trips the
// guard and nothing is deleted; (d) failover: a new primary on the
// standby's volume serves the copy's objects and takes writes; (e) the old
// primary rejoins as the copy: a file it got after the last sync is copied
// to the new primary first, then the copy matches it again.

const mirrorID state.ServiceInstanceID = "sin_01J9Z8X7W6V5T4S3R2Q1P0N9N5"

type mirrorEnv struct {
	*transferEnv
	ctx context.Context
	m   *bucketmirror.Manager
}

func (me *mirrorEnv) bucketWorkload(wl state.WorkloadID) state.WorkloadSpec {
	return state.WorkloadSpec{ID: wl, Role: state.RoleServing, Buckets: &state.BucketsSpec{
		Port: 7070, AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Region: "us-east-1",
		Buckets: []state.BucketSpec{{Name: "uploads"}, {Name: "assets", Public: true}},
	}}
}

func (me *mirrorEnv) nodeState(primary state.WorkloadID, copyIP netip.Addr, reclaim bool) *state.NodeState {
	return &state.NodeState{
		ServerID:  me.serverID,
		Workloads: []state.WorkloadSpec{me.bucketWorkload(primary)},
		BucketMirrors: []state.BucketMirrorSpec{{ID: mirrorID, Workload: primary, Target: state.AddrPort(netip.AddrPortFrom(copyIP, 7070).String()),
			TargetServer: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MZ", Interval: "30s", Reclaim: reclaim}},
	}
}

// pass wakes the mirror and waits for a complete pass that started after
// now (lastSyncedAt is a complete pass's start).
func (me *mirrorEnv) pass(t *testing.T) state.BucketMirrorStatus {
	t.Helper()
	since := time.Now()
	me.m.Wake(mirrorID)
	deadline := time.Now().Add(5 * time.Minute)
	for time.Now().Before(deadline) {
		if st := me.m.Status(); len(st) == 1 && st[0].State != state.BucketMirrorSyncing && st[0].LastSyncedAt != nil && st[0].LastSyncedAt.After(since) {
			return st[0]
		}
		time.Sleep(200 * time.Millisecond)
	}
	t.Fatalf("no pass: %+v", me.m.Status())
	return state.BucketMirrorStatus{}
}

func (me *mirrorEnv) standby(t *testing.T, volume string) (state.WorkloadID, netip.Addr, string) {
	t.Helper()
	wl := state.WorkloadID(randomID("wl"))
	id := me.runMounted(me.ctx, t, wl, s3Image, map[string]secret.Secret{"ROOT_ACCESS_KEY": ocRootKey, "ROOT_SECRET_KEY": ocRootSecret}, []string{"posix", "/data"},
		[]mount.Mount{{Type: mount.TypeVolume, Source: volume, Target: "/data"}})
	me.images[wl] = s3Image
	ip := netip.MustParseAddr(me.ip(me.ctx, t, id))
	c := adminClient(t, ip, ocRootKey, ocRootSecret)
	deadline := time.Now().Add(time.Minute)
	for {
		if _, err := c.ListObjects(me.ctx, "none", "", "", 1); err == nil || s3.IsNotFound(err) {
			return wl, ip, id
		}
		if time.Now().After(deadline) {
			t.Fatal("the standby versitygw did not start")
		}
		time.Sleep(time.Second)
	}
}

func keys(ctx context.Context, t *testing.T, c *s3.Client, bucket string) []string {
	t.Helper()
	var out []string
	token := ""
	for {
		p, err := c.ListObjects(ctx, bucket, "", token, 1000)
		if err != nil {
			t.Fatal(err)
		}
		for _, o := range p.Objects {
			out = append(out, o.Key)
		}
		if p.Next == "" {
			slices.Sort(out)
			return out
		}
		token = p.Next
	}
}

func body(ctx context.Context, t *testing.T, c *s3.Client, bucket, key string) string {
	t.Helper()
	r, _, err := c.GetObject(ctx, bucket, key)
	if err != nil {
		t.Fatalf("get %s: %v", key, err)
	}
	defer func() { _ = r.Close() }()
	b, _ := io.ReadAll(r)
	return string(b)
}

func put(ctx context.Context, t *testing.T, c *s3.Client, bucket, key, text string) {
	t.Helper()
	if _, err := c.PutObject(ctx, bucket, key, strings.NewReader(text), int64(len(text)), s3.Info{ContentType: "text/plain"}); err != nil {
		t.Fatalf("put %s: %v", key, err)
	}
}

func TestBucketMirror(t *testing.T) {
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	t.Cleanup(cancel)
	me := &mirrorEnv{transferEnv: te, ctx: ctx}
	primaryWL, primaryIP := te.versitygw(ctx, t, ocRootKey, ocRootSecret)
	_, volume := te.serviceVolume(ctx, t)
	_, standbyIP, standbyID := me.standby(t, volume)
	primary := adminClient(t, primaryIP, ocRootKey, ocRootSecret)
	standby := adminClient(t, standbyIP, ocRootKey, ocRootSecret)

	allowed := map[netip.Addr]bool{standbyIP: true, primaryIP: true}
	me.m = bucketmirror.New(bucketmirror.Options{
		Runtime: te.eng,
		WorkloadEnv: func(id state.WorkloadID) (map[string]secret.Secret, error) {
			if env, ok := te.envs[id]; ok {
				return env, nil
			}
			return nil, fmt.Errorf("unknown workload %s", id)
		},
		AllowTarget: func(a state.AddrPort) (netip.AddrPort, error) {
			ap, err := a.Parse()
			if err != nil || !allowed[ap.Addr()] {
				return netip.AddrPort{}, fmt.Errorf("%s is not a copy of this test", a)
			}
			return ap, nil
		},
	})
	t.Cleanup(func() { me.m.Stop(context.Background()) })

	for _, b := range []string{"uploads", "assets"} {
		if err := primary.CreateBucket(ctx, b, ""); err != nil {
			t.Fatal(err)
		}
	}
	for i := range 60 {
		put(ctx, t, primary, "uploads", fmt.Sprintf("u/%03d.txt", i), fmt.Sprintf("file %d %s", i, strings.Repeat("x", i)))
	}
	put(ctx, t, primary, "assets", "logo.svg", "<svg/>")
	big := bytes.Repeat([]byte("launchroom-mirror "), (70<<20)/18+1)
	if _, err := primary.PutObject(ctx, "uploads", "big.bin", bytes.NewReader(big), int64(len(big)), s3.Info{ContentType: "application/octet-stream", Meta: map[string]string{"owner": "ada"}}); err != nil {
		t.Fatal(err)
	}

	// (a) The first pass copies everything; the copy's buckets appear.
	me.m.Sync(ctx, me.nodeState(primaryWL, standbyIP, false))
	st := me.pass(t)
	if st.State != state.BucketMirrorIdle || st.LastSyncedAt == nil || st.Objects != 62 || st.ObjectsBehind != 0 {
		t.Fatalf("first pass %+v", st)
	}
	if got, want := keys(ctx, t, standby, "uploads"), keys(ctx, t, primary, "uploads"); !slices.Equal(got, want) {
		t.Fatalf("copy %d keys, primary %d", len(got), len(want))
	}
	if in, err := standby.HeadObject(ctx, "uploads", "big.bin"); err != nil || in.Size != int64(len(big)) || in.Meta["owner"] != "ada" {
		t.Fatalf("big.bin on the copy %+v %v", in, err)
	}
	firstSync := *st.LastSyncedAt

	// (b) Added, changed and deleted: one pass mirrors all of it.
	put(ctx, t, primary, "uploads", "u/new-1.txt", "new one")
	put(ctx, t, primary, "uploads", "u/new-2.txt", "new two")
	put(ctx, t, primary, "uploads", "u/003.txt", "changed and longer")
	put(ctx, t, primary, "uploads", "u/004.txt", "file 4 yyyy") // same size, other content
	for _, k := range []string{"u/005.txt", "u/006.txt"} {
		if err := primary.DeleteObject(ctx, "uploads", k); err != nil {
			t.Fatal(err)
		}
	}
	st = me.pass(t)
	if st.State != state.BucketMirrorIdle || !st.LastSyncedAt.After(firstSync) || st.Guard || st.PendingDeletes != 0 {
		t.Fatalf("second pass %+v", st)
	}
	if got, want := keys(ctx, t, standby, "uploads"), keys(ctx, t, primary, "uploads"); !slices.Equal(got, want) {
		t.Fatalf("after changes: copy %v, primary %v", got, want)
	}
	if got := body(ctx, t, standby, "uploads", "u/004.txt"); got != "file 4 yyyy" {
		t.Fatalf("u/004.txt on the copy %q", got)
	}

	// A pass with nothing to do moves nothing (the multipart copy's ETag
	// is explained after one check).
	st = me.pass(t)
	if st.ObjectsBehind != 0 || st.PendingDeletes != 0 {
		t.Fatalf("idle pass %+v", st)
	}

	// (c) A mass deletion trips the guard: nothing goes on the copy.
	before := keys(ctx, t, standby, "uploads")
	for i := 10; i < 50; i++ {
		if err := primary.DeleteObject(ctx, "uploads", fmt.Sprintf("u/%03d.txt", i)); err != nil {
			t.Fatal(err)
		}
	}
	st = me.pass(t)
	if !st.Guard || st.PendingDeletes != 40 {
		t.Fatalf("guard pass %+v", st)
	}
	if got := keys(ctx, t, standby, "uploads"); !slices.Equal(got, before) {
		t.Fatalf("the guard let %d deletions through", len(before)-len(got))
	}
	if err := (&state.Report{BucketMirrors: []state.BucketMirrorStatus{st}}).Validate(); err != nil && strings.Contains(err.Error(), "bucketMirrors") {
		t.Fatalf("status doesn't validate: %v", err)
	}

	// The primary gets a file after the last pass; then its server goes away.
	put(ctx, t, primary, "uploads", "late.txt", "written just before the outage")

	// (d) Failover: the standby's workload stops, a new primary starts on
	// its volume (the dashboard moved the volume and the placement) and
	// serves the copy's objects.
	me.m.Sync(ctx, nil)
	te.remove(ctx, t, standbyID)
	newWL, newIP, _ := me.standby(t, volume)
	allowed[newIP] = true
	promoted := adminClient(t, newIP, ocRootKey, ocRootSecret)
	if got := keys(ctx, t, promoted, "uploads"); !slices.Equal(got, before) {
		t.Fatalf("the promoted copy serves %d keys, want %d", len(got), len(before))
	}
	if got := body(ctx, t, promoted, "uploads", "u/003.txt"); got != "changed and longer" {
		t.Fatalf("u/003.txt %q", got)
	}
	put(ctx, t, promoted, "uploads", "after-failover.txt", "written to the new primary")

	// (e) The old primary rejoins as the copy: late.txt is copied over first,
	// then the copy matches the new primary (the 40 files the guard kept
	// come back to it, nothing on the new primary is lost).
	me.m.Sync(ctx, me.nodeState(newWL, primaryIP, true))
	st = me.pass(t)
	if st.State != state.BucketMirrorIdle || st.ReclaimedAt == nil || st.Reclaimed != 1 {
		t.Fatalf("rejoin pass %+v", st)
	}
	if got := body(ctx, t, promoted, "uploads", "late.txt"); got != "written just before the outage" {
		t.Fatalf("late.txt on the new primary %q", got)
	}
	if got, want := keys(ctx, t, primary, "uploads"), keys(ctx, t, promoted, "uploads"); !slices.Equal(got, want) {
		t.Fatalf("old primary %d keys, new primary %d", len(got), len(want))
	}
	if got := body(ctx, t, primary, "assets", "logo.svg"); got != "<svg/>" {
		t.Fatalf("logo.svg %q", got)
	}
}
