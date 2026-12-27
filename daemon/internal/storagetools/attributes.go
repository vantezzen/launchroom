//go:build linux

package storagetools

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"path"
	"strings"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// readFlags never block on a pipe and never follow a link.
const readFlags = unix.O_RDONLY | unix.O_CLOEXEC | unix.O_NOFOLLOW | unix.O_NONBLOCK

// ReadAttributes calls each with every regular file and folder that has
// user.* attributes, in the order of a Docker archive. Files that vanish
// meanwhile are skipped.
func ReadAttributes(ctx context.Context, root string, each func(storagevol.FileAttributes) error) (*storagevol.AttributesDone, error) {
	d, err := openRoot(root)
	if err != nil {
		return nil, err
	}
	defer d.close()
	r := &attributeReader{each: each, buf: make([]byte, 64<<10)}
	if err := r.folder(ctx, d); err != nil {
		return nil, err
	}
	return &r.done, nil
}

type attributeReader struct {
	each func(storagevol.FileAttributes) error
	done storagevol.AttributesDone
	buf  []byte
}

func (r *attributeReader) folder(ctx context.Context, d *folder) error {
	var st unix.Stat_t
	if err := unix.Fstat(d.fd, &st); err != nil {
		return err
	}
	if err := r.one(d.fd, d.rel, &st); err != nil {
		return err
	}
	list, err := d.names()
	if err != nil {
		return err
	}
	for _, n := range list {
		if err := ctx.Err(); err != nil {
			return err
		}
		rel := path.Join(d.rel, n)
		st, err := statAt(d.fd, n)
		if errors.Is(err, unix.ENOENT) {
			continue
		}
		if err != nil {
			return fmt.Errorf("read %q: %w", rel, err)
		}
		switch kind(st) {
		case unix.S_IFDIR:
			sub, err := openFolder(d.fd, n, rel)
			if vanished(err) {
				continue
			}
			if err != nil {
				return err
			}
			err = r.folder(ctx, sub)
			sub.close()
			if err != nil {
				return err
			}
		case unix.S_IFREG:
			fd, err := unix.Openat(d.fd, n, readFlags, 0)
			if vanished(err) {
				continue
			}
			if err != nil {
				return fmt.Errorf("read %q: %w", rel, err)
			}
			// What was opened decides, not what was there before.
			if err = unix.Fstat(fd, st); err == nil && kind(st) == unix.S_IFREG {
				err = r.one(fd, rel, st)
			}
			_ = unix.Close(fd)
			if err != nil {
				return err
			}
		}
	}
	return nil
}

// vanished: the file was deleted or replaced since the folder was listed.
func vanished(err error) bool {
	return errors.Is(err, unix.ENOENT) || errors.Is(err, unix.ENOTDIR) || errors.Is(err, unix.ELOOP) || errors.Is(err, unix.ENXIO)
}

func (r *attributeReader) one(fd int, rel string, st *unix.Stat_t) error {
	list, err := attrNames(fd)
	if err != nil {
		return fmt.Errorf("attributes of %q: %w", rel, err)
	}
	f := storagevol.FileAttributes{Path: []byte(rel), Folder: kind(st) == unix.S_IFDIR}
	if !f.Folder {
		f.Size, f.Modified = st.Size, int64(st.Mtim.Sec) //nolint:unconvert // Sec differs by architecture
	}
	skipped, total := false, 0
	for _, n := range list {
		if !strings.HasPrefix(n, "user.") {
			continue
		}
		size, err := unix.Fgetxattr(fd, n, r.buf)
		if errors.Is(err, unix.ENODATA) {
			continue
		}
		if err != nil {
			return fmt.Errorf("attributes of %q: %w", rel, err)
		}
		total += len(n) + size
		if !storagevol.KeepsAttribute(n) || total > storagevol.MaxAttributeBytes || len(f.Attributes) == storagevol.MaxAttributes {
			skipped = true
			break
		}
		f.Attributes = append(f.Attributes, storagevol.Attribute{Name: []byte(n), Value: bytes.Clone(r.buf[:size])})
	}
	if skipped {
		r.done.Skipped++ // all or nothing: half of them would mislead the program
		return nil
	}
	if len(f.Attributes) == 0 {
		return nil
	}
	r.done.Files++
	return r.each(f)
}

// maxAttributesLine is more than the largest valid entry takes.
const maxAttributesLine = 2 << 20

// WriteAttributes sets the attributes of the files in (one JSON entry per
// line) on the files below root. It follows no link, and skips files that
// aren't there or can't hold them. An invalid entry ends it.
func WriteAttributes(ctx context.Context, root string, in io.Reader) (*storagevol.AttributesDone, error) {
	d, err := openRoot(root)
	if err != nil {
		return nil, err
	}
	defer d.close()
	w := &attributeWriter{walker: walker{open: []*folder{d}}}
	defer w.closeTo(1)
	sc := bufio.NewScanner(in)
	sc.Buffer(make([]byte, 64<<10), maxAttributesLine)
	for sc.Scan() {
		if err := ctx.Err(); err != nil {
			return nil, err
		}
		var f storagevol.FileAttributes
		if err := json.Unmarshal(sc.Bytes(), &f); err != nil {
			return nil, errors.New("an entry of the list can't be read")
		}
		if err := f.Validate(); err != nil {
			return nil, err
		}
		ok, err := w.set(f)
		if err != nil {
			return nil, err
		}
		if ok {
			w.done.Files++
		} else {
			w.done.Skipped++
		}
	}
	if err := sc.Err(); err != nil {
		return nil, fmt.Errorf("read the list: %w", err)
	}
	if err := unix.Syncfs(d.fd); err != nil {
		return nil, fmt.Errorf("flush: %w", err)
	}
	return &w.done, nil
}

// walker keeps the folders of the last file open: lists are sorted, so most
// files are in the same one.
type walker struct {
	open []*folder // the root and the folders below it
	at   []string  // their names, without the root
}

func (w *walker) closeTo(n int) {
	for _, d := range w.open[n:] {
		d.close()
	}
	w.open, w.at = w.open[:n], w.at[:n-1]
}

// maxOpenFolders bounds the open folders of a deep path.
const maxOpenFolders = 512

var errTooDeep = errors.New("too many folders inside each other")

// to opens the folders dirs lead to, without following a link.
func (w *walker) to(dirs []string) (*folder, error) {
	if len(dirs) >= maxOpenFolders {
		return nil, errTooDeep
	}
	same := 0
	for same < len(dirs) && same < len(w.at) && dirs[same] == w.at[same] {
		same++
	}
	w.closeTo(same + 1)
	for _, n := range dirs[same:] {
		last := w.open[len(w.open)-1]
		d, err := openFolder(last.fd, n, path.Join(last.rel, n))
		if err != nil {
			return nil, err
		}
		w.open, w.at = append(w.open, d), append(w.at, n)
	}
	return w.open[len(w.open)-1], nil
}

type attributeWriter struct {
	walker

	done storagevol.AttributesDone
}

func (w *attributeWriter) set(f storagevol.FileAttributes) (bool, error) {
	parts := strings.Split(string(f.Path), "/")
	if len(parts) == 1 && parts[0] == "." {
		return w.setOn(w.open[0].fd, ".", true, f)
	}
	d, err := w.to(parts[:len(parts)-1])
	if vanished(err) || errors.Is(err, errTooDeep) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return w.setOn(d.fd, parts[len(parts)-1], false, f)
}

func (w *attributeWriter) setOn(dir int, name string, root bool, f storagevol.FileAttributes) (bool, error) {
	fd := dir
	if !root {
		// A pipe or a device is looked at before anything opens it.
		st, err := statAt(dir, name)
		if vanished(err) || err == nil && kind(st) != unix.S_IFREG && kind(st) != unix.S_IFDIR {
			return false, nil
		}
		if err == nil {
			fd, err = unix.Openat(dir, name, readFlags, 0)
		}
		if vanished(err) {
			return false, nil
		}
		if err != nil {
			return false, fmt.Errorf("open %q: %w", f.Path, err)
		}
		defer func() { _ = unix.Close(fd) }()
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil {
		return false, err
	}
	if f.Folder != (kind(&st) == unix.S_IFDIR) || !f.Folder && kind(&st) != unix.S_IFREG {
		return false, nil
	}
	for _, a := range f.Attributes {
		err := unix.Fsetxattr(fd, string(a.Name), a.Value, 0)
		if errors.Is(err, unix.ENOTSUP) || errors.Is(err, unix.EPERM) || errors.Is(err, unix.E2BIG) || errors.Is(err, unix.ENOSPC) || errors.Is(err, unix.ERANGE) {
			return false, nil
		}
		if err != nil {
			return false, fmt.Errorf("attributes of %q: %w", f.Path, err)
		}
	}
	return true, nil
}
