package servertest

import (
	"os"
	"path/filepath"
	"testing"
)

func writeFile(t *testing.T, path, content string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
}

func TestUsableCores(t *testing.T) {
	cases := []struct {
		name     string
		affinity int
		files    map[string]string // relative to a root holding proc/ and cg/
		want     int
	}{
		{"no cgroup files: affinity", 12, nil, 12},
		{"v2 quota on the root", 12, map[string]string{"cg/cpu.max": "200000 100000\n"}, 2},
		{"v2 no limit", 12, map[string]string{"cg/cpu.max": "max 100000\n"}, 12},
		{"v2 fractional quota rounds up", 12, map[string]string{"cg/cpu.max": "150000 100000\n"}, 2},
		{"v2 tiny quota stays at 1", 12, map[string]string{"cg/cpu.max": "10000 100000\n"}, 1},
		{"affinity below the quota", 2, map[string]string{"cg/cpu.max": "800000 100000\n"}, 2},
		{"v2 limit on a parent of the own cgroup (dind /init)", 12, map[string]string{
			"proc/self/cgroup": "0::/init\n",
			"cg/cpu.max":       "200000 100000\n",
			"cg/init/cpu.max":  "max 100000\n",
		}, 2},
		{"v2 tightest level wins", 12, map[string]string{
			"proc/self/cgroup":        "0::/system.slice/launchroomd.service\n",
			"cg/cpu.max":              "max 100000\n",
			"cg/system.slice/cpu.max": "400000 100000\n",
			"cg/system.slice/launchroomd.service/cpu.max": "300000 100000\n",
		}, 3},
		{"own cgroup path leaving the root is ignored", 12, map[string]string{
			"proc/self/cgroup": "0::/../../etc\n",
			"cg/cpu.max":       "400000 100000\n",
		}, 4},
		{"v1 cfs quota", 12, map[string]string{
			"cg/cpu,cpuacct/cpu.cfs_quota_us":  "250000\n",
			"cg/cpu,cpuacct/cpu.cfs_period_us": "100000\n",
		}, 3},
		{"v1 no limit", 12, map[string]string{
			"cg/cpu/cpu.cfs_quota_us":  "-1\n",
			"cg/cpu/cpu.cfs_period_us": "100000\n",
		}, 12},
		{"garbage is no limit", 12, map[string]string{"cg/cpu.max": "lots\n"}, 12},
		{"zero affinity stays at 1", 0, nil, 1},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			root := t.TempDir()
			for rel, content := range c.files {
				writeFile(t, filepath.Join(root, rel), content)
			}
			got := UsableCores(c.affinity, filepath.Join(root, "proc"), filepath.Join(root, "cg"))
			if got != c.want {
				t.Fatalf("UsableCores = %d, want %d", got, c.want)
			}
		})
	}
}

func TestRunUsesUsableCores(t *testing.T) {
	proc, cg := t.TempDir(), t.TempDir()
	writeStat(t, proc, "cpu  100 0 0 800 0 0 0 100 0 0\n")
	writeFile(t, filepath.Join(cg, "cpu.max"), "200000 100000\n")
	tester := New(Options{Dir: t.TempDir(), ProcRoot: proc, CgroupRoot: cg, Affinity: 12, Free: plenty, Phases: short})
	res, err := tester.Run(t.Context())
	if err != nil {
		t.Fatal(err)
	}
	if res.CPU == nil || res.CPU.Cores != 2 {
		t.Fatalf("cpu %+v", res.CPU)
	}
}
