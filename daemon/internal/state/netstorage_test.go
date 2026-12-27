package state

import (
	"net/netip"
	"strings"
	"testing"
)

func TestNFSHost(t *testing.T) {
	t.Parallel()
	good := []string{
		"nas", "nas.example.com", "192.168.1.20", "10.0.0.1", "203.0.113.20", "100.64.0.9", "fd00::20", "2001:db8::20", "a-b.c1", "1nas.home",
		"0a.b", strings.Repeat("a", 63) + ".example",
	}
	for _, h := range good {
		if err := NFSHost(h).Validate(); err != nil {
			t.Errorf("%q: %v", h, err)
		}
	}
	bad := []string{
		"", "NAS", "nas.", ".nas", "-nas", "nas-", "nas_1", "nas..x", "nas.1", "123", "1.2.3", "010.0.0.1", "[fd00::20]", "fd00::20%eth0", "FD00::20",
		"fd00:0::20", "nas:2049", "192.168.1.20/24", "nas\n", "nas example", "::ffff:192.168.1.20", "::ffff:c0a8:114", "a:b:c",
		strings.Repeat("a", 64), strings.Repeat("abcdefg.", 32) + "com", "0.0.0.0", "127.0.0.1", "::", "::1", "169.254.169.254",
	}
	for _, h := range bad {
		if NFSHost(h).Validate() == nil {
			t.Errorf("%q is accepted", h)
		}
	}
}

func TestNFSExportPath(t *testing.T) {
	t.Parallel()
	for _, p := range []string{"/", "/volume1", "/volume1/My.Apps_2-x", "/" + strings.Repeat("a", 254)} {
		if err := NFSExportPath(p).Validate(); err != nil {
			t.Errorf("%q: %v", p, err)
		}
	}
	for _, p := range []string{"", "a", "/a/", "//", "/a//b", "/.", "/a/..", "/../a", "/a b", "/a,b", "/a:b", "/a\n", "/" + strings.Repeat("a", 255)} {
		if NFSExportPath(p).Validate() == nil {
			t.Errorf("%q is accepted", p)
		}
	}
}

// last is the highest address of a range.
func last(p netip.Prefix) netip.Addr {
	b := p.Addr().AsSlice()
	for i := p.Bits(); i < len(b)*8; i++ {
		b[i/8] |= 1 << (7 - i%8)
	}
	a, _ := netip.AddrFromSlice(b)
	return a
}

// Every range of the contract's table, at its first and last address, and
// the addresses right outside it.
func TestRefusedStorageAddresses(t *testing.T) {
	t.Parallel()
	table := []string{
		"0.0.0.0/8", "127.0.0.0/8", "::/128", "::1/128", "169.254.0.0/16", "168.63.129.16/32", "fe80::/10", "fec0::/10", "fd00:ec2::254/128",
		"224.0.0.0/4", "240.0.0.0/4", "192.0.0.0/24", "ff00::/8", "::ffff:0:0/96", "64:ff9b::/96", "64:ff9b:1::/48", "2002::/16", "2001::/32",
	}
	if len(table) != len(refusedStorageAddresses) {
		t.Fatalf("%d ranges are refused, the contract has %d", len(refusedStorageAddresses), len(table))
	}
	inside := func(a netip.Addr) bool {
		for _, c := range table {
			if netip.MustParsePrefix(c).Contains(a) {
				return true
			}
		}
		return false
	}
	for _, c := range table {
		p := netip.MustParsePrefix(c)
		for _, a := range []netip.Addr{p.Addr(), last(p)} {
			if !RefusedStorageAddress(a) || NFSHost(a.String()).Validate() == nil {
				t.Errorf("%s of %s is accepted", a, c)
			}
		}
		for _, a := range []netip.Addr{p.Addr().Prev(), last(p).Next()} {
			if a.IsValid() && !inside(a) && RefusedStorageAddress(a) {
				t.Errorf("%s right outside %s is refused", a, c)
			}
		}
	}
	for a, want := range map[string]bool{
		"10.0.0.0": true, "10.255.255.255": true, "11.0.0.0": false, "172.16.0.0": true, "172.31.255.255": true, "172.32.0.0": false,
		"192.168.0.0": true, "192.169.0.0": false, "fc00::": true, "fdff:ffff::1": true, "fe00::1": false, "100.64.0.1": false, "8.8.8.8": false,
	} {
		if PrivateStorageAddress(netip.MustParseAddr(a)) != want {
			t.Errorf("%s: private is not %t", a, want)
		}
	}
	for a, want := range map[string]bool{"100.63.255.255": false, "100.64.0.0": true, "100.127.255.255": true, "100.128.0.0": false, "fd7a:115c:a1e0::1": true, "fd7a:115c:a1e1::1": false} {
		if MeshStorageAddress(netip.MustParseAddr(a)) != want {
			t.Errorf("%s: mesh is not %t", a, want)
		}
	}
	if !RefusedStorageAddress(netip.Addr{}) || !RefusedStorageAddress(netip.MustParseAddr("fd00::1%eth0")) {
		t.Error("an address without a value or with a zone is accepted")
	}
}

func TestFormatNeedsADisk(t *testing.T) {
	t.Parallel()
	s := StorageSetupSpec{
		Action: StorageFormat, Disk: &StorageDevice{Device: "8:16", SizeBytes: 1},
		Storage: StorageSpec{
			ID: "sto_01J9Z8X7W6V5T4S3R2Q1P0N9S3", Installation: "ins_01J9Z8X7W6V5T4S3R2Q1P0N9M0", Kind: StorageNFS, Filesystem: FilesystemNFS4,
			Host: "nas", Port: 2049, ExportPath: "/", NFSVersion: NFS42,
		},
	}
	if s.Validate() == nil {
		t.Error("a network storage can be formatted")
	}
	s.Action, s.Disk = StorageCreate, nil
	if err := s.Validate(); err != nil {
		t.Error(err)
	}
}
