package storagevol

import (
	"bytes"
	"crypto/sha256"
	"encoding/binary"
	"errors"
	"hash"
)

// ContentSum is the digest of a file's content and size.
type ContentSum [sha256.Size]byte

const contentBlock = 1 << 20

// Content computes a ContentSum. A copy is proven with it: what was written
// is read back from the disk and has to have the sum of what was read from
// the source. Holes count as zeros, and blocks of only zeros are left out, so
// a large hole costs nothing.
type Content struct {
	h     hash.Hash
	buf   []byte
	block int64
	end   int // of what the block holds
	used  bool
}

// NewContent returns an empty digest.
func NewContent() *Content {
	return &Content{h: sha256.New(), buf: make([]byte, contentBlock)}
}

// Reset starts the next file.
func (c *Content) Reset() {
	c.h.Reset()
	clear(c.buf)
	c.block, c.end, c.used = 0, 0, false
}

// Add takes the next part of the file; offsets only grow.
func (c *Content) Add(off int64, p []byte) {
	size := int64(len(c.buf))
	for len(p) > 0 {
		if b := off / size; b != c.block {
			c.emit()
			c.block = b
		}
		at := int(off % size)
		n := copy(c.buf[at:], p)
		c.end, c.used = at+n, true
		p, off = p[n:], off+int64(n)
	}
}

// emit writes a block without the zeros at its end, so that it doesn't
// matter whether they were data, a hole or behind the end of the file.
func (c *Content) emit() {
	if !c.used {
		return
	}
	c.used = false
	data := bytes.TrimRight(c.buf[:c.end], "\x00")
	c.end = 0
	if len(data) == 0 {
		return
	}
	var at [16]byte
	binary.BigEndian.PutUint64(at[:], uint64(c.block)) //nolint:gosec // never negative
	binary.BigEndian.PutUint64(at[8:], uint64(len(data)))
	_, _ = c.h.Write(at[:])
	_, _ = c.h.Write(data)
	clear(data)
}

// Sum ends a file of size bytes.
func (c *Content) Sum(size int64) (out ContentSum) {
	c.emit()
	var at [8]byte
	binary.BigEndian.PutUint64(at[:], uint64(size)) //nolint:gosec // never negative
	_, _ = c.h.Write(at[:])
	c.h.Sum(out[:0])
	return out
}

// FileContent is what a file of a volume has to hold.
type FileContent struct {
	// Path is relative to the volume.
	Path []byte `json:"p"`
	Size int64  `json:"s,omitempty"`
	Sum  []byte `json:"h"`
}

// Validate checks one entry.
func (f FileContent) Validate() error {
	if !validPath(string(f.Path)) || string(f.Path) == "." || f.Size < 0 || len(f.Sum) != sha256.Size {
		return errors.New("invalid file content")
	}
	return nil
}

// Verified is the result of reading a volume's files back.
type Verified struct {
	Files int64 `json:"files"`
	Bytes int64 `json:"bytes"`
	// Differs is the first file that isn't on the disk as listed.
	Differs []byte `json:"differs,omitempty"`
}
