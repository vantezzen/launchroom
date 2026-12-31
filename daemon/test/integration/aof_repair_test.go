//go:build integration

package integration

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// A power failure leaves zeros at the end of the append-only file: the
// engine refuses to start until RepairAOF cut them off (D194).
func TestUnwrittenAOFEnd(t *testing.T) {
	for name, tc := range map[string]struct{ image, server, cli string }{
		"redis":  {redisImage, "redis-server", "redis-cli"},
		"valkey": {valkeyImage, "valkey-server", "valkey-cli"},
	} {
		t.Run(name, func(t *testing.T) {
			te := setupTransfersWith(t, func(o *backup.Options) {
				o.Policy.AllowedRegistries = append(o.Policy.AllowedRegistries, "docker.io/valkey/")
			})
			ctx, cancel := context.WithTimeout(context.Background(), 5*time.Minute)
			defer cancel()
			wl := state.WorkloadID(randomID("wl"))
			_, vol := te.serviceVolume(ctx, t)
			// fsync every write: OrbStack's kernel drops what isn't on the disk
			// when a container is killed.
			mounts := []mount.Mount{{Type: mount.TypeVolume, Source: vol, Target: "/data"}}
			id := te.runMounted(ctx, t, wl, tc.image, map[string]secret.Secret{}, []string{tc.server, "--appendonly", "yes", "--appendfsync", "always"}, mounts)
			te.images[wl] = tc.image
			waitExec(ctx, t, te.pitrEnv, id, []string{tc.cli, "ping"})
			for i := range 50 {
				te.output(ctx, t, id, []string{tc.cli, "SET", fmt.Sprintf("k%d", i), strings.Repeat("v", 200)})
			}
			const file = "/data/appendonlydir/appendonly.aof.1.incr.aof"
			damage := func(id string, tail []byte) string {
				t.Helper()
				if err := te.engine.StopContainer(ctx, id, 5*time.Second); err != nil {
					t.Fatal(err)
				}
				helper := te.runMounted(ctx, t, state.WorkloadID(randomID("wl")), tc.image, map[string]secret.Secret{}, []string{"sleep", "60"}, mounts)
				res, err := te.engine.ExecStream(ctx, helper, docker.ExecOptions{Argv: []string{"tee", "-a", file}, Stdin: bytes.NewReader(tail)})
				if err != nil || res.ExitCode != 0 {
					t.Fatalf("damaging the file: %+v %v", res, err)
				}
				_ = te.engine.RemoveContainer(ctx, helper)
				if err := te.engine.StartContainer(ctx, id); err != nil {
					t.Fatal(err)
				}
				var lines []string
				for range 50 {
					time.Sleep(200 * time.Millisecond)
					if c, err := te.engine.InspectContainer(ctx, id); err == nil && !c.Running() {
						break
					}
				}
				_ = te.engine.StreamLogs(ctx, id, docker.LogsOptions{Tail: 20}, func(l docker.LogLine) error {
					lines = append(lines, l.Text)
					return nil
				})
				got, ok := backup.DamagedAOF(lines)
				if !ok {
					t.Fatalf("the engine started, or failed in another way: %q", lines)
				}
				return got
			}

			// Half an entry, then 100,000 zeros (more than one read of the tail).
			got := damage(id, append([]byte("*3\r\n$3\r\nSET\r\n$2\r\nx"), make([]byte, 100_000)...))
			cut, err := te.eng.RepairAOF(ctx, wl, got)
			if err != nil || cut != 100_000 {
				t.Fatalf("cut %d bytes, %v", cut, err)
			}
			if err := te.engine.StartContainer(ctx, id); err != nil {
				t.Fatal(err)
			}
			waitExec(ctx, t, te.pitrEnv, id, []string{tc.cli, "ping"})
			if n := strings.TrimSpace(string(te.output(ctx, t, id, []string{tc.cli, "DBSIZE"}))); n != "50" {
				t.Fatalf("%s keys after the repair", n)
			}

			// Other damage is not touched.
			got = damage(id, []byte("garbage\r\n"))
			if _, err := te.eng.RepairAOF(ctx, wl, got); !errors.Is(err, backup.ErrAOFNotUnwritten) {
				t.Fatalf("other damage: %v", err)
			}
		})
	}
}
