// Package dbtunnel gives a program on this machine a plain local port for a
// temporary database access, which speaks TLS with a certificate made for
// it: drivers differ in how they take such a certificate, so the tunnel
// checks it instead (docs/16 §3.3, docs/09 R39).
package dbtunnel

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/binary"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"net"
	"strconv"
	"sync"
	"time"
)

const (
	dialTimeout = 5 * time.Second

	pgCancelRequest = 80877102
	pgSSLRequest    = 80877103
	pgGSSENCRequest = 80877104
	pgMaxStartup    = 10000
	pgMaxError      = 8192
)

// Remote is where a database access listens.
type Remote struct {
	Addresses []string // tried in order
	Port      int
	CertPEM   string // the only certificate accepted
	Postgres  bool
	// OnRefused is called when the remote doesn't take a new connection: the
	// access has ended, or one of its connection limits is reached.
	OnRefused func(ctx context.Context)
}

// Tunnel is a listener on 127.0.0.1.
type Tunnel struct {
	remote  Remote
	address string
	tls     *tls.Config
	ln      net.Listener
	cancel  context.CancelFunc
	wg      sync.WaitGroup
}

// Open checks that the remote answers and starts listening.
func Open(ctx context.Context, r Remote) (*Tunnel, error) {
	block, _ := pem.Decode([]byte(r.CertPEM))
	if block == nil {
		return nil, errors.New("the server sent no certificate")
	}
	t := &Tunnel{remote: r, tls: pinned(block.Bytes)}
	if r.Postgres {
		t.tls.NextProtos = []string{"postgresql"}
	}
	var lastErr error
	for _, a := range r.Addresses {
		addr := net.JoinHostPort(a, strconv.Itoa(r.Port))
		c, err := t.dial(ctx, addr)
		if err == nil {
			_ = c.Close()
			t.address = addr
			break
		}
		lastErr = err
	}
	if t.address == "" {
		if lastErr == nil {
			lastErr = errors.New("the server has no address")
		}
		return nil, lastErr
	}
	var lc net.ListenConfig
	ln, err := lc.Listen(ctx, "tcp4", "127.0.0.1:0")
	if err != nil {
		return nil, err
	}
	t.ln = ln
	run, cancel := context.WithCancel(context.WithoutCancel(ctx))
	t.cancel = cancel
	t.wg.Add(1)
	go t.accept(run)
	return t, nil
}

// Port is the local port.
func (t *Tunnel) Port() int {
	addr, _ := t.ln.Addr().(*net.TCPAddr)
	return addr.Port
}

// Close ends the listener and every connection.
func (t *Tunnel) Close() {
	t.cancel()
	_ = t.ln.Close()
	t.wg.Wait()
}

// pinned accepts exactly the certificate the dashboard named.
func pinned(der []byte) *tls.Config {
	return &tls.Config{
		MinVersion:         tls.VersionTLS12,
		InsecureSkipVerify: true, //nolint:gosec // VerifyConnection compares the whole certificate, which is stricter than a chain and also holds for a private address it doesn't name
		VerifyConnection: func(s tls.ConnectionState) error {
			if len(s.PeerCertificates) == 0 || !bytes.Equal(s.PeerCertificates[0].Raw, der) {
				return x509.CertificateInvalidError{Reason: x509.NotAuthorizedToSign, Detail: "not the certificate of this access"}
			}
			return nil
		},
	}
}

func (t *Tunnel) dial(ctx context.Context, addr string) (net.Conn, error) {
	ctx, cancel := context.WithTimeout(ctx, dialTimeout)
	defer cancel()
	d := &tls.Dialer{Config: t.tls}
	return d.DialContext(ctx, "tcp", addr)
}

func (t *Tunnel) accept(ctx context.Context) {
	defer t.wg.Done()
	for {
		c, err := t.ln.Accept()
		if err != nil {
			return
		}
		t.wg.Add(1)
		go func() {
			defer t.wg.Done()
			t.serve(ctx, c)
		}()
	}
}

func (t *Tunnel) serve(ctx context.Context, local net.Conn) {
	defer func() { _ = local.Close() }()
	stop := context.AfterFunc(ctx, func() { _ = local.Close() })
	defer stop()
	var first []byte
	if t.remote.Postgres {
		var err error
		if first, err = startup(local); err != nil {
			return
		}
		if binary.BigEndian.Uint32(first[4:8]) == pgCancelRequest {
			t.cancelQuery(ctx, first)
			return
		}
	}
	remote, err := t.dial(ctx, t.address)
	if err != nil {
		if ctx.Err() == nil && t.remote.OnRefused != nil {
			t.remote.OnRefused(ctx)
		}
		return
	}
	defer func() { _ = remote.Close() }()
	stopRemote := context.AfterFunc(ctx, func() { _ = remote.Close() })
	defer stopRemote()
	if _, err := remote.Write(first); err != nil {
		return
	}
	done := make(chan struct{}, 2)
	pipe := func(dst, src net.Conn) {
		_, _ = io.Copy(dst, src)
		done <- struct{}{}
	}
	go pipe(remote, local)
	full := false
	go func() {
		full = t.remote.Postgres && roleIsFull(local, remote)
		pipe(local, remote)
	}()
	<-done
	_ = local.Close()
	_ = remote.Close()
	<-done
	if full && ctx.Err() == nil && t.remote.OnRefused != nil {
		t.remote.OnRefused(ctx)
	}
}

// startup answers a client's questions for encryption with "no" (this end is
// on the same machine) and returns its first real packet.
func startup(c net.Conn) ([]byte, error) {
	for {
		pkt := make([]byte, 8)
		if _, err := io.ReadFull(c, pkt); err != nil {
			return nil, err
		}
		n := binary.BigEndian.Uint32(pkt[:4])
		if n < 8 || n > pgMaxStartup {
			return nil, fmt.Errorf("startup packet of %d bytes", n)
		}
		switch binary.BigEndian.Uint32(pkt[4:8]) {
		case pgSSLRequest, pgGSSENCRequest:
			if _, err := c.Write([]byte{'N'}); err != nil {
				return nil, err
			}
			continue
		}
		rest := make([]byte, n-8)
		if _, err := io.ReadFull(c, rest); err != nil {
			return nil, err
		}
		return append(pkt, rest...), nil
	}
}

// roleIsFull passes the server's messages on until the session is ready, and
// reports whether the server ended it because the role holds as many
// connections as it may. The driver only repeats PostgreSQL's words, which
// name neither the limit nor what to do.
func roleIsFull(local io.Writer, remote io.Reader) bool {
	for {
		head := make([]byte, 5)
		if _, err := io.ReadFull(remote, head); err != nil {
			return false
		}
		if _, err := local.Write(head); err != nil {
			return false
		}
		n := int64(binary.BigEndian.Uint32(head[1:])) - 4
		if head[0] == 'E' && n > 0 && n <= pgMaxError {
			body := make([]byte, n)
			read, _ := io.ReadFull(remote, body)
			_, _ = local.Write(body[:read])
			// 53300 also stands for a full database; only this one names the role.
			return bytes.Contains(body, []byte("\x00C53300\x00")) && bytes.Contains(body, []byte("lr_tmp_"))
		}
		if n < 0 || head[0] == 'E' {
			return false
		}
		if _, err := io.CopyN(local, remote, n); err != nil || head[0] == 'Z' {
			return false
		}
	}
}

// cancelQuery passes a cancel request on the way psql sends it: a connection
// of its own without TLS, holding a process id and its key.
func (t *Tunnel) cancelQuery(ctx context.Context, pkt []byte) {
	d := net.Dialer{Timeout: dialTimeout}
	c, err := d.DialContext(ctx, "tcp", t.address)
	if err != nil {
		return
	}
	defer func() { _ = c.Close() }()
	_ = c.SetDeadline(time.Now().Add(dialTimeout))
	if _, err := c.Write(pkt); err == nil {
		_, _ = io.Copy(io.Discard, c)
	}
}
