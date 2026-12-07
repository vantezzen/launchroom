package backup

import (
	"context"
	"fmt"
	"io"
	"net/netip"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Helpers object copies (D144) share with imports: finding a workload's
// running container and address, and running a fixed command in it.

// WorkloadAddress returns a running workload's container id and its address
// on its environment network (only workloads in the verified NodeState).
func (e *Engine) WorkloadAddress(ctx context.Context, wl state.WorkloadID) (string, netip.Addr, error) {
	id, err := e.container(ctx, wl)
	if err != nil {
		return "", netip.Addr{}, err
	}
	if e.o.Workload == nil || e.o.Runtime == nil {
		return "", netip.Addr{}, fmt.Errorf("backup: workload addresses: %w", ErrUnsupported)
	}
	rt, err := e.o.Workload(wl)
	if err != nil {
		return "", netip.Addr{}, err
	}
	c, err := e.o.Runtime.InspectContainer(ctx, id)
	if err != nil {
		return "", netip.Addr{}, err
	}
	ip, ok := c.Networks[rt.Network]
	if !ok || !ip.IsValid() {
		return "", netip.Addr{}, fmt.Errorf("backup: workload %s has no address on its environment network", wl)
	}
	return id, ip, nil
}

// ExecTo runs a fixed command in a container with stdin (nil: none) and
// its stdout copied to w. A non-zero exit is an error with the stderr tail,
// every env value masked.
func (e *Engine) ExecTo(ctx context.Context, id string, stdin io.Reader, env, argv []string, w io.Writer) error {
	res, err := e.o.Docker.ExecStream(ctx, id, docker.ExecOptions{Argv: argv, Env: env, Stdin: stdin, Stdout: w})
	if err != nil {
		return fmt.Errorf("backup: running %s: %w", argv[0], err)
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("%s failed (exit %d): %s", argv[0], res.ExitCode, maskTail(res.Stderr, env))
	}
	return nil
}
