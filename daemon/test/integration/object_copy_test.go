//go:build integration

package integration

import (
	"bytes"
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"fmt"
	"io"
	"net/http"
	"net/netip"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/objectcopy"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Object copies and Bucket services (D144) against real versitygw servers
// (the pinned image of the template and the Bucket service) in the dind
// daemon: a source bucket copied into a Bucket workload (a multipart object
// and metadata kept), a copy cancelled half way and run again (nothing
// copied twice), public files copied by the URLs a Postgres table holds,
// the scan, and the Bucket service step's buckets and public policy.

const (
	ocSourceKey    = "sourcekey"
	ocSourceSecret = "source-secret-123456"
	ocRootKey      = "bucketroot"
	ocRootSecret   = "bucket-root-secret-123"
)

type objectEnv struct {
	*transferEnv
	priv     *ecdh.PrivateKey
	srcIP    netip.Addr
	tgtWL    state.WorkloadID
	tgtIP    netip.Addr
	srcAdmin *s3.Client
	tgtAdmin *s3.Client
}

func (te *transferEnv) versitygw(ctx context.Context, t *testing.T, access, secretKey string) (state.WorkloadID, netip.Addr) {
	t.Helper()
	wl := state.WorkloadID(randomID("wl"))
	id := te.run(ctx, t, wl, s3Image, map[string]secret.Secret{"ROOT_ACCESS_KEY": secret.Secret(access), "ROOT_SECRET_KEY": secret.Secret(secretKey)}, []string{"posix", "/tmp"})
	te.images[wl] = s3Image
	ip := netip.MustParseAddr(te.ip(ctx, t, id))
	deadline := time.Now().Add(time.Minute)
	for {
		c, err := s3.New(s3.Config{Endpoint: "http://" + ip.String() + ":7070", PathStyle: true, Access: secret.Secret(access), Secret: secret.Secret(secretKey), Transport: s3.WorkloadTransport(netip.AddrPortFrom(ip, 7070))})
		if err != nil {
			t.Fatal(err)
		}
		if _, err := c.ListObjects(ctx, "none", "", "", 1); err == nil || s3.IsNotFound(err) {
			return wl, ip
		}
		if time.Now().After(deadline) {
			t.Fatalf("versitygw did not start: %v", err)
		}
		time.Sleep(time.Second)
	}
}

func adminClient(t *testing.T, ip netip.Addr, access, secretKey string) *s3.Client {
	t.Helper()
	c, err := s3.New(s3.Config{Endpoint: "http://" + ip.String() + ":7070", PathStyle: true, Access: secret.Secret(access), Secret: secret.Secret(secretKey), Transport: s3.WorkloadTransport(netip.AddrPortFrom(ip, 7070))})
	if err != nil {
		t.Fatal(err)
	}
	return c
}

func setupObjects(t *testing.T) (*objectEnv, context.Context) {
	t.Helper()
	te := setupTransfers(t, redisSourceRemote())
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	t.Cleanup(cancel)
	priv, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	oe := &objectEnv{transferEnv: te, priv: priv}
	_, oe.srcIP = te.versitygw(ctx, t, ocSourceKey, ocSourceSecret)
	oe.tgtWL, oe.tgtIP = te.versitygw(ctx, t, ocRootKey, ocRootSecret)
	oe.srcAdmin = adminClient(t, oe.srcIP, ocSourceKey, ocSourceSecret)
	oe.tgtAdmin = adminClient(t, oe.tgtIP, ocRootKey, ocRootSecret)
	return oe, ctx
}

func (oe *objectEnv) options() objectcopy.Options {
	return objectcopy.Options{
		ServerID: oe.serverID, SealingKey: oe.priv, Remote: redisSourceRemote(), Runtime: oe.eng,
		WorkloadEnv: func(id state.WorkloadID) (map[string]secret.Secret, error) {
			if env, ok := oe.envs[id]; ok {
				return env, nil
			}
			return nil, fmt.Errorf("unknown workload %s", id)
		},
	}
}

func (oe *objectEnv) sealedCreds(t *testing.T, task state.TaskID) *state.Sealed {
	t.Helper()
	s, err := sealed.SealJSON(state.TaskEnv{ServerID: oe.serverID, TaskID: task, Env: map[string]secret.Secret{
		objectcopy.EnvAccessKey: ocSourceKey, objectcopy.EnvSecretKey: ocSourceSecret,
	}}, oe.priv.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return &s
}

func (oe *objectEnv) target(bucket string) *state.ObjectTarget {
	return &state.ObjectTarget{Workload: oe.tgtWL, Port: 7070, Region: "us-east-1", AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY",
		Bucket: state.ObjectBucket(bucket), CreateBucket: true}
}

func TestObjectCopyBucket(t *testing.T) {
	oe, ctx := setupObjects(t)
	const small = 300
	if err := oe.srcAdmin.CreateBucket(ctx, "src", ""); err != nil {
		t.Fatal(err)
	}
	for i := range small {
		body := fmt.Sprintf("file %d %s", i, strings.Repeat("x", i))
		if _, err := oe.srcAdmin.PutObject(ctx, "src", fmt.Sprintf("media/%04d.txt", i), strings.NewReader(body), int64(len(body)), s3.Info{ContentType: "text/plain"}); err != nil {
			t.Fatal(err)
		}
	}
	big := bytes.Repeat([]byte("launchroom-object-copy "), (70<<20)/23+1)
	if _, err := oe.srcAdmin.PutObject(ctx, "src", "media/big.bin", bytes.NewReader(big), int64(len(big)),
		s3.Info{ContentType: "application/octet-stream", CacheControl: "max-age=60", Meta: map[string]string{"owner": "ada"}}); err != nil {
		t.Fatal(err)
	}
	spec := func(mode state.ObjectCopyMode, task state.TaskID) *state.ObjectCopySpec {
		return &state.ObjectCopySpec{Mode: mode, MaxBytes: 1 << 30,
			Source: &state.ObjectSource{Kind: state.ObjectSourceS3, Endpoint: state.S3Endpoint("http://" + oe.srcIP.String() + ":7070"), Bucket: "src", Prefix: "media/",
				Credentials: oe.sealedCreds(t, task)},
			Target: oe.target("uploads")}
	}
	o := oe.options()

	// Inspect first: nothing moves.
	task := state.TaskID(taskID())
	res, err := objectcopy.Run(ctx, o, task, spec(state.ObjectInspect, task), objectcopy.Logf(oe.logf))
	if err != nil || res.Objects != small+1 || res.Largest != int64(len(big)) || len(res.SampleKeys) != 5 || res.Present != 0 {
		t.Fatalf("inspect %+v %v", res, err)
	}

	// A copy cancelled once some files arrived.
	cctx, cancelCopy := context.WithCancel(ctx)
	var stopped atomic.Bool
	go func() {
		for cctx.Err() == nil {
			p, err := oe.tgtAdmin.ListObjects(cctx, "uploads", "", "", 1000)
			if err == nil && len(p.Objects) >= 120 {
				stopped.Store(true)
				cancelCopy()
				return
			}
			time.Sleep(50 * time.Millisecond)
		}
	}()
	task = state.TaskID(taskID())
	_, err = objectcopy.Run(cctx, o, task, spec(state.ObjectCopy, task), objectcopy.Logf(oe.logf))
	cancelCopy()
	if err == nil || !stopped.Load() {
		t.Fatalf("the copy wasn't interrupted: %v", err)
	}
	before := countObjects(ctx, t, oe.tgtAdmin, "uploads")

	task = state.TaskID(taskID())
	res, err = objectcopy.Run(ctx, o, task, spec(state.ObjectCopy, task), objectcopy.Logf(oe.logf))
	if err != nil {
		t.Fatal(err)
	}
	// The target may still store files whose upload was cancelled after its
	// last byte, so a few more than counted can be there.
	if res.Present < int64(before) || res.Copied == 0 || res.Present+res.Copied != small+1 {
		t.Fatalf("resume after %d objects: %+v", before, res)
	}
	if n := countObjects(ctx, t, oe.tgtAdmin, "uploads"); n != small+1 {
		t.Fatalf("%d objects at the target", n)
	}
	in, err := oe.tgtAdmin.HeadObject(ctx, "uploads", "big.bin")
	if err != nil || in.Size != int64(len(big)) || in.ContentType != "application/octet-stream" || in.CacheControl != "max-age=60" ||
		in.Meta["owner"] != "ada" || in.Meta[objectcopy.MetaSourceETag] == "" {
		t.Fatalf("big.bin %+v %v", in, err)
	}
	body, _, err := oe.tgtAdmin.GetObject(ctx, "uploads", "big.bin")
	if err != nil {
		t.Fatal(err)
	}
	got, _ := io.ReadAll(body)
	_ = body.Close()
	if !bytes.Equal(got, big) {
		t.Fatal("big.bin differs")
	}

	// A third run copies nothing.
	task = state.TaskID(taskID())
	if res, err = objectcopy.Run(ctx, o, task, spec(state.ObjectCopy, task), objectcopy.Logf(oe.logf)); err != nil || res.Copied != 0 || res.Present != small+1 {
		t.Fatalf("third run %+v %v", res, err)
	}
}

func countObjects(ctx context.Context, t *testing.T, c *s3.Client, bucket string) int {
	t.Helper()
	n, token := 0, ""
	for {
		p, err := c.ListObjects(ctx, bucket, "", token, 1000)
		if err != nil {
			t.Fatal(err)
		}
		n += len(p.Objects)
		if p.Next == "" {
			return n
		}
		token = p.Next
	}
}

func TestObjectCopyBucketServiceAndURLs(t *testing.T) {
	oe, ctx := setupObjects(t)

	// The Bucket service step: buckets created, one public.
	spec := &state.BucketsSpec{Port: 7070, AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Region: "us-east-1",
		Buckets: []state.BucketSpec{{Name: "private-files"}, {Name: "public-files", Public: true}}}
	for range 2 {
		if err := reconcile.SetupBuckets(ctx, netip.AddrPortFrom(oe.tgtIP, 7070), spec, ocRootKey, ocRootSecret); err != nil {
			t.Fatal(err)
		}
	}
	for _, b := range []string{"private-files", "public-files"} {
		if _, err := oe.tgtAdmin.PutObject(ctx, b, "hello.txt", strings.NewReader("hi"), 2, s3.Info{}); err != nil {
			t.Fatal(err)
		}
	}
	anon := func(path string) int {
		req, _ := http.NewRequestWithContext(ctx, http.MethodGet, "http://"+oe.tgtIP.String()+":7070/"+path, nil)
		res, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		_ = res.Body.Close()
		return res.StatusCode
	}
	if anon("public-files/hello.txt") != http.StatusOK || anon("private-files/hello.txt") != http.StatusForbidden || anon("public-files?list-type=2") != http.StatusForbidden {
		t.Fatal("bucket access is not as configured")
	}

	// Public files on the source server, linked from a Postgres table.
	srcSpec := &state.BucketsSpec{Port: 7070, AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Region: "us-east-1",
		Buckets: []state.BucketSpec{{Name: "blob-store", Public: true}}}
	if err := reconcile.SetupBuckets(ctx, netip.AddrPortFrom(oe.srcIP, 7070), srcSpec, ocSourceKey, ocSourceSecret); err != nil {
		t.Fatal(err)
	}
	for _, k := range []string{"avatars/ann.png", "avatars/bob smith.png", "docs/terms.pdf"} {
		if _, err := oe.srcAdmin.PutObject(ctx, "blob-store", k, strings.NewReader("data:"+k), int64(len("data:"+k)), s3.Info{ContentType: "image/png"}); err != nil {
			t.Fatal(err)
		}
	}
	prefix := "http://" + oe.srcIP.String() + ":7070/blob-store/"
	dbWL, dbID := oe.db(ctx, t, postgres17Image, pgEnv("pg-pw-123456"))
	oe.waitPG(ctx, t, dbID, "pg-pw-123456")
	oe.psql(ctx, t, dbID, "pg-pw-123456", "CREATE TABLE users (id int, avatar text, note varchar(200)); "+
		"INSERT INTO users VALUES (1, '"+prefix+"avatars/ann.png', 'x'), (2, '"+prefix+"avatars/bob%20smith.png?v=2', '"+prefix+"docs/terms.pdf'), "+
		"(3, '"+prefix+"avatars/ann.png', 'dup'), (4, '"+prefix+"missing.png', null), (5, 'https://elsewhere.example/x.png', null)")

	db := state.URLDatabase{Engine: state.EnginePostgres, Workload: dbWL}
	o := oe.options()
	res, err := objectcopy.Run(ctx, o, state.TaskID(taskID()), &state.ObjectCopySpec{Mode: state.ObjectScan,
		Scan: &state.URLScanSpec{Database: db, Prefixes: []state.URLPrefix{state.URLPrefix(prefix)}}}, objectcopy.Logf(oe.logf))
	if err != nil || len(res.Columns) != 2 || res.Columns[0].Column != "avatar" || res.Columns[0].Rows != 4 || res.Columns[0].Table != "public.users" {
		t.Fatalf("scan %+v %v", res, err)
	}

	copySpec := &state.ObjectCopySpec{Mode: state.ObjectCopy, MaxBytes: 1 << 30,
		Source: &state.ObjectSource{Kind: state.ObjectSourceURLs, Database: &db, Prefixes: []state.URLPrefix{state.URLPrefix(prefix)}},
		Target: oe.target("public-files")}
	copySpec.Target.Prefix = "blob/"
	res, err = objectcopy.Run(ctx, o, state.TaskID(taskID()), copySpec, objectcopy.Logf(oe.logf))
	if err != nil || res.Objects != 4 || res.Copied != 3 || res.Failed != 1 {
		t.Fatalf("url copy %+v %v", res, err)
	}
	if anon("public-files/blob/avatars/bob%20smith.png") != http.StatusOK {
		t.Fatal("a copied file isn't served")
	}
	res, err = objectcopy.Run(ctx, o, state.TaskID(taskID()), copySpec, objectcopy.Logf(oe.logf))
	if err != nil || res.Present != 3 || res.Copied != 0 {
		t.Fatalf("second url copy %+v %v", res, err)
	}
}
