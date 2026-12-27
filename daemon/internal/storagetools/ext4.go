//go:build linux

package storagetools

import (
	"encoding/binary"
	"errors"
	"io"

	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// A read-only look at one fixed file of an ext4 that isn't mounted:
// launchroom/.storage. It understands what mkfs.ext4 makes (extents, 32 and
// 64 bit group descriptors) and gives up on everything else; the disk may be
// crafted, so every number is bounded.

var errExt4 = errors.New("the marker can't be read without mounting")

type ext4 struct {
	r          io.ReaderAt
	block      int64
	inodeSize  int64
	perGroup   uint32
	inodes     uint32
	descSize   int64
	firstBlock int64
	bits64     bool
	// reads bounds the work on a crafted disk.
	reads int
}

const (
	ext4ExtentsFlag = 0x80000
	ext4InlineFlag  = 0x10000000
	ext4EncryptFlag = 0x800
	ext4RootInode   = 2
	ext4MaxReads    = 4096
	ext4MaxDir      = 4 << 20
)

func ext4Marker(r io.ReaderAt) ([]byte, error) {
	sb := make([]byte, 1024)
	if _, err := r.ReadAt(sb, 1024); err != nil {
		return nil, err
	}
	logBlock := binary.LittleEndian.Uint32(sb[0x18:])
	if logBlock > 6 {
		return nil, errExt4
	}
	e := &ext4{
		r: r, block: 1024 << logBlock, inodeSize: int64(binary.LittleEndian.Uint16(sb[0x58:])), perGroup: binary.LittleEndian.Uint32(sb[0x28:]),
		inodes: binary.LittleEndian.Uint32(sb), descSize: 32, firstBlock: int64(binary.LittleEndian.Uint32(sb[0x14:])),
		bits64: binary.LittleEndian.Uint32(sb[0x60:])&0x80 != 0,
	}
	if e.bits64 {
		e.descSize = int64(binary.LittleEndian.Uint16(sb[0xfe:]))
	}
	if e.inodeSize < 128 || e.inodeSize > e.block || e.perGroup == 0 || e.descSize < 32 || e.descSize > 1024 {
		return nil, errExt4
	}
	ino := uint32(ext4RootInode)
	for i, name := range markerPath {
		dir, err := e.file(ino, 0x4000, ext4MaxDir)
		if err != nil {
			return nil, err
		}
		if ino = lookup(dir, e.block, name); ino == 0 {
			return nil, errExt4
		}
		if i == len(markerPath)-1 {
			return e.file(ino, 0x8000, storagevol.MaxMarkerBytes)
		}
	}
	return nil, errExt4
}

func (e *ext4) read(off int64, n int64) ([]byte, error) {
	if e.reads++; e.reads > ext4MaxReads || off < 0 || n < 0 || n > ext4MaxDir {
		return nil, errExt4
	}
	b := make([]byte, n)
	if _, err := e.r.ReadAt(b, off); err != nil {
		return nil, err
	}
	return b, nil
}

// file reads the whole content of inode ino when it has the given type.
func (e *ext4) file(ino uint32, typ uint16, limit int64) ([]byte, error) {
	if ino == 0 || ino > e.inodes {
		return nil, errExt4
	}
	group, index := int64((ino-1)/e.perGroup), int64((ino-1)%e.perGroup)
	d, err := e.read((e.firstBlock+1)*e.block+group*e.descSize, e.descSize)
	if err != nil {
		return nil, err
	}
	tab := int64(binary.LittleEndian.Uint32(d[8:]))
	if e.bits64 && e.descSize >= 64 {
		tab |= int64(binary.LittleEndian.Uint32(d[0x28:])&0xffff) << 32
	}
	in, err := e.read(tab*e.block+index*e.inodeSize, 128)
	if err != nil {
		return nil, err
	}
	size := int64(binary.LittleEndian.Uint32(in[4:]))
	if typ == 0x8000 && binary.LittleEndian.Uint32(in[0x6c:]) != 0 {
		return nil, errExt4
	}
	flags := binary.LittleEndian.Uint32(in[0x20:])
	if binary.LittleEndian.Uint16(in)&0xf000 != typ || size > limit || flags&ext4ExtentsFlag == 0 || flags&(ext4InlineFlag|ext4EncryptFlag) != 0 {
		return nil, errExt4
	}
	out := make([]byte, size)
	if err := e.extents(in[0x28:0x64], out, 5); err != nil {
		return nil, err
	}
	return out, nil
}

// extents copies the blocks an extent node covers into out.
func (e *ext4) extents(node, out []byte, depth int) error {
	if depth < 0 || len(node) < 12 || binary.LittleEndian.Uint16(node) != 0xf30a {
		return errExt4
	}
	n, leaf := int(binary.LittleEndian.Uint16(node[2:])), binary.LittleEndian.Uint16(node[6:]) == 0
	if 12+n*12 > len(node) {
		return errExt4
	}
	for i := range n {
		x := node[12+i*12 : 24+i*12]
		if !leaf {
			child := int64(binary.LittleEndian.Uint32(x[4:])) | int64(binary.LittleEndian.Uint16(x[8:]))<<32
			b, err := e.read(child*e.block, e.block)
			if err != nil {
				return err
			}
			if err := e.extents(b, out, depth-1); err != nil {
				return err
			}
			continue
		}
		length := int64(binary.LittleEndian.Uint16(x[4:]))
		if length > 32768 {
			continue // reserved but never written: zeros
		}
		start := int64(binary.LittleEndian.Uint16(x[6:]))<<32 | int64(binary.LittleEndian.Uint32(x[8:]))
		to := int64(binary.LittleEndian.Uint32(x)) * e.block
		if to >= int64(len(out)) {
			continue
		}
		b, err := e.read(start*e.block, min(length*e.block, int64(len(out))-to))
		if err != nil {
			return err
		}
		copy(out[to:], b)
	}
	return nil
}

// lookup finds name in a folder's blocks (hashed folders stay readable as a
// plain list). 0: not there.
func lookup(dir []byte, block int64, name string) uint32 {
	for start := int64(0); start+block <= int64(len(dir)); start += block {
		b := dir[start : start+block]
		for off := 0; off+8 <= len(b); {
			rec, n := int(binary.LittleEndian.Uint16(b[off+4:])), int(b[off+6])
			if rec < 8 || off+rec > len(b) || 8+n > rec {
				break
			}
			if ino := binary.LittleEndian.Uint32(b[off:]); ino != 0 && string(b[off+8:off+8+n]) == name {
				return ino
			}
			off += rec
		}
	}
	return 0
}
