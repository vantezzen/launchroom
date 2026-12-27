//go:build linux

package storagetools

import (
	"bytes"
	"crypto/rand"
	"errors"
	"fmt"
	"io"
	"os"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	checkFile    = "launchroom-check"
	checkRenamed = "launchroom-check-2"
	// checkUser is the user many database images run as.
	checkUser = 999
)

// CheckShare tries in an empty folder what services need from a share. It
// deletes the files it made, also those an earlier check left behind.
func CheckShare(dir string) *storagevol.Check {
	root, err := os.OpenRoot(dir)
	if err != nil {
		return &storagevol.Check{Failed: []state.StorageSetupRefusal{state.SetupNotWritable}, Message: err.Error()}
	}
	defer func() { _ = root.Close() }()
	clean := func() {
		_ = root.Remove(checkFile)
		_ = root.Remove(checkRenamed)
	}
	clean()
	defer clean()
	c := &storagevol.Check{}
	fail := func(r state.StorageSetupRefusal, err error) {
		c.Failed = append(c.Failed, r)
		if c.Message == "" {
			c.Message = state.Shorten(err.Error(), 512)
		}
	}
	f, r, err := checkWrite(root)
	if err != nil {
		fail(r, err)
		return c
	}
	defer func() { _ = f.Close() }()
	if err := checkOwner(f); err != nil {
		fail(state.SetupOwner, err)
	}
	c.Lock = checkLock(root, f)
	c.Xattr = checkXattr(int(f.Fd())) //nolint:gosec // a file descriptor
	if err := errors.Join(root.Rename(checkFile, checkRenamed), root.Remove(checkRenamed)); err != nil {
		fail(state.SetupNotWritable, err)
	} else if _, err := root.Lstat(checkRenamed); !errors.Is(err, os.ErrNotExist) {
		fail(state.SetupNotWritable, errors.New("a deleted file is still there"))
	}
	return c
}

func checkWrite(root *os.Root) (*os.File, state.StorageSetupRefusal, error) {
	f, err := root.OpenFile(checkFile, os.O_CREATE|os.O_EXCL|os.O_RDWR, 0o600)
	if err != nil {
		return nil, state.SetupNotWritable, err
	}
	bad := func(r state.StorageSetupRefusal, err error) (*os.File, state.StorageSetupRefusal, error) {
		_ = f.Close()
		return nil, r, err
	}
	want := make([]byte, 128<<10)
	_, _ = rand.Read(want)
	if _, err := f.Write(want); err != nil {
		return bad(state.SetupNotWritable, err)
	}
	if err := f.Sync(); err != nil {
		return bad(state.SetupSync, err)
	}
	// Without this the kernel answers from its own memory.
	if err := unix.Fadvise(int(f.Fd()), 0, 0, unix.FADV_DONTNEED); err != nil { //nolint:gosec // a file descriptor
		return bad(state.SetupSync, err)
	}
	got, err := io.ReadAll(io.NewSectionReader(f, 0, int64(len(want))+1))
	if err != nil || !bytes.Equal(got, want) {
		return bad(state.SetupSync, errors.Join(errors.New("a file read back differs from what was written"), err))
	}
	return f, "", nil
}

// checkOwner reads the owner back: a server that maps every user to one may
// accept the change and ignore it.
func checkOwner(f *os.File) error {
	for _, id := range []int{checkUser, 0} {
		if err := f.Chown(id, id); err != nil {
			return err
		}
		var st unix.Stat_t
		if err := unix.Fstat(int(f.Fd()), &st); err != nil { //nolint:gosec // a file descriptor
			return err
		}
		if int(st.Uid) != id || int(st.Gid) != id {
			return fmt.Errorf("a file given to user %d belongs to %d:%d", id, st.Uid, st.Gid)
		}
	}
	return nil
}

// checkLock takes a lock and sees whether a second open file is kept out.
// Locks of open files are used, because a process never blocks itself with
// the other kind.
func checkLock(root *os.Root, f *os.File) bool {
	other, err := root.OpenFile(checkFile, os.O_RDWR, 0)
	if err != nil {
		return false
	}
	defer func() { _ = other.Close() }()
	lock := func(f *os.File) error {
		return unix.FcntlFlock(f.Fd(), unix.F_OFD_SETLK, &unix.Flock_t{Type: unix.F_WRLCK, Whence: io.SeekStart})
	}
	return lock(f) == nil && lock(other) != nil
}

func checkXattr(fd int) bool {
	const name, value = "user.launchroom", "1"
	if unix.Fsetxattr(fd, name, []byte(value), 0) != nil {
		return false
	}
	b := make([]byte, 8)
	n, err := unix.Fgetxattr(fd, name, b)
	return err == nil && string(b[:n]) == value
}
