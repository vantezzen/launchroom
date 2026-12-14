package lrbotcheck

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"math/bits"
	"net/http"
	"strconv"
	"strings"
	"time"
)

// Tokens (D158). Both are dot-separated, URL-safe and signed with
// HMAC-SHA256 (truncated to 128 bits) over a domain-separated message that
// binds them to the host, the visitor's network and the user agent:
//
//	challenge: 1.<keyId>.<issued unix>.<difficulty>.<nonce>.<mac>
//	pass:      1.<keyId>.<issued unix>.<mac>
//
// A challenge is valid for ChallengeTTL; its solution is a decimal counter
// n where SHA-256("<challenge>.<n>") starts with difficulty zero bits. The
// pass cookie is valid for PassTTL. Either verifies with any configured key
// whose id it names, so tokens signed before a rotation stay valid while
// the previous key is sent along.

// CookieName is the pass cookie: __Host- keeps it to this exact host,
// HTTPS and path /.
const CookieName = "__Host-lr_pass"

const (
	tokenVersion = "1"
	macBytes     = 16
	nonceBytes   = 16
	maxCounter   = 20
)

var b64 = base64.RawURLEncoding

func (h *Handler) key(id uint32) []byte {
	for _, k := range h.keys {
		if k.id == id {
			return k.raw
		}
	}
	return nil
}

func mac(k []byte, kind string, parts ...string) []byte {
	m := hmac.New(sha256.New, k)
	m.Write([]byte("lr-bot-check/" + kind))
	for _, p := range parts {
		var n [4]byte
		binary.BigEndian.PutUint32(n[:], uint32(len(p))) //nolint:gosec // request values are far below 4 GiB
		m.Write(n[:])
		m.Write([]byte(p))
	}
	return m.Sum(nil)[:macBytes]
}

// binding is what both tokens are bound to.
func binding(r *http.Request, v visitor) []string {
	return []string{host(r), v.network, r.UserAgent()}
}

// newChallenge signs a challenge for the request.
func (h *Handler) newChallenge(r *http.Request, v visitor) string {
	k := h.keys[0]
	id := strconv.FormatUint(uint64(k.id), 10)
	issued := strconv.FormatInt(now().Unix(), 10)
	diff := strconv.Itoa(h.Difficulty)
	nonce := b64.EncodeToString(randomBytes(nonceBytes))
	sig := mac(k.raw, "challenge", append(binding(r, v), id, issued, diff, nonce)...)
	return strings.Join([]string{tokenVersion, id, issued, diff, nonce, b64.EncodeToString(sig)}, ".")
}

// checkSolution verifies a challenge and its counter for the request.
func (h *Handler) checkSolution(r *http.Request, v visitor, challenge, counter string) bool {
	parts := strings.Split(challenge, ".")
	if len(parts) != 6 || parts[0] != tokenVersion || !v.ok {
		return false
	}
	k, issued, ok := h.keyAndTime(parts[1], parts[2])
	if !ok {
		return false
	}
	diff, err := strconv.Atoi(parts[3])
	if err != nil || strconv.Itoa(diff) != parts[3] || diff < h.Difficulty || diff > MaxDifficulty {
		return false
	}
	t := now()
	if issued.After(t.Add(clockSkew)) || t.Sub(issued) > ChallengeTTL {
		return false
	}
	sig, err := b64.DecodeString(parts[5])
	if err != nil || !hmac.Equal(sig, mac(k, "challenge", append(binding(r, v), parts[1], parts[2], parts[3], parts[4])...)) {
		return false
	}
	return validCounter(counter) && LeadingZeroBits(challenge, counter) >= diff
}

func validCounter(n string) bool {
	if n == "" || len(n) > maxCounter || (len(n) > 1 && n[0] == '0') {
		return false
	}
	for i := 0; i < len(n); i++ {
		if n[i] < '0' || n[i] > '9' {
			return false
		}
	}
	return true
}

// LeadingZeroBits counts the leading zero bits of SHA-256("<challenge>.<counter>").
func LeadingZeroBits(challenge, counter string) int {
	sum := sha256.Sum256([]byte(challenge + "." + counter))
	n := 0
	for _, b := range sum {
		if b != 0 {
			return n + bits.LeadingZeros8(b)
		}
		n += 8
	}
	return n
}

// newPass signs a pass for the request.
func (h *Handler) newPass(r *http.Request, v visitor) string {
	k := h.keys[0]
	id := strconv.FormatUint(uint64(k.id), 10)
	issued := strconv.FormatInt(now().Unix(), 10)
	sig := mac(k.raw, "pass", append(binding(r, v), id, issued)...)
	return strings.Join([]string{tokenVersion, id, issued, b64.EncodeToString(sig)}, ".")
}

// validPass reports whether the request carries a valid pass cookie.
func (h *Handler) validPass(r *http.Request, v visitor) bool {
	if !v.ok {
		return false
	}
	for _, c := range r.CookiesNamed(CookieName) {
		if h.checkPass(r, v, c.Value) {
			return true
		}
	}
	return false
}

func (h *Handler) checkPass(r *http.Request, v visitor, value string) bool {
	parts := strings.Split(value, ".")
	if len(parts) != 4 || parts[0] != tokenVersion {
		return false
	}
	k, issued, ok := h.keyAndTime(parts[1], parts[2])
	if !ok {
		return false
	}
	t := now()
	if issued.After(t.Add(clockSkew)) || t.Sub(issued) > PassTTL {
		return false
	}
	sig, err := b64.DecodeString(parts[3])
	return err == nil && hmac.Equal(sig, mac(k, "pass", append(binding(r, v), parts[1], parts[2])...))
}

// keyAndTime parses a token's key id and issue time.
func (h *Handler) keyAndTime(id, issued string) ([]byte, time.Time, bool) {
	n, err := strconv.ParseUint(id, 10, 32)
	if err != nil || strconv.FormatUint(n, 10) != id {
		return nil, time.Time{}, false
	}
	k := h.key(uint32(n))
	sec, err := strconv.ParseInt(issued, 10, 64)
	if k == nil || err != nil || strconv.FormatInt(sec, 10) != issued || sec <= 0 {
		return nil, time.Time{}, false
	}
	return k, time.Unix(sec, 0), true
}
