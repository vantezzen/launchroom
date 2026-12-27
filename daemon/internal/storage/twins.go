package storage

import (
	"context"
	"fmt"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// ---- Copies of a disk (a provider's snapshot) on the same server ----
//
// Docker mounts a disk by its UUID and takes whichever of two the server names
// last. So while a storage's disk has a copy on this server, nothing new
// starts on it. What can't be read (temporary, RAID, unreadable disks) can't
// be judged and doesn't stop anything.

// candidate is a filesystem on this server. member tells the disks of one
// btrfs apart, which share a UUID; mounted: it is a btrfs in use, and the
// kernel holds all of its disks.
type candidate struct {
	dev     state.DeviceNumber
	uuid    state.FilesystemUUID
	fs      state.FilesystemType
	member  string
	mounted bool
}

func diskKey(d hostmounts.Disk) string {
	return fmt.Sprintf("disk %s %d %s", d.Device, d.SizeBytes, d.Serial)
}

// candidates reads the UUIDs of the server's disks and mounted filesystems.
// Answers are kept until a disk or mount changes. held: the caller has m.scan.
func (m *Manager) candidates(ctx context.Context, t hostmounts.Table, disks []hostmounts.Disk, swaps []string, root string, held bool) []candidate {
	var out []candidate
	done := map[state.DeviceNumber]bool{}
	for _, whole := range disks {
		if whole.Virtual() && (!m.o.LoopDisks || !strings.HasPrefix(whole.Name, "loop")) || whole.SizeBytes == 0 {
			continue
		}
		parts := whole.Partitions
		if len(parts) == 0 {
			parts = []hostmounts.Disk{whole}
		}
		for _, p := range parts {
			done[p.Device] = true
			switch {
			case p.Btrfs != nil:
				out = append(out, candidate{dev: p.Device, uuid: p.Btrfs.UUID, fs: "btrfs", mounted: true})
				continue
			case m.system(t, disks, p, root) || p.Parent != "" && p.SizeBytes < minPartition:
				continue
			}
			f := m.foundDisk(ctx, t, p, swaps, root, held)
			if f.UUID == "" || !state.DiskFilesystem(f.Filesystem) {
				continue
			}
			c := candidate{dev: p.Device, uuid: f.UUID, fs: f.Filesystem}
			m.mu.Lock()
			if id := m.seen[diskKey(p)].identity; id != nil {
				c.member = id.Member
			}
			m.mu.Unlock()
			out = append(out, c)
		}
	}
	// What is mounted from elsewhere, such as an LVM snapshot.
	for _, mnt := range t {
		if done[mnt.Device] || anonymous(mnt.Device) || !state.DiskFilesystem(mnt.Filesystem) || !m.offered(t, mnt, root) {
			continue
		}
		done[mnt.Device] = true
		if f := m.foundMount(ctx, t, mnt, state.FoundStorage{Device: mnt.Device}, root, held); f.UUID != "" {
			out = append(out, candidate{dev: mnt.Device, uuid: f.UUID, fs: f.Filesystem})
		}
	}
	return out
}

// copied are the devices among all that another one is a copy of.
func copied(all []candidate) map[state.DeviceNumber]bool {
	out := map[state.DeviceNumber]bool{}
	for i, a := range all {
		for _, b := range all[i+1:] {
			if a.uuid != b.uuid || a.dev == b.dev {
				continue
			}
			switch {
			case a.fs != "btrfs" || b.fs != "btrfs" || !a.mounted && !b.mounted && a.member == b.member:
				out[a.dev], out[b.dev] = true, true
			case a.mounted && !b.mounted:
				out[b.dev] = true
			case b.mounted && !a.mounted:
				out[a.dev] = true
			}
		}
	}
	return out
}

func (m *Manager) copies(ctx context.Context, t hostmounts.Table, disks []hostmounts.Disk, swaps []string, root string, held bool) map[state.DeviceNumber]bool {
	return copied(m.candidates(ctx, t, disks, swaps, root, held))
}

// twins are the devices that are copies of a storage's disk, which was just
// found as p. Without p (it couldn't be mounted) they are all devices with
// that filesystem, so one alone is no copy. The caller has m.scan.
func (m *Manager) twins(ctx context.Context, t hostmounts.Table, spec state.StorageSpec, p *storagevol.Probe) ([]state.DeviceNumber, error) {
	disks, err := m.o.Host.Disks()
	if err != nil {
		return nil, err
	}
	swaps, err := m.o.Host.Swaps()
	if err != nil {
		return nil, err
	}
	var dev state.DeviceNumber
	if p != nil {
		dev = p.Device
	}
	var out []state.DeviceNumber
	all := m.candidates(ctx, t, disks, swaps, m.o.DataRoot(), true)
	double := copied(all)
	for _, c := range all {
		if c.uuid == spec.UUID && (double[c.dev] || !anonymous(dev) && c.fs != "btrfs") && c.dev != dev {
			out = append(out, c.dev)
		}
	}
	// A service that runs keeps the disk it was started on, which can't be
	// read beside it, while the look just now got the other one.
	if anonymous(dev) {
		return out, nil
	}
	vols, err := m.o.Docker.ListVolumes(ctx)
	if err != nil {
		return nil, err
	}
	here := map[state.DeviceNumber]bool{}
	for _, d := range disks {
		for _, x := range append([]hostmounts.Disk{d}, d.Partitions...) {
			here[x.Device] = x.SizeBytes > 0
		}
	}
	for _, v := range vols {
		if v.Storage() != spec.ID || !names.ReServiceVolume.MatchString(v.Name) && !names.ReStorageVolume.MatchString(v.Name) {
			continue
		}
		point := strings.TrimSuffix(m.o.DataRoot(), "/") + "/volumes/" + v.Name + "/_data"
		for _, mnt := range t {
			// A disk that was pulled can stay mounted; it is no copy.
			if mnt.Point == point && mnt.Device != dev && here[mnt.Device] && !slices.Contains(out, mnt.Device) {
				out = append(out, mnt.Device)
			}
		}
	}
	return out, nil
}
