// Command storage-tools is the only program of the launchroom-storage-tools
// image (D170, docs/09 §6.7). launchroomd and dockerd-guard start it with one
// of a few fixed commands; it has no network and prints JSON lines.
package main

import (
	"context"
	"os"
	"os/signal"
	"syscall"

	"github.com/vantezzen/launchroom/daemon/internal/storagetools"
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	os.Exit(storagetools.Main(ctx, os.Args[1:], os.Stdin, os.Stdout))
}
