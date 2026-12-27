package storagevol

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	// Entrypoint is the only program of the tools image launchroomd runs.
	Entrypoint = "/storage-tools"
	// Device is where the format and identify helpers find their one disk.
	Device = "/dev/target"
	// SourceMount is where the data helper reads.
	SourceMount = "/source"
	// TargetMount is where the data helper writes.
	TargetMount = "/target"
	// Root is the storage's root in the probe and setup helpers.
	Root = names.StorageMount

	helperPids   = 64
	smallMemory  = 128 << 20
	copyMemory   = 512 << 20
	copyCPUShare = 512
)

// Verb is what a helper does.
type Verb string

// Verbs. VerbNone is the setup helper, which is never started.
const (
	VerbNone     Verb = ""
	VerbProbe    Verb = "probe"
	VerbFormat   Verb = "format"
	VerbIdentify Verb = "identify"
	VerbCopy     Verb = "copy"
	VerbEmpty    Verb = "empty"
	VerbMeasure  Verb = "measure"
	VerbSpeed    Verb = "speed"
	// VerbReadAttributes and VerbWriteAttributes print and set the extended
	// attributes of a volume's files. launchroomd is attached to them: the
	// list goes through no log.
	VerbReadAttributes  Verb = "read-attributes"
	VerbWriteAttributes Verb = "write-attributes"
	// VerbVerify reads the files of a list back from the disk and compares
	// their content. It changes nothing.
	VerbVerify Verb = "verify"
	// VerbCheck tries on an empty throwaway folder what services need from a
	// share: writes that last, file owners, locks and extended attributes.
	VerbCheck Verb = "check"
)

// Attached reports whether launchroomd is attached to the helper's streams.
func (v Verb) Attached() bool { return v == VerbReadAttributes || v.takesList() }

// takesList: launchroomd sends it a list of files.
func (v Verb) takesList() bool { return v == VerbWriteAttributes || v == VerbVerify }

// Command is the typed argv of a helper.
type Command struct {
	Verb Verb
	// Format and identify: the disk as the server sees it.
	Disk state.StorageDevice
	UUID state.FilesystemUUID
	// Copy: the pass, and the start of the first pass (zero: compare the
	// content of files that look equal, because no fence can be trusted).
	Pass  state.VolumeCopyPass
	Fence time.Time
}

// Args is the argv.
func (c Command) Args() []string {
	switch c.Verb {
	case VerbNone:
		return nil
	case VerbFormat, VerbIdentify:
		out := []string{string(c.Verb), "--device=" + string(c.Disk.Device), "--size=" + strconv.FormatInt(c.Disk.SizeBytes, 10), "--serial=" + c.Disk.Serial}
		if c.Verb == VerbFormat {
			out = append(out, "--uuid="+string(c.UUID))
		}
		return out
	case VerbCopy:
		out := []string{string(c.Verb), string(c.Pass)}
		if !c.Fence.IsZero() {
			out = append(out, "--fence="+c.Fence.UTC().Format(time.RFC3339Nano))
		}
		return out
	case VerbProbe, VerbEmpty, VerbMeasure, VerbSpeed, VerbReadAttributes, VerbWriteAttributes, VerbVerify, VerbCheck:
	}
	return []string{string(c.Verb)}
}

// ParseCommand is the strict inverse of Args.
func ParseCommand(args []string) (Command, error) {
	bad := errors.New("not a storage helper command")
	if len(args) == 0 {
		return Command{}, nil
	}
	c := Command{Verb: Verb(args[0])}
	flags := map[string]string{}
	for i, a := range args[1:] {
		if c.Verb == VerbCopy && i == 0 {
			c.Pass = state.VolumeCopyPass(a)
			if c.Pass.Validate() != nil {
				return Command{}, bad
			}
			continue
		}
		k, v, ok := strings.Cut(a, "=")
		if _, dup := flags[k]; !ok || dup {
			return Command{}, bad
		}
		flags[k] = v
	}
	switch c.Verb {
	case VerbFormat, VerbIdentify:
		size, err := strconv.ParseInt(flags["--size"], 10, 64)
		c.Disk = state.StorageDevice{Device: state.DeviceNumber(flags["--device"]), SizeBytes: size, Serial: flags["--serial"]}
		if err != nil || size < 1 || c.Disk.Device.Validate() != nil || !plain(c.Disk.Serial) {
			return Command{}, bad
		}
		if c.Verb == VerbFormat {
			c.UUID = state.FilesystemUUID(flags["--uuid"])
			if c.UUID.Validate() != nil {
				return Command{}, bad
			}
		}
	case VerbCopy:
		if v, ok := flags["--fence"]; ok {
			t, err := time.Parse(time.RFC3339Nano, v)
			if err != nil || t.IsZero() {
				return Command{}, bad
			}
			c.Fence = t
		}
	case VerbProbe, VerbEmpty, VerbMeasure, VerbSpeed, VerbReadAttributes, VerbWriteAttributes, VerbVerify, VerbCheck:
	case VerbNone:
		return Command{}, bad
	default:
		return Command{}, bad
	}
	// The argv has exactly one spelling: anything unknown, missing or
	// reordered differs here.
	got := c.Args()
	if len(got) != len(args) {
		return Command{}, bad
	}
	for i := range got {
		if got[i] != args[i] {
			return Command{}, bad
		}
	}
	return c, nil
}

func plain(s string) bool {
	for _, r := range s {
		if r < 0x20 || r > 0x7e {
			return false
		}
	}
	return len(s) <= 128
}

// Helper is one storage helper container.
type Helper struct {
	Image  state.ImageRef
	Server state.ServerID
	// Storage is the storage the probe and setup helpers mount.
	Storage state.StorageID
	Command Command
	// Source and Target are the data helper's volumes.
	Source, Target *Place
	// HostDevice is the disk's path on the server ("/dev/sdb"), derived from
	// its number and never taken from a request.
	HostDevice string
}

// Kind is the helper's launchroom.helper label.
func (h Helper) Kind() string {
	switch h.Command.Verb {
	case VerbNone:
		return names.HelperStorageSetup
	case VerbProbe:
		return names.HelperStorageProbe
	case VerbFormat:
		return names.HelperStorageFormat
	case VerbIdentify:
		return names.HelperStorageIdentify
	case VerbCopy, VerbEmpty, VerbMeasure, VerbSpeed, VerbReadAttributes, VerbWriteAttributes, VerbVerify, VerbCheck:
	}
	return names.HelperStorageData
}

var prefixes = map[string]string{
	names.HelperStorageProbe: names.StorageProbePrefix, names.HelperStorageSetup: names.StorageSetupPrefix,
	names.HelperStorageFormat: names.StorageFormatPrefix, names.HelperStorageIdentify: names.StorageIdentifyPrefix,
	names.HelperStorageData: names.StorageDataPrefix,
}

// NewName is a fresh container name for the helper.
func (h Helper) NewName() string { return names.StorageHelper(prefixes[h.Kind()]) }

// Capabilities are what a data helper may do beyond any container (approved
// by the owner on 2026-12-26, contract §14): files of every owner in the
// folders it has. Everything else runs without any.
func (h Helper) Capabilities() []string {
	switch h.Command.Verb {
	case VerbCopy, VerbEmpty:
		return []string{"CHOWN", "DAC_OVERRIDE", "FOWNER", "SETGID"}
	case VerbMeasure, VerbReadAttributes, VerbVerify:
		return []string{"DAC_OVERRIDE"}
	case VerbWriteAttributes:
		return []string{"DAC_OVERRIDE", "FOWNER"} // FOWNER: folders with the sticky bit
	case VerbCheck:
		return []string{"CHOWN"}
	case VerbNone, VerbProbe, VerbFormat, VerbIdentify, VerbSpeed:
	}
	return nil
}

func (h Helper) mounts() ([]mount.Mount, error) {
	need := func(src, dst bool) error {
		if (h.Source != nil) != src || (h.Target != nil) != dst {
			return fmt.Errorf("storage helper %s: wrong volumes", h.Command.Verb)
		}
		return nil
	}
	var out []mount.Mount
	switch h.Command.Verb {
	case VerbNone, VerbProbe:
		if err := h.Storage.Validate(); err != nil {
			return nil, err
		}
		return []mount.Mount{{Type: mount.TypeVolume, Source: names.StorageVolume(h.Storage), Target: Root, ReadOnly: h.Command.Verb == VerbProbe}}, need(false, false)
	case VerbFormat, VerbIdentify:
		return nil, need(false, false)
	case VerbCopy:
		if err := need(true, true); err != nil {
			return nil, err
		}
		out = append(out, h.Source.Mount(SourceMount, true), h.Target.Mount(TargetMount, false))
	case VerbMeasure, VerbReadAttributes, VerbVerify:
		if err := need(true, false); err != nil {
			return nil, err
		}
		out = append(out, h.Source.Mount(SourceMount, true))
	case VerbEmpty, VerbSpeed, VerbWriteAttributes, VerbCheck:
		if err := need(false, true); err != nil {
			return nil, err
		}
		out = append(out, h.Target.Mount(TargetMount, false))
	}
	return out, nil
}

// Container is the exact container of the helper.
func (h Helper) Container() (*container.Config, *container.HostConfig, error) {
	ms, err := h.mounts()
	if err != nil {
		return nil, nil, err
	}
	labels := map[string]string{names.LabelManaged: "true", names.LabelServer: string(h.Server), names.LabelHelper: h.Kind()}
	if h.Storage != "" {
		labels[names.LabelStorage] = string(h.Storage)
	}
	pids, memory, shares := int64(helperPids), int64(smallMemory), int64(0)
	switch h.Command.Verb {
	case VerbCopy, VerbMeasure, VerbEmpty, VerbReadAttributes, VerbWriteAttributes, VerbVerify:
		memory, shares = copyMemory, copyCPUShare
	case VerbSpeed, VerbFormat:
		memory = copyMemory // what they write counts until it is on the disk
	case VerbNone, VerbProbe, VerbIdentify, VerbCheck:
	}
	hc := &container.HostConfig{
		NetworkMode: "none", CapDrop: []string{"ALL"}, CapAdd: h.Capabilities(), SecurityOpt: []string{policy.NoNewPrivileges},
		ReadonlyRootfs: true, Mounts: ms, RestartPolicy: container.RestartPolicy{Name: container.RestartPolicyDisabled},
		LogConfig: container.LogConfig{Type: policy.LogDriver, Config: map[string]string{"max-size": policy.LogMaxSize, "max-file": policy.LogMaxFile}},
		Resources: container.Resources{Memory: memory, MemorySwap: memory, PidsLimit: &pids, CPUShares: shares},
	}
	if v := h.Command.Verb; v == VerbFormat || v == VerbIdentify {
		if !strings.HasPrefix(h.HostDevice, "/dev/") {
			return nil, nil, errors.New("storage helper: no device")
		}
		if v == VerbFormat {
			// The server's own device node, not a copy: udev watches that one
			// and learns the new filesystem's UUID when it is closed after
			// writing. The rule allows this one disk only.
			hc.Mounts = []mount.Mount{{Type: mount.TypeBind, Source: h.HostDevice, Target: Device}}
			hc.DeviceCgroupRules = []string{"b " + string(h.Command.Disk.Device) + " rw"}
		} else {
			hc.Devices = []container.DeviceMapping{{PathOnHost: h.HostDevice, PathInContainer: Device, CgroupPermissions: "r"}}
		}
	}
	cfg := &container.Config{Image: string(h.Image), Entrypoint: []string{Entrypoint}, Cmd: h.Command.Args(), Labels: labels, NetworkDisabled: true}
	if h.Command.Verb.Attached() {
		hc.LogConfig = container.LogConfig{Type: "none", Config: map[string]string{}} // file names and values are nobody's log
		in := h.Command.Verb.takesList()
		cfg.OpenStdin, cfg.StdinOnce = in, in
	}
	return cfg, hc, nil
}

// SameContainer reports whether a request is exactly this helper: every
// field is compared, so nothing can be added to one.
func (h Helper) SameContainer(cfg *container.Config, hc *container.HostConfig) error {
	wantCfg, wantHC, err := h.Container()
	if err != nil {
		return err
	}
	if !sameJSON(wantCfg, cfg) {
		return errors.New("the container config is not launchroomd's")
	}
	if !sameJSON(normalize(wantHC), normalize(hc)) {
		return errors.New("the host config is not launchroomd's")
	}
	return nil
}

// sameJSON compares what Docker would read.
func sameJSON(a, b any) bool {
	ra, errA := json.Marshal(a)
	rb, errB := json.Marshal(b)
	return errA == nil && errB == nil && bytes.Equal(ra, rb)
}

// normalize makes the spellings equal that Docker and its client treat
// alike: capability prefixes and order, and empty against missing lists.
func normalize(in *container.HostConfig) *container.HostConfig {
	hc := *in
	hc.CapAdd, hc.CapDrop = capabilities(in.CapAdd), capabilities(in.CapDrop)
	if len(hc.Devices) == 0 {
		hc.Devices = nil
	}
	if len(hc.DeviceCgroupRules) == 0 {
		hc.DeviceCgroupRules = nil
	}
	if len(hc.Mounts) == 0 {
		hc.Mounts = nil
	}
	if hc.LogConfig.Config == nil {
		hc.LogConfig.Config = map[string]string{}
	}
	return &hc
}

func capabilities(in []string) []string {
	var out []string
	for _, c := range in {
		out = append(out, strings.TrimPrefix(strings.ToUpper(c), "CAP_"))
	}
	slices.Sort(out)
	return out
}

// Requested reduces an existing container's inspection to what a create
// request says: Docker adds defaults and the image's own labels and
// environment, which the check at create already saw as empty.
func Requested(cfg *container.Config, hc *container.HostConfig) (*container.Config, *container.HostConfig) {
	labels := map[string]string{}
	for k, v := range cfg.Labels {
		// launchroom.dev marks locally built images and means nothing here.
		if strings.HasPrefix(k, "launchroom.") && k != "launchroom.dev" {
			labels[k] = v
		}
	}
	return &container.Config{
			Image: cfg.Image, Entrypoint: cfg.Entrypoint, Cmd: cfg.Cmd, Labels: labels, NetworkDisabled: cfg.NetworkDisabled,
			AttachStdin: cfg.AttachStdin, AttachStdout: cfg.AttachStdout, OpenStdin: cfg.OpenStdin, StdinOnce: cfg.StdinOnce, Tty: cfg.Tty,
		},
		&container.HostConfig{
			NetworkMode: hc.NetworkMode, CapDrop: hc.CapDrop, CapAdd: hc.CapAdd, SecurityOpt: hc.SecurityOpt, ReadonlyRootfs: hc.ReadonlyRootfs,
			Mounts: hc.Mounts, RestartPolicy: hc.RestartPolicy, LogConfig: hc.LogConfig, Privileged: hc.Privileged, Binds: hc.Binds,
			Resources: container.Resources{Memory: hc.Memory, MemorySwap: hc.MemorySwap, PidsLimit: hc.PidsLimit, CPUShares: hc.CPUShares, Devices: hc.Devices, DeviceCgroupRules: hc.DeviceCgroupRules},
		}
}
