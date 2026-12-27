//go:build linux

package storagetools

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// maxContentLine is more than the longest valid path takes.
const maxContentLine = 64 << 10

// Verify reads the files of in (one JSON entry per line) back from the disk
// below root and compares them with what they have to hold, like a copy does
// with what it wrote. It ends at the first one that differs.
func Verify(ctx context.Context, root string, in io.Reader, progress func(state.CopyProgress)) (*storagevol.Verified, error) {
	d, err := openRoot(root)
	if err != nil {
		return nil, err
	}
	defer d.close()
	if err := unix.Syncfs(d.fd); err != nil {
		return nil, fmt.Errorf("flush: %w", err)
	}
	v := &verifier{walker: walker{open: []*folder{d}}, buf: make([]byte, copyBuffer), content: storagevol.NewContent(), progress: progress, reported: time.Now()}
	defer v.closeTo(1)
	sc := bufio.NewScanner(in)
	sc.Buffer(make([]byte, 64<<10), maxContentLine)
	var (
		batch []storagevol.FileContent
		bytes int64
	)
	for more := true; more; {
		if more = sc.Scan(); more {
			var f storagevol.FileContent
			if json.Unmarshal(sc.Bytes(), &f) != nil || f.Validate() != nil {
				return nil, errors.New("an entry of the list can't be read")
			}
			batch, bytes = append(batch, f), bytes+f.Size
			if len(batch) < maxBatchFiles && bytes < flushEvery {
				continue
			}
		}
		if err := v.files(ctx, batch); err != nil || v.done.Differs != nil {
			return &v.done, err
		}
		batch, bytes = batch[:0], 0
	}
	if err := sc.Err(); err != nil {
		return nil, fmt.Errorf("read the list: %w", err)
	}
	return &v.done, nil
}

type verifier struct {
	walker

	buf      []byte
	content  *storagevol.Content
	done     storagevol.Verified
	progress func(state.CopyProgress)
	reported time.Time
}

// files drops all of them from the cache before it reads the first one.
func (v *verifier) files(ctx context.Context, batch []storagevol.FileContent) error {
	for _, read := range []bool{false, true} {
		for _, f := range batch {
			if err := ctx.Err(); err != nil {
				return err
			}
			same, err := v.file(ctx, f, read)
			if err != nil {
				return err
			}
			if !same {
				v.done.Differs = f.Path
				return nil
			}
		}
	}
	return nil
}

func (v *verifier) file(ctx context.Context, f storagevol.FileContent, read bool) (bool, error) {
	parts := strings.Split(string(f.Path), "/")
	d, err := v.to(parts[:len(parts)-1])
	if vanished(err) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	name := parts[len(parts)-1]
	st, err := statAt(d.fd, name)
	if vanished(err) || err == nil && kind(st) != unix.S_IFREG {
		return false, nil
	}
	if err != nil {
		return false, fmt.Errorf("read %q: %w", f.Path, err)
	}
	fd, err := unix.Openat(d.fd, name, readFlags, 0)
	if vanished(err) {
		return false, nil
	}
	if err != nil {
		return false, fmt.Errorf("open %q: %w", f.Path, err)
	}
	defer func() { _ = unix.Close(fd) }()
	if !read {
		return true, drop(fd)
	}
	same, err := holds(ctx, fd, f.Size, storagevol.ContentSum(f.Sum), v.buf, v.content, v.read)
	if err != nil {
		return false, fmt.Errorf("read %q: %w", f.Path, err)
	}
	if same {
		v.done.Files++
	}
	return same, nil
}

func (v *verifier) read(n int64) {
	v.done.Bytes += n
	if v.progress != nil && time.Since(v.reported) >= progressEvery {
		v.reported = time.Now()
		v.progress(state.CopyProgress{DoneBytes: v.done.Bytes})
	}
}
