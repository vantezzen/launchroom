package backup

import (
	"context"
	"crypto/tls"
	"net"
	"net/http"
)

// Shared address rules (D134, D144): object copies dial S3 sources and
// public file URLs with exactly the rules of remote file downloads.

// AllowsHTTP reports whether plain http may be used at all (only to
// addresses LR_FIREWALL_ALLOW_PRIVATE lists).
func (o RemoteOptions) AllowsHTTP() bool { return len(o.AllowPrivate) > 0 }

// Transport returns an HTTP transport whose every connection is dialled to
// an address checked by the remote-file rules for scheme ("https" or
// "http"): no proxy, TLS 1.2 or newer, no transparent decompression.
func (o RemoteOptions) Transport(scheme string) *http.Transport {
	return &http.Transport{
		Proxy: nil,
		DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
			host, port, err := net.SplitHostPort(addr)
			if err != nil {
				return nil, errRemoteConnect
			}
			ctx, cancel := context.WithTimeout(ctx, remoteConnectTimeout)
			defer cancel()
			return o.dialChecked(ctx, scheme, host, port)
		},
		TLSClientConfig:       &tls.Config{MinVersion: tls.VersionTLS12, RootCAs: o.RootCAs},
		TLSHandshakeTimeout:   remoteConnectTimeout,
		ResponseHeaderTimeout: remoteHeaderTimeout,
		DisableCompression:    true,
		MaxIdleConnsPerHost:   8,
		ForceAttemptHTTP2:     true,
	}
}

// CheckURL parses a file URL by the remote-file rules (https, or http with
// an allow-list; no user info) and returns its scheme, host and port. The
// address itself is checked when it is dialled.
func (o RemoteOptions) CheckURL(raw string) (scheme, host, port string, err error) {
	r, err := parseRemoteURL(raw, o)
	if err != nil {
		return "", "", "", err
	}
	return r.u.Scheme, r.u.Hostname(), r.port(), nil
}

// RemoteReason maps a client error to a sentence without the URL.
func RemoteReason(err error) error { return classifyRemote(err) }
