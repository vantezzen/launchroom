package objectcopy

import (
	"bytes"
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/s3/s3test"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	testServer state.ServerID   = "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK"
	testTask   state.TaskID     = "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9Q1"
	targetWL   state.WorkloadID = "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8"
	dbWL       state.WorkloadID = "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7"
)

// fakeRuntime answers WorkloadAddress with loopback and runs scripted
// database clients.
type fakeRuntime struct {
	mu      sync.Mutex
	scripts []string
	argv    [][]string
	answer  func(script string) string
}

func (f *fakeRuntime) WorkloadAddress(context.Context, state.WorkloadID) (string, netip.Addr, error) {
	return "container", netip.MustParseAddr("127.0.0.1"), nil
}

func (f *fakeRuntime) ExecTo(_ context.Context, _ string, stdin io.Reader, _, argv []string, w io.Writer) error {
	b, _ := io.ReadAll(stdin)
	f.mu.Lock()
	f.scripts = append(f.scripts, string(b))
	f.argv = append(f.argv, argv)
	f.mu.Unlock()
	_, err := io.WriteString(w, f.answer(string(b)))
	return err
}

type rig struct {
	o      Options
	src    *s3test.Server
	tgt    *s3test.Server
	srcURL string
	port   int
	priv   *ecdh.PrivateKey
	rt     *fakeRuntime
}

func newRig(t *testing.T) *rig {
	t.Helper()
	priv, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	r := &rig{src: s3test.New("SRCKEY"), tgt: s3test.New("ROOTKEY"), priv: priv, rt: &fakeRuntime{answer: func(string) string { return "" }}}
	hs := httptest.NewServer(r.src)
	ht := httptest.NewServer(r.tgt)
	t.Cleanup(hs.Close)
	t.Cleanup(ht.Close)
	r.srcURL = hs.URL
	u, _ := url.Parse(ht.URL)
	r.port, _ = strconv.Atoi(u.Port())
	r.o = Options{
		ServerID: testServer, SealingKey: priv, Runtime: r.rt,
		Remote: backup.RemoteOptions{AllowPrivate: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")}},
		WorkloadEnv: func(id state.WorkloadID) (map[string]secret.Secret, error) {
			return map[string]secret.Secret{"ROOT_ACCESS_KEY": "ROOTKEY", "ROOT_SECRET_KEY": "root-secret", "POSTGRES_PASSWORD": "pw", "POSTGRES_USER": "app"}, nil
		},
		PartSize: 1 << 20, RetryDelay: time.Millisecond, ProgressGap: time.Hour,
	}
	return r
}

func (r *rig) creds(t *testing.T, task state.TaskID, env map[string]secret.Secret) *state.Sealed {
	t.Helper()
	s, err := sealed.SealJSON(state.TaskEnv{ServerID: testServer, TaskID: task, Env: env}, r.priv.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return &s
}

func (r *rig) s3Spec(t *testing.T, mode state.ObjectCopyMode) *state.ObjectCopySpec {
	return &state.ObjectCopySpec{
		Mode: mode,
		Source: &state.ObjectSource{Kind: state.ObjectSourceS3, Endpoint: state.S3Endpoint(r.srcURL), Bucket: "src", Prefix: "media/",
			Credentials: r.creds(t, testTask, map[string]secret.Secret{EnvAccessKey: "SRCKEY", EnvSecretKey: "src-secret"})},
		Target: &state.ObjectTarget{Workload: targetWL, Port: state.Port(r.port), Region: "us-east-1", AccessKeyEnv: "ROOT_ACCESS_KEY",
			SecretKeyEnv: "ROOT_SECRET_KEY", Bucket: "uploads", CreateBucket: true},
		MaxBytes: 1 << 30,
	}
}

func seed(r *rig, n int) {
	for i := range n {
		r.src.Put("src", fmt.Sprintf("media/%03d.txt", i), []byte(strings.Repeat("x", i+1)), http.Header{"Content-Type": {"text/plain"}})
	}
	big := bytes.Repeat([]byte("0123456789abcdef"), (5<<20)/16+7)
	r.src.Put("src", "media/big.bin", big, http.Header{"Content-Type": {"application/octet-stream"}, "X-Amz-Meta-Owner": {"ada"}, "Cache-Control": {"max-age=60"}})
}

func TestCopyKeepsMetadataAndResumes(t *testing.T) {
	r := newRig(t)
	seed(r, 30)
	res, err := Run(context.Background(), r.o, testTask, r.s3Spec(t, state.ObjectCopy), nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Objects != 31 || res.Copied != 31 || res.Present != 0 {
		t.Fatalf("first run %+v", res)
	}
	big, ok := r.tgt.Get("uploads", "big.bin")
	if !ok || len(big.Body) != (5<<20)/16*16+7*16 || big.Header.Get("X-Amz-Meta-Owner") != "ada" || big.Header.Get("Cache-Control") != "max-age=60" {
		t.Fatalf("big object %v %v", ok, big.Header)
	}
	if big.Header.Get("X-Amz-Meta-Lr-Source-Size") == "" || big.Header.Get("X-Amz-Meta-Lr-Source-Etag") == "" {
		t.Fatalf("copy markers missing: %v", big.Header)
	}
	puts := r.tgt.Puts["uploads/big.bin"]
	res, err = Run(context.Background(), r.o, testTask, r.s3Spec(t, state.ObjectCopy), nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Copied != 0 || res.Present != 31 {
		t.Fatalf("second run copied again: %+v", res)
	}
	if r.tgt.Puts["uploads/big.bin"] != puts {
		t.Fatal("multipart object uploaded twice")
	}
}

func TestInterruptedCopyContinues(t *testing.T) {
	r := newRig(t)
	seed(r, 10)
	r.src.FailGets["media/004.txt"] = 99
	_, err := Run(context.Background(), r.o, testTask, r.s3Spec(t, state.ObjectCopy), nil)
	if err == nil || !strings.Contains(err.Error(), "1 of 11 files couldn't be copied") || !strings.Contains(err.Error(), "media/004.txt") {
		t.Fatalf("err %v", err)
	}
	r.src.FailGets["media/004.txt"] = 1 // one transient failure: retried
	res, err := Run(context.Background(), r.o, testTask, r.s3Spec(t, state.ObjectCopy), nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Copied != 1 || res.Present != 10 {
		t.Fatalf("resume %+v", res)
	}
	for _, k := range r.tgt.Keys("uploads") {
		if r.tgt.Puts["uploads/"+k] != 1 {
			t.Fatalf("%s uploaded %d times", k, r.tgt.Puts["uploads/"+k])
		}
	}
}

func TestInspectAndLimits(t *testing.T) {
	r := newRig(t)
	seed(r, 3)
	spec := r.s3Spec(t, state.ObjectInspect)
	res, err := Run(context.Background(), r.o, testTask, spec, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Objects != 4 || res.Largest < 5<<20 || len(res.SampleKeys) != 4 || res.OverLimit || res.Present != 0 {
		t.Fatalf("inspect %+v", res)
	}
	if r.tgt.Requests[http.MethodPut] != 0 {
		t.Fatal("an inspection wrote to the target")
	}
	spec.MaxBytes = 100
	if res, err = Run(context.Background(), r.o, testTask, spec, nil); err != nil || !res.OverLimit {
		t.Fatalf("over limit: %+v %v", res, err)
	}
	copySpec := r.s3Spec(t, state.ObjectCopy)
	copySpec.MaxBytes = 100
	if _, err := Run(context.Background(), r.o, testTask, copySpec, nil); err == nil || !strings.Contains(err.Error(), "more than") {
		t.Fatalf("copy over the limit: %v", err)
	}
	if len(r.tgt.Keys("uploads")) != 0 {
		t.Fatal("a refused copy moved files")
	}
	r.o.Free = func() (int64, bool) { return 1 << 20, true }
	if _, err := Run(context.Background(), r.o, testTask, r.s3Spec(t, state.ObjectCopy), nil); err == nil || !strings.Contains(err.Error(), "disk space") {
		t.Fatalf("disk check: %v", err)
	}
}

func TestSourceAddressRules(t *testing.T) {
	r := newRig(t)
	spec := r.s3Spec(t, state.ObjectInspect)
	r.o.Remote = backup.RemoteOptions{}
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "plain http") {
		t.Fatalf("http without allow-list: %v", err)
	}
	spec.Source.Endpoint = state.S3Endpoint(strings.Replace(r.srcURL, "http://", "https://", 1))
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "private") {
		t.Fatalf("loopback over https: %v", err)
	}
	r.o.Remote = backup.RemoteOptions{AllowPrivate: []netip.Prefix{netip.MustParsePrefix("0.0.0.0/0")}}
	spec.Source.Endpoint = "http://169.254.169.254"
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || strings.Contains(err.Error(), "src-secret") {
		t.Fatalf("metadata address: %v", err)
	}
}

func TestCredentialsAreBoundToTask(t *testing.T) {
	r := newRig(t)
	spec := r.s3Spec(t, state.ObjectInspect)
	spec.Source.Credentials = r.creds(t, "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9Q9", map[string]secret.Secret{EnvAccessKey: "SRCKEY", EnvSecretKey: "s"})
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "source credentials") {
		t.Fatalf("other task's credentials: %v", err)
	}
	spec.Source.Credentials = r.creds(t, testTask, map[string]secret.Secret{EnvAccessKey: "SRCKEY", EnvSecretKey: "s", "PATH": "/x"})
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "must hold") {
		t.Fatalf("extra names: %v", err)
	}
}

func TestKeys(t *testing.T) {
	for _, bad := range []string{"", strings.Repeat("a", 1025), "a\x00b", "a\nb", string([]byte{0xff})} {
		if validKey(bad) == nil {
			t.Errorf("validKey(%q) passed", bad)
		}
	}
	prefixes := []state.URLPrefix{"https://abc.public.blob.vercel-storage.com/"}
	for in, want := range map[string]string{
		"https://abc.public.blob.vercel-storage.com/avatars/a%20b.png?download=1": "avatars/a b.png",
		"https://abc.public.blob.vercel-storage.com/x.png#frag":                   "x.png",
	} {
		if got, err := urlKey(in, prefixes); err != nil || got != want {
			t.Errorf("urlKey(%q) = %q, %v", in, got, err)
		}
	}
	if _, err := urlKey("https://abc.public.blob.vercel-storage.com/a%00b", prefixes); err == nil {
		t.Error("NUL in a decoded key passed")
	}
}

func TestScanScripts(t *testing.T) {
	if got := likePattern(`https://x.com/a_b%c\d`); got != `https://x.com/a\_b\%c\\d%` {
		t.Fatalf("likePattern = %q", got)
	}
	prefixes := []state.URLPrefix{"https://x.com/", "https://y.com/"}
	pg := &dbScan{engine: state.EnginePostgres}
	cols := []column{{schema: "public", table: `we"ird`, name: "url"}}
	script := pg.countScript(cols, prefixes)
	if !strings.Contains(script, `"public"."we""ird"`) || !strings.Contains(script, `"url"::text LIKE :'p0' OR "url"::text LIKE :'p1'`) || strings.Contains(script, "x.com") {
		t.Fatalf("postgres script:\n%s", script)
	}
	my := &dbScan{engine: state.EngineMySQL}
	script = my.countScript([]column{{table: "a`b", name: "c"}}, prefixes[:1])
	if !strings.Contains(script, "`a``b`") || !strings.Contains(script, "X'"+hex.EncodeToString([]byte("https://x.com/%"))+"'") ||
		!strings.Contains(script, "READ ONLY") || !strings.Contains(script, "max_execution_time") || strings.Contains(script, "x.com") {
		t.Fatalf("mysql script:\n%s", script)
	}
	if safeName(`a\b`) || safeName("a\nb") || !safeName("ok") {
		t.Fatal("safeName")
	}
}

func hexRow(parts ...string) string {
	out := make([]string, len(parts))
	for i, p := range parts {
		out[i] = hex.EncodeToString([]byte(p))
	}
	return strings.Join(out, "|")
}

func TestScanCountsColumns(t *testing.T) {
	r := newRig(t)
	r.rt.answer = func(script string) string {
		switch {
		case strings.Contains(script, "encode(convert_to"):
			return hexRow("public", "users", "avatar_url") + "\n" + hexRow("public", "posts", "cover") + "\n" + hexRow("public", "posts", "title") + "\n"
		case strings.Contains(script, "COUNT(*)"):
			// title timed out: no line.
			return "lr|0|1203|1203|0\nlr|1|100000|0|100000\n"
		}
		return ""
	}
	res, err := Run(context.Background(), r.o, testTask, &state.ObjectCopySpec{Mode: state.ObjectScan, Scan: &state.URLScanSpec{
		Database: state.URLDatabase{Engine: state.EnginePostgres, Workload: dbWL}, Prefixes: []state.URLPrefix{"https://a.com/", "https://b.com/"},
	}}, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.ColumnsScanned != 2 || res.ColumnsSkipped != 1 || len(res.Columns) != 2 {
		t.Fatalf("scan %+v", res)
	}
	if c := res.Columns[0]; c.Table != "public.posts" || c.Column != "cover" || c.Prefix != 1 || !c.Capped {
		t.Fatalf("first column %+v", c)
	}
	argv := strings.Join(r.rt.argv[1], " ")
	if !strings.Contains(argv, "p1=https://b.com/%") || strings.Contains(argv, "pw") {
		t.Fatalf("argv %s", argv)
	}
}

func TestURLCopy(t *testing.T) {
	r := newRig(t)
	files := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, req *http.Request) {
		switch req.URL.Path {
		case "/blob/a.png":
			w.Header().Set("Content-Type", "image/png")
			_, _ = w.Write([]byte("png-bytes"))
		case "/blob/dir/b%20c.txt", "/blob/dir/b c.txt":
			_, _ = w.Write([]byte("text"))
		default:
			http.NotFound(w, req)
		}
	}))
	defer files.Close()
	prefix := files.URL + "/blob/"
	r.rt.answer = func(script string) string {
		switch {
		case strings.Contains(script, "encode(convert_to"):
			return hexRow("public", "users", "avatar") + "\n"
		case strings.Contains(script, "COUNT(*)"):
			return "lr|0|3|3\n"
		case strings.Contains(script, "SELECT DISTINCT"):
			return prefix + "a.png\x00" + prefix + "dir/b%20c.txt?x=1\x00" + prefix + "gone.png\x00" + prefix + "a.png\x00"
		}
		return ""
	}
	spec := &state.ObjectCopySpec{Mode: state.ObjectCopy,
		Source:   &state.ObjectSource{Kind: state.ObjectSourceURLs, Database: &state.URLDatabase{Engine: state.EnginePostgres, Workload: dbWL}, Prefixes: []state.URLPrefix{state.URLPrefix(prefix)}},
		Target:   &state.ObjectTarget{Workload: targetWL, Port: state.Port(r.port), Region: "us-east-1", AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Bucket: "blobs", Prefix: "vercel/", CreateBucket: true},
		MaxBytes: 1 << 30}
	res, err := Run(context.Background(), r.o, testTask, spec, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Objects != 3 || res.Copied != 2 || res.Failed != 1 || len(res.Failures) != 1 {
		t.Fatalf("url copy %+v", res)
	}
	if o, ok := r.tgt.Get("blobs", "vercel/a.png"); !ok || string(o.Body) != "png-bytes" || o.Header.Get("Content-Type") != "image/png" {
		t.Fatalf("a.png %v", ok)
	}
	if _, ok := r.tgt.Get("blobs", "vercel/dir/b c.txt"); !ok {
		t.Fatalf("decoded key missing: %v", r.tgt.Keys("blobs"))
	}
	res, err = Run(context.Background(), r.o, testTask, spec, nil)
	if err != nil || res.Present != 2 || res.Copied != 0 {
		t.Fatalf("second url copy %+v %v", res, err)
	}
}

// workloadToS3 copies the Bucket workload's bucket "uploads" (r.tgt) to the
// external bucket "dst" at r.src (D150).
func (r *rig) workloadToS3(t *testing.T, mode state.ObjectCopyMode) *state.ObjectCopySpec {
	return &state.ObjectCopySpec{
		Mode: mode,
		Source: &state.ObjectSource{Kind: state.ObjectSourceWorkload, Workload: targetWL, Port: state.Port(r.port), Region: "us-east-1",
			AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Bucket: "uploads"},
		Target: &state.ObjectTarget{Kind: state.ObjectTargetS3, Endpoint: state.S3Endpoint(r.srcURL), Region: "auto", Bucket: "dst",
			Credentials: r.creds(t, testTask, map[string]secret.Secret{EnvTargetAccessKey: "SRCKEY", EnvTargetSecretKey: "src-secret"})},
		MaxBytes: 1 << 30,
	}
}

func TestWorkloadToExternalCopyResumes(t *testing.T) {
	r := newRig(t)
	for i := range 12 {
		r.tgt.Put("uploads", fmt.Sprintf("a/%02d.txt", i), []byte(strings.Repeat("y", i+1)), http.Header{"Content-Type": {"text/plain"}})
	}
	r.tgt.Put("uploads", "big.bin", bytes.Repeat([]byte("z"), 3<<20), nil)
	spec := r.workloadToS3(t, state.ObjectCopy)
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "dst") {
		t.Fatalf("missing external bucket: %v", err)
	}
	r.src.CreateBucket("dst")
	// The server's disk doesn't matter: nothing lands on it.
	r.o.Free = func() (int64, bool) { return 1, true }
	res, err := Run(context.Background(), r.o, testTask, spec, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Objects != 13 || res.Copied != 13 {
		t.Fatalf("first run %+v", res)
	}
	obj, ok := r.src.Get("dst", "a/03.txt")
	if !ok || string(obj.Body) != "yyyy" || obj.Header.Get("X-Amz-Meta-Lr-Source-Etag") == "" || obj.Header.Get("Content-Type") != "text/plain" {
		t.Fatalf("copied object %v %+v", ok, obj)
	}
	res, err = Run(context.Background(), r.o, testTask, r.workloadToS3(t, state.ObjectCopy), nil)
	if err != nil || res.Copied != 0 || res.Present != 13 {
		t.Fatalf("second run %+v %v", res, err)
	}
	in, err := Run(context.Background(), r.o, testTask, r.workloadToS3(t, state.ObjectInspect), nil)
	if err != nil || in.Objects != 13 || in.Present != 13 {
		t.Fatalf("inspect %+v %v", in, err)
	}
}

func TestExternalTargetRules(t *testing.T) {
	r := newRig(t)
	r.tgt.Put("uploads", "x", []byte("x"), nil)
	r.src.CreateBucket("dst")
	spec := r.workloadToS3(t, state.ObjectCopy)
	spec.Target.Credentials = r.creds(t, "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9Q9", map[string]secret.Secret{EnvTargetAccessKey: "SRCKEY", EnvTargetSecretKey: "src-secret"})
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "target credentials") {
		t.Fatalf("other task's credentials: %v", err)
	}
	spec.Target.Credentials = r.creds(t, testTask, map[string]secret.Secret{EnvAccessKey: "SRCKEY", EnvSecretKey: "src-secret"})
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "exactly") {
		t.Fatalf("source names in a target: %v", err)
	}
	spec = r.workloadToS3(t, state.ObjectCopy)
	r.o.Remote = backup.RemoteOptions{}
	if _, err := Run(context.Background(), r.o, testTask, spec, nil); err == nil || !strings.Contains(err.Error(), "plain http") {
		t.Fatalf("http target without allow-list: %v", err)
	}
	if len(r.src.Keys("dst")) != 0 {
		t.Fatal("a refused copy wrote")
	}
}

func TestExternalToWorkloadCopy(t *testing.T) {
	r := newRig(t)
	seed(r, 5)
	spec := r.s3Spec(t, state.ObjectCopy)
	res, err := Run(context.Background(), r.o, testTask, spec, nil)
	if err != nil || res.Copied != 6 {
		t.Fatalf("back to the server %+v %v", res, err)
	}
}
