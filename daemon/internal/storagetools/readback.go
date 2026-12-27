//go:build linux

package storagetools

import (
	"context"
	"errors"
	"fmt"
	"os"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// ---- Reading back (contract §5.2) ----
//
// A file gets its name in the target only after its content was read from the
// target's disk and compared with what was read from the source. A write that
// reported success isn't proof: the kernel can lose data without an error,
// and a copy is all that is left once the old one is deleted.

const (
	maxBatchFiles = 1000
	// maxBatchFolders: each one keeps two descriptors open.
	maxBatchFolders = 100
	// syncEach: up to so many files are flushed one by one, so that a small
	// change doesn't wait for everything else on the disk.
	syncEach = 8
)

// written is a file under its temporary name, or something to do after the
// files before it are in place.
type written struct {
	src, dst *folder
	do       func(src, dst *folder) error

	name, tmp, rel string
	from           unix.Stat_t
	ino            inode
	size, bytes    int64
	sum            storagevol.ContentSum
	// writing and reading are the halves of the file's share of the progress.
	writing, reading int64
}

type batch struct {
	items []*written
	files int
	bytes int64
	// held are descriptors of the folders, which may be left before the
	// batch is done.
	held map[*folder]*folder
}

func (b *batch) full() bool {
	return b.bytes >= flushEvery || len(b.items) >= maxBatchFiles || len(b.held) >= 2*maxBatchFolders
}

func (b *batch) hold(d *folder) (*folder, error) {
	if h := b.held[d]; h != nil {
		return h, nil
	}
	fd, err := unix.FcntlInt(uintptr(d.fd), unix.F_DUPFD_CLOEXEC, 0)
	if err != nil {
		return nil, fmt.Errorf("open folder %q again: %w", d.rel, err)
	}
	if b.held == nil {
		b.held = map[*folder]*folder{}
	}
	b.held[d] = &folder{fd: fd, f: os.NewFile(uintptr(fd), d.rel), rel: d.rel}
	return b.held[d], nil
}

func (b *batch) add(src, dst *folder, it *written) (err error) {
	if it.src, err = b.hold(src); err != nil {
		return err
	}
	if it.dst, err = b.hold(dst); err != nil {
		return err
	}
	b.items = append(b.items, it)
	return nil
}

// later runs f when everything written so far is in place.
func (c *Copier) later(src, dst *folder, f func(src, dst *folder) error) error {
	if len(c.batch.items) == 0 {
		return f(src, dst)
	}
	return c.batch.add(src, dst, &written{do: f})
}

// write copies a file. It gets its name when its batch is settled.
func (c *Copier) write(ctx context.Context, src, dst *folder, name, rel string, s *unix.Stat_t) error {
	share := s.Blocks * 512
	it := &written{name: name, rel: rel, from: *s, writing: share / 2, reading: share - share/2}
	if err := c.file(ctx, src, dst, it); err != nil {
		return err
	}
	if err := c.batch.add(src, dst, it); err != nil {
		_ = unix.Unlinkat(dst.fd, it.tmp, 0)
		return err
	}
	c.batch.files++
	c.batch.bytes += it.bytes
	c.credit(&it.writing, it.writing)
	c.placed(s, rel, it.ino)
	return nil
}

// abandon removes what isn't in place.
func (c *Copier) abandon() {
	for _, it := range c.batch.items {
		if it.tmp != "" {
			_ = unix.Unlinkat(it.dst.fd, it.tmp, 0)
		}
	}
	for _, f := range c.batch.held {
		f.close()
	}
	c.batch = batch{}
}

// settle flushes the batch, reads every file back from the disk and puts it
// in place. A file that differs is copied once more; then the pass ends.
func (c *Copier) settle(ctx context.Context) error {
	defer c.abandon()
	if c.batch.files > syncEach {
		if err := unix.Syncfs(c.target); err != nil {
			return full(fmt.Errorf("flush the target: %w", err))
		}
	}
	// All of them before the first one is read: on ext4, dropping and reading
	// file by file made closing each one take milliseconds.
	for _, it := range c.batch.items {
		if it.do != nil {
			continue
		}
		if err := c.toDisk(it, c.batch.files <= syncEach); err != nil {
			return err
		}
	}
	for _, it := range c.batch.items {
		if err := ctx.Err(); err != nil {
			return err
		}
		if it.do != nil {
			if err := it.do(it.src, it.dst); err != nil {
				return err
			}
			continue
		}
		same, err := c.readBack(ctx, it)
		if err != nil {
			return err
		}
		if !same {
			if same, err = c.again(ctx, it); err != nil {
				return err
			}
			if !same {
				continue
			}
		}
		if err := unix.Renameat(it.dst.fd, it.tmp, it.dst.fd, it.name); err != nil {
			return targetErr("rename", it.rel, err)
		}
		it.tmp = ""
		c.credit(&it.reading, it.reading)
	}
	return nil
}

// again copies a file once more whose content wasn't on the disk. false: the
// source is gone, which a live pass accepts.
func (c *Copier) again(ctx context.Context, it *written) (bool, error) {
	if len(c.out.Details) < maxDetails {
		c.out.Details = append(c.out.Details, fmt.Sprintf("%q wasn't on the target as it was written and was copied again", it.rel))
	}
	_ = unix.Unlinkat(it.dst.fd, it.tmp, 0)
	delete(c.copies, it.ino)
	it.tmp = ""
	if err := c.file(ctx, it.src, it.dst, it); err != nil {
		if gone(err) {
			c.skipped[it.rel] = true
			delete(c.links, inodeOf(&it.from))
			return false, c.vanished(it.rel)
		}
		return false, full(err)
	}
	c.placed(&it.from, it.rel, it.ino)
	if err := c.toDisk(it, true); err != nil {
		return false, err
	}
	same, err := c.readBack(ctx, it)
	if err == nil && !same {
		err = refuse(state.CopyTargetDiffers, fmt.Sprintf("%q", it.rel))
	}
	return same, err
}

// drop makes the next reads of a flushed file come from the disk (on a
// network share: from its server). It is only for files that are complete.
func drop(fd int) error {
	if err := unix.Fadvise(fd, 0, 0, unix.FADV_DONTNEED); err != nil {
		return fmt.Errorf("drop the cache: %w", err)
	}
	return nil
}

// toDisk makes sure that a written file is on the disk and nowhere else.
func (c *Copier) toDisk(it *written, flush bool) error {
	fd, err := openFile(it.dst.fd, it.tmp)
	if err != nil {
		return targetErr("open", it.rel, err)
	}
	defer func() { _ = unix.Close(fd) }()
	if flush {
		if err := unix.Fdatasync(fd); err != nil {
			return full(targetErr("write", it.rel, err))
		}
	}
	if c.wrote != nil {
		c.wrote(it.dst.fd, it.tmp)
	}
	return drop(fd)
}

// readBack reads a written file from the disk and compares it with what was
// read from the source.
func (c *Copier) readBack(ctx context.Context, it *written) (bool, error) {
	fd, err := openFile(it.dst.fd, it.tmp)
	if err != nil {
		return false, targetErr("open", it.rel, err)
	}
	defer func() { _ = unix.Close(fd) }()
	same, err := holds(ctx, fd, it.size, it.sum, c.cmp, c.content, func(n int64) { c.credit(&it.reading, n) })
	if err != nil && ctx.Err() == nil {
		err = targetErr("read", it.rel, err)
	}
	return same, err
}

// holds reads an open file and reports whether it is size bytes long and has
// the content of sum. One that can't be read counts as different.
func holds(ctx context.Context, fd int, size int64, sum storagevol.ContentSum, buf []byte, d *storagevol.Content, read func(int64)) (bool, error) {
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil {
		return false, err
	}
	if st.Size != size {
		return false, nil
	}
	d.Reset()
	err := regions(fd, size, func(off, end int64) error {
		for off < end {
			if err := ctx.Err(); err != nil {
				return err
			}
			n, err := unix.Pread(fd, buf[:min(int64(len(buf)), end-off)], off)
			if errors.Is(err, unix.EINTR) {
				continue
			}
			if err != nil {
				return err
			}
			if n == 0 {
				return errShort
			}
			d.Add(off, buf[:n])
			off += int64(n)
			read(int64(n))
		}
		return nil
	})
	switch {
	case ctx.Err() != nil:
		return false, ctx.Err()
	case errors.Is(err, errShort) || errors.Is(err, unix.EIO):
		return false, nil
	case err != nil:
		return false, err
	}
	return d.Sum(size) == sum, nil
}

var errShort = errors.New("shorter than expected")
