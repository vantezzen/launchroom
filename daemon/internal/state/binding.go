package state

import (
	"errors"
	"regexp"
	"strings"
)

// ---- Response binding (protocol/SIGNING.md §3.1) ----
//
// A dashboard response signature covers the request it answers, not just the
// body: a signature made for one endpoint, server or request never verifies
// as the answer to another (no replay of an old lease, no transfer chunk
// passing as a NodeState). launchroomd asks for it on every request with
// ResponseBindingHeader and accepts nothing else.

const (
	// ResponseBindingHeader asks the dashboard to sign its response over the
	// bound message (value ResponseBindingV1). Dashboards that predate it
	// ignore it and are refused by launchroomd (the control plane is always
	// updated first, docs/03 §10).
	ResponseBindingHeader = "X-Lr-Response-Binding"
	// ResponseBindingV1 is the only binding version.
	ResponseBindingV1 = "v1"
	// ResponseBindingPrefix starts every bound message. It can never start a
	// JSON document, so a bound signature and a raw one never overlap.
	ResponseBindingPrefix = "launchroom-response/v1\n"
)

var (
	bindingMethodPattern = regexp.MustCompile(`^[A-Z]{1,16}$`)
	bindingKeyIDPattern  = regexp.MustCompile(`^[A-Za-z0-9_]{1,64}$`)
	bindingNoncePattern  = regexp.MustCompile(`^[A-Za-z0-9_-]{22}$`)
)

// ResponseBinding names the signed request a response answers: the RFC 9421
// components of protocol/SIGNING.md §2.2 that identify it.
type ResponseBinding struct {
	// Method is the request method, uppercase.
	Method string `json:"method"`
	// Path is the "@path" component (as sent, still percent-encoded).
	Path string `json:"path"`
	// Query is the "@query" component ("?" plus the raw query, or "?").
	Query string `json:"query"`
	// KeyID is the request's keyid: the server id, or "enroll".
	KeyID string `json:"keyId"`
	// Nonce is the request's X-LR-Nonce.
	Nonce string `json:"nonce"`
}

// Validate checks the components by grammar; none may hold a line break.
func (b ResponseBinding) Validate() error {
	switch {
	case !bindingMethodPattern.MatchString(b.Method):
		return errors.New("state: response binding: invalid method")
	case !strings.HasPrefix(b.Path, "/") || len(b.Path) > 2048 || strings.ContainsAny(b.Path, "\r\n"):
		return errors.New("state: response binding: invalid path")
	case !strings.HasPrefix(b.Query, "?") || len(b.Query) > 4096 || strings.ContainsAny(b.Query, "\r\n"):
		return errors.New("state: response binding: invalid query")
	case !bindingKeyIDPattern.MatchString(b.KeyID):
		return errors.New("state: response binding: invalid keyid")
	case !bindingNoncePattern.MatchString(b.Nonce):
		return errors.New("state: response binding: invalid nonce")
	}
	return nil
}

// Message is what the dashboard signs for a response with body:
//
//	launchroom-response/v1\n<method>\n<path>\n<query>\n<keyid>\n<nonce>\n<body>
//
// Every component is one line (Validate), so the message is unambiguous.
func (b ResponseBinding) Message(body []byte) []byte {
	var sb strings.Builder
	sb.Grow(len(ResponseBindingPrefix) + len(b.Method) + len(b.Path) + len(b.Query) + len(b.KeyID) + len(b.Nonce) + 5 + len(body))
	sb.WriteString(ResponseBindingPrefix)
	for _, part := range []string{b.Method, b.Path, b.Query, b.KeyID, b.Nonce} {
		sb.WriteString(part)
		sb.WriteByte('\n')
	}
	sb.Write(body)
	return []byte(sb.String())
}
