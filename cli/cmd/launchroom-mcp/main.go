// Command launchroom-mcp serves `launchroom mcp`'s tools at the dashboard's
// /mcp (docs/16-api-and-cli.md §7.7). It ships in the dashboard image and
// runs as the control plane's mcp service; people never install it.
//
//	LAUNCHROOM_MCP_API_URL  the dashboard, e.g. http://dashboard:8000
//	LAUNCHROOM_MCP_LISTEN   address to listen on (default :8090)
package main

import (
	"context"
	"errors"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/vantezzen/launchroom/cli/internal/mcpserver"
)

// version is set at build time (-ldflags "-X main.version=…").
var version = "dev"

func main() {
	log := slog.New(slog.NewJSONHandler(os.Stderr, nil))
	if err := run(log); err != nil {
		log.Error("launchroom-mcp stopped", "error", err)
		os.Exit(1)
	}
}

func run(log *slog.Logger) error {
	apiURL := os.Getenv("LAUNCHROOM_MCP_API_URL")
	if apiURL == "" {
		return errors.New("LAUNCHROOM_MCP_API_URL is not set")
	}
	listen := os.Getenv("LAUNCHROOM_MCP_LISTEN")
	if listen == "" {
		listen = ":8090"
	}
	mux := http.NewServeMux()
	mux.Handle("/mcp", mcpserver.NewHTTP(mcpserver.HTTPOptions{Version: version, APIURL: apiURL, Log: os.Stderr}))
	mux.HandleFunc("GET /healthz", func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusNoContent) })
	srv := &http.Server{
		Addr:              listen,
		Handler:           mux,
		ReadHeaderTimeout: 10 * time.Second,
		// Bodies are small JSON; answers may stream for half an hour.
		ReadTimeout: 30 * time.Second,
		IdleTimeout: 2 * time.Minute,
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	failed := make(chan error, 1)
	go func() { failed <- srv.ListenAndServe() }()
	log.Info("serving MCP", "listen", listen, "api", apiURL, "version", version)
	select {
	case err := <-failed:
		return err
	case <-ctx.Done():
	}
	// Waiting calls end here; what they wait for carries on in launchroom.
	grace, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if err := srv.Shutdown(grace); err != nil {
		return srv.Close()
	}
	return nil
}
