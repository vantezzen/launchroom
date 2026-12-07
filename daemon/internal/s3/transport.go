package s3

import (
	"context"
	"encoding/json"
	"errors"
	"net"
	"net/http"
	"net/netip"
	"time"
)

// WorkloadTransport dials only ap (a workload's own container address on
// its environment network): plain http, no proxy, any other address is
// refused.
func WorkloadTransport(ap netip.AddrPort) *http.Transport {
	want := ap.String()
	d := net.Dialer{Timeout: 30 * time.Second}
	return &http.Transport{
		Proxy: nil,
		DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
			if addr != want {
				return nil, errors.New("refusing an address other than the workload's own")
			}
			return d.DialContext(ctx, "tcp", want)
		},
		DisableCompression:    true,
		ResponseHeaderTimeout: 5 * time.Minute,
		MaxIdleConnsPerHost:   16,
	}
}

// PublicReadPolicy is the only bucket policy launchroom sets: anyone may
// read objects (GetObject); listing, writing and deleting stay private.
// The bucket name is validated by the caller (S3 DNS-style grammar).
func PublicReadPolicy(bucket string) []byte {
	type statement struct {
		Effect    string   `json:"Effect"`
		Principal string   `json:"Principal"`
		Action    []string `json:"Action"`
		Resource  []string `json:"Resource"`
	}
	doc := struct {
		Version   string      `json:"Version"`
		Statement []statement `json:"Statement"`
	}{"2012-10-17", []statement{{"Allow", "*", []string{"s3:GetObject"}, []string{"arn:aws:s3:::" + bucket + "/*"}}}}
	b, _ := json.Marshal(doc) //nolint:errchkjson // plain strings
	return b
}
