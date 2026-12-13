package objectcopy

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net/netip"
	"strconv"
	"strings"
	"sync"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Metadata a copy writes on every object (lower case, without x-amz-meta-).
const (
	MetaSourceETag = "lr-source-etag"
	MetaSourceSize = "lr-source-size"
)

// target is the bucket a copy writes into.
type target struct {
	c      *s3.Client
	bucket string
	prefix string
}

// Names in an s3 target's sealed credentials (D150).
const (
	EnvTargetAccessKey = "TARGET_ACCESS_KEY_ID"
	EnvTargetSecretKey = "TARGET_SECRET_ACCESS_KEY"
)

// openTarget connects to the target: a workload's S3 API on its own
// container address with the keys from its own sealed env, or (kind s3) a
// bucket at an S3 endpoint through the remote file rules with the keys
// sealed to this server and task. An s3 target's bucket must exist.
func openTarget(ctx context.Context, o Options, task state.TaskID, t *state.ObjectTarget) (*target, error) {
	if t.IsS3() {
		return openS3Target(ctx, o, task, t)
	}
	c, err := dialWorkload(ctx, o, t.Workload, t.Port, t.Path, t.Region, t.AccessKeyEnv, t.SecretKeyEnv, "target")
	if err != nil {
		return nil, err
	}
	tg := &target{c: c, bucket: string(t.Bucket), prefix: string(t.Prefix)}
	if err := c.HeadBucket(ctx, tg.bucket); err != nil {
		if !s3.IsNotFound(err) || !t.CreateBucket {
			return nil, fmt.Errorf("object copy: the target bucket %s: %w", tg.bucket, err)
		}
		if err := c.CreateBucket(ctx, tg.bucket, string(t.Region)); err != nil {
			return nil, fmt.Errorf("object copy: creating the target bucket %s: %w", tg.bucket, err)
		}
	}
	return tg, nil
}

func openS3Target(ctx context.Context, o Options, task state.TaskID, t *state.ObjectTarget) (*target, error) {
	if t.Credentials == nil {
		return nil, errors.New("object copy: an s3 target needs credentials")
	}
	env, err := sealed.OpenTaskEnv(*t.Credentials, o.SealingKey, o.ServerID, task)
	if err != nil {
		return nil, fmt.Errorf("target credentials: %w", err)
	}
	if len(env) != 2 || env[EnvTargetAccessKey].IsZero() || env[EnvTargetSecretKey].IsZero() {
		return nil, fmt.Errorf("target credentials: the sealed env must hold exactly %s and %s", EnvTargetAccessKey, EnvTargetSecretKey)
	}
	c, err := remoteClient(o, string(t.Endpoint), "", string(t.Region), t.Bucket, t.PathStyle, env[EnvTargetAccessKey], env[EnvTargetSecretKey], "", "target")
	if err != nil {
		return nil, err
	}
	tg := &target{c: c, bucket: string(t.Bucket), prefix: string(t.Prefix)}
	if err := c.HeadBucket(ctx, tg.bucket); err != nil {
		return nil, fmt.Errorf("object copy: the target bucket %s: %w", tg.bucket, err)
	}
	return tg, nil
}

// dialWorkload is an S3 client for a workload's own S3 API on its
// container address, signed with the keys its own sealed env holds.
func dialWorkload(ctx context.Context, o Options, wl state.WorkloadID, port state.Port, path state.S3Path, region state.Region, accessEnv, secretEnv state.EnvName, role string) (*s3.Client, error) {
	if o.Runtime == nil || o.WorkloadEnv == nil {
		return nil, errors.New("object copy: this server can't reach workloads")
	}
	env, err := o.WorkloadEnv(wl)
	if err != nil {
		return nil, fmt.Errorf("object copy: the %s's environment: %w", role, err)
	}
	access, secretKey := env[string(accessEnv)], env[string(secretEnv)]
	if access.IsZero() || secretKey.IsZero() {
		return nil, fmt.Errorf("object copy: the %s has no %s or %s", role, accessEnv, secretEnv)
	}
	_, ip, err := o.Runtime.WorkloadAddress(ctx, wl)
	if err != nil {
		return nil, fmt.Errorf("object copy: the %s isn't running: %w", role, err)
	}
	return workloadClient(netip.AddrPortFrom(ip, uint16(port)), string(path), string(region), access, secretKey) //nolint:gosec // validated 1-65535
}

// workloadClient is an S3 client that only ever dials ap (a workload's own
// container address): plain http on the environment network.
func workloadClient(ap netip.AddrPort, path, region string, access, secretKey secret.Secret) (*s3.Client, error) {
	return s3.New(s3.Config{Endpoint: "http://" + ap.String(), Path: path, Region: region, PathStyle: true, Access: access, Secret: secretKey, Transport: s3.WorkloadTransport(ap)})
}

// localTarget reports whether a copy writes to this server's disk.
func localTarget(t *state.ObjectTarget) bool { return t == nil || !t.IsS3() }

// diskOptions are o for a copy's disk checks: none when the target is s3.
func diskOptions(o Options, t *state.ObjectTarget) Options {
	if !localTarget(t) {
		o.Free = nil
	}
	return o
}

// present reports whether the target holds key with the source's size and
// ETag (its own ETag, or the one a copy recorded in its metadata).
func (t *target) present(ctx context.Context, key string, size int64, etag string) (bool, error) {
	in, err := t.c.HeadObject(ctx, t.bucket, key)
	if s3.IsNotFound(err) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	if in.Size != size {
		return false, nil
	}
	if etag == "" {
		return in.Meta[MetaSourceSize] == strconv.FormatInt(size, 10), nil
	}
	return in.ETag == etag || in.Meta[MetaSourceETag] == etag, nil
}

// upload writes body (size bytes, -1 unknown) to key: one PUT up to a part,
// a multipart upload above (streamed part by part when the size is known,
// buffered one part at a time when it isn't).
func (t *target) upload(ctx context.Context, key string, body io.Reader, size, partSize int64, in s3.Info) (int64, error) {
	if size >= 0 && size <= partSize {
		_, err := t.c.PutObject(ctx, t.bucket, key, body, size, in)
		return size, err
	}
	if size < 0 {
		var first bytes.Buffer
		n, err := io.CopyN(&first, body, partSize+1)
		if err != nil && !errors.Is(err, io.EOF) {
			return 0, err
		}
		if n <= partSize {
			_, err := t.c.PutObject(ctx, t.bucket, key, bytes.NewReader(first.Bytes()), n, in)
			return n, err
		}
		body = io.MultiReader(&first, body)
	}
	id, err := t.c.CreateMultipart(ctx, t.bucket, key, in)
	if err != nil {
		return 0, err
	}
	written, err := t.parts(ctx, key, id, body, size, partSize)
	if err != nil {
		actx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		_ = t.c.AbortMultipart(actx, t.bucket, key, id)
		cancel()
		return 0, err
	}
	return written, nil
}

func (t *target) parts(ctx context.Context, key, id string, body io.Reader, size, partSize int64) (int64, error) {
	var parts []s3.Part
	var written int64
	buf := []byte(nil)
	for n := 1; ; n++ {
		var r io.Reader
		var length int64
		if size >= 0 {
			length = min(partSize, size-written)
			if length <= 0 {
				break
			}
			r = io.LimitReader(body, length)
		} else {
			if buf == nil {
				buf = make([]byte, partSize)
			}
			m, err := io.ReadFull(body, buf)
			if m == 0 {
				if errors.Is(err, io.EOF) {
					break
				}
				return 0, err
			}
			if err != nil && !errors.Is(err, io.ErrUnexpectedEOF) {
				return 0, err
			}
			r, length = bytes.NewReader(buf[:m]), int64(m)
		}
		etag, err := t.c.UploadPart(ctx, t.bucket, key, id, n, r, length)
		if err != nil {
			return 0, err
		}
		parts = append(parts, s3.Part{Number: n, ETag: etag})
		written += length
		if size < 0 && length < partSize {
			break
		}
	}
	if len(parts) == 0 {
		return 0, errors.New("the source sent no data")
	}
	return written, t.c.CompleteMultipart(ctx, t.bucket, key, id, parts)
}

// validKey checks a key a copy writes: valid UTF-8, at most 1024 bytes, no
// control characters.
func validKey(key string) error {
	if key == "" || len(key) > maxKeyBytes {
		return errors.New("the name is empty or longer than 1024 bytes")
	}
	if !utf8.ValidString(key) {
		return errors.New("the name isn't valid UTF-8")
	}
	for _, r := range key {
		if unicode.IsControl(r) {
			return errors.New("the name holds control characters")
		}
	}
	return nil
}

// displayKey is a key for the task log and the result: one line, clipped.
func displayKey(key string) string {
	key = strings.ToValidUTF8(key, "?")
	key = strings.Map(func(r rune) rune {
		if unicode.IsControl(r) {
			return '?'
		}
		return r
	}, key)
	if strings.TrimSpace(key) == "" {
		key = "(unnamed)"
	}
	return state.Clip(key, 256)
}

// failures collects up to MaxObjectFailures failures and counts all.
type failures struct {
	mu    sync.Mutex
	n     int64
	items []state.ObjectFailure
}

func (f *failures) add(key string, err error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.n++
	if len(f.items) < state.MaxObjectFailures {
		f.items = append(f.items, state.ObjectFailure{Key: displayKey(key), Reason: state.Clip(oneLine(err.Error()), 256)})
	}
}

func oneLine(s string) string {
	s = strings.Join(strings.Fields(s), " ")
	if s == "" {
		return "failed"
	}
	return s
}

// retry runs fn up to tries times while its error is transient.
func retry(ctx context.Context, o Options, transient func(error) bool, fn func() error) error {
	var err error
	for i := range o.Tries {
		if err = fn(); err == nil || !transient(err) || ctx.Err() != nil {
			return err
		}
		if i == o.Tries-1 {
			break
		}
		select {
		case <-time.After(o.RetryDelay * time.Duration(1<<i)):
		case <-ctx.Done():
			return ctx.Err()
		}
	}
	return err
}

// keptInfo is what a copy writes on the target: the kept headers, the
// source's user metadata and the copy's own markers.
func keptInfo(in s3.Info, etag string, size int64) s3.Info {
	meta := make(map[string]string, len(in.Meta)+2)
	for k, v := range in.Meta {
		if k != MetaSourceETag && k != MetaSourceSize && validMetaName(k) && validMetaValue(v) {
			meta[k] = v
		}
	}
	if etag != "" {
		meta[MetaSourceETag] = etag
	}
	if size >= 0 {
		meta[MetaSourceSize] = strconv.FormatInt(size, 10)
	}
	return s3.Info{ContentType: in.ContentType, CacheControl: in.CacheControl, ContentDisposition: in.ContentDisposition, ContentEncoding: in.ContentEncoding, Meta: meta}
}

func validMetaName(k string) bool {
	if k == "" || len(k) > 128 {
		return false
	}
	for _, r := range k {
		if (r < 'a' || r > 'z') && (r < '0' || r > '9') && r != '-' && r != '_' && r != '.' {
			return false
		}
	}
	return true
}

func validMetaValue(v string) bool {
	if len(v) > 2048 {
		return false
	}
	for _, r := range v {
		if r < 0x20 || r == 0x7f || r > 0x7e {
			return false
		}
	}
	return true
}

// targetKey maps a source key (under the source prefix) to the target.
func (t *target) key(sourceKey, sourcePrefix string) string {
	return t.prefix + strings.TrimPrefix(sourceKey, sourcePrefix)
}
