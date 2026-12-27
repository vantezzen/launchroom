package hostmounts_test

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const table = `1 0 8:1 / / rw,relatime shared:1 - ext4 /dev/sda1 rw
20 1 0:20 / /proc rw - proc proc rw
21 1 0:21 / /run rw,nosuid - tmpfs tmpfs rw
30 1 8:2 / /boot rw - ext4 /dev/sda2 rw
40 1 8:16 / /mnt/data rw,relatime shared:9 - ext4 /dev/sdb rw
41 1 0:55 / /mnt/nas rw - nfs4 192.168.1.20:/vol1 rw,vers=4.2,secret=x
42 1 8:16 /sub /srv/part rw - ext4 /dev/sdb rw
43 1 8:32 / /srv/with\040space rw - xfs /dev/sdc rw
44 1 8:48 / /srv/ro ro - ext4 /dev/sdd rw
45 1 8:1 /opt/x /mnt/root-bind rw - ext4 /dev/sda1 rw
46 1 8:64 / /mnt/home2 rw - ext4 /dev/sde rw
47 1 8:64 / /home rw - ext4 /dev/sde rw
48 1 0:60 / /mnt/tmp rw - tmpfs tmpfs rw
50 1 8:80 / /mnt/covered rw - ext4 /dev/sdf rw
51 1 0:61 / /mnt/covered/in rw - nfs4 h:/x rw
52 50 8:96 / /mnt/covered rw - ext4 /dev/sdg rw
60 1 8:16 / /var/lib/docker/volumes/lr-st_0123456789abcdef/_data rw - ext4 /dev/sdb rw
`

const root = "/var/lib/docker"

func parse(t *testing.T, s string) hostmounts.Table {
	t.Helper()
	tab, err := hostmounts.Parse(strings.NewReader(s))
	if err != nil {
		t.Fatal(err)
	}
	return tab
}

func TestCheckMountPoint(t *testing.T) {
	tab := parse(t, table)
	for p, want := range map[state.HostMountPath]string{
		"/mnt/data":       "",
		"/mnt/nas":        "",
		"/srv/ro":         "",
		"/mnt/covered":    "",
		"/srv/part":       "folder of another mount",
		"/mnt/root-bind":  "folder of another mount",
		"/mnt/home2":      "server's own (/home)",
		"/mnt/tmp":        "can't be a storage",
		"/mnt/none":       "nothing is mounted",
		"/mnt":            "nothing is mounted",
		"/var/lib/docker": "not allowed",
		"/home":           "not allowed",
		"/mnt/data/":      "mount point",
	} {
		m, err := tab.CheckMountPoint(p, root)
		if want == "" && err != nil || want != "" && (err == nil || !strings.Contains(err.Error(), want)) {
			t.Errorf("%s: got %v, want %q", p, err, want)
		}
		if p == "/mnt/covered" && m.Device != "8:96" {
			t.Errorf("covered mount returned: %+v", m)
		}
	}
	// Docker's data on the disk makes it the server's own, wherever it is mounted.
	if _, err := tab.CheckMountPoint("/mnt/data", "/mnt/data/docker"); err == nil {
		t.Error("a mount point above Docker's data passed")
	}
	moved := parse(t, table+"70 1 8:16 / /srv/docker rw - ext4 /dev/sdb rw\n")
	if _, err := moved.CheckMountPoint("/mnt/data", "/srv/docker"); err == nil {
		t.Error("the disk with Docker's data passed")
	}
	volumes := parse(t, table+"70 1 8:16 / /var/lib/docker/volumes rw - ext4 /dev/sdb rw\n")
	if _, err := volumes.CheckMountPoint("/mnt/data", root); err == nil {
		t.Error("the disk with Docker's volumes passed")
	}
}

func TestParse(t *testing.T) {
	tab := parse(t, table)
	if m, ok := tab.Top("/srv/with space"); !ok || m.Device != "8:32" {
		t.Errorf("escaped path: %+v %t", m, ok)
	}
	if m, _ := tab.Top("/srv/ro"); !m.ReadOnly {
		t.Error("read-only mount not seen")
	}
	if m, _ := tab.At("/mnt/covered/in/x"); m.Device != "8:96" {
		t.Errorf("a covered child mount is visible: %+v", m)
	}
	for _, bad := range []string{"", "x", "1 0 8:1 / /mnt rw - ext4 /dev/sda1 rw\n", table + "broken line\n"} {
		if _, err := hostmounts.Parse(strings.NewReader(bad)); err == nil {
			t.Errorf("parsed %q", bad)
		}
	}
}

func TestKeyIgnoresDocker(t *testing.T) {
	a := parse(t, table).Key(root)
	b := parse(t, table+"90 1 8:16 /launchroom /var/lib/docker/tmp/safe-mount1 rw - ext4 /dev/sdb rw\n91 1 0:9 net:[1] /run/docker/netns/x rw - nsfs nsfs rw\n").Key(root)
	c := parse(t, strings.Replace(table, "/mnt/data rw", "/mnt/data ro", 1)).Key(root)
	if a != b || a == c {
		t.Error("the key follows Docker's mounts or misses the server's")
	}
}

// sys writes a small /sys tree.
func sys(t *testing.T, files map[string]string) string {
	t.Helper()
	dir := t.TempDir()
	for p, v := range files {
		f := filepath.Join(dir, p)
		if err := os.MkdirAll(filepath.Dir(f), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(f, []byte(v+"\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return dir
}

func TestIdle(t *testing.T) {
	dir := sys(t, map[string]string{
		"block/sda/dev": "8:0", "block/sda/size": "1000", "block/sda/ro": "0",
		"block/sda/sda1/dev": "8:1", "block/sda/sda1/size": "10", "block/sda/sda1/ro": "0", "block/sda/sda1/partition": "1",
		"block/sda/sda9/dev": "8:9", "block/sda/sda9/size": "10", "block/sda/sda9/ro": "0", "block/sda/sda9/partition": "9",
		"block/sdb/dev": "8:16", "block/sdb/size": "2048", "block/sdb/ro": "0",
		"block/sdx/dev": "65:0", "block/sdx/size": "2048", "block/sdx/ro": "0", "block/sdx/device/model": " QEMU  ", "block/sdx/serial": "abc",
		"block/sdy/dev": "65:16", "block/sdy/size": "2048", "block/sdy/ro": "0", "block/sdy/holders/dm-0": "",
		"block/sdz/dev": "65:32", "block/sdz/size": "2048", "block/sdz/ro": "0",
		"block/sdu/dev": "65:48", "block/sdu/size": "4096", "block/sdu/ro": "0",
		"block/sdu/sdu1/dev": "65:49", "block/sdu/sdu1/size": "2048", "block/sdu/sdu1/ro": "0", "block/sdu/sdu1/partition": "1",
		"block/nvme1n1/dev": "259:0", "block/nvme1n1/size": "2048", "block/nvme1n1/ro": "0",
		"block/nvme1n1/device/model": "Amazon EC2 NVMe Instance Storage              ",
		"swaps":                      "Filename Type Size Used Priority\n/dev/sdz partition 1 0 -2",
	})
	h := hostmounts.Host{SysRoot: dir, SwapFile: filepath.Join(dir, "swaps"), Table: parse(t, table), DataRoot: root}
	for dev, want := range map[state.DeviceNumber]string{
		"65:0": "", "65:49": "", "259:0": "",
		"8:0": "partitions", "8:1": "mounted", "8:9": "the server runs from", "8:16": "mounted", "65:16": "dm-0", "65:32": "swap",
		"65:48": "partitions", "9:9": "no such disk",
	} {
		_, err := h.Idle(dev)
		if want == "" && err != nil || want != "" && (err == nil || !strings.Contains(err.Error(), want)) {
			t.Errorf("%s: got %v, want %q", dev, err, want)
		}
	}
	d, _ := h.Idle("65:0")
	if d.Model != "QEMU" || d.Serial != "abc" || d.SizeBytes != 1<<20 || d.Temporary != nil {
		t.Errorf("disk facts: %+v", d)
	}
	if d, _ := h.Idle("259:0"); d.Temporary == nil || !*d.Temporary {
		t.Error("the provider's temporary disk isn't recognised")
	}
	h.SwapFile = filepath.Join(dir, "none")
	if _, err := h.Idle("65:0"); err == nil {
		t.Error("a disk passed although swap couldn't be read")
	}
}

// A mounted btrfs is found through /sys/fs/btrfs: neither its device number
// nor, with several disks or a path by UUID, its source name the disk.
func TestIdleBtrfs(t *testing.T) {
	const system, data = "11111111-2222-3333-4444-555555555555", "22222222-2222-3333-4444-555555555555"
	files := map[string]string{
		"block/sda/dev": "8:0", "block/sda/size": "9000", "block/sda/ro": "0",
		"block/sda/sda1/dev": "8:1", "block/sda/sda1/size": "10", "block/sda/sda1/ro": "0", "block/sda/sda1/partition": "1",
		"block/sda/sda2/dev": "8:2", "block/sda/sda2/size": "10", "block/sda/sda2/ro": "0", "block/sda/sda2/partition": "2",
		"block/sdd/dev": "8:48", "block/sdd/size": "9000", "block/sdd/ro": "0",
		"block/sdd/sdd1/dev": "8:49", "block/sdd/sdd1/size": "10", "block/sdd/sdd1/ro": "0", "block/sdd/sdd1/partition": "1",
		"block/sdd/sdd2/dev": "8:50", "block/sdd/sdd2/size": "10", "block/sdd/sdd2/ro": "0", "block/sdd/sdd2/partition": "2",
		"fs/btrfs/features/x": "", "swaps": "Filename",
		"fs/btrfs/" + system + "/devices/sda1/x": "", "fs/btrfs/" + data + "/devices/sdd1/x": "",
	}
	for _, c := range []struct{ rootSource, dataSource, sda2, sdd2 string }{
		{"/dev/sda1", "/dev/disk/by-uuid/" + data, "the server runs from", ""},
		{"/dev/disk/by-uuid/" + system, "/dev/sdd1", "the server runs from", ""},
		// The source doesn't say which disk it is: both could be.
		{"/dev/root", "/dev/sdd1", "the server runs from", "the server runs from"},
	} {
		dir := sys(t, files)
		tab := parse(t, "1 0 0:30 / / rw - btrfs "+c.rootSource+" rw\n2 1 0:31 / /mnt/data rw - btrfs "+c.dataSource+" rw\n")
		h := hostmounts.Host{SysRoot: dir, SwapFile: filepath.Join(dir, "swaps"), Table: tab, DataRoot: "/var/lib/docker"}
		for dev, want := range map[state.DeviceNumber]string{"8:1": "mounted", "8:49": "mounted", "8:2": c.sda2, "8:50": c.sdd2} {
			_, err := h.Idle(dev)
			if want == "" && err != nil || want != "" && (err == nil || !strings.Contains(err.Error(), want)) {
				t.Errorf("root %s, %s: got %v, want %q", c.rootSource, dev, err, want)
			}
		}
	}
}
