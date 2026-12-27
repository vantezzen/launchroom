package controlplane

import (
	"context"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// TransferTimeout bounds one transfer chunk request (D55, docs/14 §12.2): a
// chunk of up to 32 MiB over a slow uplink takes longer than the default.
const TransferTimeout = 5 * time.Minute

// timeoutKey overrides the per-request timeout for one call.
type timeoutKey struct{}

// rawBody is a request body sent as is (not JSON-encoded).
type rawBody struct {
	data        []byte
	contentType string
}

// FetchTransferChunk returns chunk n (0-based) of an uploaded transfer:
// GET /daemon/v1/transfers/{id}/chunks/{n}. The body must be signed by a
// trusted control-plane key (X-LR-Signature) as the answer to this request
// (protocol/SIGNING.md §3.1), so the chunk's bytes, which the person who
// uploaded them chose, can never pass as another document. At most limit bytes.
func (c *Client) FetchTransferChunk(ctx context.Context, id state.TransferID, n int, limit int64) ([]byte, error) {
	if err := id.Validate(); err != nil {
		return nil, fmt.Errorf("controlplane: %w", err)
	}
	if n < 0 || limit < 1 {
		return nil, fmt.Errorf("controlplane: invalid chunk %d", n)
	}
	ctx = context.WithValue(ctx, timeoutKey{}, TransferTimeout)
	r, err := c.do(ctx, http.MethodGet, "transfers/"+string(id)+"/chunks/"+strconv.Itoa(n), nil, nil, http.Header{"Accept": {"application/octet-stream"}}, limit)
	if err != nil {
		return nil, err
	}
	if r.status != http.StatusOK {
		return nil, statusError(r)
	}
	body, _, err := c.verified(r)
	if err != nil {
		return nil, err
	}
	return body, nil
}

// PutTransferChunk uploads chunk n (0-based) of an export:
// PUT /daemon/v1/transfers/{id}/chunks/{n}. The request signature covers
// the body (content-digest).
func (c *Client) PutTransferChunk(ctx context.Context, id state.TransferID, n int, data []byte) error {
	return c.putChunk(ctx, id, n, nil, data)
}

// CheckTransferChunk asks whether chunk n of a stream was stored with this
// digest, without sending it again (D170): nil when it was, HTTP 422 when it
// had another one and 409 when it wasn't stored.
func (c *Client) CheckTransferChunk(ctx context.Context, id state.TransferID, n int, sha256 state.SHA256Hex) error {
	if err := sha256.Validate(); err != nil {
		return fmt.Errorf("controlplane: %w", err)
	}
	return c.putChunk(ctx, id, n, url.Values{"sha256": {string(sha256)}}, nil)
}

func (c *Client) putChunk(ctx context.Context, id state.TransferID, n int, query url.Values, data []byte) error {
	if err := id.Validate(); err != nil {
		return fmt.Errorf("controlplane: %w", err)
	}
	if n < 0 {
		return fmt.Errorf("controlplane: invalid chunk %d", n)
	}
	ctx = context.WithValue(ctx, timeoutKey{}, TransferTimeout)
	r, err := c.do(ctx, http.MethodPut, "transfers/"+string(id)+"/chunks/"+strconv.Itoa(n), query, rawBody{data: data, contentType: "application/octet-stream"}, nil, maxResponseBytes)
	if err != nil {
		return err
	}
	if r.status != http.StatusOK && r.status != http.StatusNoContent {
		return statusError(r)
	}
	return nil
}

// TransferStream is how far a stream is (D170):
// GET /daemon/v1/transfers/{id}/stream, signed like every document.
func (c *Client) TransferStream(ctx context.Context, id state.TransferID) (*state.TransferStream, error) {
	if err := id.Validate(); err != nil {
		return nil, fmt.Errorf("controlplane: %w", err)
	}
	r, err := c.do(ctx, http.MethodGet, "transfers/"+string(id)+"/stream", nil, nil, nil, maxResponseBytes)
	if err != nil {
		return nil, err
	}
	if r.status != http.StatusOK {
		return nil, statusError(r)
	}
	return decodeSigned[state.TransferStream](c, r)
}

// AckTransfer says that this import attempt has taken every chunk of a
// stream below next (D170): POST /daemon/v1/transfers/{id}/ack.
func (c *Client) AckTransfer(ctx context.Context, id state.TransferID, next, attempt int) error {
	if err := id.Validate(); err != nil {
		return fmt.Errorf("controlplane: %w", err)
	}
	ack := &state.TransferAck{TypeMeta: state.NewTypeMeta(state.KindTransferAck), Next: next, Attempt: attempt}
	if err := ack.Validate(); err != nil {
		return fmt.Errorf("controlplane: %w", err)
	}
	r, err := c.do(ctx, http.MethodPost, "transfers/"+string(id)+"/ack", nil, ack, nil, maxResponseBytes)
	if err != nil {
		return err
	}
	if r.status != http.StatusOK && r.status != http.StatusNoContent {
		return statusError(r)
	}
	return nil
}
