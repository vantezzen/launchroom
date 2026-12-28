package config

import (
	"errors"
	"io/fs"
	"log/slog"
	"os"
	"regexp"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	cpKey = "ed25519:Kay64UG8yvCyLhqU000LxzYeUm0L/hLIl5S8kyKWbdc="
	token = "lr_jt_Zm9vYmFyYmF6cXV4cXV1eA"
)

func envOf(m map[string]string) Lookup {
	return func(k string) (string, bool) { v, ok := m[k]; return v, ok }
}

func noFile(p string) ([]byte, error) {
	if p == "/data/cp-key" {
		return []byte(cpKey + "\n"), nil
	}
	return nil, errors.New("no file")
}

func TestLoadDefaultsAndEnv(t *testing.T) {
	cfg, err := Load(nil, envOf(map[string]string{
		EnvControlPlaneURL: "https://dash.example.com/",
		EnvCPKey:           cpKey,
		EnvJoinToken:       token,
	}), noFile)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.ControlPlaneURL.String() != "https://dash.example.com" {
		t.Errorf("url = %s", cfg.ControlPlaneURL)
	}
	if cfg.DataDir != "/data" || cfg.KeysDir() != "/data/keys" {
		t.Errorf("data dir = %s", cfg.DataDir)
	}
	if cfg.JoinToken.Reveal() != token || len(cfg.PinnedCPKey) != 32 {
		t.Error("token or key not loaded")
	}
	if cfg.LogLevel != slog.LevelInfo {
		t.Errorf("level = %v", cfg.LogLevel)
	}
	if cfg.Firewall != "enforce" || len(cfg.FirewallAllowPrivate) != 0 {
		t.Errorf("firewall = %q %v", cfg.Firewall, cfg.FirewallAllowPrivate)
	}
}

func TestLoadHostHints(t *testing.T) {
	// The installer's macOS hints (D53): a known OS is kept, anything else ignored.
	for v, want := range map[string]string{"darwin": "darwin", " Darwin ": "darwin", "linux": "linux", "": "", "windows": "", "$(x)": ""} {
		cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvHostOS: v, EnvHostModel: " Mac mini "}), noFile)
		if err != nil {
			t.Fatal(err)
		}
		if string(cfg.HostOS) != want || cfg.HostModel != "Mac mini" {
			t.Errorf("LR_HOST_OS=%q: %q %q", v, cfg.HostOS, cfg.HostModel)
		}
	}
}

func TestLoadFirewall(t *testing.T) {
	cfg, err := Load(nil, envOf(map[string]string{
		EnvControlPlaneURL: "https://dash.example.com", EnvFirewall: "OFF", EnvFirewallAllowPrivate: "192.168.1.0/24, 10.20.0.0/16",
	}), noFile)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.Firewall != "off" || len(cfg.FirewallAllowPrivate) != 2 || cfg.FirewallAllowPrivate[1].String() != "10.20.0.0/16" {
		t.Fatalf("firewall = %q %v", cfg.Firewall, cfg.FirewallAllowPrivate)
	}
}

func TestFlagsOverrideEnv(t *testing.T) {
	cfg, err := Load([]string{"--control-plane-url", "http://cp.localhost:8080", "--data-dir", "/srv/daemon", "--log-level", "debug"},
		envOf(map[string]string{EnvControlPlaneURL: "https://ignored.example.com", EnvDataDir: "/ignored"}), noFile)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.ControlPlaneURL.Host != "cp.localhost:8080" || cfg.DataDir != "/srv/daemon" || cfg.LogLevel != slog.LevelDebug {
		t.Errorf("cfg = %+v", cfg)
	}
}

func TestJoinTokenFromFile(t *testing.T) {
	read := func(p string) ([]byte, error) {
		if p != "/run/secrets/join" {
			t.Fatalf("read %s", p)
		}
		return []byte(token + "\n"), nil
	}
	cfg, err := Load(nil, envOf(map[string]string{
		EnvControlPlaneURL: "https://dash.example.com", EnvCPKey: cpKey, EnvJoinTokenFile: "/run/secrets/join",
	}), read)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.JoinToken.Reveal() != token {
		t.Fatal("token not read from file")
	}
}

func TestCPKeyFromFile(t *testing.T) {
	read := func(p string) ([]byte, error) {
		switch p {
		case "/data/cp-key":
			return []byte(cpKey + "\n"), nil
		case "/run/secrets/join":
			return []byte(token), nil
		}
		return nil, fs.ErrNotExist
	}
	cfg, err := Load(nil, envOf(map[string]string{
		EnvControlPlaneURL: "https://dash.example.com", EnvCPKeyFile: "/data/cp-key", EnvJoinTokenFile: "/run/secrets/join",
	}), read)
	if err != nil {
		t.Fatal(err)
	}
	if len(cfg.PinnedCPKey) != 32 {
		t.Fatal("key not read from file")
	}
	// Env and file may both be set if they agree (dev: .env + data volume).
	if _, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvCPKey: cpKey, EnvCPKeyFile: "/data/cp-key"}), read); err != nil {
		t.Fatal(err)
	}
	// Env set, file missing → env.
	cfg, err = Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvCPKey: cpKey, EnvCPKeyFile: "/data/missing"}), read)
	if err != nil || len(cfg.PinnedCPKey) != 32 {
		t.Fatalf("env fallback: %v", err)
	}
	// A missing key file is "unset": fine once enrolled (no token) ...
	cfg, err = Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvCPKeyFile: "/data/missing"}), read)
	if err != nil || cfg.PinnedCPKey != nil {
		t.Fatalf("cfg=%+v err=%v", cfg, err)
	}
	// ... but enrolling without it is refused.
	_, err = Load(nil, envOf(map[string]string{
		EnvControlPlaneURL: "https://dash.example.com", EnvCPKeyFile: "/data/missing", EnvJoinTokenFile: "/run/secrets/join",
	}), read)
	if err == nil || !strings.Contains(err.Error(), EnvCPKeyFile) {
		t.Fatalf("err = %v", err)
	}
}

func TestIngressDefaults(t *testing.T) {
	cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com"}), noFile)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.AskAddr.String() != DefaultAskAddr || cfg.AccessLogAddr.String() != DefaultAccessLogAddr || cfg.HTTPSRedirectPort != 443 {
		t.Fatalf("cfg = %+v", cfg)
	}
}

func TestLoadErrors(t *testing.T) {
	base := map[string]string{EnvControlPlaneURL: "https://dash.example.com"}
	with := func(kv ...string) map[string]string {
		m := map[string]string{}
		for k, v := range base {
			m[k] = v
		}
		for i := 0; i < len(kv); i += 2 {
			m[kv[i]] = kv[i+1]
		}
		return m
	}
	cases := []struct {
		name string
		args []string
		env  map[string]string
		want string
	}{
		{"missing url", nil, map[string]string{}, "control-plane URL is required"},
		{"ftp url", nil, with(EnvControlPlaneURL, "ftp://x"), "must be http(s)"},
		{"url with creds", nil, with(EnvControlPlaneURL, "https://u:p@x"), "credentials"},
		{"url with query", nil, with(EnvControlPlaneURL, "https://x/?a=b"), "query"},
		{"relative data dir", nil, with(EnvDataDir, "data"), "absolute"},
		{"bad cp key", nil, with(EnvCPKey, "ed25519:nope"), EnvCPKey},
		{"token without cp key", nil, with(EnvJoinToken, token), "requires " + EnvCPKey},
		{"token and file", nil, with(EnvCPKey, cpKey, EnvJoinToken, token, EnvJoinTokenFile, "/x"), "only one"},
		{"bad token", nil, with(EnvCPKey, cpKey, EnvJoinToken, "short"), "invalid format"},
		{"relative token file", nil, with(EnvCPKey, cpKey, EnvJoinTokenFile, "token.txt"), "absolute"},
		{"unreadable token file", nil, with(EnvCPKey, cpKey, EnvJoinTokenFile, "/missing"), "read"},
		{"token as flag", []string{"--join-token", token}, with(EnvCPKey, cpKey), "only accepted via"},
		{"stray args", []string{"extra"}, base, "unexpected arguments"},
		{"bad log level", []string{"--log-level", "loud"}, base, "log level"},
		{"key and differing key file", nil, with(EnvCPKey, "ed25519:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=", EnvCPKeyFile, "/data/cp-key"), "different keys"},
		{"relative key file", nil, with(EnvCPKeyFile, "cp-key"), "absolute"},
		{"unreadable key file", nil, with(EnvCPKeyFile, "/x"), "read " + EnvCPKeyFile},
		{"public ask addr", nil, with(EnvAskAddr, "0.0.0.0:2021"), "loopback"},
		{"public access log addr", nil, with(EnvAccessLogAddr, "0.0.0.0:2022"), "loopback"},
		{"public wake addr", nil, with(EnvWakeAddr, "0.0.0.0:2024"), "loopback"},
		{"bad https port", nil, with(EnvHTTPSRedirectPort, "0"), EnvHTTPSRedirectPort},
		{"bad firewall mode", nil, with(EnvFirewall, "permissive"), EnvFirewall},
		{"firewall allow-list not a cidr", nil, with(EnvFirewallAllowPrivate, "192.168.1.1"), EnvFirewallAllowPrivate},
		{"firewall allow-list host bits set", nil, with(EnvFirewallAllowPrivate, "192.168.1.5/24"), EnvFirewallAllowPrivate},
		{"firewall allow-list one bad entry", nil, with(EnvFirewallAllowPrivate, "192.168.1.0/24,nas.local"), EnvFirewallAllowPrivate},
		{"firewall allow-list everything", nil, with(EnvFirewallAllowPrivate, "0.0.0.0/0"), EnvFirewallAllowPrivate},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			_, err := Load(tc.args, envOf(tc.env), noFile)
			if err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("err = %v, want %q", err, tc.want)
			}
			if strings.Contains(err.Error(), token) {
				t.Fatal("error message leaks the token")
			}
		})
	}
}

func TestBackupConfig(t *testing.T) {
	cfg, err := Load(nil, envOf(map[string]string{
		EnvControlPlaneURL: "https://dash.example.com", EnvResticBinary: "/opt/restic", EnvBackupInsecureHosts: " MinIO , s3-dev ",
	}), noFile)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.ResticBinary != "/opt/restic" || strings.Join(cfg.BackupInsecureHosts, ",") != "minio,s3-dev" {
		t.Fatalf("cfg = %q %q", cfg.ResticBinary, cfg.BackupInsecureHosts)
	}
	if _, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvResticBinary: "restic"}), noFile); err == nil {
		t.Fatal("relative restic path accepted")
	}
}

func TestAllowedLocalUpstreams(t *testing.T) {
	base := map[string]string{EnvControlPlaneURL: "https://dash.example.com"}
	with := func(v string) map[string]string {
		m := map[string]string{EnvAllowedLocalUpstreams: v}
		for k, x := range base {
			m[k] = x
		}
		return m
	}
	cfg, err := Load(nil, envOf(base), noFile)
	if err != nil || len(cfg.AllowedLocalUpstreams) != 0 {
		t.Fatalf("default: %v %v", cfg.AllowedLocalUpstreams, err)
	}
	cfg, err = Load(nil, envOf(with(" 127.0.0.1:8000, [::1]:9000 ")), noFile)
	if err != nil || len(cfg.AllowedLocalUpstreams) != 2 || cfg.AllowedLocalUpstreams[0].String() != "127.0.0.1:8000" {
		t.Fatalf("parsed: %v %v", cfg.AllowedLocalUpstreams, err)
	}
	for _, bad := range []string{"localhost:8000", "127.0.0.1", "127.0.0.1:0", "0.0.0.0:80", "127.0.0.1:8000,nope"} {
		if _, err := Load(nil, envOf(with(bad)), noFile); err == nil || !strings.Contains(err.Error(), EnvAllowedLocalUpstreams) {
			t.Errorf("%q: err = %v", bad, err)
		}
	}
}

func TestLoadPublicIP(t *testing.T) {
	base := map[string]string{EnvControlPlaneURL: "https://dash.example.com"}
	cfg, err := Load(nil, envOf(base), noFile)
	if err != nil || cfg.PublicIPs != nil {
		t.Fatalf("defaults: %+v %v", cfg.PublicIPs, err)
	}
	with := func(k, v string) map[string]string {
		m := map[string]string{EnvControlPlaneURL: "https://dash.example.com"}
		m[k] = v
		return m
	}
	cfg, err = Load(nil, envOf(with(EnvPublicIPs, "93.184.216.34,2a01:4f8::1")), noFile)
	if err != nil || cfg.PublicIPs == nil || cfg.PublicIPs.IPv4 != "93.184.216.34" || cfg.PublicIPs.IPv6 != "2a01:4f8::1" {
		t.Fatalf("configured: %+v %v", cfg.PublicIPs, err)
	}
	if _, err := Load(nil, envOf(with(EnvPublicIPs, "172.18.0.1")), noFile); err == nil || !strings.Contains(err.Error(), EnvPublicIPs) {
		t.Errorf("private address accepted: %v", err)
	}
}

// LR_REMOTE_ACCESS: on, off or a list of kinds (D61, D67). Volume SFTP runs
// no shell or session, so LR_INTERACTIVE_SESSIONS doesn't gate it.
func TestRemoteAccessKinds(t *testing.T) {
	for v, want := range map[string][3]bool{
		"":                    {true, true, true},
		"on":                  {true, true, true},
		"off":                 {false, false, false},
		"ssh":                 {true, false, false},
		"volume":              {false, false, true},
		"ssh,volume":          {true, false, true},
		" Database , Volume ": {false, true, true},
	} {
		cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvRemoteAccess: strings.ReplaceAll(v, " ", "")}), noFile)
		if err != nil {
			t.Fatalf("%q: %v", v, err)
		}
		got := [3]bool{cfg.RemoteAccessAllowed("ssh"), cfg.RemoteAccessAllowed("database"), cfg.RemoteAccessAllowed("volume")}
		if got != want {
			t.Errorf("LR_REMOTE_ACCESS=%q: %v, want %v", v, got, want)
		}
	}
	for _, bad := range []string{"all", "ssh,ssh", "ssh,", "shell"} {
		if _, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvRemoteAccess: bad}), noFile); err == nil {
			t.Errorf("LR_REMOTE_ACCESS=%q accepted", bad)
		}
	}
	cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvInteractiveSessions: "off"}), noFile)
	if err != nil {
		t.Fatal(err)
	}
	if cfg.RemoteAccessAllowed("ssh") || cfg.RemoteAccessAllowed("database") || !cfg.RemoteAccessAllowed("volume") {
		t.Error("LR_INTERACTIVE_SESSIONS=off: only volume access stays")
	}
}

func TestRemoteAccessPorts(t *testing.T) {
	base := map[string]string{EnvControlPlaneURL: "https://dash.example.com"}
	cfg, err := Load(nil, envOf(base), noFile)
	if err != nil || cfg.RemoteAccessPorts != DefaultRemoteAccessPorts {
		t.Fatalf("default: %+v %v", cfg.RemoteAccessPorts, err)
	}
	base[EnvRemoteAccessPorts] = " 41000-41099 "
	if cfg, err = Load(nil, envOf(base), noFile); err != nil || cfg.RemoteAccessPorts != (PortRange{Lo: 41000, Hi: 41099}) {
		t.Fatalf("set: %+v %v", cfg.RemoteAccessPorts, err)
	}
	for _, bad := range []string{"80-90", "41000", "41099-41000", "40000-41000", "a-b"} {
		base[EnvRemoteAccessPorts] = bad
		if _, err := Load(nil, envOf(base), noFile); err == nil || !strings.Contains(err.Error(), EnvRemoteAccessPorts) {
			t.Errorf("%q accepted: %v", bad, err)
		}
	}
}

// Every switch is on by default, off with "off" and refuses anything else.
func TestLoadSwitches(t *testing.T) {
	for name, off := range map[string]func(Config) bool{
		EnvLinkProbe:          func(c Config) bool { return c.LinkProbeOff },
		EnvControlPlaneFollow: func(c Config) bool { return c.ControlPlaneFollowOff },
		EnvPublicIPDetect:     func(c Config) bool { return c.PublicIPDetectOff },
		EnvDataTransfers:      func(c Config) bool { return !c.DataTransfers },
		EnvHibernation:        func(c Config) bool { return c.HibernationOff },
	} {
		for v, want := range map[string]bool{"": false, "on": false, "ON": false, "off": true, "Off": true} {
			cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", name: v}), noFile)
			if err != nil || off(cfg) != want {
				t.Errorf("%s=%q: off=%v err=%v", name, v, off(cfg), err)
			}
		}
		if _, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", name: "maybe"}), noFile); err == nil {
			t.Errorf("%s=maybe accepted", name)
		}
	}
}

// daemon/README.md is the reference of launchroomd's environment: every
// variable config reads is listed there.
func TestEnvDocumented(t *testing.T) {
	readme, err := os.ReadFile("../../README.md")
	if err != nil {
		t.Fatal(err)
	}
	var src []byte
	for _, f := range []string{"config.go", "guard.go"} {
		b, err := os.ReadFile(f)
		if err != nil {
			t.Fatal(err)
		}
		src = append(src, b...)
	}
	for _, m := range regexp.MustCompile(`"(LR_[A-Z0-9_]+)"`).FindAllStringSubmatch(string(src), -1) {
		if !strings.Contains(string(readme), "`"+m[1]+"`") && !strings.Contains(string(readme), m[1]+"`") {
			t.Errorf("%s is not documented in daemon/README.md", m[1])
		}
	}
}

func TestLoadGuard(t *testing.T) {
	g, err := LoadGuard(envOf(map[string]string{}))
	if err != nil || g.Upstream != DefaultGuardUpstream || g.Listen != DefaultGuardListen || g.InteractiveSessions != "on" || g.LogLevel != slog.LevelInfo {
		t.Fatalf("defaults: %+v %v", g, err)
	}
	g, err = LoadGuard(envOf(map[string]string{EnvInteractiveSessions: "DATA", EnvGuardRootlessKitAPI: "/run/rk.sock", EnvSystemImageDigests: "caddy=sha256:" + strings.Repeat("a", 64)}))
	if err != nil || g.InteractiveSessions != "data" || g.RootlessKitAPI != "/run/rk.sock" || len(g.SystemImageDigests["caddy"]) != 1 {
		t.Fatalf("set: %+v %v", g, err)
	}
	for k, v := range map[string]string{EnvInteractiveSessions: "maybe", EnvSystemImageDigests: "caddy=latest", EnvLogLevel: "loud"} {
		if _, err := LoadGuard(envOf(map[string]string{k: v})); err == nil {
			t.Errorf("%s=%q accepted", k, v)
		}
	}
}

func TestWatchdogSetting(t *testing.T) {
	for in, want := range map[string]string{"": "on", "on": "on", "NOTIFY": "notify", " off ": "off"} {
		cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvWatchdog: in}), noFile)
		if err != nil || cfg.Watchdog != want {
			t.Errorf("LR_WATCHDOG=%q: got %q, %v; want %q", in, cfg.Watchdog, err, want)
		}
	}
	if _, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvWatchdog: "maybe"}), noFile); err == nil {
		t.Error("LR_WATCHDOG=maybe accepted")
	}
}

func TestParseHostInspection(t *testing.T) {
	now := time.Date(2026, 12, 7, 10, 0, 0, 0, time.UTC)
	in7 := now.AddDate(0, 0, 7).Format(time.RFC3339)
	cases := []struct {
		mode, until   string
		read, volumes bool
		problem       bool
	}{
		{"", "", false, false, false},
		{"off", in7, false, false, false},
		{"read", in7, true, false, false},
		{"READ,volumes", in7, true, true, false},
		{"on", in7, false, false, true},
		{"read", "", false, false, true},
		{"read", "tomorrow", false, false, true},
		{"read", now.Add(-time.Minute).Format(time.RFC3339), false, false, true},
		{"read", now.AddDate(0, 0, 40).Format(time.RFC3339), false, false, true},
		{"read", now.AddDate(0, 0, 30).Format(time.RFC3339), true, false, false},
	}
	for _, c := range cases {
		h, problem := ParseHostInspection(c.mode, c.until, now)
		if h.Read != c.read || h.Volumes != c.volumes || (problem != "") != c.problem {
			t.Errorf("%q %q: got %+v %q", c.mode, c.until, h, problem)
		}
		if h.Read && !h.On(now) {
			t.Errorf("%q %q: not on at now", c.mode, c.until)
		}
		if h.On(h.Until) || h.On(h.Until.Add(time.Second)) {
			t.Errorf("%q %q: still on at or after its expiry", c.mode, c.until)
		}
	}
}

func TestParseStandbyPorts(t *testing.T) {
	for in, want := range map[string][2]int{"": {18080, 18443}, "18081, 18444": {18081, 18444}, "1024,65535": {1024, 65535}} {
		got, err := ParseStandbyPorts(in)
		if err != nil || got != want {
			t.Errorf("%q: %v %v", in, got, err)
		}
	}
	for _, in := range []string{"80,443", "18080", "18080,18080", "2019,18443", "18080,2024", "5000,18443", "8000,18443", "x,y", "18080,70000", "1,2,3"} {
		if _, err := ParseStandbyPorts(in); err == nil {
			t.Errorf("%q accepted", in)
		}
	}
	cfg, err := Load(nil, envOf(map[string]string{EnvControlPlaneURL: "https://dash.example.com", EnvIngressStandbyPorts: "19080,19443"}), noFile)
	if err != nil || cfg.StandbyHTTPPort != 19080 || cfg.StandbyHTTPSPort != 19443 {
		t.Fatalf("%+v %v", cfg.StandbyHTTPPort, err)
	}
}

func TestParseCloudflareIPs(t *testing.T) {
	def, err := ParseCloudflareIPs("")
	if err != nil || len(def) != len(state.CloudflareRanges) {
		t.Fatalf("default = %v, %v", def, err)
	}
	if off, err := ParseCloudflareIPs("off"); err != nil || off != nil {
		t.Fatalf("off = %v, %v", off, err)
	}
	if got, err := ParseCloudflareIPs("172.16.0.0/12, 2001:db8::/32"); err != nil || len(got) != 2 {
		t.Fatalf("replace = %v, %v", got, err)
	}
	for _, bad := range []string{"0.0.0.0/0", "10.0.0.0/7", "::/0", "2001::/8", "10.0.0.1/8", "x", "10.0.0.0/8,", "fe80::%eth0/64"} {
		if _, err := ParseCloudflareIPs(bad); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}
