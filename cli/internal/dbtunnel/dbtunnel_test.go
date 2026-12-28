package dbtunnel

import (
	"bufio"
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"encoding/binary"
	"encoding/pem"
	"io"
	"math/big"
	"net"
	"testing"
	"time"
)

func certificate(t *testing.T) (tls.Certificate, string) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	tpl := &x509.Certificate{SerialNumber: big.NewInt(1), NotAfter: time.Now().Add(time.Hour)}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}, string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}))
}

// server echoes what it gets, over TLS.
func server(t *testing.T, cert tls.Certificate) net.Listener {
	t.Helper()
	ln, err := tls.Listen("tcp", "127.0.0.1:0", &tls.Config{Certificates: []tls.Certificate{cert}, NextProtos: []string{"postgresql"}, MinVersion: tls.VersionTLS12})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = ln.Close() })
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go func() { _, _ = io.Copy(c, c); _ = c.Close() }()
		}
	}()
	return ln
}

func port(ln net.Listener) int { return ln.Addr().(*net.TCPAddr).Port }

func packet(code uint32, body string) []byte {
	b := binary.BigEndian.AppendUint32(nil, uint32(8+len(body))) //nolint:gosec // a short literal
	return append(binary.BigEndian.AppendUint32(b, code), body...)
}

func TestPostgresAnswersEncryptionLocallyAndPassesTheRest(t *testing.T) {
	cert, certPEM := certificate(t)
	ln := server(t, cert)
	// The first address doesn't answer.
	closed := make(chan struct{})
	tun, err := Open(context.Background(), Remote{Addresses: []string{"127.0.0.2.invalid", "127.0.0.1"}, Port: port(ln), CertPEM: certPEM, Postgres: true, OnRefused: func(context.Context) { close(closed) }})
	if err != nil {
		t.Fatal(err)
	}
	defer tun.Close()
	c, err := (&net.Dialer{}).DialContext(context.Background(), "tcp", tun.ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = c.Close() }()
	r := bufio.NewReader(c)
	_, _ = c.Write(packet(pgSSLRequest, ""))
	if b, err := r.ReadByte(); err != nil || b != 'N' {
		t.Fatalf("SSLRequest: %q %v", b, err)
	}
	start := packet(196608, "user\x00me\x00\x00")
	_, _ = c.Write(start)
	got := make([]byte, len(start))
	if _, err := io.ReadFull(r, got); err != nil || string(got) != string(start) {
		t.Fatalf("startup packet: %q %v", got, err)
	}

	_ = ln.Close()
	again, err := (&net.Dialer{}).DialContext(context.Background(), "tcp", tun.ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = again.Close() }()
	_, _ = again.Write(start)
	select {
	case <-closed:
	case <-time.After(10 * time.Second):
		t.Fatal("a refused connection must be reported")
	}
}

func TestAFullRoleIsReported(t *testing.T) {
	message := func(kind byte, body string) []byte {
		b := append([]byte{kind, 0, 0, 0, 0}, body...)
		binary.BigEndian.PutUint32(b[1:], uint32(len(body)+4)) //nolint:gosec // small test message
		return b
	}
	greeting := append(message('R', "\x00\x00\x00\x00"), message('S', "client_encoding\x00UTF8\x00")...)
	for name, c := range map[string]struct {
		reply []byte
		want  bool
	}{
		"role":     {append(greeting, message('E', "SFATAL\x00C53300\x00Mtoo many connections for role \"lr_tmp_abc\"\x00\x00")...), true},
		"database": {append(greeting, message('E', "SFATAL\x00C53300\x00Msorry, too many clients already\x00\x00")...), false},
		"password": {message('E', "SFATAL\x00C28P01\x00Mpassword authentication failed for user \"lr_tmp_abc\"\x00\x00"), false},
		"later":    {append(append(greeting, message('Z', "I")...), message('E', "SERROR\x00C53300\x00Mlr_tmp_\x00\x00")...), false},
		"cut off":  {[]byte{'E', 0, 0}, false},
	} {
		var got bytes.Buffer
		if full := roleIsFull(&got, bytes.NewReader(c.reply)); full != c.want {
			t.Errorf("%s: full = %v", name, full)
		}
		if name != "later" && name != "cut off" && !bytes.Equal(got.Bytes(), c.reply) {
			t.Errorf("%s: passed on %q", name, got.Bytes())
		}
	}
}

func TestOnlyTheNamedCertificate(t *testing.T) {
	cert, _ := certificate(t)
	_, other := certificate(t)
	ln := server(t, cert)
	if tun, err := Open(context.Background(), Remote{Addresses: []string{"127.0.0.1"}, Port: port(ln), CertPEM: other}); err == nil {
		tun.Close()
		t.Fatal("another certificate must be refused")
	}
}
