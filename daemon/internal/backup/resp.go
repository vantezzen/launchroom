package backup

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"net"
	"strconv"
	"time"
)

// A minimal RESP2 client for Redis and Valkey sources (docs/14 §12.3):
// commands are arrays of bulk strings, replies are read with bounds.

const (
	respMaxBulk  = rdbMaxValue + 64
	respMaxArray = 1 << 20
	respMaxLine  = 64 << 10
)

// respError is an error reply ("-NOPERM …").
type respError string

func (e respError) Error() string { return string(e) }

// respValue is one reply.
type respValue struct {
	kind byte // + - : $ *
	str  []byte
	int  int64
	arr  []respValue
	null bool
}

// err is the reply as an error when it is one.
func (v respValue) err() error {
	if v.kind == '-' {
		return respError(v.str)
	}
	return nil
}

// writeCommand writes one command as an array of bulk strings.
func writeCommand(w *bufio.Writer, args ...[]byte) error {
	_, _ = w.WriteString("*" + strconv.Itoa(len(args)) + "\r\n")
	for _, a := range args {
		_, _ = w.WriteString("$" + strconv.Itoa(len(a)) + "\r\n")
		_, _ = w.Write(a)
		if _, err := w.WriteString("\r\n"); err != nil {
			return err
		}
	}
	return nil
}

func strArgs(args ...string) [][]byte {
	out := make([][]byte, len(args))
	for i, a := range args {
		out[i] = []byte(a)
	}
	return out
}

// respConn is a connection to a source server.
type respConn struct {
	c       net.Conn
	r       *bufio.Reader
	w       *bufio.Writer
	timeout time.Duration
}

func newRespConn(c net.Conn, timeout time.Duration) *respConn {
	return &respConn{c: c, r: bufio.NewReaderSize(c, 256<<10), w: bufio.NewWriterSize(c, 64<<10), timeout: timeout}
}

func (c *respConn) Close() error { return c.c.Close() }

// send queues a command (pipelined until flush).
func (c *respConn) send(args ...string) error { return writeCommand(c.w, strArgs(args...)...) }

func (c *respConn) flush() error {
	_ = c.c.SetDeadline(time.Now().Add(c.timeout))
	return c.w.Flush()
}

// do sends one command and reads its reply.
func (c *respConn) do(args ...string) (respValue, error) {
	if err := c.send(args...); err != nil {
		return respValue{}, err
	}
	if err := c.flush(); err != nil {
		return respValue{}, err
	}
	return c.read()
}

func (c *respConn) line() ([]byte, error) {
	var out []byte
	for {
		chunk, err := c.r.ReadSlice('\n')
		out = append(out, chunk...)
		if err == nil {
			break
		}
		if !errors.Is(err, bufio.ErrBufferFull) {
			return nil, err
		}
		if len(out) > respMaxLine {
			return nil, errors.New("the source sent a line that is too long")
		}
	}
	if len(out) < 2 || out[len(out)-2] != '\r' {
		return nil, errors.New("the source sent something that isn't the Redis protocol")
	}
	return out[:len(out)-2], nil
}

// read reads one reply.
func (c *respConn) read() (respValue, error) {
	_ = c.c.SetReadDeadline(time.Now().Add(c.timeout))
	return c.readValue(0)
}

func (c *respConn) readValue(depth int) (respValue, error) {
	if depth > 4 {
		return respValue{}, errors.New("the source sent a reply nested too deeply")
	}
	l, err := c.line()
	if err != nil {
		return respValue{}, err
	}
	if len(l) == 0 {
		return respValue{}, errors.New("the source sent an empty reply")
	}
	v := respValue{kind: l[0]}
	body := l[1:]
	switch v.kind {
	case '+', '-':
		v.str = body
		return v, nil
	case ':':
		v.int, err = strconv.ParseInt(string(body), 10, 64)
		return v, err
	case '$':
		n, err := strconv.Atoi(string(body))
		if err != nil || n < -1 || n > respMaxBulk {
			return respValue{}, fmt.Errorf("the source sent a value of %s bytes, more than launchroom accepts", string(body))
		}
		if n == -1 {
			v.null = true
			return v, nil
		}
		v.str = make([]byte, n+2)
		if _, err := io.ReadFull(c.r, v.str); err != nil {
			return respValue{}, err
		}
		v.str = v.str[:n]
		return v, nil
	case '*':
		n, err := strconv.Atoi(string(body))
		if err != nil || n < -1 || n > respMaxArray {
			return respValue{}, errors.New("the source sent an array launchroom can't read")
		}
		if n == -1 {
			v.null = true
			return v, nil
		}
		v.arr = make([]respValue, 0, n)
		for range n {
			e, err := c.readValue(depth + 1)
			if err != nil {
				return respValue{}, err
			}
			v.arr = append(v.arr, e)
		}
		return v, nil
	}
	return respValue{}, errors.New("the source sent something that isn't the Redis protocol")
}
