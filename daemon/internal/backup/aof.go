package backup

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// A power failure can leave the end of a file unwritten: the file system
// already knows the new size, but the last blocks read as zeros. Redis and
// Valkey load an append-only file that ends too early, not one with zeros
// at its end, and restart forever (D194). RepairAOF cuts the zeros off. No
// entry ends with a zero byte (entries end with CRLF), so nothing that was
// written is lost; the entry cut in half before them is dropped by the
// engine itself (aof-load-truncated, on by default).

const (
	helperAOF = "aof"
	aofMount  = "/data"
	// aofMaxZeros bounds the unwritten end: more is not what a power
	// failure leaves behind (the kernel writes dirty pages within 30 s).
	aofMaxZeros = 64 << 20
)

var reDamagedAOF = regexp.MustCompile(`Bad file format reading the append only file(?: ([A-Za-z0-9._-]{1,128}))?:`)

// DamagedAOF finds the engine's message about an append-only file it can't
// load in a crashed container's last lines and returns the file's name.
func DamagedAOF(lines []string) (string, bool) {
	for i := len(lines) - 1; i >= 0; i-- {
		if m := reDamagedAOF.FindStringSubmatch(lines[i]); m != nil {
			if m[1] == "" { // Redis 6 has one file and doesn't name it
				return "appendonly.aof", true
			}
			return m[1], true
		}
	}
	return "", false
}

// ErrAOFNotUnwritten means the file does not end with zeros: its damage is
// something else and launchroomd leaves it alone.
var ErrAOFNotUnwritten = errors.New("the append-only file is damaged, but not by an unwritten end")

// RepairAOF cuts the unwritten end off the append-only file name of a
// workload that can't load it, and returns how many bytes that were. The
// workload is left as it is: it can't write to the file before it loaded
// it, and Docker's restart policy starts it again.
func (e *Engine) RepairAOF(ctx context.Context, wl state.WorkloadID, name string) (int64, error) {
	if e.o.Runtime == nil || e.o.Workload == nil {
		return 0, fmt.Errorf("backup: repairing append-only files: %w", ErrUnsupported)
	}
	rt, err := e.o.Workload(wl)
	if err != nil {
		return 0, err
	}
	res := state.Resources{CPUs: 0.5, MemoryMB: 128, Pids: 64}
	if err := e.checkRuntime(ctx, rt.Image, res); err != nil {
		return 0, err
	}
	c, err := docker.WorkloadContainer(ctx, e.o.Docker, wl)
	if err != nil {
		return 0, err
	}
	if c == nil {
		return 0, fmt.Errorf("backup: workload %s has no container on this server", wl)
	}
	vol, err := e.containerVolume(ctx, *c)
	if err != nil {
		return 0, err
	}
	e.sweepThrowaways(ctx, helperAOF)
	id, err := e.createThrowaway(ctx, throwaway{
		purpose: helperAOF, image: rt.Image, volume: &vol, mountPath: aofMount, entrypoint: []string{"sleep"}, cmd: []string{"300"}, resources: res,
	})
	if err != nil {
		return 0, err
	}
	defer e.removeQuietly(ctx, id)
	if err := e.o.Runtime.StartContainer(ctx, id); err != nil {
		return 0, fmt.Errorf("backup: starting the helper: %w", err)
	}
	return e.cutZeros(ctx, id, name)
}

// cutZeros truncates the one file called name in the helper's volume at the
// end of its data.
func (e *Engine) cutZeros(ctx context.Context, id, name string) (int64, error) {
	found, err := e.output(ctx, id, 4096, "find", aofMount, "-type", "f", "-name", name)
	if err != nil {
		return 0, err
	}
	file := strings.TrimSpace(string(found))
	if file == "" || strings.Contains(file, "\n") {
		return 0, fmt.Errorf("backup: %s is not exactly one file in the volume", name)
	}
	out, err := e.output(ctx, id, 64, "stat", "-c", "%s", file)
	if err != nil {
		return 0, err
	}
	size, err := strconv.ParseInt(strings.TrimSpace(string(out)), 10, 64)
	if err != nil {
		return 0, fmt.Errorf("backup: size of %s: %w", name, err)
	}
	for n := int64(64 << 10); ; n *= 8 {
		n = min(n, aofMaxZeros, size)
		tail, err := e.output(ctx, id, int(n), "tail", "-c", strconv.FormatInt(n, 10), file)
		if err != nil {
			return 0, err
		}
		if int64(len(tail)) != n {
			return 0, fmt.Errorf("backup: %s changed while it was read", name)
		}
		zeros := n - int64(len(bytes.TrimRight(tail, "\x00")))
		switch {
		case zeros == 0:
			return 0, ErrAOFNotUnwritten
		case zeros < n || n == size:
			_, err := e.output(ctx, id, 256, "truncate", "-s", strconv.FormatInt(size-zeros, 10), file)
			return zeros, err
		case n == aofMaxZeros:
			return 0, fmt.Errorf("backup: more than %s at the end of %s are empty", humanBytes(aofMaxZeros), name)
		}
	}
}

// output runs a command in a container and returns up to limit bytes of
// what it printed; an exit code other than 0 is an error.
func (e *Engine) output(ctx context.Context, id string, limit int, argv ...string) ([]byte, error) {
	var out bytes.Buffer
	res, err := e.o.Runtime.ExecStream(ctx, id, docker.ExecOptions{Argv: argv, Stdout: &limitedWriter{w: &out, n: limit}})
	if err != nil {
		return nil, fmt.Errorf("backup: %s: %w", argv[0], err)
	}
	if res.ExitCode != 0 {
		return nil, fmt.Errorf("backup: %s exited with %d", argv[0], res.ExitCode)
	}
	return out.Bytes(), nil
}
