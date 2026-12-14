// Package s3 is a small S3 client for launchroomd's object copies and
// Bucket services (D144): SigV4 header signing, ListObjectsV2, objects
// (head, streaming get, put, multipart), buckets and bucket policies. It
// takes its HTTP transport from the caller, so every connection goes
// through the caller's address rules, and an S3 API may live under a path
// on its endpoint (Supabase: /storage/v1/s3). Errors carry the operation,
// the S3 error code and the status only: never credentials, signatures,
// query strings or response bodies.
package s3

import (
	"bytes"
	"context"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

// Config configures a Client.
type Config struct {
	// Endpoint is scheme://host[:port], nothing else.
	Endpoint string
	// Path is where the S3 API lives on the endpoint ("" or "/s3").
	Path string
	// Region signs the requests (default us-east-1).
	Region string
	// PathStyle puts the bucket in the path instead of the host name. It is
	// implied for an API under a path and for an IP address or localhost
	// endpoint, which have no bucket subdomains.
	PathStyle bool
	// Access and Secret sign the requests; both empty: anonymous.
	Access, Secret, SessionToken secret.Secret
	// Transport sends the requests (required: the caller's dial rules).
	Transport http.RoundTripper
	// Timeout bounds requests without a body stream (default 2 minutes).
	Timeout time.Duration
	Now     func() time.Time
}

// Client talks to one S3 endpoint.
type Client struct {
	scheme, host, path string
	pathStyle          bool
	sig                *signer
	hc                 *http.Client
	timeout            time.Duration
	now                func() time.Time
}

// New checks the config and returns a client.
func New(c Config) (*Client, error) {
	u, err := url.Parse(c.Endpoint)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" || u.User != nil || (u.Path != "" && u.Path != "/") || u.RawQuery != "" {
		return nil, errors.New("s3: the endpoint must be http(s)://host[:port]")
	}
	if c.Transport == nil {
		return nil, errors.New("s3: a transport is required")
	}
	if c.Path != "" && (!strings.HasPrefix(c.Path, "/") || strings.HasSuffix(c.Path, "/") || strings.ContainsAny(c.Path, "?#%")) {
		return nil, errors.New("s3: the api path must start with / and have no query")
	}
	if c.Region == "" {
		c.Region = "us-east-1"
	}
	if c.Timeout <= 0 {
		c.Timeout = 2 * time.Minute
	}
	if c.Now == nil {
		c.Now = time.Now
	}
	cl := &Client{
		scheme: u.Scheme, host: u.Host, path: c.Path, pathStyle: c.PathStyle || c.Path != "" || hostOnlyEndpoint(u.Hostname()),
		hc: &http.Client{
			Transport: c.Transport,
			// S3 APIs answer, they don't redirect: a redirect is refused.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
		timeout: c.Timeout, now: c.Now,
	}
	if c.Access.IsZero() != c.Secret.IsZero() {
		return nil, errors.New("s3: an access key needs its secret")
	}
	if !c.Access.IsZero() {
		cl.sig = &signer{access: c.Access.Reveal(), secretKey: c.Secret.Reveal(), token: c.SessionToken.Reveal(), region: c.Region}
	}
	return cl, nil
}

// hostOnlyEndpoint reports a host that can't carry a bucket subdomain.
func hostOnlyEndpoint(h string) bool {
	return h == "localhost" || net.ParseIP(h) != nil
}

// Error is an S3 error answer or a transport failure.
type Error struct {
	Op     string
	Status int    // 0: no answer
	Code   string // S3 error code ("NoSuchKey"), when the answer had one
	cause  error
}

func (e *Error) Error() string {
	switch {
	case e.Status == 0:
		return "s3: " + e.Op + ": " + e.cause.Error()
	case e.Code != "":
		return fmt.Sprintf("s3: %s: %s (HTTP %d)", e.Op, e.Code, e.Status)
	}
	return fmt.Sprintf("s3: %s: HTTP %d", e.Op, e.Status)
}

func (e *Error) Unwrap() error { return e.cause }

// IsNotFound reports a missing object, bucket or policy.
func IsNotFound(err error) bool {
	var e *Error
	if !errors.As(err, &e) {
		return false
	}
	return e.Status == http.StatusNotFound || e.Code == "NoSuchKey" || e.Code == "NoSuchBucket" || e.Code == "NoSuchBucketPolicy"
}

// IsCode reports an S3 error with code.
func IsCode(err error, code string) bool {
	var e *Error
	return errors.As(err, &e) && e.Code == code
}

// Transient reports an error worth retrying: no answer, a throttle or a
// server error.
func Transient(err error) bool {
	var e *Error
	if !errors.As(err, &e) {
		return false
	}
	if errors.Is(err, context.Canceled) {
		return false
	}
	return e.Status == 0 || e.Status == http.StatusTooManyRequests || e.Status >= 500 || e.Code == "SlowDown" || e.Code == "RequestTimeout"
}

// target builds the request URL for bucket and key (key "" is the bucket).
func (c *Client) target(bucket, key string) (host, rawPath, path string) {
	host = c.host
	parts := []string{c.path}
	if bucket != "" {
		if c.pathStyle {
			parts = append(parts, "/"+bucket)
		} else {
			host = bucket + "." + c.host
		}
	}
	p := strings.Join(parts, "")
	if key != "" {
		p += "/" + key
	}
	if p == "" {
		p = "/"
	}
	return host, uriEncode(p, true), p
}

type request struct {
	op, method, bucket, key string
	query                   url.Values
	header                  http.Header
	body                    io.Reader
	size                    int64 // -1 unknown
	hash                    string
	stream                  bool // the caller reads the body: no request timeout
}

func (c *Client) do(ctx context.Context, r request) (*http.Response, error) {
	host, raw, path := c.target(r.bucket, r.key)
	u := &url.URL{Scheme: c.scheme, Host: host, Path: path, RawPath: raw, RawQuery: canonicalQuery(r.query)}
	var cancel context.CancelFunc = func() {}
	if !r.stream && r.body == nil {
		ctx, cancel = context.WithTimeout(ctx, c.timeout)
	}
	req, err := http.NewRequestWithContext(ctx, r.method, u.String(), r.body)
	if err != nil {
		cancel()
		return nil, &Error{Op: r.op, cause: errors.New("bad request")}
	}
	req.Header.Set("User-Agent", "launchroomd")
	for k, vs := range r.header {
		req.Header[k] = vs
	}
	if r.body != nil && r.size >= 0 {
		req.ContentLength = r.size
		if r.size == 0 {
			req.Body = http.NoBody
		}
	}
	hash := r.hash
	if hash == "" {
		hash = EmptySHA256
	}
	if c.sig != nil {
		c.sig.sign(req, raw, hash, c.now())
	}
	res, err := c.hc.Do(req)
	if err != nil {
		cancel()
		return nil, &Error{Op: r.op, cause: transportError(err)}
	}
	if res.StatusCode >= 300 {
		e := &Error{Op: r.op, Status: res.StatusCode}
		if res.StatusCode != http.StatusNotModified {
			var body struct {
				Code string `xml:"Code"`
			}
			b, _ := io.ReadAll(io.LimitReader(res.Body, 64<<10))
			if xml.Unmarshal(b, &body) == nil && validCode(body.Code) {
				e.Code = body.Code
			}
		}
		_ = res.Body.Close()
		cancel()
		return nil, e
	}
	if r.stream {
		res.Body = &cancelBody{ReadCloser: res.Body, cancel: cancel}
	} else {
		b, err := io.ReadAll(io.LimitReader(res.Body, 16<<20))
		_ = res.Body.Close()
		cancel()
		if err != nil {
			return nil, &Error{Op: r.op, cause: transportError(err)}
		}
		res.Body = io.NopCloser(bytes.NewReader(b))
	}
	return res, nil
}

// call sends a request whose answer body isn't needed.
func (c *Client) call(ctx context.Context, r request) error {
	res, err := c.do(ctx, r)
	if err != nil {
		return err
	}
	return res.Body.Close()
}

// transportError drops the request URL a *url.Error carries.
func transportError(err error) error {
	var ue *url.Error
	if errors.As(err, &ue) {
		if errors.Is(ue.Err, context.Canceled) {
			return context.Canceled
		}
		if errors.Is(ue.Err, context.DeadlineExceeded) {
			return context.DeadlineExceeded
		}
		return ue.Err
	}
	return err
}

func validCode(s string) bool {
	if s == "" || len(s) > 64 {
		return false
	}
	for _, r := range s {
		if (r < 'A' || r > 'Z') && (r < 'a' || r > 'z') && (r < '0' || r > '9') && r != '.' {
			return false
		}
	}
	return true
}

type cancelBody struct {
	io.ReadCloser
	cancel context.CancelFunc
}

func (b *cancelBody) Close() error {
	err := b.ReadCloser.Close()
	b.cancel()
	return err
}

// Object is one listed object.
type Object struct {
	Key  string
	Size int64
	ETag string
}

// Page is one page of a listing.
type Page struct {
	Objects []Object
	// Next is the continuation token of the next page ("" when done).
	Next string
}

// ListObjects reads one ListObjectsV2 page of up to maxKeys keys.
func (c *Client) ListObjects(ctx context.Context, bucket, prefix, token string, maxKeys int) (Page, error) {
	q := url.Values{"list-type": {"2"}}
	if prefix != "" {
		q.Set("prefix", prefix)
	}
	if token != "" {
		q.Set("continuation-token", token)
	}
	if maxKeys > 0 {
		q.Set("max-keys", strconv.Itoa(maxKeys))
	}
	res, err := c.do(ctx, request{op: "list objects", method: http.MethodGet, bucket: bucket, query: q})
	if err != nil {
		return Page{}, err
	}
	defer func() { _ = res.Body.Close() }()
	var out struct {
		IsTruncated           bool   `xml:"IsTruncated"`
		NextContinuationToken string `xml:"NextContinuationToken"`
		Contents              []struct {
			Key  string `xml:"Key"`
			Size int64  `xml:"Size"`
			ETag string `xml:"ETag"`
		} `xml:"Contents"`
	}
	if err := xml.NewDecoder(res.Body).Decode(&out); err != nil {
		return Page{}, &Error{Op: "list objects", Status: res.StatusCode, cause: errors.New("unreadable listing")}
	}
	p := Page{Objects: make([]Object, 0, len(out.Contents))}
	for _, o := range out.Contents {
		p.Objects = append(p.Objects, Object{Key: o.Key, Size: o.Size, ETag: TrimETag(o.ETag)})
	}
	if out.IsTruncated {
		if out.NextContinuationToken == "" {
			return Page{}, &Error{Op: "list objects", Status: res.StatusCode, cause: errors.New("a truncated listing without a continuation token")}
		}
		p.Next = out.NextContinuationToken
	}
	return p, nil
}

// TrimETag drops the quotes around an ETag.
func TrimETag(s string) string { return strings.Trim(strings.TrimSpace(s), `"`) }

// Info is an object's size, ETag and the headers a copy keeps.
type Info struct {
	Size               int64
	ETag               string
	ContentType        string
	CacheControl       string
	ContentDisposition string
	ContentEncoding    string
	// Meta is the user metadata, by lower-case name without x-amz-meta-.
	Meta map[string]string
}

func infoOf(h http.Header, size int64) Info {
	in := Info{
		Size: size, ETag: TrimETag(h.Get("ETag")), ContentType: h.Get("Content-Type"), CacheControl: h.Get("Cache-Control"),
		ContentDisposition: h.Get("Content-Disposition"), ContentEncoding: h.Get("Content-Encoding"), Meta: map[string]string{},
	}
	for k, vs := range h {
		lk := strings.ToLower(k)
		if name, ok := strings.CutPrefix(lk, "x-amz-meta-"); ok && name != "" && len(vs) > 0 {
			in.Meta[name] = vs[0]
		}
	}
	return in
}

func (in Info) headers() http.Header {
	h := http.Header{}
	set := func(k, v string) {
		if v != "" {
			h.Set(k, v)
		}
	}
	set("Content-Type", in.ContentType)
	set("Cache-Control", in.CacheControl)
	set("Content-Disposition", in.ContentDisposition)
	set("Content-Encoding", in.ContentEncoding)
	for k, v := range in.Meta {
		h.Set("X-Amz-Meta-"+k, v)
	}
	return h
}

// HeadObject reads an object's info.
func (c *Client) HeadObject(ctx context.Context, bucket, key string) (Info, error) {
	res, err := c.do(ctx, request{op: "head object", method: http.MethodHead, bucket: bucket, key: key})
	if err != nil {
		return Info{}, err
	}
	defer func() { _ = res.Body.Close() }()
	return infoOf(res.Header, res.ContentLength), nil
}

// GetObject streams an object; the caller closes the body.
func (c *Client) GetObject(ctx context.Context, bucket, key string) (io.ReadCloser, Info, error) {
	res, err := c.do(ctx, request{op: "get object", method: http.MethodGet, bucket: bucket, key: key, stream: true})
	if err != nil {
		return nil, Info{}, err
	}
	return res.Body, infoOf(res.Header, res.ContentLength), nil
}

// PutObject uploads size bytes of body (unsigned payload) with in's headers.
func (c *Client) PutObject(ctx context.Context, bucket, key string, body io.Reader, size int64, in Info) (string, error) {
	res, err := c.do(ctx, request{op: "put object", method: http.MethodPut, bucket: bucket, key: key, header: in.headers(), body: body, size: size, hash: unsignedPayload})
	if err != nil {
		return "", err
	}
	defer func() { _ = res.Body.Close() }()
	return TrimETag(res.Header.Get("ETag")), nil
}

// Part is an uploaded part of a multipart upload.
type Part struct {
	Number int
	ETag   string
}

// CreateMultipart starts a multipart upload.
func (c *Client) CreateMultipart(ctx context.Context, bucket, key string, in Info) (string, error) {
	res, err := c.do(ctx, request{op: "create multipart upload", method: http.MethodPost, bucket: bucket, key: key, query: url.Values{"uploads": {""}}, header: in.headers()})
	if err != nil {
		return "", err
	}
	defer func() { _ = res.Body.Close() }()
	var out struct {
		UploadID string `xml:"UploadId"`
	}
	if err := xml.NewDecoder(res.Body).Decode(&out); err != nil || out.UploadID == "" {
		return "", &Error{Op: "create multipart upload", Status: res.StatusCode, cause: errors.New("no upload id")}
	}
	return out.UploadID, nil
}

// UploadPart uploads part n (from 1).
func (c *Client) UploadPart(ctx context.Context, bucket, key, uploadID string, n int, body io.Reader, size int64) (string, error) {
	q := url.Values{"partNumber": {strconv.Itoa(n)}, "uploadId": {uploadID}}
	res, err := c.do(ctx, request{op: "upload part", method: http.MethodPut, bucket: bucket, key: key, query: q, body: body, size: size, hash: unsignedPayload})
	if err != nil {
		return "", err
	}
	defer func() { _ = res.Body.Close() }()
	return TrimETag(res.Header.Get("ETag")), nil
}

// CompleteMultipart finishes a multipart upload.
func (c *Client) CompleteMultipart(ctx context.Context, bucket, key, uploadID string, parts []Part) error {
	var b bytes.Buffer
	b.WriteString(`<CompleteMultipartUpload xmlns="http://s3.amazonaws.com/doc/2006-03-01/">`)
	for _, p := range parts {
		fmt.Fprintf(&b, `<Part><PartNumber>%d</PartNumber><ETag>"%s"</ETag></Part>`, p.Number, xmlText(p.ETag))
	}
	b.WriteString(`</CompleteMultipartUpload>`)
	body := b.Bytes()
	res, err := c.do(ctx, request{
		op: "complete multipart upload", method: http.MethodPost, bucket: bucket, key: key, query: url.Values{"uploadId": {uploadID}},
		header: http.Header{"Content-Type": {"application/xml"}}, body: bytes.NewReader(body), size: int64(len(body)), hash: sha256Hex(body),
	})
	if err != nil {
		return err
	}
	defer func() { _ = res.Body.Close() }()
	// An error can arrive inside a 200 answer.
	var out struct {
		XMLName xml.Name
		Code    string `xml:"Code"`
	}
	if xml.NewDecoder(res.Body).Decode(&out) == nil && out.XMLName.Local == "Error" {
		e := &Error{Op: "complete multipart upload", Status: res.StatusCode}
		if validCode(out.Code) {
			e.Code = out.Code
		}
		return e
	}
	return nil
}

// AbortMultipart drops an unfinished multipart upload.
func (c *Client) AbortMultipart(ctx context.Context, bucket, key, uploadID string) error {
	err := c.call(ctx, request{op: "abort multipart upload", method: http.MethodDelete, bucket: bucket, key: key, query: url.Values{"uploadId": {uploadID}}})
	return err
}

// DeleteObject removes an object; one that is gone already is fine.
func (c *Client) DeleteObject(ctx context.Context, bucket, key string) error {
	err := c.call(ctx, request{op: "delete object", method: http.MethodDelete, bucket: bucket, key: key})
	if IsNotFound(err) {
		return nil
	}
	return err
}

func xmlText(s string) string {
	var b bytes.Buffer
	_ = xml.EscapeText(&b, []byte(s))
	return b.String()
}

// HeadBucket checks the bucket exists and the keys reach it.
func (c *Client) HeadBucket(ctx context.Context, bucket string) error {
	err := c.call(ctx, request{op: "head bucket", method: http.MethodHead, bucket: bucket})
	return err
}

// CreateBucket creates the bucket; one the keys own already is fine.
func (c *Client) CreateBucket(ctx context.Context, bucket, region string) error {
	r := request{op: "create bucket", method: http.MethodPut, bucket: bucket}
	if region != "" && region != "us-east-1" {
		body := []byte(`<CreateBucketConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><LocationConstraint>` + xmlText(region) + `</LocationConstraint></CreateBucketConfiguration>`)
		r.body, r.size, r.hash = bytes.NewReader(body), int64(len(body)), sha256Hex(body)
		r.header = http.Header{"Content-Type": {"application/xml"}}
	}
	err := c.call(ctx, r)
	if IsCode(err, "BucketAlreadyOwnedByYou") {
		return nil
	}
	return err
}

// PutBucketPolicy sets the bucket's policy document.
func (c *Client) PutBucketPolicy(ctx context.Context, bucket string, policy []byte) error {
	err := c.call(ctx, request{
		op: "put bucket policy", method: http.MethodPut, bucket: bucket, query: url.Values{"policy": {""}},
		header: http.Header{"Content-Type": {"application/json"}}, body: bytes.NewReader(policy), size: int64(len(policy)), hash: sha256Hex(policy),
	})
	return err
}

// DeleteBucketPolicy removes the bucket's policy; none is fine.
func (c *Client) DeleteBucketPolicy(ctx context.Context, bucket string) error {
	err := c.call(ctx, request{op: "delete bucket policy", method: http.MethodDelete, bucket: bucket, query: url.Values{"policy": {""}}})
	if IsNotFound(err) {
		return nil
	}
	return err
}
