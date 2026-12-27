package state

import (
	"math"
	"time"
)

// ---- server_test: "Test this server" (D168) ----

// ServerTestSpec asks launchroomd to measure this server's CPU and disk for
// about a minute (daemon feature "serverTest"). The phases, sizes and time
// limits are launchroomd's own (internal/servertest), so the dashboard can't
// make a test longer or larger. One test runs at a time per server.
type ServerTestSpec struct {
	// Storage runs only the disk part, in a folder of its own on this
	// storage of the NodeState (feature "storage", D170).
	Storage StorageID `json:"storage,omitzero" lr:"feature=storage"`
}

// TaskType implements TaskSpec.
func (*ServerTestSpec) TaskType() TaskType { return TaskServerTest }

// Validate implements TaskSpec.
func (s *ServerTestSpec) Validate() error {
	var e errs
	if s.Storage != "" {
		e.check("storage", s.Storage)
	}
	return e.err()
}

// ServerTestSkip is why the disk part of a server test was left out.
type ServerTestSkip string

// Disk skip reasons.
const (
	// ServerTestLowSpace: less free space than the test file needs plus a margin.
	ServerTestLowSpace ServerTestSkip = "low_space"
	// ServerTestDiskFailed: the test file couldn't be written.
	ServerTestDiskFailed ServerTestSkip = "failed"
)

var serverTestSkips = []string{string(ServerTestLowSpace), string(ServerTestDiskFailed)}

// ProtocolSchema implements SchemaDescriber.
func (ServerTestSkip) ProtocolSchema() ScalarSchema { return enumSchema(serverTestSkips) }

// Validate checks the value.
func (v ServerTestSkip) Validate() error {
	return checkEnum("server test skip", string(v), serverTestSkips)
}

// ServerTestResult is TaskCompletion.serverTest: what one server test
// measured. A value that couldn't be measured is omitted.
type ServerTestResult struct {
	StartedAt  time.Time `json:"startedAt"`
	DurationMs int64     `json:"durationMs" jsonschema:"minimum=0"`
	// Arch is the CPU architecture (Go's GOARCH: amd64, arm64), which picks
	// the reference the dashboard compares with.
	Arch string          `json:"arch" jsonschema:"maxLength=16"`
	CPU  *ServerTestCPU  `json:"cpu,omitzero" jsonschema:"nullable"`
	Disk *ServerTestDisk `json:"disk,omitzero" jsonschema:"nullable"`
	// DiskSkipped is set when the disk part was left out.
	DiskSkipped ServerTestSkip `json:"diskSkipped,omitzero"`
}

// ServerTestCPU is the CPU part: the same compression work on one core,
// then on every core at once.
type ServerTestCPU struct {
	// Cores is the number of cores the all-core phase used.
	Cores int `json:"cores" jsonschema:"minimum=1,maximum=1024"`
	// SingleMBps is the work done on one core, in MB of input per second.
	SingleMBps float64 `json:"singleMbps" jsonschema:"minimum=0"`
	// AllMBps is the work done on all cores together.
	AllMBps float64 `json:"allMbps" jsonschema:"minimum=0"`
	// SingleSpreadPct is how much the single-core rate varied between
	// half-second slices (slowest against the median, 0–100): a dedicated
	// core stays within a few percent.
	SingleSpreadPct float64 `json:"singleSpreadPct" jsonschema:"minimum=0,maximum=100"`
	// StealPct is the CPU time other guests took during the all-core phase
	// (/proc/stat steal), 0–100; omitted when it couldn't be read.
	StealPct *float64 `json:"stealPct,omitzero" jsonschema:"nullable,minimum=0,maximum=100"`
}

// ServerTestDisk is the disk part, on the filesystem of launchroomd's data
// directory.
type ServerTestDisk struct {
	// WriteMBps is sequential writing including the final fsync.
	WriteMBps *float64 `json:"writeMbps,omitzero" jsonschema:"nullable,minimum=0"`
	// ReadMBps is sequential reading past the page cache (O_DIRECT);
	// omitted where the filesystem doesn't support it.
	ReadMBps *float64 `json:"readMbps,omitzero" jsonschema:"nullable,minimum=0"`
	// RandomReadIops is 4 KiB reads at random offsets per second (O_DIRECT).
	RandomReadIops *float64 `json:"randomReadIops,omitzero" jsonschema:"nullable,minimum=0"`
	// FsyncP50Ms and FsyncP99Ms are the latencies of a 4 KiB write plus fsync.
	FsyncP50Ms *float64 `json:"fsyncP50Ms,omitzero" jsonschema:"nullable,minimum=0"`
	FsyncP99Ms *float64 `json:"fsyncP99Ms,omitzero" jsonschema:"nullable,minimum=0"`
}

func (r *ServerTestResult) validate(e *errs) {
	p := "serverTest"
	if r.StartedAt.IsZero() {
		e.addf(p+".startedAt", "is required")
	}
	if r.DurationMs < 0 {
		e.addf(p+".durationMs", "must be >= 0")
	}
	if r.Arch == "" || len(r.Arch) > 16 {
		e.addf(p+".arch", "must be 1 to 16 bytes")
	}
	if r.DiskSkipped != "" {
		e.check(p+".diskSkipped", r.DiskSkipped)
	}
	if c := r.CPU; c != nil {
		if c.Cores < 1 || c.Cores > 1024 {
			e.addf(p+".cpu.cores", "must be between 1 and 1024")
		}
		for name, v := range map[string]float64{"singleMbps": c.SingleMBps, "allMbps": c.AllMBps} {
			if math.IsNaN(v) || math.IsInf(v, 0) || v < 0 {
				e.addf(p+".cpu."+name, "must be >= 0")
			}
		}
		checkFloat(e, p+".cpu.singleSpreadPct", &c.SingleSpreadPct, 100)
		checkFloat(e, p+".cpu.stealPct", c.StealPct, 100)
	}
	if d := r.Disk; d != nil {
		for name, v := range map[string]*float64{
			"writeMbps": d.WriteMBps, "readMbps": d.ReadMBps, "randomReadIops": d.RandomReadIops,
			"fsyncP50Ms": d.FsyncP50Ms, "fsyncP99Ms": d.FsyncP99Ms,
		} {
			checkFloat(e, p+".disk."+name, v, math.MaxFloat64)
		}
	}
}
