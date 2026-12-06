package sealed

import (
	"crypto/ecdh"
	"crypto/rand"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestOpenCronRequestHeaders(t *testing.T) {
	priv, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	seal := func(h state.CronRequestHeaders) state.Sealed {
		t.Helper()
		s, err := SealJSON(h, priv.PublicKey(), rand.Reader)
		if err != nil {
			t.Fatal(err)
		}
		return s
	}
	ok := seal(state.CronRequestHeaders{ServerID: vecServerID, WorkloadID: vecWorkload, Headers: map[string]secret.Secret{"Authorization": "Bearer s3cret"}})
	h, err := OpenCronRequestHeaders(ok, priv, vecServerID, vecWorkload)
	if err != nil || h["Authorization"].Reveal() != "Bearer s3cret" {
		t.Fatalf("open = %v, %v", h, err)
	}
	if _, err := OpenCronRequestHeaders(ok, priv, vecServerID, vecOtherWl); err == nil {
		t.Fatal("headers re-targeted to another cron")
	}
	if _, err := OpenCronRequestHeaders(ok, priv, vecOtherSrv, vecWorkload); err == nil {
		t.Fatal("headers re-targeted to another server")
	}
	for name, hdrs := range map[string]map[string]secret.Secret{
		"denied":    {"Host": "evil.example"},
		"crlf":      {"X-Token": "a\r\nX-Evil: 1"},
		"grammar":   {"X Token": "a"},
		"forwarded": {"x-forwarded-for": "1.2.3.4"},
	} {
		_, err := OpenCronRequestHeaders(seal(state.CronRequestHeaders{ServerID: vecServerID, WorkloadID: vecWorkload, Headers: hdrs}), priv, vecServerID, vecWorkload)
		if err == nil {
			t.Fatalf("%s: accepted", name)
		}
		if strings.Contains(err.Error(), "evil") || strings.Contains(err.Error(), "1.2.3.4") {
			t.Fatalf("%s: error leaks the value: %v", name, err)
		}
	}
	many := map[string]secret.Secret{}
	for i := range state.MaxCronRequestHeaders + 1 {
		many["X-H"+string(rune('a'+i))] = "v"
	}
	if _, err := OpenCronRequestHeaders(seal(state.CronRequestHeaders{ServerID: vecServerID, WorkloadID: vecWorkload, Headers: many}), priv, vecServerID, vecWorkload); err == nil {
		t.Fatal("too many headers accepted")
	}
}
