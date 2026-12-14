package hostinfo

import (
	"bytes"
	"context"
	"io"
	"os"
	"path/filepath"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// HardeningOptions configures Hardening; tests point ProcRoot at a fake tree.
type HardeningOptions struct {
	// ProcRoot is /proc. With `pid: host` (production) it lists the host's processes.
	ProcRoot string
	// Pid is launchroomd's own pid (default os.Getpid()).
	Pid int
	// Engine returns Docker's view of the host (its OS name); nil = unknown OS.
	Engine func(ctx context.Context) (docker.EngineInfo, error)
	// Mac is true on a Mac (LR_HOST_OS=darwin, D53): nothing is reported.
	Mac bool
}

// maxProcesses bounds the process scan (a host with more is unusual; the
// rest is not read).
const maxProcesses = 65536

// Hardening reports whether the basic hardening the installer offers runs
// on the host (D164): unattended-upgrades' service (its
// unattended-upgrade-shutdown process, started by unattended-upgrades.service
// on Debian and Ubuntu) and fail2ban's server. It only reads the host's
// process list, which launchroomd sees through `pid: host` (argv in
// /proc/<pid>/cmdline is readable without ptrace rights): no host files,
// no commands, no new mounts. It returns nil when it can't tell: launchroomd
// is PID 1 of its own namespace, PID 1 is not systemd (a container server,
// a Mac's VM, a host without the services' systemd units), or a Mac.
// Security updates are "unknown" on distributions other than Debian and
// Ubuntu, whose update mechanisms keep no process running.
func Hardening(ctx context.Context, o HardeningOptions) *state.HostHardening {
	if o.Mac {
		return nil
	}
	if o.ProcRoot == "" {
		o.ProcRoot = "/proc"
	}
	if o.Pid == 0 {
		o.Pid = os.Getpid()
	}
	if o.Pid == 1 || strings.TrimSpace(string(readText(filepath.Join(o.ProcRoot, "1", "comm")))) != "systemd" {
		return nil
	}
	entries, err := os.ReadDir(o.ProcRoot)
	if err != nil {
		return nil
	}
	var updates, fail2ban bool
	n := 0
	for _, e := range entries {
		if !isPid(e.Name()) {
			continue
		}
		if n++; n > maxProcesses {
			break
		}
		switch processName(filepath.Join(o.ProcRoot, e.Name(), "cmdline")) {
		case "unattended-upgrade-shutdown":
			updates = true
		case "fail2ban-server":
			fail2ban = true
		}
	}
	h := &state.HostHardening{SecurityUpdates: state.HardeningUnknown, Fail2ban: onOff(fail2ban)}
	if o.Engine != nil {
		if info, err := o.Engine(ctx); err == nil && debianFamily(info.OperatingSystem) {
			h.SecurityUpdates = onOff(updates)
		}
	}
	return h
}

func onOff(on bool) state.HardeningState {
	if on {
		return state.HardeningOn
	}
	return state.HardeningOff
}

// debianFamily reports whether Docker's OS name ("Ubuntu 24.04.1 LTS",
// "Debian GNU/Linux 12 (bookworm)") is one the installer hardens.
func debianFamily(osName string) bool {
	s := strings.ToLower(osName)
	return strings.HasPrefix(s, "debian") || strings.HasPrefix(s, "ubuntu")
}

func isPid(name string) bool {
	if name == "" || len(name) > 10 {
		return false
	}
	for _, r := range name {
		if r < '0' || r > '9' {
			return false
		}
	}
	return true
}

// processName is the program a process runs, from its argv: the base name
// of argv[0], or of argv[1] when argv[0] is an interpreter (both services
// are Python scripts: "/usr/bin/python3 /usr/bin/fail2ban-server -xf start").
func processName(cmdline string) string {
	f, err := os.Open(cmdline) //nolint:gosec // /proc/<pid>/cmdline, pid checked by isPid
	if err != nil {
		return ""
	}
	defer func() { _ = f.Close() }()
	data, err := io.ReadAll(io.LimitReader(f, 4096))
	if err != nil {
		return ""
	}
	data = bytes.TrimRight(data, "\x00")
	if len(data) == 0 {
		// Kernel threads have no argv.
		return ""
	}
	args := bytes.Split(data, []byte{0})
	name := filepath.Base(string(args[0]))
	if strings.HasPrefix(name, "python") && len(args) > 1 {
		for _, a := range args[1:] {
			if !bytes.HasPrefix(a, []byte("-")) {
				return filepath.Base(string(a))
			}
		}
	}
	return name
}
