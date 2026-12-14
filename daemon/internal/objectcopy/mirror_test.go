package objectcopy

import (
	"bytes"
	"context"
	"fmt"
	"net/http"
	"net/http/httptest"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/s3/s3test"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

func TestDeletesAllowed(t *testing.T) {
	cases := []struct {
		n, total, approved int64
		want               bool
	}{
		{0, 0, 0, true},
		{1, 2, 0, true},        // small numbers always pass
		{10, 10, 0, true},      // the floor
		{11, 110, 0, true},     // exactly a tenth
		{11, 109, 0, false},    // more than a tenth
		{500, 1000, 0, false},  // a mass deletion
		{500, 1000, 500, true}, // confirmed
		{501, 1000, 500, false},
		{1000, 1000, 0, false}, // everything
	}
	for _, c := range cases {
		if got := DeletesAllowed(c.n, c.total, c.approved); got != c.want {
			t.Errorf("DeletesAllowed(%d, %d, %d) = %v", c.n, c.total, c.approved, got)
		}
	}
}

func TestDiffBucket(t *testing.T) {
	primary := []s3.Object{
		{Key: "same", Size: 3, ETag: "a"},
		{Key: "new", Size: 4, ETag: "b"},
		{Key: "resized", Size: 5, ETag: "c"},
		{Key: "multipart", Size: 9, ETag: "d-2"},
		{Key: "indexed", Size: 9, ETag: "e-3"},
		{Key: "changed", Size: 2, ETag: "f2"},
	}
	copyList := []s3.Object{
		{Key: "same", Size: 3, ETag: "a"},
		{Key: "resized", Size: 6, ETag: "c"},
		{Key: "multipart", Size: 9, ETag: "x"},
		{Key: "indexed", Size: 9, ETag: "y"},
		{Key: "changed", Size: 2, ETag: "f1"},
		{Key: "gone-2", Size: 1, ETag: "g"},
		{Key: "gone-1", Size: 1, ETag: "h"},
	}
	idx := MirrorIndex{indexKey("b", "indexed"): {Source: "e-3", Copy: "y"}, indexKey("b", "stale"): {Source: "1", Copy: "2"}}
	keep := MirrorIndex{}
	d := diffBucket("b", primary, copyList, idx, keep)
	keys := func(objs []s3.Object) []string {
		var out []string
		for _, o := range objs {
			out = append(out, o.Key)
		}
		return out
	}
	if got := keys(d.copy); !slices.Equal(got, []string{"new", "resized"}) {
		t.Fatalf("copy %v", got)
	}
	if got := keys(d.verify); !slices.Equal(got, []string{"multipart", "changed"}) {
		t.Fatalf("verify %v", got)
	}
	if !slices.Equal(d.deletes, []string{"gone-1", "gone-2"}) || d.inSync != 2 {
		t.Fatalf("deletes %v in sync %d", d.deletes, d.inSync)
	}
	if len(keep) != 1 || keep[indexKey("b", "indexed")].Copy != "y" {
		t.Fatalf("index kept %v", keep)
	}
	if got := keys(onlyOn(copyList, primary)); !slices.Equal(got, []string{"gone-2", "gone-1"}) {
		t.Fatalf("only on the copy %v", got)
	}
}

type mirrorRig struct {
	primary, copy *s3test.Server
	in            MirrorInput
	m             *Mirror
}

func newMirrorRig(t *testing.T) *mirrorRig {
	t.Helper()
	r := &mirrorRig{primary: s3test.New("ROOTKEY"), copy: s3test.New("ROOTKEY")}
	hp, hc := httptest.NewServer(r.primary), httptest.NewServer(r.copy)
	t.Cleanup(hp.Close)
	t.Cleanup(hc.Close)
	client := func(url string) *s3.Client {
		c, err := s3.New(s3.Config{Endpoint: url, PathStyle: true, Access: secret.Secret("ROOTKEY"), Secret: secret.Secret("root-secret"), Transport: http.DefaultTransport})
		if err != nil {
			t.Fatal(err)
		}
		return c
	}
	r.primary.CreateBucket("uploads")
	r.primary.CreateBucket("assets")
	r.in = MirrorInput{Primary: client(hp.URL), Copy: client(hc.URL), Buckets: []string{"assets", "uploads"}}
	r.m = NewMirror(Options{PartSize: 1 << 20, RetryDelay: time.Millisecond})
	return r
}

func (r *mirrorRig) pass(t *testing.T, idx MirrorIndex) (MirrorResult, MirrorIndex) {
	t.Helper()
	res, keep, err := r.m.Pass(context.Background(), r.in, idx)
	if err != nil {
		t.Fatal(err)
	}
	return res, keep
}

func TestMirrorPass(t *testing.T) {
	r := newMirrorRig(t)
	for i := range 30 {
		r.primary.Put("uploads", fmt.Sprintf("u/%02d.txt", i), []byte(strings.Repeat("x", i+1)), http.Header{"Content-Type": {"text/plain"}})
	}
	big := bytes.Repeat([]byte("big "), (3<<20)/4)
	r.primary.Put("assets", "big.bin", big, http.Header{"X-Amz-Meta-Owner": {"ada"}})

	// First pass: the buckets appear on the copy and everything is copied.
	res, idx := r.pass(t, nil)
	if res.Objects != 31 || res.Copied != 31 || res.ObjectsBehind != 0 || res.Deleted != 0 || !res.Complete() || !r.copy.HasBucket("uploads") {
		t.Fatalf("first pass %+v", res)
	}
	if o, ok := r.copy.Get("assets", "big.bin"); !ok || !bytes.Equal(o.Body, big) || o.Header.Get("X-Amz-Meta-Owner") != "ada" || o.Header.Get("X-Amz-Meta-"+MetaSourceETag) == "" {
		t.Fatalf("big.bin on the copy %+v", o)
	}

	// Second pass: nothing to do. The multipart copy of big.bin is checked
	// once with a HEAD, then the index explains its ETag.
	heads := r.copy.Requests[http.MethodHead]
	res, idx = r.pass(t, idx)
	if res.Copied != 0 || res.Deleted != 0 || len(idx) != 1 {
		t.Fatalf("second pass %+v index %v", res, idx)
	}
	res, idx = r.pass(t, idx)
	if res.Copied != 0 || r.copy.Requests[http.MethodHead]-heads != 1+2+2 { // one verify, two HeadBuckets per pass
		t.Fatalf("third pass %+v heads %d", res, r.copy.Requests[http.MethodHead]-heads)
	}

	// Added, changed and deleted on the primary: all mirrored in one pass.
	r.primary.Put("uploads", "u/new.txt", []byte("new"), nil)
	r.primary.Put("uploads", "u/03.txt", []byte("changed!"), nil)
	r.primary.Put("uploads", "u/04.txt", []byte("chang"), nil) // same size, other ETag
	r.primary.Delete("uploads", "u/05.txt")
	r.primary.Delete("uploads", "u/06.txt")
	res, idx = r.pass(t, idx)
	if res.Copied != 3 || res.Deleted != 2 || res.PendingDeletes != 0 || res.Guard {
		t.Fatalf("mirrored pass %+v", res)
	}
	if o, _ := r.copy.Get("uploads", "u/04.txt"); string(o.Body) != "chang" {
		t.Fatalf("u/04.txt %q", o.Body)
	}
	if _, ok := r.copy.Get("uploads", "u/05.txt"); ok {
		t.Fatal("u/05.txt is still on the copy")
	}

	// A mass deletion trips the guard: nothing is deleted, new files still copy.
	for i := 7; i < 30; i++ {
		r.primary.Delete("uploads", fmt.Sprintf("u/%02d.txt", i))
	}
	r.primary.Put("uploads", "u/after.txt", []byte("after"), nil)
	res, idx = r.pass(t, idx)
	if !res.Guard || res.PendingDeletes != 23 || res.Deleted != 0 || res.Copied != 1 {
		t.Fatalf("guard pass %+v", res)
	}
	if n := len(r.copy.Keys("uploads")); n != 30 {
		t.Fatalf("%d objects left on the copy", n)
	}
	// Confirmed: the next pass deletes them.
	r.in.ApprovedDeletes = 23
	res, _ = r.pass(t, idx)
	if res.Guard || res.Deleted != 23 || res.PendingDeletes != 0 {
		t.Fatalf("approved pass %+v", res)
	}
	if !slices.Equal(r.copy.Keys("uploads"), r.primary.Keys("uploads")) {
		t.Fatalf("copy %v primary %v", r.copy.Keys("uploads"), r.primary.Keys("uploads"))
	}
}

func TestMirrorReclaimAndFailures(t *testing.T) {
	r := newMirrorRig(t)
	// After a failover the old primary rejoins as the copy holding a file
	// the new primary never got, and an older version of another.
	r.primary.Put("uploads", "both.txt", []byte("new version"), nil)
	r.copy.Put("uploads", "both.txt", []byte("old"), nil)
	r.copy.Put("uploads", "late.txt", []byte("written just before the outage"), nil)
	r.copy.CreateBucket("assets")
	r.in.Reclaim = true
	res, _ := r.pass(t, nil)
	if res.Reclaimed != 1 || res.Deleted != 0 || res.Copied != 1 {
		t.Fatalf("reclaim pass %+v", res)
	}
	if o, ok := r.primary.Get("uploads", "late.txt"); !ok || string(o.Body) != "written just before the outage" {
		t.Fatal("late.txt wasn't copied back")
	}
	if o, _ := r.primary.Get("uploads", "both.txt"); string(o.Body) != "new version" {
		t.Fatalf("the primary's version was overwritten: %q", o.Body)
	}
	if o, _ := r.copy.Get("uploads", "both.txt"); string(o.Body) != "new version" {
		t.Fatalf("the copy kept %q", o.Body)
	}

	// An object that keeps failing stays behind; the pass isn't complete.
	r.in.Reclaim = false
	r.primary.Put("uploads", "flaky.txt", []byte("flaky"), nil)
	r.primary.FailGets["flaky.txt"] = 100
	res, _ = r.pass(t, nil)
	if res.Complete() || res.Failed != 1 || res.ObjectsBehind != 1 || !strings.Contains(res.FirstFailure, "flaky.txt") {
		t.Fatalf("failing pass %+v", res)
	}
	r.primary.FailGets["flaky.txt"] = 0
	if res, _ = r.pass(t, nil); !res.Complete() || res.Copied != 1 || res.ObjectsBehind != 0 {
		t.Fatalf("resumed pass %+v", res)
	}
}

func TestLimiter(t *testing.T) {
	now := time.Unix(0, 0)
	clock := func() time.Time { return now }
	l := NewLimiter(1000, clock)
	if NewLimiter(0, clock) != nil {
		t.Fatal("0 must be unlimited")
	}
	ctx := context.Background()
	if err := l.wait(ctx, 1000); err != nil {
		t.Fatal(err)
	}
	// The bucket is empty: the next read waits until the clock moves.
	done := make(chan struct{})
	go func() { _ = l.wait(ctx, 500); close(done) }()
	select {
	case <-done:
		t.Fatal("didn't wait")
	case <-time.After(50 * time.Millisecond):
	}
	l.mu.Lock()
	now = now.Add(time.Second)
	l.mu.Unlock()
	select {
	case <-done:
	case <-time.After(3 * time.Second):
		t.Fatal("still waiting after the clock moved")
	}
}
