package hostinfo

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// fakeProc writes /proc/<pid>/{comm,cmdline} for each process (argv joined by NUL).
func fakeProc(t *testing.T, procs map[string][]string) string {
	t.Helper()
	root := t.TempDir()
	for pid, argv := range procs {
		dir := filepath.Join(root, pid)
		if err := os.MkdirAll(dir, 0o750); err != nil {
			t.Fatal(err)
		}
		comm := filepath.Base(argv[0])
		if err := os.WriteFile(filepath.Join(dir, "comm"), []byte(comm+"\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, "cmdline"), []byte(strings.Join(argv, "\x00")+"\x00"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	// Not processes: skipped.
	_ = os.MkdirAll(filepath.Join(root, "sys"), 0o750)
	_ = os.WriteFile(filepath.Join(root, "loadavg"), []byte("0.1 0.1 0.1 1/100 1\n"), 0o600)
	return root
}

func engine(osName string, err error) func(context.Context) (docker.EngineInfo, error) {
	return func(context.Context) (docker.EngineInfo, error) {
		return docker.EngineInfo{OperatingSystem: osName}, err
	}
}

func TestHardening(t *testing.T) {
	ubuntu := engine("Ubuntu 24.04.1 LTS", nil)
	hardened := map[string][]string{
		"1":    {"systemd"},
		"612":  {"/usr/bin/python3", "/usr/share/unattended-upgrades/unattended-upgrade-shutdown", "--wait-for-signal"},
		"731":  {"/usr/bin/python3", "/usr/bin/fail2ban-server", "-xf", "start"},
		"900":  {"/usr/sbin/sshd", "-D"},
		"4242": {"/usr/local/bin/launchroomd"},
	}
	bare := map[string][]string{
		"1":    {"systemd"},
		"900":  {"/usr/sbin/sshd", "-D"},
		"4242": {"/usr/local/bin/launchroomd"},
	}
	cases := []struct {
		name  string
		procs map[string][]string
		o     HardeningOptions
		want  *state.HostHardening
	}{
		{"both running on Ubuntu", hardened, HardeningOptions{Engine: ubuntu}, &state.HostHardening{SecurityUpdates: state.HardeningOn, Fail2ban: state.HardeningOn}},
		{"neither running on Debian", bare, HardeningOptions{Engine: engine("Debian GNU/Linux 12 (bookworm)", nil)}, &state.HostHardening{SecurityUpdates: state.HardeningOff, Fail2ban: state.HardeningOff}},
		{"fail2ban only, on Fedora: updates unknown", map[string][]string{"1": {"systemd"}, "731": {"/usr/bin/python3", "-s", "/usr/bin/fail2ban-server", "-xf", "start"}}, HardeningOptions{Engine: engine("Fedora Linux 41 (Server Edition)", nil)}, &state.HostHardening{SecurityUpdates: state.HardeningUnknown, Fail2ban: state.HardeningOn}},
		{"Docker's OS name unreadable", hardened, HardeningOptions{Engine: engine("", errors.New("down"))}, &state.HostHardening{SecurityUpdates: state.HardeningUnknown, Fail2ban: state.HardeningOn}},
		{"own PID namespace (dind dev server)", map[string][]string{"1": {"docker-init"}, "7": {"/usr/bin/python3", "/usr/bin/fail2ban-server"}}, HardeningOptions{Engine: ubuntu}, nil},
		{"launchroomd is PID 1", hardened, HardeningOptions{Engine: ubuntu, Pid: 1}, nil},
		{"a Mac", hardened, HardeningOptions{Engine: ubuntu, Mac: true}, nil},
		{"no systemd (OpenRC)", map[string][]string{"1": {"openrc-init"}}, HardeningOptions{Engine: engine("Alpine Linux v3.21", nil)}, nil},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			o := tc.o
			o.ProcRoot = fakeProc(t, tc.procs)
			if o.Pid == 0 {
				o.Pid = 4242
			}
			got := Hardening(context.Background(), o)
			switch {
			case tc.want == nil && got != nil:
				t.Fatalf("want nil, got %+v", got)
			case tc.want != nil && (got == nil || *got != *tc.want):
				t.Fatalf("want %+v, got %+v", tc.want, got)
			}
			if got != nil {
				if err := got.SecurityUpdates.Validate(); err != nil {
					t.Fatal(err)
				}
			}
		})
	}
}

func TestHardeningWithoutProc(t *testing.T) {
	if h := Hardening(context.Background(), HardeningOptions{ProcRoot: filepath.Join(t.TempDir(), "missing"), Pid: 9}); h != nil {
		t.Fatalf("want nil, got %+v", h)
	}
}

func TestProcessName(t *testing.T) {
	dir := t.TempDir()
	for argv, want := range map[string]string{
		"/usr/sbin/sshd\x00-D\x00":                                                        "sshd",
		"/usr/bin/python3\x00/usr/bin/fail2ban-server":                                    "fail2ban-server",
		"python3.12\x00-u\x00/opt/x/unattended-upgrade-shutdown\x00--wait-for-signal\x00": "unattended-upgrade-shutdown",
		"": "",
	} {
		p := filepath.Join(dir, "cmdline")
		if err := os.WriteFile(p, []byte(argv), 0o600); err != nil {
			t.Fatal(err)
		}
		if got := processName(p); got != want {
			t.Errorf("%q: got %q, want %q", argv, got, want)
		}
	}
	if processName(filepath.Join(dir, "none")) != "" {
		t.Error("missing file should give an empty name")
	}
}
