//go:build linux

package servertest

import (
	"os"
	"syscall"
)

// openDirect opens path for reading past the page cache (O_DIRECT) with a
// page-aligned buffer of n bytes (anonymous mmap); release frees it.
func openDirect(path string, n int) (*os.File, []byte, func(), error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_DIRECT, 0) //nolint:gosec // our own temp file
	if err != nil {
		return nil, nil, nil, err
	}
	buf, err := syscall.Mmap(-1, 0, n, syscall.PROT_READ|syscall.PROT_WRITE, syscall.MAP_ANON|syscall.MAP_PRIVATE)
	if err != nil {
		_ = f.Close()
		return nil, nil, nil, err
	}
	return f, buf, func() { _ = syscall.Munmap(buf) }, nil
}
