package servertest

import (
	"bufio"
	"bytes"
	"math"
	"os"
	"path/filepath"
	"strconv"
	"strings"
)

// UsableCores is the number of cores this process may use: the smaller of
// the CPUs in its affinity mask and its CPU quota (cgroup v2 cpu.max on the
// process's cgroup and every parent up to the mount, or cgroup v1
// cpu.cfs_quota_us / cpu.cfs_period_us), rounded up, at least 1. A server
// whose cgroup (LXC, a container, a systemd slice) caps it at 2 CPUs on a
// 12-core host gets 2, so the all-core phase isn't compared against cores
// it can never use.
func UsableCores(affinity int, procRoot, cgroupRoot string) int {
	n := max(affinity, 1)
	if quota, ok := cgroupQuota(procRoot, cgroupRoot); ok {
		n = min(n, int(math.Ceil(quota)))
	}
	return min(max(n, 1), maxCores)
}

// cgroupQuota returns the tightest CPU quota in cores (ok=false: none).
func cgroupQuota(procRoot, cgroupRoot string) (float64, bool) {
	best, found := 0.0, false
	take := func(q float64, ok bool) {
		if ok && (!found || q < best) {
			best, found = q, true
		}
	}
	// cgroup v2: walk from the process's own cgroup up to the mount root.
	// Inside a private cgroup namespace the process often sits in a child
	// (dind's /init) whose cpu.max is "max" while the limit is on the root.
	dir := filepath.Clean(cgroupRoot)
	if rel, ok := ownCgroupV2(procRoot); ok {
		dir = filepath.Join(cgroupRoot, rel)
	}
	for {
		take(readCPUMax(filepath.Join(dir, "cpu.max")))
		if dir == filepath.Clean(cgroupRoot) {
			break
		}
		parent := filepath.Dir(dir)
		if parent == dir {
			break
		}
		dir = parent
	}
	// cgroup v1, the mount root only (a container's own cgroup there).
	for _, sub := range []string{"cpu", "cpu,cpuacct"} {
		take(readCFS(filepath.Join(cgroupRoot, sub)))
	}
	return best, found
}

// ownCgroupV2 reads the unified ("0::") path from /proc/self/cgroup. A path
// that leaves the root ("..") is refused.
func ownCgroupV2(procRoot string) (string, bool) {
	data, err := os.ReadFile(filepath.Join(procRoot, "self", "cgroup")) //nolint:gosec // /proc under the configured root
	if err != nil {
		return "", false
	}
	sc := bufio.NewScanner(bytes.NewReader(data))
	for sc.Scan() {
		rest, ok := strings.CutPrefix(sc.Text(), "0::")
		if !ok {
			continue
		}
		rel := filepath.Clean("/" + strings.TrimSpace(rest))
		if strings.Contains(rel, "..") {
			return "", false
		}
		return rel, true
	}
	return "", false
}

// readCPUMax parses cgroup v2 cpu.max ("200000 100000"; "max 100000" is no limit).
func readCPUMax(path string) (float64, bool) {
	data, err := os.ReadFile(path) //nolint:gosec // a cgroup file under the configured root
	if err != nil {
		return 0, false
	}
	f := strings.Fields(string(data))
	if len(f) < 1 || f[0] == "max" {
		return 0, false
	}
	period := 100000.0
	if len(f) > 1 {
		p, err := strconv.ParseFloat(f[1], 64)
		if err != nil {
			return 0, false
		}
		period = p
	}
	return quotaCores(f[0], period)
}

// readCFS parses cgroup v1 cpu.cfs_quota_us and cpu.cfs_period_us (-1: no limit).
func readCFS(dir string) (float64, bool) {
	q, err := os.ReadFile(filepath.Join(dir, "cpu.cfs_quota_us")) //nolint:gosec // a cgroup file under the configured root
	if err != nil {
		return 0, false
	}
	p, err := os.ReadFile(filepath.Join(dir, "cpu.cfs_period_us")) //nolint:gosec // a cgroup file under the configured root
	if err != nil {
		return 0, false
	}
	period, err := strconv.ParseFloat(strings.TrimSpace(string(p)), 64)
	if err != nil {
		return 0, false
	}
	return quotaCores(strings.TrimSpace(string(q)), period)
}

func quotaCores(quota string, period float64) (float64, bool) {
	q, err := strconv.ParseFloat(quota, 64)
	if err != nil || q <= 0 || period <= 0 {
		return 0, false
	}
	return q / period, true
}
