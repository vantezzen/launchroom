package build

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"

	"github.com/containerd/platforms"
	bkclient "github.com/moby/buildkit/client"
	"github.com/moby/buildkit/client/llb"
	rpgenerate "github.com/railwayapp/railpack/core/generate"
	rpplan "github.com/railwayapp/railpack/core/plan"
	"golang.org/x/sys/unix"
)

// Prepare downloads what every build without a Dockerfile needs, before the
// first one asks for it: mise and Railpack's images, 75 seconds of a first
// deployment on a 1-core server (docs/04 §12, D188). The images are fetched
// once per Railpack version, noted in the data folder: a server that only
// builds Dockerfiles doesn't fetch them again after its cleanup removed them.
// Nothing keeps running afterwards.
func (b *Builder) Prepare(ctx context.Context) error {
	var st unix.Statfs_t
	if err := unix.Statfs(b.o.DataDir, &st); err != nil {
		return err
	}
	if free := st.Bavail * uint64(st.Bsize); free < prepareMinFree { //nolint:gosec // G115: a block size is positive
		return fmt.Errorf("%d MB of free disk, not enough to download build images ahead", free>>20)
	}
	railpackMu.Lock()
	err := defaultMiseSetup().prepare()
	railpackMu.Unlock()
	if err != nil && !errors.Is(err, errNoMiseShim) {
		return fmt.Errorf("mise: %w", err)
	}
	mark := filepath.Join(b.o.DataDir, "build-images-"+RailpackVersion)
	if _, err := os.Stat(mark); err == nil {
		return nil
	}
	c, err := b.o.BuildKit(ctx, func(string) {})
	if err != nil {
		return err
	}
	defer func() { _ = c.Close() }()
	for _, image := range []string{RailpackFrontend, rpplan.RailpackRuntimeImage, rpgenerate.RailpackBuilderImage} {
		if err := unpackImage(ctx, c, image, llb.Platform(platforms.Normalize(platforms.DefaultSpec()))); err != nil {
			return fmt.Errorf("%s: %w", image, err)
		}
	}
	return os.WriteFile(mark, nil, 0o600)
}

// prepareMinFree keeps small disks for the apps: the images take 0.9 GB.
const prepareMinFree = 10 << 30

// unpackImage makes BuildKit download and unpack an image. BuildKit fetches
// an image only when a step needs its files, so one step touches it.
func unpackImage(ctx context.Context, c *bkclient.Client, image string, platform llb.ConstraintsOpt) error {
	def, err := llb.Image(image, platform).File(llb.Mkdir("/launchroom-prepare", 0o755)).Marshal(ctx, platform)
	if err != nil {
		return err
	}
	status := make(chan *bkclient.SolveStatus)
	go func() {
		for range status { //nolint:revive // drained: no build log to ship
		}
	}()
	_, err = c.Solve(ctx, def, bkclient.SolveOpt{}, status)
	return err
}
