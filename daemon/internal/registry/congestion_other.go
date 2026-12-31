//go:build !linux

package registry

import "net"

func useBBR(net.Conn) {}
