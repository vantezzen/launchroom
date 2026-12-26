//go:build !linux

package servertest

import (
	"errors"
	"os"
)

// openDirect is Linux-only (O_DIRECT).
func openDirect(string, int) (*os.File, []byte, func(), error) {
	return nil, nil, nil, errors.New("direct reads need Linux")
}
