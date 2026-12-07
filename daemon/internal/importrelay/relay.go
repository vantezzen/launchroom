package importrelay

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/netip"
	"sync"
	"sync/atomic"
	"time"
)

// maxConnsPerSession bounds the connections one import opens at once
// (dump tools open one or a few).
const maxConnsPerSession = 8

// dialTimeout bounds connecting to the source.
const dialTimeout = 15 * time.Second

// Server is the relay's one listener on lr-system-import's gateway. It is
// open only while a session runs; each session belongs to one throwaway's
// address and relays to one resolved source. A connection from any other
// address is closed before a byte is read.
type Server struct {
	listen netip.AddrPort
	log    *slog.Logger
	// dial connects to a source (tests replace it).
	dial func(ctx context.Context, addr netip.AddrPort) (net.Conn, error)

	mu       sync.Mutex
	ln       net.Listener
	sessions map[netip.Addr]*Session
	stop     context.CancelFunc
}

// New returns a relay that listens on listen (the gateway and Port) while
// sessions are open.
func New(listen netip.AddrPort, log *slog.Logger) *Server {
	if log == nil {
		log = slog.New(slog.DiscardHandler)
	}
	return &Server{listen: listen, log: log, sessions: map[netip.Addr]*Session{}, dial: func(ctx context.Context, addr netip.AddrPort) (net.Conn, error) {
		d := net.Dialer{Timeout: dialTimeout}
		return d.DialContext(ctx, "tcp", addr.String())
	}}
}

// Addr is where throwaways connect.
func (s *Server) Addr() netip.AddrPort { return s.listen }

// Session is one import's relay: from one throwaway address to one source.
type Session struct {
	srv   *Server
	from  netip.Addr
	to    netip.AddrPort
	label string

	ctx    context.Context
	cancel context.CancelFunc
	timer  *time.Timer
	conns  atomic.Int32
	total  atomic.Int32
	bytes  atomic.Int64
	wg     sync.WaitGroup
	once   sync.Once
	mu     sync.Mutex
	closed bool
}

// Open starts relaying connections from from to to until the session is
// closed or until passes. label names the source in logs (a container
// name, never a value).
func (s *Server) Open(ctx context.Context, from netip.Addr, to netip.AddrPort, until time.Time, label string) (*Session, error) {
	if !from.IsValid() || !to.IsValid() || to.Port() == 0 {
		return nil, errors.New("importrelay: a session needs a source and a target address")
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if _, busy := s.sessions[from]; busy {
		return nil, fmt.Errorf("importrelay: %s already has a session", from)
	}
	if s.ln == nil {
		var lc net.ListenConfig
		ln, err := lc.Listen(ctx, "tcp", s.listen.String())
		if err != nil {
			return nil, fmt.Errorf("importrelay: listening on %s: %w", s.listen, err)
		}
		lctx, stop := context.WithCancel(context.WithoutCancel(ctx))
		s.ln, s.stop = ln, stop
		go s.serve(lctx, ln)
		s.log.Info("import relay listening", "addr", s.listen.String())
	}
	sctx, cancel := context.WithCancel(context.WithoutCancel(ctx))
	ss := &Session{srv: s, from: from, to: to, label: label, ctx: sctx, cancel: cancel}
	ss.mu.Lock()
	ss.timer = time.AfterFunc(time.Until(until), func() {
		s.log.Warn("import relay session reached its deadline", "source", label)
		ss.Close()
	})
	ss.mu.Unlock()
	s.sessions[from] = ss
	s.log.Info("import relay session opened", "source", label, "from", from.String())
	return ss, nil
}

// Bytes is what the session relayed so far, both directions.
func (ss *Session) Bytes() int64 { return ss.bytes.Load() }

// Close ends the session and its connections; the listener closes with
// the last session.
func (ss *Session) Close() {
	ss.once.Do(func() {
		ss.mu.Lock()
		ss.timer.Stop()
		ss.mu.Unlock()
		s := ss.srv
		s.mu.Lock()
		if s.sessions[ss.from] == ss {
			delete(s.sessions, ss.from)
		}
		if len(s.sessions) == 0 && s.ln != nil {
			_ = s.ln.Close()
			s.stop()
			s.ln, s.stop = nil, nil
			s.log.Info("import relay closed")
		}
		s.mu.Unlock()
		ss.mu.Lock()
		ss.closed = true
		ss.mu.Unlock()
		ss.cancel()
		ss.wg.Wait()
		s.log.Info("import relay session closed", "source", ss.label, "connections", ss.total.Load(), "bytes", ss.bytes.Load())
	})
}

func (s *Server) serve(ctx context.Context, ln net.Listener) {
	for {
		c, err := ln.Accept()
		if err != nil {
			if ctx.Err() == nil && !errors.Is(err, net.ErrClosed) {
				s.log.Warn("import relay accept failed", "err", err)
			}
			return
		}
		ss := s.sessionFor(c.RemoteAddr())
		if ss == nil {
			// Not the throwaway of a running import: closed unread.
			_ = c.Close()
			s.log.Warn("import relay refused a connection", "from", c.RemoteAddr().String())
			continue
		}
		ss.relay(c)
	}
}

func (s *Server) sessionFor(remote net.Addr) *Session {
	ta, ok := remote.(*net.TCPAddr)
	if !ok {
		return nil
	}
	ap := ta.AddrPort()
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.sessions[ap.Addr().Unmap()]
}

func (ss *Session) relay(c net.Conn) {
	ss.mu.Lock()
	if ss.closed || ss.conns.Load() >= maxConnsPerSession {
		ss.mu.Unlock()
		_ = c.Close()
		return
	}
	ss.conns.Add(1)
	ss.total.Add(1)
	ss.wg.Add(1)
	ss.mu.Unlock()
	go func() {
		defer ss.wg.Done()
		defer ss.conns.Add(-1)
		defer func() { _ = c.Close() }()
		up, err := ss.srv.dial(ss.ctx, ss.to)
		if err != nil {
			ss.srv.log.Warn("import relay couldn't reach the source", "source", ss.label, "err", err)
			return
		}
		defer func() { _ = up.Close() }()
		stop := context.AfterFunc(ss.ctx, func() {
			_ = c.Close()
			_ = up.Close()
		})
		defer stop()
		done := make(chan struct{}, 2)
		pipe := func(dst, src net.Conn) {
			n, _ := io.Copy(dst, src)
			ss.bytes.Add(n)
			if tc, ok := dst.(*net.TCPConn); ok {
				_ = tc.CloseWrite()
			}
			done <- struct{}{}
		}
		go pipe(up, c)
		go pipe(c, up)
		<-done
		<-done
	}()
}
