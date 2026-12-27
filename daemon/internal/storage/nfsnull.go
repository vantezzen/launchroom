package storage

import (
	"context"
	"crypto/rand"
	"encoding/binary"
	"errors"
	"io"
	"net"
	"net/netip"
	"time"
)

// An NFS server is asked with the protocol's own NULL call before Docker
// mounts anything: a port where something else answers keeps a mount, and
// with it the container, hanging for three minutes (spike-nfs.md).

const (
	dialTimeout = 3 * time.Second
	nullTimeout = 3 * time.Second
	nfsProgram  = 100003
	maxNullLen  = 512
)

var (
	errNoNFS      = errors.New("no NFS server answered")
	errNFSVersion = errors.New("the NFS server doesn't offer version 4")
)

// nfsNull calls procedure 0 of NFS version 4 at the address.
func nfsNull(ctx context.Context, at netip.AddrPort) error {
	d := net.Dialer{Timeout: dialTimeout}
	c, err := d.DialContext(ctx, "tcp", at.String())
	if err != nil {
		return errors.Join(errNoNFS, err)
	}
	defer func() { _ = c.Close() }()
	defer context.AfterFunc(ctx, func() { _ = c.Close() })()
	_ = c.SetDeadline(time.Now().Add(nullTimeout))
	call, id := nullCall()
	if _, err := c.Write(call); err != nil {
		return errors.Join(errNoNFS, err)
	}
	return readNull(c, id)
}

// nullCall is one record: the last-fragment bit with the length, then the
// call (RFC 5531 §9) without credentials.
func nullCall() (b []byte, id uint32) {
	var x [4]byte
	_, _ = rand.Read(x[:])
	id = binary.BigEndian.Uint32(x[:])
	for _, v := range []uint32{1<<31 | 40, id, 0, 2, nfsProgram, 4, 0, 0, 0, 0, 0} {
		b = binary.BigEndian.AppendUint32(b, v)
	}
	return b, id
}

func readNull(r io.Reader, id uint32) error {
	var head [4]byte
	if _, err := io.ReadFull(r, head[:]); err != nil {
		return errors.Join(errNoNFS, err)
	}
	h := binary.BigEndian.Uint32(head[:])
	n := h &^ (1 << 31)
	if h == n || n < 24 || n > maxNullLen || n%4 != 0 {
		return errNoNFS
	}
	raw := make([]byte, n)
	if _, err := io.ReadFull(r, raw); err != nil {
		return errors.Join(errNoNFS, err)
	}
	w := make([]uint32, 0, n/4)
	for i := 0; i < len(raw); i += 4 {
		w = append(w, binary.BigEndian.Uint32(raw[i:]))
	}
	if w[0] != id || w[1] != 1 {
		return errNoNFS
	}
	if w[2] != 0 {
		return errNoNFS // denied: a server that wants credentials for nothing
	}
	verf := (int(w[4]) + 3) / 4 //nolint:gosec // bounded below
	if w[4] > 400 || 5+verf >= len(w) {
		return errNoNFS
	}
	switch w[5+verf] {
	case 0:
		return nil
	case 2: // PROG_MISMATCH
		return errNFSVersion
	}
	return errNoNFS
}
