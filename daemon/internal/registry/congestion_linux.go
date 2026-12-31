package registry

import (
	"net"

	"golang.org/x/sys/unix"
)

// useBBR switches a connection between two servers to the BBR congestion
// control (D193). Linux's default halves its speed on every lost packet and
// recovers slowly over long distances: through the private network's relay,
// which drops a few packets in a thousand, an image was sent at 8 Mbit/s
// instead of 29. Only launchroomd's own connections change, not the server's
// setting; with NET_ADMIN the kernel loads the module itself. Where it can't
// (rootless Docker, kernels without BBR), the connection stays as it was.
func useBBR(c net.Conn) {
	tc, ok := c.(*net.TCPConn)
	if !ok {
		return
	}
	if a, ok := tc.RemoteAddr().(*net.TCPAddr); !ok || a.IP.IsLoopback() {
		return
	}
	raw, err := tc.SyscallConn()
	if err != nil {
		return
	}
	_ = raw.Control(func(fd uintptr) {
		_ = unix.SetsockoptString(int(fd), unix.IPPROTO_TCP, unix.TCP_CONGESTION, "bbr") //nolint:gosec // a file descriptor fits an int
	})
}
