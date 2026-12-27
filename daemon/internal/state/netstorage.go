package state

import (
	"fmt"
	"net/netip"
	"regexp"
	"slices"
	"strings"
)

// ---- Network storage launchroom mounts itself (D170, kind nfs) ----

// FeatureNetworkStorage announces storages of kind nfs: launchroomd resolves
// the address, checks it, keeps apps away from it with the firewall and lets
// Docker mount the share (docs/03 §14). Announced only together with "storage".
const FeatureNetworkStorage DaemonFeature = "networkStorage"

const (
	maxNFSHost       = 253
	maxNFSExportPath = 255
	hostLabelPart    = `[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?`
)

var (
	reNFSHost       = regexp.MustCompile(`^(?:` + hostLabelPart + `(?:\.` + hostLabelPart + `)*|[0-9a-f]*:[0-9a-f:]+)$`)
	reNFSExportPath = regexp.MustCompile(`^(?:/|(?:/[A-Za-z0-9._-]+)+)$`)
)

func prefixes(cidrs []string) []netip.Prefix {
	out := make([]netip.Prefix, 0, len(cidrs))
	for _, c := range cidrs {
		out = append(out, netip.MustParsePrefix(c))
	}
	return out
}

func inAny(a netip.Addr, list []netip.Prefix) bool {
	return slices.ContainsFunc(list, func(p netip.Prefix) bool { return p.Contains(a) })
}

// The addresses a network storage may never have. launchroomd, dockerd-guard
// and, through vocabulary.json, the dashboard read this one list.
var (
	refusedStorageAddresses = []string{
		// This server.
		"0.0.0.0/8", "127.0.0.0/8", "::/128", "::1/128",
		// Link-local and cloud metadata.
		"169.254.0.0/16", "168.63.129.16/32", "fe80::/10", "fec0::/10", "fd00:ec2::254/128",
		// Multicast and reserved.
		"224.0.0.0/4", "240.0.0.0/4", "192.0.0.0/24", "ff00::/8",
		// IPv4 written as IPv6, which would get around the rows above.
		"::ffff:0:0/96", "64:ff9b::/96", "64:ff9b:1::/48", "2002::/16", "2001::/32",
	}
	// meshStorageAddresses are refused only while this server is in
	// launchroom's private network, which uses them. dockerd-guard can't see
	// that, so launchroomd decides it alone.
	meshStorageAddresses    = []string{"100.64.0.0/10", "fd7a:115c:a1e0::/48"}
	privateStorageAddresses = []string{"10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "fc00::/7"}

	refusedStoragePrefixes = prefixes(refusedStorageAddresses)
	meshStoragePrefixes    = prefixes(meshStorageAddresses)
	privateStoragePrefixes = prefixes(privateStorageAddresses)
)

// RefusedStorageAddress reports whether no network storage may be at a, on
// any server.
func RefusedStorageAddress(a netip.Addr) bool {
	return !a.IsValid() || a.Zone() != "" || a.Is4In6() || inAny(a, refusedStoragePrefixes)
}

// MeshStorageAddress reports whether a is in the range of private networks
// like Tailscale, which launchroom's own uses as well.
func MeshStorageAddress(a netip.Addr) bool { return inAny(a, meshStoragePrefixes) }

// PrivateStorageAddress reports whether a is a local network's. Everything
// else that isn't refused is public and needs StorageSpec.allowPublic,
// except the range of MeshStorageAddress, which no one can reach from outside.
func PrivateStorageAddress(a netip.Addr) bool { return inAny(a, privateStoragePrefixes) }

// NFSHost is where a network storage is: an IPv4 or IPv6 address in its
// canonical form, or a lowercase DNS name.
type NFSHost string

// ProtocolSchema implements SchemaDescriber.
func (NFSHost) ProtocolSchema() ScalarSchema { return strSchema(reNFSHost, maxNFSHost) }

// Validate checks the grammar, and a literal address against the refused ranges.
func (v NFSHost) Validate() error {
	s := string(v)
	if err := checkPattern("network storage host", s, reNFSHost, maxNFSHost); err != nil {
		return err
	}
	if a, ok := v.Addr(); ok {
		if a.String() != s {
			return fmt.Errorf("network storage host %q must be written as %s", s, a)
		}
		if RefusedStorageAddress(a) {
			return fmt.Errorf("network storage host %s is in a range launchroom doesn't use", s)
		}
		return nil
	}
	last := s[strings.LastIndexByte(s, '.')+1:]
	if strings.Contains(s, ":") || strings.Trim(last, "0123456789") == "" {
		return fmt.Errorf("network storage host %q is neither an address nor a name", s)
	}
	return nil
}

// Addr is the literal address (false for a name).
func (v NFSHost) Addr() (netip.Addr, bool) {
	a, err := netip.ParseAddr(string(v))
	return a, err == nil
}

// NFSExportPath is the folder an NFS server shares.
type NFSExportPath string

// ProtocolSchema implements SchemaDescriber.
func (NFSExportPath) ProtocolSchema() ScalarSchema {
	return strSchema(reNFSExportPath, maxNFSExportPath)
}

// Validate checks the grammar.
func (v NFSExportPath) Validate() error {
	if err := checkPattern("network storage folder", string(v), reNFSExportPath, maxNFSExportPath); err != nil {
		return err
	}
	if hasDotSegment(string(v)) {
		return fmt.Errorf("network storage folder %q must not have . or .. segments", string(v))
	}
	return nil
}

// NFSVersion is the protocol version a share is mounted with.
type NFSVersion string

// Versions. 4.2 has extended attributes, which Buckets need.
const (
	NFS42 NFSVersion = "4.2"
	NFS41 NFSVersion = "4.1"
)

var nfsVersions = []string{string(NFS42), string(NFS41)}

// ProtocolSchema implements SchemaDescriber.
func (NFSVersion) ProtocolSchema() ScalarSchema { return enumSchema(nfsVersions) }

// Validate checks the value.
func (v NFSVersion) Validate() error { return checkEnum("nfs version", string(v), nfsVersions) }

// FilesystemNFS4 is the filesystem type of every storage of kind nfs.
const FilesystemNFS4 FilesystemType = "nfs4"

func (s *StorageSpec) validateNFS(e *errs, p string) {
	e.check(p+".host", s.Host)
	if s.Port < 1 || s.Port > 65535 {
		e.addf(p+".port", "must be between 1 and 65535")
	}
	e.check(p+".exportPath", s.ExportPath)
	e.check(p+".nfsVersion", s.NFSVersion)
	if s.Filesystem != FilesystemNFS4 {
		e.addf(p+".filesystem", "must be nfs4 for kind nfs")
	}
}

func (s *StorageSpec) validateNoNFS(e *errs, p string) {
	for field, set := range map[string]bool{
		"host": s.Host != "", "port": s.Port != 0, "allowPublic": s.AllowPublic, "exportPath": s.ExportPath != "", "nfsVersion": s.NFSVersion != "",
	} {
		if set {
			e.addf(p+"."+field, "is only valid for kind nfs")
		}
	}
}

// StorageProblem is what is wrong with the address of a network storage. A
// running service is left alone in every case.
type StorageProblem string

// Problems.
const (
	// ProblemUnresolved: the name gives no address right now. launchroomd goes
	// on with the last one, and services may start.
	ProblemUnresolved StorageProblem = "unresolved"
	// ProblemRefusedAddress: the name now leads to an address launchroom
	// doesn't use. Nothing starts on it.
	ProblemRefusedAddress StorageProblem = "refused_address"
	// ProblemPublicAddress: the name now leads to a public address nobody
	// confirmed. Nothing starts on it.
	ProblemPublicAddress StorageProblem = "public_address"
)

var storageProblems = []string{string(ProblemUnresolved), string(ProblemRefusedAddress), string(ProblemPublicAddress)}

// ProtocolSchema implements SchemaDescriber.
func (StorageProblem) ProtocolSchema() ScalarSchema { return enumSchema(storageProblems) }

// Validate checks the value.
func (v StorageProblem) Validate() error {
	return checkEnum("storage problem", string(v), storageProblems)
}

// StorageAddress is the literal address a network storage is mounted from.
type StorageAddress string

// ProtocolSchema implements SchemaDescriber.
func (StorageAddress) ProtocolSchema() ScalarSchema {
	return ScalarSchema{Type: "string", MaxLength: 45}
}

// Validate checks the form.
func (v StorageAddress) Validate() error {
	a, err := netip.ParseAddr(string(v))
	if err != nil || a.String() != string(v) || a.Zone() != "" {
		return fmt.Errorf("storage address %q isn't a canonical address", truncate(string(v)))
	}
	return nil
}

// StorageChecks is what launchroomd tried on a network storage or a mounted
// share during its setup (kinds nfs and mount).
type StorageChecks struct {
	// Xattr: files keep extended attributes, which Buckets need.
	Xattr bool `json:"xattr"`
	// Lock: file locks work, which databases need.
	Lock bool `json:"lock"`
	// Warnings are findings that would refuse a network storage launchroom
	// mounts itself (not_writable, owner, sync). A share the server mounted
	// is set up anyway.
	Warnings []StorageSetupRefusal `json:"warnings,omitzero" jsonschema:"nullable,maxItems=8"`
}

func (c *StorageChecks) validate(e *errs, p string) {
	checkCount(e, p+".warnings", len(c.Warnings), 0, 8)
	for i, w := range c.Warnings {
		if w != SetupNotWritable && w != SetupOwner && w != SetupSync {
			e.addf(idx(p+".warnings", i), "must be not_writable, owner or sync")
		}
	}
}

// MaxTakenOver bounds NodeState.takenOver.
const MaxTakenOver = 256

// VolumeTakeover is a managed database's volume on a shared storage that a
// person moved to another server while this one didn't answer. A container of
// this server that still runs on it is killed, not stopped: a database that
// says goodbye writes into files the other server already uses.
type VolumeTakeover struct {
	Volume  VolumeID  `json:"volume"`
	Name    HostName  `json:"name"`
	Storage StorageID `json:"storage"`
	// Epoch is the claim the other server has; higher than any this one had.
	Epoch int64 `json:"epoch" jsonschema:"minimum=1,maximum=2147483648"`
	// By is the server that took it over.
	By ServerID `json:"by"`
}

func (s *NodeState) validateTakenOver(e *errs, declared map[VolumeID]bool, storages map[StorageID]bool) {
	checkCount(e, "takenOver", len(s.TakenOver), 0, MaxTakenOver)
	names := make([]HostName, 0, len(s.TakenOver))
	for i, t := range s.TakenOver {
		p := idx("takenOver", i)
		e.check(p+".volume", t.Volume)
		e.check(p+".name", t.Name)
		e.check(p+".storage", t.Storage)
		e.check(p+".by", t.By)
		checkEpoch(e, p+".epoch", t.Epoch)
		if declared[t.Volume] || slices.ContainsFunc(s.Volumes, func(v VolumeSpec) bool { return v.Name == t.Name }) {
			e.addf(p+".volume", "is still declared on this server")
		}
		if !storages[t.Storage] {
			e.addf(p+".storage", "references unknown storage %s", t.Storage)
		}
		if t.By == s.ServerID {
			e.addf(p+".by", "is this server")
		}
		names = append(names, t.Name)
	}
	unique(e, "takenOver.name", names)
}

// TakeoverWay is how this server learned that a database was taken over.
type TakeoverWay string

// Ways.
const (
	// TakeoverByDashboard: NodeState.takenOver.
	TakeoverByDashboard TakeoverWay = "dashboard"
	// TakeoverByStorage: the other server's claim on the storage.
	TakeoverByStorage TakeoverWay = "storage"
)

var takeoverWays = []string{string(TakeoverByDashboard), string(TakeoverByStorage)}

// ProtocolSchema implements SchemaDescriber.
func (TakeoverWay) ProtocolSchema() ScalarSchema { return enumSchema(takeoverWays) }

// Validate checks the value.
func (v TakeoverWay) Validate() error { return checkEnum("takeover way", string(v), takeoverWays) }

// EventTakeover says who took a database over (stopped events, taken_over).
type EventTakeover struct {
	Volume VolumeID    `json:"volume"`
	By     ServerID    `json:"by"`
	Epoch  int64       `json:"epoch" jsonschema:"minimum=1,maximum=2147483648"`
	Way    TakeoverWay `json:"way"`
}

func (t *EventTakeover) validate(e *errs, p string) {
	e.check(p+".volume", t.Volume)
	e.check(p+".by", t.By)
	checkEpoch(e, p+".epoch", t.Epoch)
	e.check(p+".way", t.Way)
}
