package state

import (
	"crypto/ed25519"
	"crypto/rand"
	"path/filepath"
	"strings"
	"testing"
)

func testBinding() ResponseBinding {
	return ResponseBinding{Method: "GET", Path: "/daemon/v1/state", Query: "?have=0", KeyID: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", Nonce: "bGF1bmNocm9vbS1ub25jZQ"}
}

func TestResponseBindingValidate(t *testing.T) {
	if err := testBinding().Validate(); err != nil {
		t.Fatal(err)
	}
	bad := map[string]func(*ResponseBinding){
		"lowercase method":  func(b *ResponseBinding) { b.Method = "get" },
		"relative path":     func(b *ResponseBinding) { b.Path = "daemon/v1/state" },
		"newline in path":   func(b *ResponseBinding) { b.Path = "/daemon/v1/state\nPOST" },
		"query without ?":   func(b *ResponseBinding) { b.Query = "have=0" },
		"newline in query":  func(b *ResponseBinding) { b.Query = "?a=\n" },
		"keyid with dash":   func(b *ResponseBinding) { b.KeyID = "srv-1" },
		"short nonce":       func(b *ResponseBinding) { b.Nonce = "abc" },
		"empty":             func(b *ResponseBinding) { *b = ResponseBinding{} },
		"nonce with spaces": func(b *ResponseBinding) { b.Nonce = "bGF1bmNocm9vbS1ub25j Q" },
	}
	for name, mutate := range bad {
		t.Run(name, func(t *testing.T) {
			b := testBinding()
			mutate(&b)
			if b.Validate() == nil {
				t.Fatal("accepted")
			}
		})
	}
	msg := string(testBinding().Message([]byte(`{"a":1}`)))
	if !strings.HasPrefix(msg, ResponseBindingPrefix) || !strings.HasSuffix(msg, "\nbGF1bmNocm9vbS1ub25jZQ\n{\"a\":1}") {
		t.Fatalf("message = %q", msg)
	}
}

// TestBoundStateIsVerifiedAgainstItsRequest: a NodeState verifies only with
// the binding it was signed for, and the store persists that binding so a
// restart re-verifies it (PROTOCOL-1).
func TestBoundStateIsVerifiedAgainstItsRequest(t *testing.T) {
	pub, key, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	v := keyVerifier{pub}
	server := ServerID("srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK")
	ns := validNodeState(t)
	ns.Version = 20
	raw, err := Encode(ns)
	if err != nil {
		t.Fatal(err)
	}
	b := testBinding()
	sig := sign(key, b.Message(raw))

	if _, err := VerifyNodeState(raw, sig, v, server); err == nil {
		t.Fatal("bound signature accepted as a raw one")
	}
	other := b
	other.Nonce = "AAAAAAAAAAAAAAAAAAAAAA"
	if _, err := VerifyBoundNodeState(raw, sig, other, v, server); err == nil {
		t.Fatal("signature accepted for another request")
	}
	if _, err := VerifyBoundNodeState(raw, sign(key, raw), b, v, server); err == nil {
		t.Fatal("raw signature accepted as a bound one")
	}
	ss, err := VerifyBoundNodeState(raw, sig, b, v, server)
	if err != nil {
		t.Fatal(err)
	}

	path := filepath.Join(t.TempDir(), "state.json")
	s := NewStore(path, v, server)
	if err := s.Accept(ss); err != nil {
		t.Fatal(err)
	}
	s2 := NewStore(path, v, server)
	if err := s2.Load(); err != nil {
		t.Fatal(err)
	}
	if got := s2.Current(); got.State.Version != 20 || got.Binding == nil || *got.Binding != b {
		t.Fatalf("reloaded = %+v", got)
	}

	// A state persisted before response binding (raw signature) still loads.
	legacy := NewStore(filepath.Join(t.TempDir(), "state.json"), v, server)
	if err := legacy.Accept(&SignedState{Raw: raw, Signature: sign(key, raw)}); err != nil {
		t.Fatal(err)
	}
}
