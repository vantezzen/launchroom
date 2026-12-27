package controlplane

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/identity"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const transferID = state.TransferID("dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R0")

func TestTransferChunks(t *testing.T) {
	id, _ := identity.Generate()
	f, srv := newFakeCP(t, id.SigningPublicKey())
	c := clientFor(t, id, srv.URL, string(serverID), identity.KeySet{kid: f.pub()})
	ctx := context.Background()

	t.Run("fetch verifies the signature", func(t *testing.T) {
		f.set(func(r *http.Request, _ []byte) reply {
			if r.Method != http.MethodGet || r.URL.Path != "/daemon/v1/transfers/"+string(transferID)+"/chunks/3" {
				t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
			}
			if r.Header.Get("Accept") != "application/octet-stream" {
				t.Errorf("accept %q", r.Header.Get("Accept"))
			}
			return reply{status: 200, body: "\x00\x01chunk"}
		})
		got, err := c.FetchTransferChunk(ctx, transferID, 3, 1<<20)
		if err != nil || string(got) != "\x00\x01chunk" {
			t.Fatalf("%q %v", got, err)
		}
		f.set(func(*http.Request, []byte) reply { return reply{status: 200, body: "x", sign: "other"} })
		var se *SignatureError
		if _, err := c.FetchTransferChunk(ctx, transferID, 3, 1<<20); !errors.As(err, &se) {
			t.Fatalf("forged chunk accepted: %v", err)
		}
		f.set(func(*http.Request, []byte) reply { return reply{status: 200, body: strings.Repeat("a", 10)} })
		if _, err := c.FetchTransferChunk(ctx, transferID, 3, 5); err == nil {
			t.Fatal("oversized chunk accepted")
		}
		f.set(func(*http.Request, []byte) reply { return reply{status: 410, body: "gone", sign: "none"} })
		var api *APIError
		if _, err := c.FetchTransferChunk(ctx, transferID, 3, 5); !errors.As(err, &api) || api.Status != 410 {
			t.Fatalf("%v", err)
		}
	})

	t.Run("put sends the raw body", func(t *testing.T) {
		data := bytes.Repeat([]byte{0xff, 0x00}, 1000)
		f.set(func(r *http.Request, body []byte) reply {
			if r.Method != http.MethodPut || r.Header.Get("Content-Type") != "application/octet-stream" || !bytes.Equal(body, data) {
				t.Errorf("bad put %s %q", r.Method, r.Header.Get("Content-Type"))
			}
			return reply{status: 204, sign: "none"}
		})
		if err := c.PutTransferChunk(ctx, transferID, 0, data); err != nil {
			t.Fatal(err)
		}
		f.set(func(*http.Request, []byte) reply { return reply{status: 404, sign: "none"} })
		if err := c.PutTransferChunk(ctx, transferID, 0, data); err == nil {
			t.Fatal("404 accepted")
		}
	})
}

func TestTransferStream(t *testing.T) {
	id, _ := identity.Generate()
	f, srv := newFakeCP(t, id.SigningPublicKey())
	c := clientFor(t, id, srv.URL, string(serverID), identity.KeySet{kid: f.pub()})
	ctx := context.Background()
	path := "/daemon/v1/transfers/" + string(transferID)

	t.Run("the state is signed", func(t *testing.T) {
		const open = `{"apiVersion":"launchroom.vantezzen.io/v1","kind":"TransferStream","state":"open","next":70,"acked":12}`
		f.set(func(r *http.Request, _ []byte) reply {
			if r.Method != http.MethodGet || r.URL.Path != path+"/stream" {
				t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
			}
			return reply{status: 200, body: open}
		})
		s, err := c.TransferStream(ctx, transferID)
		if err != nil || s.State != state.StreamOpen || s.Next != 70 || s.Acked != 12 {
			t.Fatalf("%+v %v", s, err)
		}
		f.set(func(*http.Request, []byte) reply { return reply{status: 200, body: open, sign: "other"} })
		var se *SignatureError
		if _, err := c.TransferStream(ctx, transferID); !errors.As(err, &se) {
			t.Fatalf("forged state accepted: %v", err)
		}
	})

	t.Run("ack", func(t *testing.T) {
		f.set(func(r *http.Request, body []byte) reply {
			var a state.TransferAck
			if err := json.Unmarshal(body, &a); err != nil || r.Method != http.MethodPost || r.URL.Path != path+"/ack" || a.Kind != state.KindTransferAck || a.Next != 7 || a.Attempt != 2 {
				t.Errorf("%s %s %s", r.Method, r.URL.Path, body)
			}
			return reply{status: 204, sign: "none"}
		})
		if err := c.AckTransfer(ctx, transferID, 7, 2); err != nil {
			t.Fatal(err)
		}
		if err := c.AckTransfer(ctx, transferID, -1, 1); err == nil {
			t.Fatal("negative ack sent")
		}
	})

	t.Run("a digest check sends no bytes", func(t *testing.T) {
		sum := strings.Repeat("ab", 32)
		f.set(func(r *http.Request, body []byte) reply {
			if r.Method != http.MethodPut || r.URL.Path != path+"/chunks/4" || r.URL.Query().Get("sha256") != sum || len(body) != 0 {
				t.Errorf("%s %s %d bytes", r.Method, r.URL, len(body))
			}
			return reply{status: 422, sign: "none"}
		})
		var api *APIError
		if err := c.CheckTransferChunk(ctx, transferID, 4, state.SHA256Hex(sum)); !errors.As(err, &api) || api.Status != 422 {
			t.Fatalf("%v", err)
		}
		if err := c.CheckTransferChunk(ctx, transferID, 4, "nope"); err == nil {
			t.Fatalf("invalid digest: %v", err)
		}
	})
}

func TestRetryAfter(t *testing.T) {
	for in, want := range map[string]time.Duration{"": 0, "-3": 0, "soon": 0, "5": 5 * time.Second, "86400": time.Minute} {
		if got := retryAfter(in); got != want {
			t.Errorf("%q: %s", in, got)
		}
	}
}
