package metrics

import (
	"bufio"
	"bytes"
	"context"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type hostReading struct {
	cpuPct, stealPct, iowaitPct, load1     *float64
	buildCPU                               *float64
	components                             map[state.SystemComponent]*componentReading
	memUsed, memTotal, diskUsed, diskTotal *float64
	rxBps, txBps                           *float64
}

// CPUTimes are the aggregate jiffies of /proc/stat's "cpu" line.
type CPUTimes struct{ Total, Idle, IOWait, Steal uint64 }

// CPUShares are percentages of all CPUs' time between two readings.
type CPUShares struct {
	// Busy is everything but idle and iowait (steal included).
	Busy float64
	// Steal is time the hypervisor ran other guests while this one wanted to run.
	Steal float64
	// IOWait is idle time with disk I/O outstanding.
	IOWait float64
}

// Since returns the shares between prev and t; ok=false when the counters
// didn't advance or went backwards.
func (t CPUTimes) Since(prev CPUTimes) (CPUShares, bool) {
	if t.Total <= prev.Total || t.Idle < prev.Idle || t.Steal < prev.Steal || t.IOWait < prev.IOWait {
		return CPUShares{}, false
	}
	dt := float64(t.Total - prev.Total)
	pct := func(v uint64) float64 { return min(100, max(0, float64(v)/dt*100)) }
	return CPUShares{
		Busy:   pct(t.Total - prev.Total - (t.Idle - prev.Idle)),
		Steal:  pct(t.Steal - prev.Steal),
		IOWait: pct(t.IOWait - prev.IOWait),
	}, true
}

type netCounters struct{ rx, tx uint64 }

func ptr(v float64) *float64 { return &v }

func (c *Collector) read(rel string) ([]byte, bool) {
	f, err := os.Open(filepath.Join(c.o.ProcRoot, rel)) //nolint:gosec // fixed /proc paths
	if err != nil {
		return nil, false
	}
	defer func() { _ = f.Close() }()
	data, err := io.ReadAll(io.LimitReader(f, 1<<20))
	return data, err == nil
}

func (c *Collector) sampleHost(ctx context.Context, now time.Time) hostReading {
	var h hostReading
	if cur, ok := c.cpuTimes(); ok {
		if p := c.prevCPU; p != nil {
			if sh, ok := cur.Since(*p); ok {
				h.cpuPct, h.stealPct, h.iowaitPct = ptr(sh.Busy), ptr(sh.Steal), ptr(sh.IOWait)
			}
		}
		c.prevCPU = &cur
	}
	if total, avail, ok := c.memory(); ok {
		h.memTotal, h.memUsed = ptr(float64(total)), ptr(float64(max(total-avail, 0)))
	}
	if c.o.Disk != nil {
		if fs, ok := c.o.Disk(ctx); ok && fs.TotalMB > 0 {
			h.diskTotal, h.diskUsed = ptr(float64(fs.TotalMB)), ptr(float64(max(fs.TotalMB-fs.FreeMB, 0)))
		}
	}
	if counters, ok := c.netCounters(); ok {
		if c.prevNet != nil {
			if secs := now.Sub(c.prevNetT).Seconds(); secs >= 1 {
				var rx, tx uint64
				for name, cur := range counters {
					prev, seen := c.prevNet[name]
					if !seen || cur.rx < prev.rx || cur.tx < prev.tx {
						continue // new interface or counter reset
					}
					rx += cur.rx - prev.rx
					tx += cur.tx - prev.tx
				}
				h.rxBps, h.txBps = ptr(float64(rx)/secs), ptr(float64(tx)/secs)
			}
		}
		c.prevNet, c.prevNetT = counters, now
	}
	h.load1 = c.load1()
	return h
}

// cpuTimes reads the aggregate CPU times of /proc/stat.
func (c *Collector) cpuTimes() (CPUTimes, bool) {
	data, ok := c.read("stat")
	if !ok {
		return CPUTimes{}, false
	}
	return ParseCPUTimes(data)
}

// ParseCPUTimes parses the aggregate "cpu" line of /proc/stat: total of
// user, nice, system, idle, iowait, irq, softirq, steal (guest time is
// included in user); idle = idle + iowait. Kernels or hypervisors without
// steal accounting report 0 there (or omit the field).
func ParseCPUTimes(data []byte) (CPUTimes, bool) {
	line, _, _ := bytes.Cut(data, []byte("\n"))
	f := strings.Fields(string(line))
	if len(f) < 5 || f[0] != "cpu" {
		return CPUTimes{}, false
	}
	var t CPUTimes
	for i, s := range f[1:min(len(f), 9)] {
		v, err := strconv.ParseUint(s, 10, 64)
		if err != nil {
			return CPUTimes{}, false
		}
		t.Total += v
		switch i {
		case 3:
			t.Idle += v
		case 4:
			t.Idle += v
			t.IOWait = v
		case 7:
			t.Steal = v
		}
	}
	return t, true
}

// memory returns MemTotal and MemAvailable in MB.
func (c *Collector) memory() (total, avail int64, ok bool) {
	data, ok := c.read("meminfo")
	if !ok {
		return 0, 0, false
	}
	m, ok := hostinfo.ParseMemInfo(data)
	return m.TotalMB, m.AvailableMB, ok
}

// netCounters parses /proc/net/dev (receive bytes is the 1st, transmit bytes
// the 9th number after the interface name).
func (c *Collector) netCounters() (map[string]netCounters, bool) {
	data, ok := c.read(filepath.Join("net", "dev"))
	if !ok {
		return nil, false
	}
	out := map[string]netCounters{}
	sc := bufio.NewScanner(bytes.NewReader(data))
	for sc.Scan() {
		name, rest, found := strings.Cut(sc.Text(), ":")
		if !found {
			continue
		}
		name = strings.TrimSpace(name)
		if name == "" || strings.Contains(name, "|") || hostinfo.VirtualInterface(name) {
			continue
		}
		f := strings.Fields(rest)
		if len(f) < 9 {
			continue
		}
		rx, err1 := strconv.ParseUint(f[0], 10, 64)
		tx, err2 := strconv.ParseUint(f[8], 10, 64)
		if err1 != nil || err2 != nil {
			continue
		}
		out[name] = netCounters{rx: rx, tx: tx}
	}
	return out, true
}

func (c *Collector) load1() *float64 {
	data, ok := c.read("loadavg")
	if !ok {
		return nil
	}
	f := strings.Fields(string(data))
	if len(f) < 1 {
		return nil
	}
	v, err := strconv.ParseFloat(f[0], 64)
	if err != nil || v < 0 || v > 1e6 {
		return nil
	}
	return &v
}
