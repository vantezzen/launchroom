//go:build integration

package integration

import (
	"context"
	"log/slog"
	"maps"
	"net/netip"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

// storageTools is launchroomd's storage manager with the tools image of this
// tree.
func storageTools(t *testing.T, e *docker.Engine, server state.ServerID) *storage.Manager {
	t.Helper()
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = api.Close() }()
	img, err := api.ImageInspect(t.Context(), "launchroom-dev-storage-tools:dev")
	if err != nil {
		t.Skip("no storage tools image (make storage-tools-image)")
	}
	if _, err := api.ImageTag(t.Context(), client.ImageTagOptions{Source: "launchroom-dev-storage-tools:dev", Target: names.StorageToolsImage + ":dev"}); err != nil {
		t.Fatal(err)
	}
	guardAllowSystemDigest(t, names.SystemStorage, toolsDigest(img))
	root := func() string { return "/var/lib/docker" }
	return storage.New(storage.Options{
		Docker: e, Tools: &storage.Runner{Docker: e, Server: server, Digest: toolsDigest(img), Log: slog.New(slog.DiscardHandler)},
		Host: storage.ProcHost{DataRoot: root}, DataRoot: root, Server: server, Dir: t.TempDir(), NodeState: func() *state.NodeState { return nil },
	})
}

// bucketOn runs a Bucket's versitygw with its objects on a volume.
func (te *transferEnv) bucketOn(ctx context.Context, t *testing.T, volume string) (id string, c *s3.Client) {
	t.Helper()
	wl := state.WorkloadID(randomID("wl"))
	id = te.runMounted(ctx, t, wl, s3Image, map[string]secret.Secret{"ROOT_ACCESS_KEY": ocRootKey, "ROOT_SECRET_KEY": ocRootSecret},
		[]string{"posix", "/data"}, []mount.Mount{{Type: mount.TypeVolume, Source: volume, Target: "/data"}})
	c = adminClient(t, netip.MustParseAddr(te.ip(ctx, t, id)), ocRootKey, ocRootSecret)
	for deadline := time.Now().Add(time.Minute); ; time.Sleep(time.Second) {
		_, err := c.ListObjects(ctx, "none", "", "", 1)
		if err == nil || s3.IsNotFound(err) {
			return id, c
		}
		if time.Now().After(deadline) {
			t.Fatalf("versitygw did not start: %v", err)
		}
	}
}

// A Bucket keeps content types, own metadata and ETags in the extended
// attributes of its files. A backup and a move to another server keep them.
func TestBucketKeepsMetadata(t *testing.T) {
	te := setupTransfersWith(t, func(o *backup.Options) {
		o.Attributes = storageTools(t, o.Docker.(*docker.Engine), state.ServerID(o.ServerID))
	})
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Minute)
	defer cancel()
	volID, name := te.serviceVolume(ctx, t)
	id, c := te.bucketOn(ctx, t, name)
	if err := c.CreateBucket(ctx, "uploads", "us-east-1"); err != nil {
		t.Fatal(err)
	}
	const key = "2026/avatar.svg"
	if _, err := c.PutObject(ctx, "uploads", key, strings.NewReader("<svg/>"), 6, s3.Info{ContentType: "image/svg+xml", CacheControl: "max-age=60", Meta: map[string]string{"owner": "ada", "note": "a=b;c"}}); err != nil {
		t.Fatal(err)
	}
	want, err := c.HeadObject(ctx, "uploads", key)
	if err != nil || want.ETag == "" || want.ContentType != "image/svg+xml" || want.Meta["owner"] != "ada" {
		t.Fatalf("before: %+v %v", want, err)
	}
	same := func(how string, c *s3.Client) {
		t.Helper()
		got, err := c.HeadObject(ctx, "uploads", key)
		if err != nil {
			t.Fatalf("%s: %v", how, err)
		}
		if got.ContentType != want.ContentType || got.ETag != want.ETag || got.CacheControl != want.CacheControl || !maps.Equal(got.Meta, want.Meta) {
			t.Errorf("%s: %+v, want %+v", how, got, want)
		}
	}

	b, err := te.eng.Backup(ctx, &state.BackupSpec{Kind: state.BackupVolume, Target: state.BackupTarget{Volume: volID, Consistency: state.ConsistencyLive},
		Destination: te.dest, Tags: []state.BackupTag{"kind:volume"}}, te.creds, te.logf)
	if err != nil {
		t.Fatal(err)
	}
	if err := te.engine.RemoveContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	if _, err := te.eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupVolume, Target: state.BackupTarget{Volume: volID}, Snapshot: b.SnapshotID, Destination: te.dest}, te.creds, te.logf); err != nil {
		t.Fatal(err)
	}
	id, c = te.bucketOn(ctx, t, name)
	same("restored", c)
	if err := te.engine.RemoveContainer(ctx, id); err != nil {
		t.Fatal(err)
	}

	// A server move: the stopped volume is exported, and imported over there.
	target := state.TransferTarget{ID: te.fake.id(), ChunkBytes: transferChunk}
	out, err := te.eng.ExportVolume(ctx, &state.VolumeExportSpec{Volume: volID, Consistency: state.ConsistencyLive, Transfer: target}, backup.Credentials{}, te.logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	movedID, movedName := te.serviceVolume(ctx, t)
	if _, err := te.eng.ImportVolume(ctx, state.TaskID(taskID()), &state.VolumeImportSpec{Mode: state.ImportRun, Volume: movedID, Replace: true, File: ptrRef(te.fake.upload(te.fake.exported(t, target.ID, out)))}, te.logf, nil); err != nil {
		t.Fatal(err)
	}
	_, c = te.bucketOn(ctx, t, movedName)
	same("moved", c)
}
