//go:build integration

package integration

import (
	"bytes"
	"crypto/rand"
	"fmt"
	"io"
	"net/netip"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/objectcopy"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// A Bucket service moving between this server and an external provider
// (D150) against real versitygw servers in the dind daemon: the Bucket
// workload "on this server" and a second versitygw standing in for R2/S3
// (plain http on a private address, allowed like LR_FIREWALL_ALLOW_PRIVATE).
// (a) workload -> provider with a multipart object, metadata and the copy
// markers, then a second run that copies nothing; (b) provider -> an empty
// bucket of the workload; (c) an app configured with the variables a
// connection injects for an external backing reads and writes the bucket.

func (oe *objectEnv) targetCreds(t *testing.T, task state.TaskID) *state.Sealed {
	t.Helper()
	s, err := sealed.SealJSON(state.TaskEnv{ServerID: oe.serverID, TaskID: task, Env: map[string]secret.Secret{
		objectcopy.EnvTargetAccessKey: ocSourceKey, objectcopy.EnvTargetSecretKey: ocSourceSecret,
	}}, oe.priv.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return &s
}

func TestObjectCopyBacking(t *testing.T) {
	oe, ctx := setupObjects(t)
	external := "http://" + oe.srcIP.String() + ":7070"
	o := oe.options()

	// Files of the Bucket service on this server.
	if err := oe.tgtAdmin.CreateBucket(ctx, "uploads", ""); err != nil {
		t.Fatal(err)
	}
	const small = 120
	for i := range small {
		body := fmt.Sprintf("file %d %s", i, strings.Repeat("y", i))
		if _, err := oe.tgtAdmin.PutObject(ctx, "uploads", fmt.Sprintf("u/%04d.txt", i), strings.NewReader(body), int64(len(body)), s3.Info{ContentType: "text/plain"}); err != nil {
			t.Fatal(err)
		}
	}
	big := bytes.Repeat([]byte("launchroom-backing "), (70<<20)/19+1)
	if _, err := oe.tgtAdmin.PutObject(ctx, "uploads", "big.bin", bytes.NewReader(big), int64(len(big)),
		s3.Info{ContentType: "application/octet-stream", Meta: map[string]string{"owner": "ada"}}); err != nil {
		t.Fatal(err)
	}

	toExternal := func(mode state.ObjectCopyMode, task state.TaskID) *state.ObjectCopySpec {
		return &state.ObjectCopySpec{Mode: mode, MaxBytes: 1 << 30,
			Source: &state.ObjectSource{Kind: state.ObjectSourceWorkload, Workload: oe.tgtWL, Port: 7070, Region: "us-east-1",
				AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Bucket: "uploads"},
			Target: &state.ObjectTarget{Kind: state.ObjectTargetS3, Endpoint: state.S3Endpoint(external), Region: "us-east-1",
				Bucket: "shop-uploads", Credentials: oe.targetCreds(t, task)}}
	}

	// The provider's bucket must exist: launchroom never creates it there.
	task := state.TaskID(taskID())
	if _, err := objectcopy.Run(ctx, o, task, toExternal(state.ObjectCopy, task), objectcopy.Logf(oe.logf)); err == nil || !strings.Contains(err.Error(), "shop-uploads") {
		t.Fatalf("copy into a missing provider bucket: %v", err)
	}
	if err := oe.srcAdmin.CreateBucket(ctx, "shop-uploads", ""); err != nil {
		t.Fatal(err)
	}

	// Without the private-address allowance the plain-http provider is refused.
	strict := o
	strict.Remote = backup.RemoteOptions{LocalAddrs: func() []netip.Addr { return nil }}
	task = state.TaskID(taskID())
	if _, err := objectcopy.Run(ctx, strict, task, toExternal(state.ObjectCopy, task), objectcopy.Logf(oe.logf)); err == nil || !strings.Contains(err.Error(), "plain http") {
		t.Fatalf("plain http without the allowance: %v", err)
	}

	// (a) workload -> provider.
	task = state.TaskID(taskID())
	res, err := objectcopy.Run(ctx, o, task, toExternal(state.ObjectInspect, task), objectcopy.Logf(oe.logf))
	if err != nil || res.Objects != small+1 || res.Present != 0 {
		t.Fatalf("inspect %+v %v", res, err)
	}
	task = state.TaskID(taskID())
	res, err = objectcopy.Run(ctx, o, task, toExternal(state.ObjectCopy, task), objectcopy.Logf(oe.logf))
	if err != nil || res.Copied != small+1 {
		t.Fatalf("copy to the provider %+v %v", res, err)
	}
	in, err := oe.srcAdmin.HeadObject(ctx, "shop-uploads", "big.bin")
	if err != nil || in.Size != int64(len(big)) || in.Meta["owner"] != "ada" || in.Meta[objectcopy.MetaSourceETag] == "" || in.Meta[objectcopy.MetaSourceSize] == "" {
		t.Fatalf("big.bin at the provider %+v %v", in, err)
	}
	if n := countObjects(ctx, t, oe.srcAdmin, "shop-uploads"); n != small+1 {
		t.Fatalf("%d objects at the provider", n)
	}
	task = state.TaskID(taskID())
	if res, err = objectcopy.Run(ctx, o, task, toExternal(state.ObjectCopy, task), objectcopy.Logf(oe.logf)); err != nil || res.Copied != 0 || res.Present != small+1 {
		t.Fatalf("second run %+v %v", res, err)
	}
	// Nothing at the source was deleted.
	if n := countObjects(ctx, t, oe.tgtAdmin, "uploads"); n != small+1 {
		t.Fatalf("%d objects left on the server", n)
	}

	// (c) The app's view: the variables a connection injects for an
	// external backing (S3_ENDPOINT, S3_REGION, S3_BUCKET, the AWS keys).
	// None of the pinned images can sign S3 requests, so the test process
	// plays the app with exactly those values, from inside the dind host.
	appEnv := map[string]string{
		"S3_ENDPOINT": external, "S3_REGION": "us-east-1", "S3_BUCKET": "shop-uploads", "S3_FORCE_PATH_STYLE": "true",
		"AWS_ACCESS_KEY_ID": ocSourceKey, "AWS_SECRET_ACCESS_KEY": ocSourceSecret,
	}
	app, err := s3.New(s3.Config{Endpoint: appEnv["S3_ENDPOINT"], Region: appEnv["S3_REGION"], PathStyle: appEnv["S3_FORCE_PATH_STYLE"] == "true",
		Access: secret.Secret(appEnv["AWS_ACCESS_KEY_ID"]), Secret: secret.Secret(appEnv["AWS_SECRET_ACCESS_KEY"]), Transport: redisSourceRemote().Transport("http")})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := app.PutObject(ctx, appEnv["S3_BUCKET"], "from-app.txt", strings.NewReader("written by the app"), 18, s3.Info{ContentType: "text/plain"}); err != nil {
		t.Fatalf("app write: %v", err)
	}
	body, _, err := app.GetObject(ctx, appEnv["S3_BUCKET"], "u/0007.txt")
	if err != nil {
		t.Fatalf("app read: %v", err)
	}
	got, _ := io.ReadAll(body)
	_ = body.Close()
	if string(got) != "file 7 yyyyyyy" {
		t.Fatalf("app read %q", got)
	}

	// (b) provider -> an empty bucket of the workload (moving back).
	toServer := &state.ObjectCopySpec{Mode: state.ObjectCopy, MaxBytes: 1 << 30,
		Source: &state.ObjectSource{Kind: state.ObjectSourceS3, Endpoint: state.S3Endpoint(external), Region: "us-east-1", Bucket: "shop-uploads"},
		Target: oe.target("back")}
	task = state.TaskID(taskID())
	toServer.Source.Credentials = oe.sealedCreds(t, task)
	res, err = objectcopy.Run(ctx, o, task, toServer, objectcopy.Logf(oe.logf))
	if err != nil || res.Copied != small+2 {
		t.Fatalf("copy back %+v %v", res, err)
	}
	body, _, err = oe.tgtAdmin.GetObject(ctx, "back", "from-app.txt")
	if err != nil {
		t.Fatal(err)
	}
	got, _ = io.ReadAll(body)
	_ = body.Close()
	if string(got) != "written by the app" {
		t.Fatalf("copied back %q", got)
	}
}
